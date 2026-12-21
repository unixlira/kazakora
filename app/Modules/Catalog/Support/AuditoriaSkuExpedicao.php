<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\SkuExpedicaoDecisao;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Modules\Marketplace\Support\VariacaoDoItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * A auditoria de SKU de expedição calculada ao vivo do banco (pedido do Lira
 * 21/12/2026: "não quero planilha, quero na tela do admin"). Cada seção é
 * uma lista de pendências com o que a tela precisa para agir na linha. O
 * que já foi respondido (SkuExpedicaoDecisao) ou resolvido some sozinho.
 *
 * Seções: duvidosos, sku_automatico, variacao, kits, anuncio_errado,
 * variacao_solta, sem_produto, produto_excluido (pendências) e ligados
 * (o que já está unificado, só para conferir/desligar).
 */
class AuditoriaSkuExpedicao
{
    public const CACHE = 'sku-expedicao:auditoria';

    /**
     * Pares que a auditoria de 21/12/2026 deixou para o Lira confirmar
     * (canônico proposto, outro cadastro, dúvida). Somem quando ligados ou
     * respondidos; ids que não existem mais são ignorados.
     */
    public const DUVIDOSOS = [
        [34, 805, 'Ring light RGB 127 V do Mercado Livre é o mesmo ring light 10" com tripé 2,10 m?'],
        [206, 525, 'A bicicleta MAGNÉTICA (#525) é a mesma bicicleta MECÂNICA (#206)? Mesmo custo, nome diferente.'],
        [262, 810, 'A parafusadeira 18V do anúncio da Shopee é a parafusadeira 18V leve da Kicool? NCM diferente.'],
        [257, 256, 'O soprador 800 W sem voltagem (#256) é o soprador 800 W 110 V (#257)? Se for 220 V, responda Não.'],
        [257, 397, 'O soprador 800 W da Kicool (custo 63) é o soprador 800 W KZ (custo 90)?'],
        [117, 222, 'O caminhão 3 em 1 com pista e 6 carrinhos (custo 90) é o caminhão transformável (custo 70)?'],
        [119, 176, 'A pistola de água elétrica branca é a pistola de água elétrica LED? Mesmo custo R$ 58.'],
        [44, 8, 'As duas lanternas de cabeça têm o mesmo GTIN. São o mesmo produto (T6 x triplo LED)?'],
        [236, 395, 'O alicate bico de papagaio sem medida (#395, inativo) é o de 8"?'],
        [174, 220, 'O power bank 10000 mAh sortido (outro anúncio Shopee) é o mesmo do #174?'],
        [200, 221, 'O interruptor Wi-Fi 10 A é o interruptor inteligente de 1 a 4 teclas?'],
    ];

    /** Kits montados que a auditoria achou: produto => [[componente, quantidade]]. */
    public const KITS_CONHECIDOS = [
        246 => [[186, 2]],
        124 => [[12, 2]],
    ];

    /** "Kit 2 Máscaras", "Kit com 3", "6 unidades": kit montado de N peças iguais. */
    private const KIT_COM_QUANTIDADE = '/\bkit\s+(c\/\s*|com\s+)?\d+\b|\b\d+\s*(unidades|unid|un|pcs|pçs|peças)\b/iu';

    private const KIT_NO_NOME = '/\bkit\b|\+|\bcombo\b|\b\d+\s*(unidades|unid|un|pcs|pçs)\b|\bpar\b/iu';

    /** @var Collection<int, Product>|null */
    private ?Collection $produtos = null;

    private ?Collection $vendas = null;

    private ?Collection $abertos = null;

    private ?array $decididas = null;

    /** @var array<int, list<string>> */
    private array $palavrasDoProduto = [];

    public static function limpar(): void
    {
        Cache::forget(self::CACHE);
        Cache::forget(self::CACHE.':total');
    }

    /** Total de pendências para o selo do menu (10 min de cache). */
    public static function totalDoMenu(): int
    {
        return (int) Cache::remember(self::CACHE.':total', 600, fn () => app(self::class)->secoes()['total']);
    }

