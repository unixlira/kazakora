<?php

namespace App\Modules\Marketplace\Support\Relatorio;

use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\MarketplaceReturn;
use App\Modules\Marketplace\Support\ContributionMargin;
use App\Services\MercadoLivre\MercadoLivreAdsService;
use App\Services\MercadoLivre\MercadoLivreAuthService;
use App\Services\MercadoLivre\MercadoLivreClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Relatório mensal do Mercado Livre (pedido do Lira em 03/12/2026: "temos que
 * estar à frente da Zaio"). Tem tudo o que o relatório da agência mostra
 * (vendas, ticket, visitas, conversão, ADS com ACOS/TACOS/ROAS, top anúncios,
 * página, reputação) e o que ela não tem: o LUCRO real do canal e de cada
 * anúncio, o ADS de cada anúncio e os próximos passos tirados dos números.
 *
 * Fontes: vendas e lucro do nosso banco (os mesmos pedidos e a mesma conta de
 * ContributionMargin do resto do painel); visitas, ADS, qualidade, experiência
 * de compra e reputação da API do Mercado Livre. Toda falha de API vira um
 * aviso no relatório: ele nunca deixa de sair por causa de uma chamada.
 * Cada número vem com o do período anterior de mesmo tamanho.
 */
class RelatorioMercadoLivre
{
    public const CANAL = Order::ORIGIN_MERCADO_LIVRE;

    private const TOP = 10;

    /**
     * Limites de reputação publicados pelo Mercado Livre (60 dias): o da cor
     * verde e o do MercadoLíder. Mediações não vêm na API do vendedor.
     */
    public const LIMITES = [
        'claims' => ['nome' => 'Reclamações', 'cor' => 2.0, 'lider' => 1.0],
        'cancellations' => ['nome' => 'Canceladas por você', 'cor' => 1.5, 'lider' => 0.5],
        'delayed_handling_time' => ['nome' => 'Envios com atraso', 'cor' => 10.0, 'lider' => 6.0],
    ];

    private const TIPOS_ANUNCIO = ['gold_special' => 'Clássico', 'gold_pro' => 'Premium', 'gold_premium' => 'Premium', 'free' => 'Grátis'];

    private array $avisos = [];

    public function __construct(
        private readonly MercadoLivreClient $ml,
        private readonly MercadoLivreAuthService $auth,
        private readonly MercadoLivreAdsService $ads,
        private readonly ContributionMargin $margem,
    ) {}

    /** O período anterior de mesmo tamanho, colado antes de $de. */
    public static function anterior(Carbon $de, Carbon $ate): array
    {
        $dias = (int) $de->copy()->startOfDay()->diffInDays($ate->copy()->startOfDay()) + 1;

        return [$de->copy()->subDays($dias)->startOfDay(), $de->copy()->subDay()->startOfDay()];
    }

    /**
     * @param  Carbon  $de  primeiro dia (inclusive)
     * @param  Carbon  $ate  último dia (inclusive)
     */
    public function gerar(Carbon $de, Carbon $ate): array
    {
        $this->avisos = [];
        $de = $de->copy()->startOfDay();
        $ate = $ate->copy()->startOfDay();
        [$antDe, $antAte] = self::anterior($de, $ate);
        $vendedor = $this->vendedor();

        $vendas = ['atual' => $this->vendas($de, $ate), 'anterior' => $this->vendas($antDe, $antAte)];
        $visitas = [
            'atual' => $this->visitasDoVendedor($vendedor, $de, $ate),
            'anterior' => $this->visitasDoVendedor($vendedor, $antDe, $antAte),
        ];
        $ads = ['atual' => $this->adsDoPeriodo($de, $ate), 'anterior' => $this->adsDoPeriodo($antDe, $antAte, false)];
        foreach (['atual', 'anterior'] as $p) {
            $bruto = $vendas[$p]['bruto'];
            $vendas[$p]['conversao'] = $visitas[$p] ? round($vendas[$p]['vendas'] / $visitas[$p] * 100, 2) : null;
            if ($ads[$p]) {
                $ads[$p]['tacos'] = $bruto > 0 ? round($ads[$p]['investimento'] / $bruto * 100, 2) : null;
                $ads[$p]['roas_geral'] = $ads[$p]['investimento'] > 0 ? round($bruto / $ads[$p]['investimento'], 2) : null;
            }
        }
        $lucro = [
            'atual' => $this->lucro($de, $ate),
            'anterior' => $this->lucro($antDe, $antAte),
        ];
        $produtos = $this->produtos($de, $ate);
        $reputacao = $this->reputacao($vendedor);

        $dados = [
            'canal' => self::CANAL,
            'periodo' => ['de' => $de->toDateString(), 'ate' => $ate->toDateString(), 'dias' => (int) $de->diffInDays($ate) + 1],
            'anterior' => ['de' => $antDe->toDateString(), 'ate' => $antAte->toDateString()],
            'vendas' => $vendas,
            'visitas' => $visitas,
            'ads' => $ads,
            'lucro' => $lucro,
            'produtos' => $produtos,
            'reputacao' => $reputacao,
        ];
        $dados['proximos_passos'] = $this->proximosPassos($dados);
        $dados['avisos'] = array_values(array_unique($this->avisos));
        $dados['gerado_em'] = now()->toIso8601String();

        return $dados;
    }

    // ---------- vendas (nosso banco, os mesmos pedidos do resto do painel) ----------

    private function pedidos(Carbon $de, Carbon $ate)
    {
        return Order::filtrarCanal(DB::table('orders'), self::CANAL)
            ->where('orders.created_at', '>=', $de->copy()->startOfDay())
            ->where('orders.created_at', '<', $ate->copy()->addDay()->startOfDay());
    }

    /**
     * Vendas brutas = todo pedido do período que chegou a ser pago, como no
     * painel do ML: inclui os que depois foram cancelados ou devolvidos, que
     * aparecem separados logo abaixo.
     */
    private function vendas(Carbon $de, Carbon $ate): array
    {
        $receita = ContributionMargin::receitaSql();
        $statusVenda = array_merge(ContributionMargin::REVENUE_STATUSES, [Order::STATUS_CANCELLED]);
        $todos = $this->pedidos($de, $ate)->whereIn('orders.status', $statusVenda);
        $linha = (clone $todos)->selectRaw("COUNT(*) as n, COALESCE(SUM({$receita}), 0) as valor")->first();
        $unidades = (int) DB::table('order_items')->whereIn('order_id', (clone $todos)->select('orders.id'))->sum('quantity');
        $cancel = $this->pedidos($de, $ate)->where('orders.status', Order::STATUS_CANCELLED)
            ->selectRaw("COUNT(*) as n, COALESCE(SUM({$receita}), 0) as valor")->first();
        $dev = DB::table('marketplace_returns')
            ->join('orders', 'orders.id', '=', 'marketplace_returns.order_id')
            ->whereIn('marketplace_returns.order_id', $this->pedidos($de, $ate)->select('orders.id'))
            ->where('marketplace_returns.kind', MarketplaceReturn::KIND_DEVOLUCAO)
            ->where('marketplace_returns.situacao', '!=', MarketplaceReturn::CANCELADA)
            ->selectRaw("COUNT(DISTINCT orders.id) as n, COALESCE(SUM({$receita}), 0) as valor")->first();
        $n = (int) $linha->n;
        $bruto = round((float) $linha->valor, 2);

        return [
            'bruto' => $bruto,
            'vendas' => $n,
            'unidades' => $unidades,
            'ticket' => $n > 0 ? round($bruto / $n, 2) : 0.0,
            'canceladas' => ['n' => (int) $cancel->n, 'valor' => round((float) $cancel->valor, 2)],
            'devolvidas' => ['n' => (int) $dev->n, 'valor' => round((float) $dev->valor, 2)],
            'liquido' => round($bruto - (float) $cancel->valor, 2),
        ];
    }

    private function lucro(Carbon $de, Carbon $ate): ?array
    {
        try {
            $c = $this->margem->conta($de->copy()->startOfDay(), $ate->copy()->addDay()->startOfDay(), self::CANAL);
        } catch (Throwable $e) {
            report($e);
            $this->avisos[] = 'Não consegui calcular o lucro do período.';

            return null;
        }
        $receita = (float) ($c['receita'] ?? 0);

        return [
            'receita' => round($receita, 2),
            'custo_produtos' => round((float) ($c['custo_produtos'] ?? 0), 2),
            'taxas' => round((float) ($c['taxas'] ?? 0), 2),
            'frete' => round((float) ($c['frete'] ?? 0), 2),
            'insumos' => round((float) ($c['insumos'] ?? 0) + (float) ($c['insumos_lancados'] ?? 0), 2),
            'ads' => round((float) ($c['ads'] ?? 0), 2),
            'imposto' => round((float) ($c['imposto'] ?? 0), 2),
            'lucro' => round((float) ($c['lucro'] ?? 0), 2),
            'margem' => $receita > 0 ? round((float) ($c['lucro'] ?? 0) / $receita * 100, 1) : null,
        ];
    }

    // ---------- API do Mercado Livre ----------

    private function vendedor(): ?string
    {
        try {
            $id = $this->auth->currentToken()?->ml_user_id;
        } catch (Throwable) {
            $id = null;
        }
        if (! $id) {
            $this->avisos[] = 'Conta do Mercado Livre não conectada: visitas e reputação ficaram de fora.';
        }

        return $id ? (string) $id : null;
    }

    private function visitasDoVendedor(?string $vendedor, Carbon $de, Carbon $ate): ?int
    {
        if (! $vendedor) {
            return null;
        }
        try {
            $r = $this->ml->get("/users/{$vendedor}/items_visits", ['date_from' => $de->toDateString(), 'date_to' => $ate->toDateString()]);

            return isset($r['total_visits']) ? (int) $r['total_visits'] : null;
        } catch (Throwable $e) {
            $this->avisos[] = 'O Mercado Livre não devolveu as visitas da conta.';

            return null;
        }
    }

    private function http(): \Illuminate\Http\Client\PendingRequest
    {
        $token = $this->auth->ensureValidToken($this->auth->currentToken())->access_token;

        return Http::withToken($token)->withHeaders(['Api-Version' => '2'])->timeout(60);
    }

    /**
     * ADS do período, somado das campanhas (Mercado Ads / Product Ads). Os
     * números são os que o próprio ML calcula: faturamento direto (venda do
     * anúncio clicado), indireto (outro anúncio da loja depois do clique) e
     * orgânico dos anúncios que estão em campanha.
     */
    private function adsDoPeriodo(Carbon $de, Carbon $ate, bool $comCampanhas = true): ?array
    {
        try {
            $anunciante = $this->ads->resolveAdvertiserId();
            if (! $anunciante) {
                return null;
            }
            $campanhas = [];
            for ($offset = 0; $offset < 500; $offset += 50) {
                $res = $this->http()->get("https://api.mercadolibre.com/marketplace/advertising/MLB/advertisers/{$anunciante}/product_ads/campaigns/search", [
                    'date_from' => $de->toDateString(),
                    'date_to' => $ate->toDateString(),
                    'metrics' => 'clicks,prints,cost,direct_amount,indirect_amount,total_amount,units_quantity,direct_units_quantity,indirect_units_quantity,organic_units_quantity,organic_items_quantity,organic_units_amount',
                    'limit' => 50,
                    'offset' => $offset,
                ]);
                if ($res->failed()) {
                    throw new \RuntimeException("HTTP {$res->status()}");
                }
                foreach ($res->json('results') ?? [] as $c) {
                    $campanhas[] = $c;
                }
                if ($offset + 50 >= (int) $res->json('paging.total', 0)) {
                    break;
                }
            }
        } catch (Throwable $e) {
            report($e);
            $this->avisos[] = 'O Mercado Ads não respondeu: a parte de ADS ficou de fora.';

            return null;
        }

        $soma = fn (string $m) => array_sum(array_map(fn ($c) => (float) ($c['metrics'][$m] ?? 0), $campanhas));
        $investimento = round($soma('cost'), 2);
        $direto = round($soma('direct_amount'), 2);
        $indireto = round($soma('indirect_amount'), 2);
        $cliques = (int) $soma('clicks');
        $impressoes = (int) $soma('prints');
        $vendasAds = (int) $soma('units_quantity');

        $resumo = [
            'investimento' => $investimento,
            'faturamento_direto' => $direto,
            'faturamento_indireto' => $indireto,
            'faturamento_total' => round($direto + $indireto, 2),
            'vendas_ads' => $vendasAds,
            'vendas_diretas' => (int) $soma('direct_units_quantity'),
            'vendas_organicas' => (int) $soma('organic_items_quantity'),
            'faturamento_organico' => round($soma('organic_units_amount'), 2),
            'cliques' => $cliques,
            'impressoes' => $impressoes,
            'ctr' => $impressoes > 0 ? round($cliques / $impressoes * 100, 2) : null,
            'cpc' => $cliques > 0 ? round($investimento / $cliques, 2) : null,
            // ACOS e ROAS sobre o faturamento atribuído (direto + indireto),
            // como no painel do Mercado Ads e no relatório da agência.
            'acos' => ($direto + $indireto) > 0 ? round($investimento / ($direto + $indireto) * 100, 2) : null,
            'roas' => $investimento > 0 ? round(($direto + $indireto) / $investimento, 2) : null,
            // Parte das vendas dos anúncios em campanha que veio do ADS (o resto é orgânico).
            'participacao_ads' => ($vendasAds + (int) $soma('organic_items_quantity')) > 0
                ? round($vendasAds / ($vendasAds + (int) $soma('organic_items_quantity')) * 100, 1) : null,
            'orcamento_diario' => round(array_sum(array_map(fn ($c) => ($c['status'] ?? '') === 'active' ? (float) ($c['budget'] ?? 0) : 0, $campanhas)), 2),
            'campanhas_ativas' => count(array_filter($campanhas, fn ($c) => ($c['status'] ?? '') === 'active')),
        ];
        if ($comCampanhas) {
            $resumo['campanhas'] = collect($campanhas)
                ->map(function ($c) {
                    $m = $c['metrics'] ?? [];
                    $gasto = (float) ($m['cost'] ?? 0);
                    $atribuido = (float) ($m['total_amount'] ?? 0);

                    return [
                        'id' => $c['id'] ?? null,
                        'nome' => (string) ($c['name'] ?? ''),
                        'status' => (string) ($c['status'] ?? ''),
                        'estrategia' => $c['strategy'] ?? null,
                        'roas_objetivo' => isset($c['roas_target']) ? (float) $c['roas_target'] : null,
                        'orcamento' => isset($c['budget']) ? (float) $c['budget'] : null,
                        'investimento' => round($gasto, 2),
                        'faturamento' => round((float) ($m['total_amount'] ?? 0), 2),
                        'vendas' => (int) ($m['units_quantity'] ?? 0),
                        'cliques' => (int) ($m['clicks'] ?? 0),
                        'acos' => $atribuido > 0 ? round($gasto / $atribuido * 100, 2) : null,
                        'roas' => $gasto > 0 ? round($atribuido / $gasto, 2) : null,
                    ];
                })
                ->filter(fn ($c) => $c['investimento'] > 0 || $c['status'] === 'active')
                ->sortByDesc('investimento')->values()->all();
        }

        return $resumo;
    }

    /** Gasto e venda de cada anúncio no Mercado Ads, no período. */
    private function adsPorAnuncio(Carbon $de, Carbon $ate): array
    {
        try {
            $anunciante = $this->ads->resolveAdvertiserId();
            if (! $anunciante) {
                return [];
            }
            $porItem = [];
            for ($offset = 0; $offset < 2000; $offset += 50) {
                $res = $this->http()->get("https://api.mercadolibre.com/marketplace/advertising/MLB/advertisers/{$anunciante}/product_ads/ads/search", [
                    'date_from' => $de->toDateString(),
                    'date_to' => $ate->toDateString(),
                    'metrics' => 'clicks,prints,cost,direct_amount,total_amount,units_quantity',
                    'limit' => 50,
                    'offset' => $offset,
                ]);
                if ($res->failed()) {
                    break;
                }
                foreach ($res->json('results') ?? [] as $a) {
                    $m = $a['metrics'] ?? [];
                    $gasto = (float) ($m['cost'] ?? 0);
                    $direto = (float) ($m['direct_amount'] ?? $m['total_amount'] ?? 0);
                    $porItem[(string) ($a['item_id'] ?? '')] = [
                        'ativo' => ($a['status'] ?? '') === 'active',
                        'investimento' => round($gasto, 2),
                        'faturamento' => round($direto, 2),
                        'vendas' => (int) ($m['units_quantity'] ?? 0),
                        'roas' => $gasto > 0 ? round($direto / $gasto, 2) : null,
                    ];
                }
                if ($offset + 50 >= (int) $res->json('paging.total', 0)) {
                    break;
                }
            }

            return $porItem;
        } catch (Throwable $e) {
            report($e);

            return [];
        }
    }

    /**
     * Os anúncios que mais faturaram: venda e lucro do nosso banco, visitas,
     * ADS, página (tipo, frete, vídeo), qualidade e experiência de compra da API.
     */
    private function produtos(Carbon $de, Carbon $ate): array
    {
        $receitaItem = 'COALESCE(order_items.subtotal, 0)';
        $validos = $this->pedidos($de, $ate)->whereIn('orders.status', ContributionMargin::REVENUE_STATUSES)->select('orders.id');
        $top = DB::table('order_items')
            ->whereIn('order_id', $validos)
            ->whereNotNull('external_item_id')
            ->groupBy('external_item_id')
            ->selectRaw("external_item_id, MAX(product_name) as nome, COUNT(DISTINCT order_id) as pedidos, SUM(quantity) as unidades, SUM({$receitaItem}) as receita")
            ->orderByDesc('receita')
            ->limit(self::TOP)
            ->get();
        if ($top->isEmpty()) {
            return [];
        }
        $ids = $top->pluck('external_item_id')->map(fn ($id) => (string) $id)->all();

        // Lucro do anúncio: as mesmas linhas de porItem() do painel, somadas pelo anúncio.
        $lucroPorAnuncio = [];
        try {
            $linhas = $this->margem->porItem($de->copy()->startOfDay(), $ate->copy()->addDay()->startOfDay(), self::CANAL)['linhas'] ?? [];
            $anuncioDoItem = DB::table('order_items')->whereIn('id', array_filter(array_column($linhas, 'item_id')))->pluck('external_item_id', 'id');
            foreach ($linhas as $l) {
                $anuncio = (string) ($anuncioDoItem[$l['item_id']] ?? '');
                if ($anuncio !== '') {
                    $lucroPorAnuncio[$anuncio] = ($lucroPorAnuncio[$anuncio] ?? 0) + (float) $l['margem'];
                }
            }
        } catch (Throwable $e) {
            report($e);
            $this->avisos[] = 'Não consegui calcular o lucro por anúncio.';
        }

        // Um anúncio por chamada: o ML desligou o /items?ids= (multiget) para
        // esta conta em dez/2026 ("Resource deprecated").
        $itens = [];
        foreach ($ids as $id) {
            try {
                $itens[$id] = $this->ml->get("/items/{$id}", ['attributes' => 'id,title,price,status,permalink,thumbnail,secure_thumbnail,listing_type_id,shipping,video_id,pictures']);
            } catch (Throwable) {
                $this->avisos[] = 'O Mercado Livre não devolveu os dados de algum anúncio.';
            }
        }
        // Visitas do período, anúncio por anúncio (o ML não aceita a lista inteira de uma vez com datas).
        $visitas = [];
        foreach ($ids as $id) {
            try {
                foreach ($this->ml->get('/items/visits', ['ids' => $id, 'date_from' => $de->toDateString(), 'date_to' => $ate->toDateString()]) as $v) {
                    $visitas[(string) ($v['item_id'] ?? '')] = (int) ($v['total_visits'] ?? 0);
                }
            } catch (Throwable) {
                $this->avisos[] = 'O Mercado Livre não devolveu as visitas de algum anúncio.';
            }
        }
        $ads = $this->adsPorAnuncio($de, $ate);

        return $top->map(function ($t) use ($itens, $visitas, $ads, $lucroPorAnuncio) {
            $id = (string) $t->external_item_id;
            $item = $itens[$id] ?? [];
            $v = $visitas[$id] ?? null;
            $qualidade = $this->qualidade($id);
            $lucro = isset($lucroPorAnuncio[$id]) ? round($lucroPorAnuncio[$id], 2) : null;
            $ad = $ads[$id] ?? null;
            $lucroDepoisDoAds = $lucro !== null ? round($lucro - (float) ($ad['investimento'] ?? 0), 2) : null;

            return [
                'item_id' => $id,
                'nome' => (string) ($item['title'] ?? $t->nome),
                'link' => $item['permalink'] ?? "https://produto.mercadolivre.com.br/{$id}",
                'imagem' => $item['pictures'][0]['secure_url'] ?? $item['secure_thumbnail'] ?? $item['thumbnail'] ?? null,
                'preco' => isset($item['price']) ? (float) $item['price'] : null,
                'status' => $item['status'] ?? null,
                'receita' => round((float) $t->receita, 2),
                'pedidos' => (int) $t->pedidos,
                'unidades' => (int) $t->unidades,
                'visitas' => $v,
                'conversao' => $v ? round((int) $t->pedidos / $v * 100, 1) : null,
                'lucro' => $lucro,
                'lucro_depois_ads' => $lucroDepoisDoAds,
                'ads' => $ad,
                'tipo' => self::TIPOS_ANUNCIO[$item['listing_type_id'] ?? ''] ?? ($item['listing_type_id'] ?? null),
                'frete_gratis' => isset($item['shipping']) ? (bool) ($item['shipping']['free_shipping'] ?? false) : null,
                'video' => array_key_exists('video_id', $item) ? ! empty($item['video_id']) : null,
                'fotos' => isset($item['pictures']) ? count($item['pictures']) : null,
                'qualidade' => $qualidade,
                'experiencia' => $this->experiencia($id),
            ];
        })->values()->all();
    }

    /** "Qualidade do anúncio" que o ML calcula, com o que ele pede para melhorar. */
    private function qualidade(string $id): ?array
    {
        try {
            $p = $this->ml->get("/item/{$id}/performance");
        } catch (Throwable) {
            return null;
        }
        $pendencias = [];
        foreach ($p['buckets'] ?? [] as $grupo) {
            foreach ($grupo['variables'] ?? [] as $v) {
                if (($v['status'] ?? '') === 'PENDING' && ! empty($v['title'])) {
                    $pendencias[] = rtrim((string) $v['title'], '.');
                }
            }
        }

        return [
            'nota' => isset($p['score']) ? (int) $p['score'] : null,
            'rotulo' => $p['level_wording'] ?? null,
            'pendencias' => array_slice($pendencias, 0, 3),
        ];
    }

    /** Experiência de compra do anúncio (0 a 100; -1 = vendas insuficientes). */
    private function experiencia(string $id): ?array
    {
        try {
            $r = $this->ml->get("/reputation/items/{$id}/purchase_experience/integrators", ['locale' => 'pt_BR']);
        } catch (Throwable) {
            return null;
        }
        $valor = isset($r['reputation']['value']) ? (int) $r['reputation']['value'] : null;
        $acao = collect($r['recommendations']['subtitles'] ?? [])->pluck('text')->filter()->first()
            ?? ($r['principal_actionable']['text'] ?? null);

        return [
            'nota' => $valor !== null && $valor >= 0 ? $valor : null,
            'cor' => $r['reputation']['color'] ?? null,
            'motivo' => collect($r['reasoning']['subtitles'] ?? [])->pluck('text')->filter()->implode(' ') ?: null,
            'acao' => $acao ?: null,
        ];
    }

    private function reputacao(?string $vendedor): ?array
    {
        if (! $vendedor) {
            return null;
        }
        try {
            $u = $this->ml->get("/users/{$vendedor}");
        } catch (Throwable $e) {
            $this->avisos[] = 'O Mercado Livre não devolveu a reputação.';

            return null;
        }
        $rep = $u['seller_reputation'] ?? [];
        $nivel = (string) ($rep['level_id'] ?? '');
        $cores = ['5_green' => 'Verde', '4_light_green' => 'Verde-claro', '3_yellow' => 'Amarelo', '2_orange' => 'Laranja', '1_red' => 'Vermelho'];
        $lider = ['silver' => 'MercadoLíder', 'gold' => 'MercadoLíder Gold', 'platinum' => 'MercadoLíder Platinum'];
        $metricas = [];
        foreach (self::LIMITES as $chave => $limite) {
            $m = $rep['metrics'][$chave] ?? null;
            if (! $m) {
                continue;
            }
            $taxa = round((float) ($m['rate'] ?? 0) * 100, 2);
            $metricas[] = [
                'chave' => $chave,
                'nome' => $limite['nome'],
                'taxa' => $taxa,
                'quantidade' => (int) ($m['value'] ?? 0),
                'limite_cor' => $limite['cor'],
                'limite_lider' => $limite['lider'],
                'ok_cor' => $taxa < $limite['cor'],
                'ok_lider' => $taxa < $limite['lider'],
            ];
        }

        return [
            'cor' => $cores[$nivel] ?? ($nivel ?: null),
            'nivel' => $nivel ?: null,
            'mercadolider' => $lider[$rep['power_seller_status'] ?? ''] ?? null,
            'vendas_60d' => (int) ($rep['metrics']['sales']['completed'] ?? 0),
            'transacoes' => [
                'total' => (int) ($rep['transactions']['total'] ?? 0),
                'concluidas' => (int) ($rep['transactions']['completed'] ?? 0),
                'canceladas' => (int) ($rep['transactions']['canceled'] ?? 0),
            ],
            'metricas' => $metricas,
        ];
    }

    // ---------- próximos passos ----------

    public static function variacao(?float $atual, ?float $anterior): ?float
    {
        if ($atual === null || $anterior === null || abs($anterior) < 0.0001) {
            return null;
        }

        return round(($atual - $anterior) / abs($anterior) * 100, 1);
    }

    /** O que fazer, tirado dos números do relatório e do diagnóstico do Diego. */
    private function proximosPassos(array $d): array
    {
        $passos = [];
        $add = function (string $prioridade, string $texto) use (&$passos) {
            $passos[] = ['prioridade' => $prioridade, 'texto' => $texto];
        };
        $fmt = fn ($v) => number_format((float) $v, 2, ',', '.');
        $v = $d['vendas'];

        $visitas = self::variacao($d['visitas']['atual'], $d['visitas']['anterior']);
        if ($visitas !== null && $visitas <= -10) {
            $add('P1', "Visitas caíram {$this->pct(abs($visitas))}: reforçar ADS nos anúncios que convertem, entrar em promoções do ML e revisar título e foto principal dos mais vendidos.");
        }
        $ticket = self::variacao($v['atual']['ticket'], $v['anterior']['ticket']);
        if ($ticket !== null && $ticket <= -10) {
            $add('P2', "Ticket médio caiu {$this->pct(abs($ticket))} (R$ {$fmt($v['atual']['ticket'])}): oferecer kits e \"leve 2\" nos anúncios mais vendidos.");
        }
        if ($v['atual']['vendas'] > 0 && $v['atual']['canceladas']['n'] / $v['atual']['vendas'] > 0.05) {
            $add('P1', "{$v['atual']['canceladas']['n']} vendas canceladas (R$ {$fmt($v['atual']['canceladas']['valor'])}): ver o motivo de cada uma em Pedidos.");
        }

        foreach ($d['produtos'] as $p) {
            $nome = mb_strimwidth($p['nome'], 0, 45, '…');
            if (($p['experiencia']['nota'] ?? null) !== null && $p['experiencia']['nota'] < 60) {
                $add('P0', "Corrigir a experiência de compra de \"{$nome}\" (nota {$p['experiencia']['nota']}/100): o ML derruba a exposição de anúncio com nota baixa.");
            }
            if ($p['lucro_depois_ads'] !== null && $p['lucro_depois_ads'] < 0) {
                $add('P0', "\"{$nome}\" deu prejuízo de R$ {$fmt(abs($p['lucro_depois_ads']))} depois do ADS: rever preço ou o ROAS objetivo da campanha.");
            }
            if (($p['ads']['investimento'] ?? 0) >= 20 && ($p['ads']['vendas'] ?? 0) === 0) {
                $add('P1', "ADS de \"{$nome}\" gastou R$ {$fmt($p['ads']['investimento'])} sem venda: pausar ou trocar a capa.");
            }
            foreach (($p['qualidade']['pendencias'] ?? []) as $pend) {
                $add('P2', "\"{$nome}\": o ML pede {$this->minuscula($pend)}.");
            }
        }
        $semVideo = array_values(array_filter(array_slice($d['produtos'], 0, 5), fn ($p) => $p['video'] === false));
        if ($semVideo) {
            $add('P2', 'Subir vídeo (clip) em '.implode(', ', array_map(fn ($p) => '"'.mb_strimwidth($p['nome'], 0, 35, '…').'"', $semVideo)).'. Confira os clips no painel do ML: a API não informa clip.');
        }

        foreach (($d['reputacao']['metricas'] ?? []) as $m) {
            if (! $m['ok_cor']) {
                $add('P0', "{$m['nome']} em {$this->pct($m['taxa'])}: acima do limite da cor ({$this->pct($m['limite_cor'])}). Risco de perder o verde.");
            } elseif (! $m['ok_lider']) {
                $add('P1', "{$m['nome']} em {$this->pct($m['taxa'])}: acima do limite do MercadoLíder ({$this->pct($m['limite_lider'])}).");
            }
        }
        if (($d['reputacao'] ?? null) && ! $d['reputacao']['mercadolider']) {
            $add('P2', 'Acompanhar o faturamento de 60 dias para conquistar a medalha MercadoLíder (o requisito de valor aparece no painel do ML).');
        }

        // Diagnóstico do Diego (marketplace:diagnostico): o que está pegando agora.
        $diag = DB::table('diagnosticos_canal')->where('canal', self::CANAL)->value('dados');
        foreach (array_slice(array_values(array_filter(json_decode((string) $diag, true)['alertas'] ?? [], fn ($a) => in_array($a['prioridade'] ?? '', ['P0', 'P1'], true))), 0, 6) as $a) {
            $nome = mb_strimwidth((string) ($a['produto']['nome'] ?? ''), 0, 40, '…');
            $add($a['prioridade'], ($nome ? "\"{$nome}\": " : '').$a['texto']);
        }

        $ordem = ['P0' => 0, 'P1' => 1, 'P2' => 2];
        usort($passos, fn ($a, $b) => $ordem[$a['prioridade']] <=> $ordem[$b['prioridade']]);

        return array_values(array_slice(collect($passos)->unique('texto')->values()->all(), 0, 15));
    }

    private function pct(float $v): string
    {
        return number_format($v, $v == floor($v) ? 0 : 2, ',', '.').'%';
    }

    private function minuscula(string $t): string
    {
        return mb_strtolower(mb_substr($t, 0, 1)).mb_substr($t, 1);
    }
}
