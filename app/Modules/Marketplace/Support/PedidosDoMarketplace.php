<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\OrderChannelFee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Pedidos de UM marketplace, um por linha, com o que a plataforma pagou à
 * loja e o que sobrou (pedido do Lira em 02/12/2026: "quando clicar em
 * shopee, quero uma tabela com número do pedido, produto, preço de venda da
 * nota, custo, pago pela plataforma, descontos da plataforma e margem de
 * contribuição; e um olho que abre o detalhe do pagamento").
 *
 * Nenhuma fórmula nova. Cada número sai da mesma peça do painel:
 *
 *   receita, custo, taxa e frete   ContributionMargin::porItem() somado por pedido
 *   pago pela plataforma           receita − taxa (order_channel_fees)
 *   preço de venda                 nota de venda autorizada (sem nota, a receita)
 *   imposto                        aliquotaSimples() × preço de venda (como imposto())
 *   insumo                         insumosLancadosPorCanal() ÷ pedidos embalados do canal
 *   Zaio                           zaioPercentual() × preço de venda (só nos canais da Zaio)
 *   margem do pedido               pago − custo − frete da loja − imposto − Zaio − insumo
 *
 * O que é do canal inteiro e não de um pedido (ADS, Flex, bônus do Flex,
 * cobranças sem pedido) fica fora das linhas e entra só na conciliação do
 * topo da tela, que fecha com o lucro do canal no painel:
 *
 *   Σ margem dos pedidos (sem Zaio) − ADS − Flex + bônus − cobranças
 *     (− Zaio, se ZAIO_NO_PAINEL) = porCanal()[canal]['lucro']
 *
 * Marketplaces só: o canal tem que ser um dos de MARKETPLACES. Site próprio
 * (KazaKora, FerraKora) nunca entra aqui.
 */
class PedidosDoMarketplace
{
    /** Endereço (slug) → canal de métrica. */
    public const CANAIS = [
        'shopee' => Order::ORIGIN_SHOPEE,
        'mercado-livre' => Order::ORIGIN_MERCADO_LIVRE,
        'tiktok-shop' => Order::ORIGIN_TIKTOK_SHOP,
        'amazon' => Order::ORIGIN_AMAZON,
        'magalu' => Order::ORIGIN_MAGALU,
        'shein' => Order::ORIGIN_SHEIN,
    ];

    public const NOMES = [
        Order::ORIGIN_SHOPEE => 'Shopee',
        Order::ORIGIN_MERCADO_LIVRE => 'Mercado Livre',
        Order::ORIGIN_TIKTOK_SHOP => 'TikTok Shop',
        Order::ORIGIN_AMAZON => 'Amazon',
        Order::ORIGIN_MAGALU => 'Magalu',
        Order::ORIGIN_SHEIN => 'Shein',
    ];

    /**
     * Colunas do demonstrativo do TikTok (e do extrato da Amazon pela
     * SP-API) que descontam do repasse: valor negativo é desconto.
     */
    private const COLUNAS_EXTRATO = [
        'platform_commission_fee' => 'Comissão da plataforma',
        // Já inclui a taxa do SFP (sfp_service_fee), que não entra de novo.
        'service_fees' => 'Taxas de serviço',
        'net_shipping_cost' => 'Frete',
        'shipping_cost' => 'Frete',
        'return_shipping_cost' => 'Frete de devolução',
        'affiliate_commissions' => 'Comissão de afiliados',
        'agency_partner_commission' => 'Comissão de agência parceira',
        'shop_ads_creator_commission' => 'Anúncios da loja (criadores)',
        'shop_ads_agency_commission' => 'Anúncios da loja (agências)',
        'gmv_max_ad_fee' => 'Anúncio GMV Max',
        'taxes' => 'Impostos retidos pela plataforma',
        'icms_difal' => 'ICMS DIFAL',
        'icms_fine' => 'Multa de ICMS',
        'adjustment_amount' => 'Ajuste',
    ];

    /** Junta os pedidos de um carrinho (pacote do ML) numa venda só, como o ML mostra. */
    private bool $agruparPacotes = true;

    public function __construct(private ContributionMargin $margem) {}

    /** Canal de métrica a partir do slug do endereço; null se não for marketplace. */
    public static function canalDoSlug(string $slug): ?string
    {
        return self::CANAIS[$slug] ?? null;
    }

    public static function slugDoCanal(string $canal): ?string
    {
        return array_search($canal, self::CANAIS, true) ?: null;
    }

    /**
     * Todos os pedidos do canal criados em [desde, ate), do mais novo ao
     * mais velho, com os totais e a conciliação com o painel.
     *
     * @return array{linhas: list<array<string, mixed>>, totais: array<string, mixed>, conciliacao: array<string, mixed>}
     */
    public function listar(Carbon $desde, Carbon $ate, string $canal, bool $incluirCancelados = false): array
    {
        $this->garantirMarketplace($canal);

        $conta = $this->margem->porItem($desde, $ate, $canal);
        $porPedido = collect($conta['linhas'])->groupBy('order_id');
        $ids = $porPedido->keys()->map(fn ($id) => (int) $id)->all();

        $pedidos = $this->dadosDosPedidos($ids);
        $itens = $this->itens($ids);
        $taxas = DB::table('order_channel_fees')->whereIn('order_id', $ids ?: [0])->get()->keyBy('order_id');
        $full = $this->pedidosFull($ids);
        $bonus = $canal === Order::ORIGIN_MERCADO_LIVRE ? $this->bonusFlex($ids) : collect();

        $simplesDesde = Carbon::parse((string) config('loja.simples.desde', '2026-09-01'))->startOfDay();
        $aliquota = ContributionMargin::aliquotaSimples();
        $zaioPct = ContributionMargin::zaioNoCanal($canal) ? ContributionMargin::zaioPercentual() : 0.0;
        $insumoPorPedido = $this->insumoPorPedido($desde, $ate, $canal);

        // Carrinho do ML com uma nota só para o pacote inteiro: a nota é
        // dividida entre os pedidos pelo total de cada um (a soma é a nota).
        $notaRateada = $this->notaDoPacote($pedidos);

        $linhas = [];
        $soma = array_fill_keys(['preco_venda', 'receita', 'custo', 'taxas', 'repasse', 'bonus_flex', 'descontos', 'frete', 'imposto', 'zaio', 'insumo', 'margem', 'margem_sem_zaio'], 0.0);

        foreach ($porPedido as $orderId => $partes) {
            $p = $pedidos->get((int) $orderId);
            if (! $p) {
                continue;
            }
            $receita = (float) $partes->sum('receita');
            $custo = (float) $partes->sum('custo_produtos');
            $taxa = (float) $partes->sum('taxas');
            $frete = (float) $partes->sum('frete');
            $precoVenda = isset($notaRateada[(int) $orderId]) ? $notaRateada[(int) $orderId] : ($p->nota !== null ? (float) $p->nota : $receita);
            $imposto = Carbon::parse($p->created_at)->gte($simplesDesde) && $aliquota > 0 ? $precoVenda * $aliquota / 100 : 0.0;
            $zaio = $precoVenda * $zaioPct / 100;
            $insumo = $full->has((int) $orderId) ? 0.0 : $insumoPorPedido;
            $repasse = $receita - $taxa;
            // Bônus do Flex: o ML credita à parte, num pagamento só dele, e
            // entra no lucro do pedido (antes só no lucro do canal).
            $bonusFlex = (float) ($bonus->get((int) $orderId)['valor'] ?? 0.0);

            // A linha mostra valores de centavo; a margem da linha é a conta
            // dos valores mostrados, para a cascata do olho fechar.
            $r = fn (float $v) => round($v, 2);
            $margem = $r($repasse) + $r($bonusFlex) - $r($custo) - $r($frete) - $r($imposto) - $r($zaio) - $r($insumo);

            foreach (['preco_venda' => $precoVenda, 'receita' => $receita, 'custo' => $custo, 'taxas' => $taxa, 'repasse' => $repasse, 'bonus_flex' => $bonusFlex,
                'descontos' => $precoVenda - $repasse, 'frete' => $frete, 'imposto' => $imposto, 'zaio' => $zaio, 'insumo' => $insumo,
                'margem' => $repasse + $bonusFlex - $custo - $frete - $imposto - $zaio - $insumo,
                'margem_sem_zaio' => $repasse + $bonusFlex - $custo - $frete - $imposto - $insumo] as $campo => $valor) {
                $soma[$campo] += $valor;
            }

            $origem = self::origemDoRepasse($canal, $taxas->get((int) $orderId), (bool) $partes->contains('tem_taxa', true));
            $linhas[] = [
                'id' => (int) $p->id,
                'pacote' => $p->channel_pack_id ? (string) $p->channel_pack_id : null,
                'pedidos' => [(int) $p->id],
                'numero' => (string) ($p->external_order_id ?: '#'.$p->id),
                'numeros' => (string) ($p->external_order_id ?: ''),
                'criado_em' => Carbon::parse($p->created_at)->toIso8601String(),
                'status' => (string) $p->status,
                'situacao' => 'venda',
                'efetiva' => true,
                ...self::resumoProduto($itens->get((int) $orderId, collect())),
                'preco_venda' => $r($precoVenda),
                'preco_sem_nota' => $p->nota === null && ! isset($notaRateada[(int) $orderId]),
                'receita' => $r($receita),
                'custo' => $r($custo),
                'sem_custo' => $partes->contains('tem_custo', false),
                'repasse' => $r($repasse),
                'repasse_origem' => $origem['origem'],
                'repasse_estimado' => in_array($origem['origem'], ['estimado', 'sem_dado'], true),
                'repasse_aguardando' => $origem['origem'] === 'aguardando',
                'repasse_a_liberar' => $origem['origem'] === 'a_liberar',
                'bonus_flex' => $r($bonusFlex),
                'bonus_flex_nota' => $bonus->get((int) $orderId)['nota'] ?? null,
                'descontos' => round($r($precoVenda) - $r($repasse), 2),
                'frete' => $r($frete),
                'imposto' => $r($imposto),
                'zaio' => $r($zaio),
                'insumo' => $r($insumo),
                'margem' => round($margem, 2),
                'margem_pct' => $precoVenda > 0 ? round($margem / $precoVenda * 100, 1) : null,
            ];
        }

        if ($this->agruparPacotes) {
            $linhas = $this->juntarPacotes($linhas, $itens);
        }

        if ($incluirCancelados) {
            $linhas = array_merge($linhas, $this->foraDaVenda($desde, $ate, $canal, $ids));
        }

        usort($linhas, fn ($a, $b) => [$b['criado_em'], $b['id']] <=> [$a['criado_em'], $a['id']]);

        return [
            'linhas' => $linhas,
            'totais' => $this->totais($soma, count($ids)),
            'conciliacao' => $this->conciliacao($desde, $ate, $canal, $conta['canal'], $soma),
        ];
    }

    /**
     * Detalhe de um pedido para o modal do olho: a cascata do preço de venda
     * até o lucro líquido, os itens, as datas e de onde veio cada valor.
     * O período define o rateio dos insumos (o mesmo da lista); sem
     * período, o mês do pedido.
     *
     * @return array<string, mixed>
     */
    public function detalhe(Order $order, ?Carbon $desde = null, ?Carbon $ate = null): array
    {
        $doPacote = $order->channel_pack_id
            ? Order::query()->where('origin', $order->origin)->where('channel_pack_id', $order->channel_pack_id)->orderBy('id')->get()
            : collect();
        if ($doPacote->count() > 1) {
            return $this->detalheDoPacote($doPacote, $desde, $ate);
        }

        return $this->detalheDoPedido($order, $desde, $ate);
    }

    /**
     * Carrinho do ML (vários pedidos num pacote): o olho mostra a venda inteira,
     * como o detalhe da venda no ML, somando as linhas de cada pedido.
     *
     * @param  Collection<int, Order>  $pedidos
     * @return array<string, mixed>
     */
    private function detalheDoPacote(Collection $pedidos, ?Carbon $desde, ?Carbon $ate): array
    {
        $antes = $this->agruparPacotes;
        $this->agruparPacotes = false;
        try {
            $partes = $pedidos->map(fn (Order $o) => $this->detalheDoPedido($o, $desde, $ate))->values();
        } finally {
            $this->agruparPacotes = $antes;
        }

        $base = $partes[0];
        $base['pedido']['numero'] = (string) $pedidos->first()->channel_pack_id;
        $base['pedido']['pacote'] = $pedidos->map(fn ($o) => ['id' => $o->id, 'numero' => (string) $o->external_order_id])->values()->all();
        $base['pedido']['efetiva'] = $partes->contains(fn ($d) => $d['pedido']['efetiva']);
        $base['itens'] = $partes->flatMap(fn ($d) => $d['itens'])->values()->all();
        $origens = $partes->pluck('origem.origem');
        $base['origem'] = $partes->first(fn ($d) => $d['origem']['origem'] === ($origens->contains('aguardando') ? 'aguardando' : ($origens->contains('estimado') ? 'estimado' : ($origens->contains('a_liberar') ? 'a_liberar' : $d['origem']['origem']))))['origem'];
        if ($base['origem']['origem'] === 'aguardando') {
            // Algum pedido do pacote ainda sem o pagamento do MP: só o preço.
            $base['cascata'] = [
                ['rotulo' => 'Preço de venda', 'valor' => round((float) $partes->sum(fn ($d) => (float) ($d['cascata'][0]['valor'] ?? 0)), 2), 'tipo' => 'base'],
                ['rotulo' => 'Pago pela plataforma', 'valor' => null, 'tipo' => 'subtotal', 'nota' => 'aguardando pagamento do Mercado Pago'],
            ];
            $base['informativo'] = [];
            unset($base['linha']);

            return $base;
        }

        $cascata = [];
        foreach ($partes as $d) {
            foreach ($d['cascata'] as $l) {
                $chave = $l['rotulo'];
                if (! isset($cascata[$chave])) {
                    $cascata[$chave] = $l + ['valor' => 0.0];
                    $cascata[$chave]['valor'] = 0.0;
                }
                $cascata[$chave]['valor'] = round($cascata[$chave]['valor'] + (float) $l['valor'], 2);
            }
        }
        // "Pago pela plataforma" e o resultado no fim, na ordem da cascata de um pedido
        $ordem = ['base' => 0, 'desconto' => 1, 'subtotal' => 2, 'credito' => 2, 'custo' => 3, 'resultado' => 4];
        $linhas = array_values($cascata);
        usort($linhas, fn ($a, $b) => ($ordem[$a['tipo']] ?? 3) <=> ($ordem[$b['tipo']] ?? 3));
        $base['cascata'] = $linhas;
        $base['informativo'] = $partes->flatMap(fn ($d) => $d['informativo'])->values()->all();
        unset($base['linha']);

        return $base;
    }

    /** @return array<string, mixed> */
    private function detalheDoPedido(Order $order, ?Carbon $desde, ?Carbon $ate): array
    {
        $canal = (string) DB::table('orders')->where('id', $order->id)->value(DB::raw(Order::canalSql()));
        $this->garantirMarketplace($canal);

        $criado = Carbon::parse($order->created_at);
        if (! $desde || ! $ate || $criado->lt($desde) || $criado->gte($ate)) {
            $desde = $criado->copy()->startOfMonth();
            $ate = $desde->copy()->addMonthNoOverflow();
        }

        $antes = $this->agruparPacotes;
        $this->agruparPacotes = false;
        try {
            $lista = $this->listar($desde, $ate, $canal, true);
        } finally {
            $this->agruparPacotes = $antes;
        }
        $linha = collect($lista['linhas'])->firstWhere('id', $order->id);
        $taxa = DB::table('order_channel_fees')->where('order_id', $order->id)->first();
        $itens = $this->itens([$order->id])->get($order->id, collect());

        $base = [
            'pedido' => [
                'id' => $order->id,
                'numero' => (string) ($order->external_order_id ?: '#'.$order->id),
                'canal' => $canal,
                'canal_nome' => self::NOMES[$canal] ?? $canal,
                'status' => (string) $order->status,
                'situacao' => $linha['situacao'] ?? 'venda',
                'efetiva' => (bool) ($linha['efetiva'] ?? false),
                'criado_em' => $criado->toIso8601String(),
                'liquidado_em' => $this->liquidadoEm($order, $canal),
                'link' => '/admin/pedidos/'.$order->id,
            ],
            'itens' => $itens->map(fn ($i) => [
                'nome' => (string) $i->product_name,
                'quantidade' => (int) $i->quantity,
                'custo_unitario' => $i->custo !== null && (int) $i->quantity > 0 ? round((float) $i->custo / (int) $i->quantity, 2) : null,
                'custo_total' => $i->custo !== null ? round((float) $i->custo, 2) : null,
            ])->values()->all(),
            'origem' => self::origemDoRepasse($canal, $taxa, $taxa !== null),
            'cascata' => [],
            'informativo' => [],
            'zaio_no_painel' => ContributionMargin::zaioNoPainel(),
        ];

        if (! $linha || ! $linha['efetiva']) {
            return $base;
        }

        if ($base['origem']['origem'] === 'aguardando') {
            // Sem o pagamento do Mercado Pago não há número de verdade para mostrar.
            $base['linha'] = $linha;
            $base['cascata'] = [
                ['rotulo' => $linha['preco_sem_nota'] ? 'Preço de venda (sem nota: valor da venda)' : 'Preço de venda (nota fiscal)', 'valor' => $linha['preco_venda'], 'tipo' => 'base'],
                ['rotulo' => 'Pago pela plataforma', 'valor' => null, 'tipo' => 'subtotal', 'nota' => 'aguardando pagamento do Mercado Pago'],
            ];

            return $base;
        }

        $descontos = $this->descontosDetalhados($order, $canal, $taxa, $linha);
        $cascata = [['rotulo' => $linha['preco_sem_nota'] ? 'Preço de venda (sem nota: valor da venda)' : 'Preço de venda (nota fiscal)', 'valor' => $linha['preco_venda'], 'tipo' => 'base']];
        foreach ($descontos as $d) {
            $cascata[] = ['rotulo' => $d['rotulo'], 'valor' => -$d['valor'], 'tipo' => 'desconto', 'nota' => $d['nota'] ?? null];
        }
        $cascata[] = ['rotulo' => 'Pago pela plataforma', 'valor' => $linha['repasse'], 'tipo' => 'subtotal', 'nota' => $linha['repasse_estimado'] ? 'estimado' : (($linha['repasse_a_liberar'] ?? false) ? 'informado pela plataforma, a liberar' : null)];
        if (($linha['bonus_flex'] ?? 0.0) != 0.0) {
            $cascata[] = ['rotulo' => 'Bônus do Flex (estorno de frete do ML)', 'valor' => $linha['bonus_flex'], 'tipo' => 'credito', 'nota' => $linha['bonus_flex_nota'] ?? null];
        }
        $cascata[] = ['rotulo' => 'Custo dos produtos', 'valor' => -$linha['custo'], 'tipo' => 'custo', 'nota' => $linha['sem_custo'] ? 'item sem custo cadastrado' : null];
        if ($linha['frete'] != 0.0) {
            $cascata[] = ['rotulo' => 'Frete pago pela loja (etiqueta)', 'valor' => -$linha['frete'], 'tipo' => 'custo'];
        }
        $cascata[] = ['rotulo' => 'Imposto ('.self::pct(ContributionMargin::aliquotaSimples()).' da nota)', 'valor' => -$linha['imposto'], 'tipo' => 'custo'];
        $cascata[] = ContributionMargin::zaioNoCanal($canal)
            ? ['rotulo' => 'Zaio ('.self::pct(ContributionMargin::zaioPercentual()).' do preço de venda)', 'valor' => -$linha['zaio'], 'tipo' => 'custo',
                'nota' => ContributionMargin::zaioNoPainel() ? null : 'o painel ainda não desconta a Zaio']
            : ['rotulo' => 'Zaio (não administra este canal)', 'valor' => 0.0, 'tipo' => 'custo'];
        $cascata[] = ['rotulo' => 'Insumo (rateio da tela Insumos)', 'valor' => -$linha['insumo'], 'tipo' => 'custo'];
        $cascata[] = ['rotulo' => 'Lucro líquido (margem de contribuição)', 'valor' => $linha['margem'], 'tipo' => 'resultado'];

        $base['linha'] = $linha;
        $base['cascata'] = $cascata;
        $base['informativo'] = $this->informativo($canal, $taxa, $order);

        return $base;
    }

    /**
     * Descontos da plataforma, um por linha, somando exatamente
     * preço de venda − pago. O detalhe vem do que a integração guardou
     * (escrow da Shopee, conciliação do Mercado Pago, demonstrativo do
     * TikTok, extrato da Amazon); a sobra fecha em "Outros ajustes".
     *
     * @return list<array{rotulo: string, valor: float, nota?: ?string}>
     */
    private function descontosDetalhados(Order $order, string $canal, ?object $taxa, array $linha): array
    {
        $linhas = [];
        $add = function (string $rotulo, float $valor, ?string $nota = null) use (&$linhas) {
            $valor = round($valor, 2);
            if (abs($valor) >= 0.01) {
                $linhas[] = ['rotulo' => $rotulo, 'valor' => $valor, 'nota' => $nota];
            }
        };

        // Nota diferente da venda considerada (TikTok: a receita é a venda
        // líquida do demonstrativo, a nota é o que o cliente pagou; o
        // desconto que o TikTok banca entra no repasse e deixa a venda
        // líquida MAIOR que a nota).
        $diferenca = round($linha['preco_venda'] - $linha['receita'], 2);
        $diferenca < 0
            ? $add('Desconto bancado pela plataforma (entra no repasse)', $diferenca, 'a venda líquida da plataforma é maior que a nota')
            : $add('Diferença entre a nota e a venda líquida', $diferenca, 'descontos e reembolsos que a plataforma tira antes do repasse');

        $totalTaxa = round($linha['receita'] - $linha['repasse'], 2);
        $detalhado = 0.0;
        $soma = function (string $rotulo, float $valor, ?string $nota = null) use ($add, &$detalhado) {
            $valor = round($valor, 2);
            if (abs($valor) >= 0.01) {
                $add($rotulo, $valor, $nota);
                $detalhado += $valor;
            }
        };

        $extrato = $taxa && $taxa->source === OrderChannelFee::SOURCE_REPORT && in_array($canal, [Order::ORIGIN_TIKTOK_SHOP, Order::ORIGIN_AMAZON], true)
            ? $this->extrato($canal, (string) $order->external_order_id) : null;

        if ($extrato) {
            $porRotulo = [];
            foreach (self::COLUNAS_EXTRATO as $coluna => $rotulo) {
                // Frete: o líquido no TikTok (custo − o que o cliente e o TikTok
                // cobriram), o custo na Amazon. Nunca os dois.
                if ($coluna === ($canal === Order::ORIGIN_TIKTOK_SHOP ? 'shipping_cost' : 'net_shipping_cost')) {
                    continue;
                }
                $porRotulo[$rotulo] = ($porRotulo[$rotulo] ?? 0.0) - (float) ($extrato->{$coluna} ?? 0);
            }
            foreach ($porRotulo as $rotulo => $valor) {
                $soma($rotulo, $valor);
            }
        } elseif ($canal === Order::ORIGIN_MERCADO_LIVRE && $taxa && is_array($cobrancas = self::breakdownDe($taxa)['cobrancas'] ?? null)) {
            // Pagamento do Mercado Pago (charges_details), linha a linha.
            $soma('Tarifa de venda ML', (float) $cobrancas['tarifa_ml']);
            $soma('Custo de cobrança MP', (float) $cobrancas['custo_mp']);
            $soma('Cupom/desconto pago pela loja', (float) $cobrancas['cupom']);
            $soma('Frete pago pela loja', (float) $taxa->shipping_fee);
            $soma('Outras tarifas', (float) $cobrancas['outras'], $cobrancas['outras_nomes'] ?? null);
        } elseif ($taxa) {
            $breakdown = json_decode((string) ($taxa->breakdown ?? ''), true) ?: [];
            $soma('Comissão da plataforma', (float) $taxa->commission_fee);
            $soma(match ($canal) {
                Order::ORIGIN_SHOPEE => 'Taxa de serviço',
                Order::ORIGIN_AMAZON => 'Taxa fixa e de serviço',
                default => 'Taxas de serviço',
            }, (float) $taxa->service_fee);
            $soma('Frete cobrado da loja', (float) $taxa->shipping_fee);
            if ($canal === Order::ORIGIN_SHOPEE) {
                $soma('Afiliados (Shopee AMS)', (float) ($breakdown['order_ams_commission_fee'] ?? 0));
            }
            if ($canal === Order::ORIGIN_TIKTOK_SHOP) {
                $soma('Comissão de afiliados (estimada)', (float) ($breakdown['afiliado_esperado'] ?? 0));
            }
            $soma('Cupom e desconto bancados pela loja', (float) $taxa->seller_discount);
        }

        $nota = match (true) {
            $canal === Order::ORIGIN_MERCADO_LIVRE && $taxa?->source === OrderChannelFee::SOURCE_REPORT => 'diferença entre o detalhe da API do ML e o que o Mercado Pago liberou',
            $taxa === null => 'a plataforma ainda não informou a taxa deste pedido',
            default => 'diferença entre o total descontado e o detalhe que a integração informa',
        };
        $add($detalhado == 0.0 ? 'Taxas da plataforma' : 'Outros ajustes da plataforma', $totalTaxa - $detalhado, $detalhado == 0.0 ? null : $nota);

        return $linhas;
    }

    /**
     * Descontos que a PLATAFORMA bancou (não saem do repasse da loja): só
     * para informação no modal.
     *
     * @return list<array{rotulo: string, valor: float}>
     */
    private function informativo(string $canal, ?object $taxa, Order $order): array
    {
        $info = [];
        if ($canal === Order::ORIGIN_SHOPEE && $taxa && (float) $taxa->platform_discount > 0) {
            $info[] = ['rotulo' => 'Desconto bancado pela Shopee (cupom, moedas, Pix)', 'valor' => round((float) $taxa->platform_discount, 2)];
        }
        // TikTok: o desconto que ele banca já aparece na cascata (venda
        // líquida maior que a nota), não se repete aqui.

        return $info;
    }

    /** Soma das linhas de venda do pedido no demonstrativo/extrato do canal. */
    private function extrato(string $canal, string $externo): ?object
    {
        if ($externo === '' || ! Schema::hasTable('marketplace_settlement_details')) {
            return null;
        }
        $colunas = array_keys(self::COLUNAS_EXTRATO);
        $existe = array_values(array_filter($colunas, fn ($c) => Schema::hasColumn('marketplace_settlement_details', $c)));

        $linha = DB::table('marketplace_settlement_details')
            ->where('channel', $canal)
            ->where('external_order_id', $externo)
            ->whereIn('transaction_type', ['Pedido', 'Order'])
            ->selectRaw('COUNT(*) as linhas, '.implode(', ', array_map(fn ($c) => "COALESCE(SUM({$c}), 0) as {$c}", $existe)))
            ->first();

        return $linha && (int) $linha->linhas > 0 ? $linha : null;
    }

    /**
     * De onde veio o "pago pela plataforma": real (extrato, conciliação,
     * escrow fechado), estimado (previsão, estimativa, escrow aberto, ML
     * antes da conciliação), manual ou sem dado (sem taxa ainda).
     *
     * @return array{origem: string, texto: string}
     */
    public static function origemDoRepasse(string $canal, ?object $taxa, bool $temTaxa = true): array
    {
        if (! $taxa || ! $temTaxa) {
            return ['origem' => 'sem_dado', 'texto' => 'A plataforma ainda não informou a taxa: por enquanto o pago é a venda inteira, sem desconto.'];
        }

        return match (true) {
            $taxa->source === OrderChannelFee::SOURCE_MANUAL => ['origem' => 'manual', 'texto' => 'Taxa digitada à mão no Fluxo de Caixa.'],
            $taxa->source === OrderChannelFee::SOURCE_ESTIMATE => ['origem' => 'estimado', 'texto' => 'Estimativa pela média do demonstrativo do TikTok, até o pedido liquidar.'],
            $taxa->source === OrderChannelFee::SOURCE_PREVISTO => ['origem' => 'a_liberar', 'texto' => 'Valor informado pelo TikTok (Finanças › Em espera): o que o TikTok declarou que vai pagar; muda só se houver ajuste até liquidar.'],
            $canal === Order::ORIGIN_SHOPEE && $taxa->payout_amount === null => ['origem' => 'estimado', 'texto' => 'Extrato (escrow) da Shopee ainda aberto: só comissão e taxa de serviço; o valor final chega quando o pedido conclui.'],
            $canal === Order::ORIGIN_SHOPEE && $taxa->source === OrderChannelFee::SOURCE_REPORT => ['origem' => 'real', 'texto' => 'Carteira da Shopee: o que a Shopee creditou por este pedido, com os ajustes depois dele.'],
            $canal === Order::ORIGIN_SHOPEE => ['origem' => 'a_liberar', 'texto' => 'Valor informado pela Shopee no extrato do pedido (get_escrow_detail): o que a Shopee declarou que vai pagar, ainda não creditado na carteira.'],
            $canal === Order::ORIGIN_MERCADO_LIVRE && $taxa->source === OrderChannelFee::SOURCE_API => ['origem' => 'aguardando', 'texto' => 'Aguardando o pagamento do Mercado Pago: o valor e cada tarifa aparecem quando o Mercado Pago informar o pagamento (segundos depois da venda).'],
            $canal === Order::ORIGIN_MERCADO_LIVRE && self::breakdownDe($taxa)['liquidado'] === false => ['origem' => 'a_liberar', 'texto' => 'Valor a receber informado pelo Mercado Pago (o mesmo do detalhe da venda no ML); ainda não liberado na conta.'],
            $canal === Order::ORIGIN_MERCADO_LIVRE && self::breakdownDe($taxa)['liquidado'] === true => ['origem' => 'real', 'texto' => 'Razão do Mercado Pago: o que foi liberado na conta por esta venda.'],
            $canal === Order::ORIGIN_MERCADO_LIVRE => ['origem' => 'real', 'texto' => 'Conciliação do Mercado Pago: líquido que caiu na conta.'],
            $canal === Order::ORIGIN_TIKTOK_SHOP => ['origem' => 'real', 'texto' => 'Demonstrativo do TikTok Shop: valor liquidado.'],
            $canal === Order::ORIGIN_AMAZON => ['origem' => 'real', 'texto' => 'Extrato financeiro da Amazon (SP-API ou relatório).'],
            default => ['origem' => 'real', 'texto' => 'Dado da integração do canal.'],
        };
    }

    /** @return array<string, mixed> */
    private static function breakdownDe(object $taxa): array
    {
        $breakdown = $taxa->breakdown ?? null;

        $lido = is_array($breakdown) ? $breakdown : (json_decode((string) $breakdown, true) ?: []);

        return $lido + ['liquidado' => null];
    }

    /** Data em que a plataforma liquidou (ou vai liquidar) o pedido, quando a integração informa. */
    private function liquidadoEm(Order $order, string $canal): ?string
    {
        $data = match ($canal) {
            Order::ORIGIN_MERCADO_LIVRE => Schema::hasTable('mercado_pago_pagamentos')
                ? DB::table('mercado_pago_pagamentos')->where('order_id', $order->id)->where('status', 'approved')->max('data_liberacao')
                : null,
            Order::ORIGIN_TIKTOK_SHOP, Order::ORIGIN_AMAZON => $order->external_order_id && Schema::hasTable('marketplace_settlement_details')
                ? DB::table('marketplace_settlement_details')->where('channel', $canal)->where('external_order_id', $order->external_order_id)
                    ->whereIn('transaction_type', ['Pedido', 'Order'])->max('settlement_date')
                : null,
            default => null,
        };

        return $data ? Carbon::parse($data)->toDateString() : null;
    }

    /**
     * Pedidos do canal no período que NÃO são venda efetiva (cancelado,
     * aguardando, estornado, devolvido, amostra). Só aparecem com o filtro
     * "incluir cancelados" e nunca entram nos totais.
     *
     * @param  list<int>  $efetivos
     * @return list<array<string, mixed>>
     */
    private function foraDaVenda(Carbon $desde, Carbon $ate, string $canal, array $efetivos): array
    {
        $pedidos = DB::table('orders')
            ->tap(fn ($q) => Order::filtrarCanal($q, $canal))
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->whereNotIn('orders.id', $efetivos ?: [0])
            ->where(fn ($q) => $q->whereNotIn('orders.fiscal_operation_type', ['purchase_return', 'sales_return'])->orWhereNull('orders.fiscal_operation_type'))
            ->selectRaw('orders.id, orders.external_order_id, orders.status, orders.created_at, orders.estornado_em, orders.amostra_em, orders.subtotal, '
                .'(SELECT i.valor_total FROM invoices i WHERE i.order_id = orders.id AND i.status = \'authorized\' AND i.operation_type = \'saida\' AND i.cancelada_em IS NULL LIMIT 1) as nota')
            ->get();
        $itens = $this->itens($pedidos->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $pedidos->map(fn ($p) => [
            'id' => (int) $p->id,
            'numero' => (string) ($p->external_order_id ?: '#'.$p->id),
            'criado_em' => Carbon::parse($p->created_at)->toIso8601String(),
            'status' => (string) $p->status,
            'situacao' => match (true) {
                $p->status === Order::STATUS_CANCELLED => 'cancelado',
                in_array($p->status, [Order::STATUS_PENDING, Order::STATUS_AWAITING_PAYMENT], true) => 'aguardando',
                $p->estornado_em !== null => 'estornado',
                $p->amostra_em !== null => 'amostra',
                default => 'devolvido',
            },
            'efetiva' => false,
            ...self::resumoProduto($itens->get((int) $p->id, collect())),
            'preco_venda' => round((float) ($p->nota ?? $p->subtotal), 2),
            'preco_sem_nota' => $p->nota === null,
            'receita' => null, 'custo' => null, 'sem_custo' => false, 'repasse' => null, 'repasse_origem' => null,
            'repasse_estimado' => false, 'repasse_a_liberar' => false, 'descontos' => null, 'frete' => null, 'imposto' => null, 'zaio' => null,
            'insumo' => null, 'margem' => null, 'margem_pct' => null,
        ])->all();
    }

    /**
     * Totais do período (só venda efetiva).
     *
     * @param  array<string, float>  $soma
     * @return array<string, mixed>
     */
    private function totais(array $soma, int $pedidos): array
    {
        $t = array_map(fn ($v) => round($v, 2), $soma);
        $t['pedidos'] = $pedidos;
        $t['margem_pct'] = $soma['preco_venda'] > 0 ? round($soma['margem'] / $soma['preco_venda'] * 100, 1) : null;

        return $t;
    }

    /**
     * Ponte entre a soma das linhas e o lucro do canal no painel (porCanal):
     * o que é do canal inteiro e não cabe em um pedido.
     *
     * @param  array{ads: float, flex: float, bonificacoes: float, cobrancas: float, insumos_lancados: float}  $doCanal
     * @param  array<string, float>  $soma
     * @return array<string, mixed>
     */
    private function conciliacao(Carbon $desde, Carbon $ate, string $canal, array $doCanal, array $soma): array
    {
        $painel = $this->margem->conta($desde, $ate, $canal);
        $zaioPainel = ContributionMargin::zaioNoPainel();
        // O bônus do Flex ligado a um pedido já está na margem da linha; a
        // ponte mostra só o que não achou pedido na lista.
        $bonusForaDaLista = $doCanal['bonificacoes'] - $soma['bonus_flex'];
        $calculado = $soma[$zaioPainel ? 'margem' : 'margem_sem_zaio'] - $doCanal['ads'] - $doCanal['flex'] + $bonusForaDaLista - $doCanal['cobrancas'];

        return [
            'soma_pedidos' => round($soma['margem'], 2),
            'zaio' => round($soma['zaio'], 2),
            'zaio_no_painel' => $zaioPainel,
            'ads' => round($doCanal['ads'], 2),
            'flex' => round($doCanal['flex'], 2),
            'bonificacoes' => round($bonusForaDaLista, 2),
            'bonificacoes_nos_pedidos' => round($soma['bonus_flex'], 2),
            'cobrancas' => round($doCanal['cobrancas'], 2),
            'lucro_painel' => round((float) $painel['lucro'], 2),
            'receita_painel' => round((float) $painel['receita'], 2),
            'pedidos_painel' => (int) $painel['pedidos'],
            'arredondamento' => round((float) $painel['lucro'] - $calculado, 2),
        ];
    }

    /**
     * Bônus do Flex de cada pedido do ML ("bonificaciones_flex" do Mercado
     * Pago, ligado pelo envio em channel_shipments). Só o aprovado: bônus
     * devolvido (venda cancelada) não conta, igual ContributionMargin::bonificacoes().
     *
     * @param  list<int>  $ids
     * @return Collection<int, array{valor: float, nota: string}>
     */
    private function bonusFlex(array $ids): Collection
    {
        if ($ids === [] || ! Schema::hasTable('mercado_pago_pagamentos') || ! Schema::hasColumn('mercado_pago_pagamentos', 'envio_id')) {
            return collect();
        }

        return DB::table('mercado_pago_pagamentos as mpp')
            ->join('channel_shipments as cs', 'cs.external_shipment_id', '=', 'mpp.envio_id')
            ->where('mpp.canal', 'bonificacao')
            ->where('mpp.status', 'approved')
            ->whereIn('cs.order_id', $ids)
            ->get(['cs.order_id', 'mpp.mp_payment_id', 'mpp.liquido', 'mpp.reembolsado', 'mpp.data_liberacao', 'mpp.status_liberacao'])
            ->unique('mp_payment_id')
            ->groupBy('order_id')
            ->map(function (Collection $ps) {
                $liberacao = $ps->max('data_liberacao');
                $liberado = $ps->every(fn ($p) => $p->status_liberacao === 'released');

                return [
                    'valor' => round((float) $ps->sum(fn ($p) => (float) $p->liquido - (float) $p->reembolsado), 2),
                    'nota' => 'crédito à parte no Mercado Pago (pagamento '.$ps->pluck('mp_payment_id')->implode(', ').')'
                        .($liberacao ? ($liberado ? ', liberado em ' : ', libera em ').Carbon::parse($liberacao)->format('d/m') : ''),
                ];
            });
    }

    /** Parte de cada pedido embalado nos lançamentos da tela Insumos (mesmo rateio do painel). */
    private function insumoPorPedido(Carbon $desde, Carbon $ate, string $canal): float
    {
        $embalados = ContributionMargin::pedidosEmbalados($desde, $ate);
        $doCanal = (float) (ContributionMargin::insumosLancadosPorCanal($desde, $ate, $embalados)[$canal] ?? 0);

        return $doCanal > 0 && ($embalados[$canal] ?? 0) > 0 ? $doCanal / $embalados[$canal] : 0.0;
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, object>
     */
    private function dadosDosPedidos(array $ids): Collection
    {
        return DB::table('orders')
            ->whereIn('orders.id', $ids ?: [0])
            ->selectRaw('orders.id, orders.external_order_id, orders.status, orders.created_at, '
                .'orders.channel_pack_id, (SELECT i.valor_total FROM invoices i WHERE i.order_id = orders.id AND i.status = \'authorized\' AND i.operation_type = \'saida\' AND i.cancelada_em IS NULL LIMIT 1) as nota')
            ->get()
            ->keyBy('id');
    }

    /**
     * Itens de cada pedido com o custo da linha (custoSql, o mesmo do painel).
     *
     * @param  list<int>  $ids
     * @return Collection<int, Collection<int, object>>
     */
    private function itens(array $ids): Collection
    {
        return DB::table('order_items')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->whereIn('order_items.order_id', $ids ?: [0])
            ->orderBy('order_items.id')
            ->selectRaw('order_items.order_id, order_items.product_name, order_items.quantity, order_items.subtotal, '
                .'CASE WHEN products.cost_price IS NULL AND order_items.manual_cost_price IS NULL THEN NULL ELSE '.ContributionMargin::custoSql().' END as custo')
            ->get()
            ->groupBy(fn ($i) => (int) $i->order_id);
    }

    /**
     * @param  list<int>  $ids
     * @return Collection<int, bool>
     */
    private function pedidosFull(array $ids): Collection
    {
        return DB::table('channel_shipments')
            ->whereIn('order_id', $ids ?: [0])
            ->where('shipping_method', MercadoLivreFull::LOGISTIC_TYPE)
            ->pluck('order_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true]);
    }

    /**
     * Produto principal (o de maior valor) e quantos itens a mais.
     *
     * @return array{produto: string, mais_itens: int, quantidade: int}
     */
    private static function resumoProduto(Collection $itens): array
    {
        $principal = $itens->sortByDesc(fn ($i) => (float) $i->subtotal)->first();

        return [
            'produto' => $principal ? Str::limit((string) $principal->product_name, 80, '…') : '—',
            'mais_itens' => max(0, $itens->count() - 1),
            'quantidade' => (int) $itens->sum('quantity'),
        ];
    }

    private static function pct(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 2, ',', ''), '0'), ',').'%';
    }

    private function garantirMarketplace(string $canal): void
    {
        if (! in_array($canal, self::CANAIS, true)) {
            throw new \InvalidArgumentException("Canal {$canal} não é marketplace.");
        }
    }

    /**
     * Junta numa linha os pedidos do mesmo pacote (carrinho do ML), como o ML
     * mostra a venda: 1 pacote, os itens de todos os pedidos e os valores
     * somados (03/12/2026, pacote 2000016422602059: limpador + alicate).
     *
     * @param  list<array<string, mixed>>  $linhas
     * @return list<array<string, mixed>>
     */
    private function juntarPacotes(array $linhas, Collection $itens): array
    {
        $grupos = collect($linhas)->filter(fn ($l) => $l['pacote'] !== null)->groupBy('pacote')->filter(fn ($g) => $g->count() > 1);
        if ($grupos->isEmpty()) {
            return $linhas;
        }
        $juntos = collect($grupos->flatten(1))->pluck('id')->all();
        $saida = array_values(array_filter($linhas, fn ($l) => ! in_array($l['id'], $juntos, true)));

        $somar = ['preco_venda', 'receita', 'custo', 'repasse', 'bonus_flex', 'descontos', 'frete', 'imposto', 'zaio', 'insumo', 'margem'];
        foreach ($grupos as $pacote => $g) {
            $g = $g->sortBy('id')->values();
            $linha = $g[0];
            foreach ($somar as $campo) {
                $linha[$campo] = round((float) $g->sum($campo), 2);
            }
            $origens = $g->pluck('repasse_origem');
            $linha['repasse_origem'] = $origens->contains('aguardando') ? 'aguardando' : ($origens->contains('estimado') ? 'estimado' : ($origens->contains('sem_dado') ? 'sem_dado' : ($origens->contains('a_liberar') ? 'a_liberar' : 'real')));
            $linha['repasse_aguardando'] = $g->contains('repasse_aguardando', true);
            $linha['repasse_estimado'] = $g->contains('repasse_estimado', true);
            $linha['repasse_a_liberar'] = ! $linha['repasse_estimado'] && $g->contains('repasse_a_liberar', true);
            $linha['preco_sem_nota'] = $g->contains('preco_sem_nota', true);
            $linha['sem_custo'] = $g->contains('sem_custo', true);
            $linha['numero'] = (string) $pacote;
            $linha['pedidos'] = $g->pluck('id')->all();
            $linha['numeros'] = $g->pluck('numeros')->implode(' ');
            $linha['criado_em'] = $g->min('criado_em');
            $todos = $g->flatMap(fn ($l) => $itens->get($l['id'], collect()))->values();
            $linha = array_merge($linha, self::resumoProduto($todos));
            $linha['margem_pct'] = $linha['preco_venda'] > 0 ? round($linha['margem'] / $linha['preco_venda'] * 100, 1) : null;
            $saida[] = $linha;
        }

        return $saida;
    }

    /**
     * Pedido => parte da nota do pacote, quando uma nota só cobre o carrinho.
     *
     * @return array<int, float>
     */
    private function notaDoPacote(Collection $pedidos): array
    {
        $pacotes = $pedidos->filter(fn ($p) => $p->channel_pack_id !== null)->pluck('channel_pack_id')->unique()->values();
        if ($pacotes->isEmpty()) {
            return [];
        }
        $doPacote = DB::table('orders')->whereIn('channel_pack_id', $pacotes)->get(['id', 'channel_pack_id', 'total'])->groupBy('channel_pack_id');
        $notas = DB::table('invoices')->whereIn('order_id', $doPacote->flatten(1)->pluck('id'))
            ->where('status', 'authorized')->where('operation_type', 'saida')->whereNull('cancelada_em')
            ->get(['order_id', 'valor_total'])->groupBy('order_id');

        $saida = [];
        foreach ($doPacote as $g) {
            if ($g->count() < 2) {
                continue;
            }
            $comNota = $g->filter(fn ($o) => $notas->has($o->id));
            $total = (float) $g->sum('total');
            if ($comNota->count() !== 1 || $total <= 0) {
                continue;
            }
            $nota = (float) $notas->get($comNota->first()->id)->first()->valor_total;
            if ($nota < $total - 0.05) {
                continue;   // a nota é só do pedido dela
            }
            $resto = $nota;
            foreach ($g->sortBy('id')->values() as $i => $o) {
                $parte = $i === $g->count() - 1 ? round($resto, 2) : round($nota * (float) $o->total / $total, 2);
                $resto -= $parte;
                $saida[(int) $o->id] = $parte;
            }
        }

        return $saida;
    }
}