    /** @return array<string, mixed> */
    public function secoes(): array
    {
        $secoes = [
            'duvidosos' => $this->duvidosos(),
            'sku_automatico' => $this->skuAutomatico(),
            'variacao' => $this->variacao(),
            'kits' => $this->kits(),
            'anuncio_errado' => $this->anuncioErrado(),
            'variacao_solta' => $this->variacaoSolta(),
            'sem_produto' => $this->semProduto(),
            'produto_excluido' => $this->produtoExcluido(),
        ];

        $contagem = collect($secoes)->map(fn ($lista, $nome) => $nome === 'kits'
            ? collect($lista)->where('provavel', true)->count()
            : count($lista))->all();

        return [
            ...$secoes,
            'ligados' => $this->ligados(),
            'contagem' => $contagem,
            'total' => array_sum($contagem),
        ];
    }

    // ── 1. Ligados ───────────────────────────────────────────────────────

    public function ligados(): array
    {
        return $this->produtos()->whereNotNull('expedicao_produto_id')
            ->groupBy(fn (Product $p) => $p->paraExpedicao()->id)
            ->map(function (Collection $duplicados, int $canonicoId) {
                $canonico = $this->produtos()->get($canonicoId) ?? Product::query()->find($canonicoId);

                return [
                    'canonico' => $canonico ? $this->linha($canonico) : ['id' => $canonicoId],
                    'duplicados' => $duplicados->map(fn (Product $p) => $this->linha($p))->values()->all(),
                ];
            })
            ->sortByDesc(fn ($g) => collect($g['duplicados'])->sum('vendas') + ($g['canonico']['vendas'] ?? 0))
            ->values()->all();
    }

    // ── 2. Duvidosos ─────────────────────────────────────────────────────

    public function duvidosos(): array
    {
        $lista = [];
        $vistos = [];
        $pares = collect(self::DUVIDOSOS);

        // Ao vivo: produto com SKU automático, vendido, sem canônico, muito
        // parecido (nome e custo) com um produto de SKU legível.
        $legiveis = $this->produtos()->filter(fn (Product $p) => ! $p->expedicao_produto_id && ! SkuDeExpedicao::automatico($p->sku_expedicao ?: $p->sku));
        $canonicos = app(CanonicoDeExpedicao::class);
        foreach ($this->produtos() as $p) {
            if ($p->expedicao_produto_id || ! $p->skuProvisorio() || ! $this->vendeu($p->id)) {
                continue;
            }
            foreach ($canonicos->parecidos($p, $legiveis, 0.6) as $s) {
                $pares->push([$s['produto']->id, $p->id, sprintf('Parece o mesmo produto (%d%% do nome igual). É?', round($s['parecido'] * 100))]);
            }
        }

        foreach ($pares as [$canonicoId, $outroId, $pergunta]) {
            $chave = 'duvidoso:'.min($canonicoId, $outroId).'-'.max($canonicoId, $outroId);
            if (isset($vistos[$chave]) || $this->decidido($chave)) {
                continue;
            }
            $vistos[$chave] = true;
            $canonico = $this->produto($canonicoId);
            $outro = $this->produto($outroId);
            if (! $canonico || ! $outro || $canonico->paraExpedicao()->id === $outro->paraExpedicao()->id) {
                continue;
            }
            $lista[] = [
                'chave' => $chave,
                'pergunta' => $pergunta,
                'canonico' => $this->linha($canonico, true),
                'outro' => $this->linha($outro, true),
            ];
        }

        return $lista;
    }

    // ── 3. SKU automático sem SKU legível ────────────────────────────────

    public function skuAutomatico(): array
    {
        $skus = app(SkuDeExpedicao::class);
        $canonicos = app(CanonicoDeExpedicao::class);
        $legiveis = $this->produtos()->filter(fn (Product $p) => ! $p->expedicao_produto_id && ! SkuDeExpedicao::automatico($p->sku_expedicao ?: $p->sku));
        $reservados = [];

        return $this->produtos()
            ->filter(fn (Product $p) => ! $p->expedicao_produto_id && $p->skuProvisorio() && ($p->is_active || $this->vendeu($p->id)))
            ->sortByDesc(fn (Product $p) => [$this->abertos()[$p->id] ?? 0, $this->vendas()[$p->id] ?? 0])
            ->map(function (Product $p) use ($skus, $canonicos, $legiveis, &$reservados) {
                $sugestao = $skus->propor($p, $reservados);
                $reservados[] = $sugestao;

                return [
                    ...$this->linha($p, true),
                    'sugestao' => $sugestao,
                    // Se for o mesmo produto de outro cadastro, ligar resolve melhor que SKU novo.
                    'parecidos' => collect($canonicos->parecidos($p, $legiveis, 0.5))
                        ->map(fn (array $s) => [...$this->linha($s['produto']), 'parecido' => round($s['parecido'], 2)])->values()->all(),
                ];
            })
            ->values()->all();
    }

    // ── 4. Variação do anúncio diferente do cadastro ─────────────────────

    public function variacao(): array
    {
        $variacoes = app(VariacaoDoItem::class);
        $grupos = [];

        OrderItem::query()
            ->with(['product', 'order:id,origin,status,packed_at,external_order_id'])
            ->whereNotNull('product_id')
            ->whereHas('order', fn ($q) => $q->where('created_at', '>=', now()->subDays(60))->where('status', '!=', Order::STATUS_CANCELLED))
            ->chunkById(500, function ($itens) use ($variacoes, &$grupos) {
                foreach ($itens as $item) {
                    if (! $item->product || ! $item->order) {
                        continue;
                    }
                    $v = $variacoes->doItem($item, $item->order->origin);
                    if (! $v['conferir']) {
                        continue;
                    }
                    // "CINZA-ESCURO" x "Cinza escuro" é a mesma cor escrita diferente.
                    $corAnuncio = collect($v['itens'])->firstWhere('rotulo', 'COR')['valor'] ?? null;
                    if ($corAnuncio && $item->product->color && CanonicoDeExpedicao::normalizar($corAnuncio) === CanonicoDeExpedicao::normalizar($item->product->color)) {
                        continue;
                    }
                    $chave = 'variacao:'.$item->product_id.':'.mb_substr((string) $v['motivo'], 0, 80);
                    $g = $grupos[$chave] ??= [
                        'chave' => $chave,
                        'produto' => $this->linha($item->product, true),
                        'motivo' => $v['motivo'],
                        'cor_cadastro' => $item->product->color,
                        'cor_anuncio' => collect($v['itens'])->firstWhere('rotulo', 'COR')['valor'] ?? null,
                        'pode_corrigir_cor' => str_starts_with((string) $v['motivo'], 'Anúncio diz '),
                        'itens' => 0,
                        'abertos' => [],
                        'anuncios' => [],
                    ];
                    $g['itens']++;
                    if ($item->external_item_id) {
                        $g['anuncios'][$item->order->origin.'|'.$item->external_item_id.'|'.$item->external_model_id] = true;
                    }
                    if ($item->order->status === Order::STATUS_PAID && $item->order->packed_at === null) {
                        $g['abertos'][$item->order_id] = ['id' => $item->order_id, 'externo' => $item->order->external_order_id, 'canal' => $item->order->origin];
                    }
                    $grupos[$chave] = $g;
                }
            });

        return collect($grupos)
            ->reject(fn ($g) => $this->decidido($g['chave']))
            ->map(fn ($g) => [
                ...$g,
                'abertos' => array_values($g['abertos']),
                'anuncios' => array_keys($g['anuncios']),
                'irma' => $this->irmaDaCor($g['produto']['id'], $g['cor_anuncio']),
            ])
            ->sortByDesc(fn ($g) => [count($g['abertos']), $g['itens']])
            ->values()->all();
    }

    // ── 5. Kit sem composição ────────────────────────────────────────────

    public function kits(): array
    {
        return $this->produtos()
            ->filter(fn (Product $p) => empty($p->kit_itens)
                && ($p->is_active || $this->vendeu($p->id))
                && ! str_starts_with((string) $p->sku, 'MOD-FS')
                && (isset(self::KITS_CONHECIDOS[$p->id]) || preg_match(self::KIT_NO_NOME, ($p->nome_interno ?? '').' '.$p->name))
                && ! $this->decidido('kit:'.$p->id))
            ->map(function (Product $p) {
                $conhecido = self::KITS_CONHECIDOS[$p->id] ?? null;
                $nome = (string) ($p->nome_interno ?: $p->name);
                $provavel = $conhecido !== null || preg_match(self::KIT_COM_QUANTIDADE, $nome) === 1;

                return [
                    ...$this->linha($p, true),
                    'chave' => 'kit:'.$p->id,
                    'provavel' => $provavel,
                    'motivo' => $conhecido ? 'Kit montado de outro produto (custo bate)' : ($provavel ? 'Nome diz quantidade: provável kit montado' : 'Tem "kit" ou "+" no nome: se vem pronto do fornecedor, responda "Não é kit"'),
                    'sugestao' => $conhecido
                        ? collect($conhecido)->map(fn ($c) => ['product_id' => $c[0], 'nome' => $this->produto($c[0])?->nomeDeExpedicao() ?? '', 'quantidade' => $c[1]])->all()
                        : [],
                ];
            })
            ->sortBy(fn ($k) => [$k['sugestao'] === [] ? 1 : 0, $k['provavel'] ? 0 : 1, -$k['vendas']])
            ->values()->all();
    }

    // ── 6. Anúncio ligado ao produto errado ──────────────────────────────

    public function anuncioErrado(): array
    {
        $grupos = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.created_at', '>=', now()->subDays(60))
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            ->whereNotNull('order_items.product_id')
            ->whereNotNull('order_items.external_item_id')
            ->groupBy('orders.origin', 'order_items.external_item_id', 'order_items.product_id')
            ->selectRaw('orders.origin as canal, order_items.external_item_id as anuncio, order_items.product_id, MAX(order_items.product_name) as titulo, COUNT(*) as itens')
            ->get();

        $lista = [];
        foreach ($grupos as $g) {
            $chave = "anuncio:{$g->canal}:{$g->anuncio}:{$g->product_id}";
            $atual = $this->produto((int) $g->product_id);
            if (! $atual || $this->decidido($chave)) {
                continue;
            }
            $titulo = CanonicoDeExpedicao::palavras((string) $g->titulo);
            if (count($titulo) < 3 || $this->parecido($titulo, $atual) >= 0.25) {
                continue;
            }
            $melhor = null;
            $nota = 0.0;
            foreach ($this->produtos() as $outro) {
                if ($outro->id === $atual->id) {
                    continue;
                }
                $n = $this->parecido($titulo, $outro);
                if ($n > $nota) {
                    [$melhor, $nota] = [$outro, $n];
                }
            }
            if (! $melhor || $nota < 0.6) {
                continue;
            }
            $abertos = OrderItem::query()->where('external_item_id', $g->anuncio)->where('product_id', $atual->id)
                ->whereHas('order', fn ($q) => $q->where('origin', $g->canal)->where('status', Order::STATUS_PAID)->whereNull('packed_at'))
                ->pluck('order_id')->unique()->values()->all();
            $lista[] = [
                'chave' => $chave,
                'canal' => $g->canal,
                'anuncio' => $g->anuncio,
                'titulo' => $g->titulo,
                'itens' => (int) $g->itens,
                'abertos' => $abertos,
                'atual' => $this->linha($atual, true),
                'sugerido' => [...$this->linha($melhor, true), 'parecido' => round($nota, 2)],
            ];
        }

        return $lista;
    }

    // ── 7. Produto que devia ser variação ────────────────────────────────

    public function variacaoSolta(): array
    {
        $listings = ProductChannelListing::query()
            ->whereNotNull('external_model_id')
            ->whereHas('product')
            ->get(['product_id', 'channel', 'external_id', 'external_model_id'])
            ->groupBy(fn ($l) => $l->channel.'|'.$l->external_id);

        $lista = [];
        foreach ($listings as $doAnuncio) {
            $ids = $doAnuncio->pluck('product_id')->unique()->values();
            if ($ids->count() < 2) {
                continue;
            }
            $produtos = $ids->map(fn ($id) => $this->produto((int) $id))->filter();
            // O "pai" proposto: quem já é pai de variações, senão o de menor id.
            $pai = $produtos->first(fn (Product $p) => $p->children()->exists()) ?? $produtos->sortBy('id')->first();
            if ($pai?->parent_product_id) {
                $pai = $this->produto((int) $pai->parent_product_id) ?? $pai;
            }
            foreach ($produtos as $p) {
                if (! $pai || $p->id === $pai->id || $p->parent_product_id === $pai->id || $p->paraExpedicao()->id === $pai->paraExpedicao()->id) {
                    continue;
                }
                $chave = "variacao_solta:{$pai->id}-{$p->id}";
                if ($this->decidido($chave)) {
                    continue;
                }
                $l = $doAnuncio->firstWhere('product_id', $p->id);
                $lista[] = [
                    'chave' => $chave,
                    'canal' => $l->channel,
                    'anuncio' => $l->external_id,
                    'modelo' => $l->external_model_id,
                    'produto' => $this->linha($p, true),
                    'pai' => [...$this->linha($pai, true), 'variacoes' => $pai->children()->pluck('color')->filter()->values()->all()],
                ];
            }
        }

        return $lista;
    }

    // ── 8. Itens sem produto e produto excluído em pedido aberto ─────────

    public function semProduto(): array
    {
        return OrderItem::query()
            ->with('order:id,origin,status,external_order_id,created_at,packed_at')
            ->whereNull('product_id')
            ->whereHas('order', fn ($q) => $q->where('created_at', '>=', now()->subDays(60))->where('status', '!=', Order::STATUS_CANCELLED))
            ->orderByDesc('id')
            ->get()
            ->reject(fn (OrderItem $i) => $this->decidido('sem_produto:'.$i->id))
            ->map(fn (OrderItem $i) => $this->linhaDoItem($i))
            ->values()->all();
    }

    public function produtoExcluido(): array
    {
        $excluidos = Product::onlyTrashed()->pluck('id');
        if ($excluidos->isEmpty()) {
            return [];
        }

        return OrderItem::query()
            ->with(['order:id,origin,status,external_order_id,created_at,packed_at', 'product' => fn ($q) => $q->withTrashed()])
            ->whereIn('product_id', $excluidos)
            ->whereHas('order', fn ($q) => $q->where('status', Order::STATUS_PAID)->whereNull('packed_at'))
            ->get()
            ->map(fn (OrderItem $i) => [...$this->linhaDoItem($i), 'produto_excluido' => ['id' => $i->product_id, 'sku' => $i->product?->sku, 'excluido_em' => $i->product?->deleted_at?->toDateString()]])
            ->values()->all();
    }

    // ── Apoio ────────────────────────────────────────────────────────────

    /** Catálogo para os seletores de produto da tela. */
    public function catalogo(): array
    {
        return $this->produtos()
            ->map(fn (Product $p) => ['id' => $p->id, 'sku' => $p->skuDeExpedicao(), 'nome' => $p->nomeDeExpedicao(), 'cor' => trim(implode(' ', array_filter([$p->color, $p->variation]))) ?: null])
            ->values()->all();
    }

    /** @return array<string, mixed> */
    public function linha(Product $p, bool $comFoto = false): array
    {
        return [
            'id' => $p->id,
            'sku' => $p->sku,
            'sku_expedicao' => $p->skuDeExpedicao(),
            'provisorio' => $p->skuProvisorio(),
            'nome' => $p->nomeDeExpedicao(),
            'nome_cadastro' => $p->name,
            'cor' => trim(implode(' · ', array_filter([$p->color, $p->variation]))) ?: null,
            'custo' => $p->cost_price !== null ? (float) $p->cost_price : null,
            'canais' => $p->relationLoaded('channelListings') ? $p->channelListings->pluck('channel')->unique()->values()->all() : [],
            'vendas' => (int) ($this->vendas()[$p->id] ?? 0),
            'em_aberto' => (int) ($this->abertos()[$p->id] ?? 0),
            'ativo' => (bool) $p->is_active,
            'foto' => $comFoto ? $this->foto($p) : null,
        ];
    }

    private function linhaDoItem(OrderItem $i): array
    {
        return [
            'chave' => 'sem_produto:'.$i->id,
            'item_id' => $i->id,
            'pedido' => $i->order_id,
            'externo' => $i->order?->external_order_id,
            'canal' => $i->order?->origin,
            'status' => $i->order?->status,
            'embalado' => $i->order?->packed_at !== null,
            'criado' => $i->order?->created_at?->toDateString(),
            'titulo' => $i->product_name,
            'quantidade' => (int) $i->quantity,
            'anuncio' => $i->external_item_id,
        ];
    }

    private function foto(Product $p): ?string
    {
        foreach (array_filter([$p->paraExpedicao(), $p, $p->parent_product_id ? $this->produto((int) $p->parent_product_id) : null]) as $alvo) {
            $alvo->loadMissing('images');
            $img = $alvo->images->firstWhere('is_primary', true) ?? $alvo->images->first();
            if ($img) {
                return $img->thumb_url ?: $img->url;
            }
        }

        return null;
    }

    /** Variação da mesma família com a cor que o anúncio diz (para religar os pedidos). */
    public function irmaDaCor(int $produtoId, ?string $cor): ?array
    {
        $produto = $this->produto($produtoId);
        if (! $produto || ! $cor) {
            return null;
        }
        $paiId = $produto->parent_product_id ?: $produto->id;
        $alvo = CanonicoDeExpedicao::normalizar($cor);
        $irma = Product::query()
            ->where(fn ($q) => $q->where('parent_product_id', $paiId)->orWhere('id', $paiId))
            ->where('id', '!=', $produto->id)
            ->get()
            ->first(fn (Product $p) => $p->color && CanonicoDeExpedicao::normalizar($p->color) === $alvo);

        return $irma ? ['id' => $irma->id, 'sku' => $irma->skuDeExpedicao(), 'cor' => $irma->color] : null;
    }

    /** Palavras do título que aparecem no nome do produto (0 a 1). */
    private function parecido(array $titulo, Product $p): float
    {
        $nomes = $this->palavrasDoProduto[$p->id] ??= array_values(array_unique([
            ...CanonicoDeExpedicao::palavras((string) $p->name),
            ...CanonicoDeExpedicao::palavras((string) $p->nome_interno),
            ...CanonicoDeExpedicao::palavras((string) $p->nome_produto),
        ]));
        if ($nomes === [] || $titulo === []) {
            return 0.0;
        }

        return count(array_intersect(array_unique($titulo), $nomes)) / count(array_unique($titulo));
    }

    /** @return Collection<int, Product> ativos + vendidos em 60 dias + ligados, por id */
    private function produtos(): Collection
    {
        return $this->produtos ??= Product::query()
            ->with(['produtoExpedicao', 'channelListings:id,product_id,channel', 'parent:id,name,nome_interno'])
            ->where(fn ($q) => $q->where('is_active', true)
                ->orWhereIn('id', $this->vendas()->keys())
                ->orWhereIn('id', $this->abertos()->keys())
                ->orWhereNotNull('expedicao_produto_id')
                ->orWhereIn('id', collect(self::DUVIDOSOS)->flatMap(fn ($p) => [$p[0], $p[1]])))
            ->orderBy('id')
            ->get()
            ->keyBy('id');
    }

    private function produto(int $id): ?Product
    {
        return $this->produtos()->get($id) ?? Product::query()->with('channelListings:id,product_id,channel')->find($id);
    }

    private function vendeu(int $id): bool
    {
        return ($this->vendas()[$id] ?? 0) > 0 || ($this->abertos()[$id] ?? 0) > 0;
    }

    /** @return Collection<int, int> pedidos por produto em 60 dias (sem cancelado) */
    private function vendas(): Collection
    {
        return $this->vendas ??= DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.created_at', '>=', now()->subDays(60))
            ->where('orders.status', '!=', Order::STATUS_CANCELLED)
            ->whereNotNull('order_items.product_id')
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, COUNT(DISTINCT orders.id) as n')
            ->pluck('n', 'product_id');
    }

    /** @return Collection<int, int> pedidos pagos ainda não embalados, por produto */
    private function abertos(): Collection
    {
        return $this->abertos ??= DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', Order::STATUS_PAID)
            ->whereNull('orders.packed_at')
            ->where('orders.created_at', '>=', now()->subDays(30))
            ->whereNotNull('order_items.product_id')
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, COUNT(DISTINCT orders.id) as n')
            ->pluck('n', 'product_id');
    }

    private function decidido(string $chave): bool
    {
        $this->decididas ??= SkuExpedicaoDecisao::query()->pluck('chave')->flip()->all();

        return isset($this->decididas[mb_substr($chave, 0, 120)]);
    }
}
