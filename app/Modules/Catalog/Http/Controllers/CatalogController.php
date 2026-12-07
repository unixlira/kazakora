<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Concerns\HandlesShopeeAuthorizationLanding;
use App\Http\Controllers\Controller;
use App\Modules\Analytics\Support\PrecoVisto;
use App\Modules\Catalog\Models\Banner;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Favorite;
use App\Modules\Catalog\Models\OfertaDoDia;
use App\Modules\Catalog\Models\OfertaRelampago;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\Catalog\Models\Review;
use App\Modules\Catalog\Support\CartoesDeOpcoes;
use App\Modules\Catalog\Support\EscadaDeKits;
use App\Modules\Catalog\Support\FaixaDoTopo;
use App\Modules\Catalog\Support\FichaTecnica;
use App\Modules\Catalog\Support\FotosDoComparativo;
use App\Modules\Catalog\Support\LayoutDaPagina;
use App\Modules\Catalog\Support\MarcaDaLoja;
use App\Modules\Catalog\Support\OfertaBlackFriday;
use App\Modules\Catalog\Support\PaginaBrinquedo;
use App\Modules\Catalog\Support\PromocoesDoProduto;
use App\Modules\Catalog\Support\VitrineHome;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Checkout\Support\PrazoDoFornecedor;
use App\Modules\Operacional\Models\ShippingMethod;
use App\Support\PaymentGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Inertia\Inertia;
use Inertia\Response;

class CatalogController extends Controller
{
    use HandlesShopeeAuthorizationLanding;

    private const PRODUCT_PAGE_VERSION = 2;

    /**
     * Um dos 3 destinos plausíveis do redirect de autorização "Seller In
     * House" da Shopee — ver HandlesShopeeAuthorizationLanding.
     */
    public function index(Request $request): Response|RedirectResponse
    {
        if ($redirect = $this->shopeeAuthorizationLandingRedirect($request)) {
            return $redirect;
        }

        $search = $request->string('search')->trim();
        $tipo = $request->query('tipo');
        $categoria = (string) $request->query('categoria', '');

        // Catálogo da busca/aba, sem departamento: base da contagem por
        // departamento da coluna de filtros (pedido 2026-10-15).
        $catalogo = Product::query()
            ->naKazaKora()
            ->comEstoque()
            // Variações continuam com página própria e compra própria, mas
            // não podem aparecer como cards soltos na vitrine: o cliente
            // precisa ver um anúncio/produto e escolher a variação dentro
            // dele, estilo Shopee/Mercado Livre.
            ->whereNull('parent_product_id')
            ->when($search->isNotEmpty(), fn ($query) => self::filtrarBusca($query, (string) $search))
            ->when($tipo === 'destaque', fn ($query) => $query->where('is_featured', true))
            ->when($tipo === 'lancamento', fn ($query) => $query->where('is_new_release', true));

        $baseQuery = (clone $catalogo)
            ->forCard()
            // Departamentos (pedido 2026-10-10): clicar no círculo filtra a vitrine.
            ->when($categoria !== '', fn ($query) => $query->whereHas('category', fn ($c) => $c->where('slug', $categoria)));

        // Preço e desconto da coluna de filtros (pedido 2026-10-15): valem o
        // preço e o "X% OFF" que o card mostra (com Oferta do Dia, Relâmpago e
        // frete embutido), que só dá para calcular aqui. O catálogo é pequeno,
        // então confere produto a produto e a lista filtra pelos ids.
        $faixa = self::FAIXAS_PRECO[(string) $request->query('preco', '')] ?? null;
        $desconto = (int) $request->query('desconto', 0);
        $filtraPreco = $faixa !== null || $desconto > 0;
        $passam = null;
        $produtosQuePassam = function () use (&$passam, $catalogo, $faixa, $desconto) {
            return $passam ??= (clone $catalogo)->comPrecoDaVariacao()->get()
                ->filter(fn (Product $produto) => ($faixa === null || ($produto->variacaoMaisBarata()->final_price >= $faixa[0] && $produto->variacaoMaisBarata()->final_price < $faixa[1]))
                    && ($desconto <= 0 || self::descontoDoCard($produto->variacaoMaisBarata()) >= $desconto))
                ->values();
        };
        if ($filtraPreco) {
            $baseQuery->whereIn('id', $produtosQuePassam()->pluck('id'));
        }

        // Ordenar (pedido 2026-10-10). Preço = o que o cliente paga (já com desconto).
        $ordenar = (string) $request->query('ordenar', '');
        // Desde 2026-10-15 pelo preço do card (com oferta e frete embutido),
        // como o filtro de preço: pelo cadastro a ordem saía trocada na tela.
        if (in_array($ordenar, ['menor_preco', 'maior_preco'], true)) {
            $porPreco = $produtosQuePassam()->sortBy(fn (Product $produto) => $produto->variacaoMaisBarata()->final_price, SORT_REGULAR, $ordenar === 'maior_preco')->pluck('id')->values();
            if ($porPreco->isNotEmpty()) {
                $baseQuery->orderByRaw('CASE id '.$porPreco->map(fn () => 'WHEN ? THEN ?')->implode(' ').' END',
                    $porPreco->flatMap(fn (int $id, int $posicao) => [$id, $posicao])->all());
            }
        }
        $baseQuery
            ->when($ordenar === 'nome', fn ($query) => $query->orderBy('name'))
            // Na busca, quem começa com o termo vem primeiro.
            ->when($ordenar === '' && $search->isNotEmpty(), fn ($query) => $query->orderByRaw(
                'CASE WHEN name LIKE ? THEN 0 WHEN name LIKE ? OR termos_busca LIKE ? THEN 1 ELSE 2 END',
                [$search.'%', '%'.$search.'%', '%'.$search.'%'],
            ));

        // Primeira leva com 8 e depois de 12 em 12 (pedido 2026-10-13): a
        // rolagem infinita da home busca a próxima página só com essa prop.
        $products = function () use ($baseQuery, $request) {
            $pagina = max(1, (int) $request->query('page', 1));
            $total = (clone $baseQuery)->toBase()->getCountForPagination();

            // Mesmo formato do paginate() nos campos que a tela usa; o
            // paginate() não serve porque supõe páginas do mesmo tamanho.
            return [
                'data' => (clone $baseQuery)
                    ->latest()
                    ->skip($pagina === 1 ? 0 : 8 + ($pagina - 2) * 12)
                    ->take($pagina === 1 ? 8 : 12)
                    ->get(),
                'current_page' => $pagina,
                'last_page' => $total <= 8 ? 1 : 1 + (int) ceil(($total - 8) / 12),
                'total' => $total,
            ];
        };

        // Sem busca/filtro a home é a vitrine (seções); com filtro, a lista com "Carregar mais".
        $modoLista = $search->isNotEmpty() || $tipo || $categoria !== '' || $filtraPreco || $request->boolean('todos');

        // Coluna de filtros: departamentos com quantos produtos cada um tem
        // na busca/aba e no preço/desconto escolhidos (o escolhido fica mesmo
        // com 0, para dar para desmarcar).
        $departamentosFiltro = function () use ($catalogo, $filtraPreco, $produtosQuePassam, $categoria) {
            $totais = $filtraPreco
                ? $produtosQuePassam()->countBy('category_id')->all()
                : (clone $catalogo)->toBase()->selectRaw('category_id, count(*) as total')->groupBy('category_id')->pluck('total', 'category_id')->all();

            return collect($this->departamentos())
                ->map(fn (array $dep) => ['slug' => $dep['slug'], 'name' => $dep['name'], 'total' => (int) ($totais[$dep['id']] ?? 0)])
                ->filter(fn (array $dep) => $dep['total'] > 0 || $dep['slug'] === $categoria)
                ->sortBy('name')
                ->values()
                ->all();
        };

        return Inertia::render('Catalog/Home', [
            'vitrine' => $modoLista ? null : fn () => app(VitrineHome::class)->montar(),
            'banners' => Banner::query()->where('is_active', true)->orderBy('sort_order')->get(['id', 'title', 'image_path', 'image_path_mobile', 'link_url']),
            'products' => $modoLista ? $products : null,
            'categories' => $this->departamentos(),
            // Na busca, sem departamentos à mostra (pedido 2026-10-15).
            'departamentosFiltro' => $modoLista && $search->isEmpty() ? $departamentosFiltro : [],
            'favoriteIds' => $request->user()
                ? Favorite::query()->where('user_id', $request->user()->id)->pluck('product_id')
                : [],
            'reviewableProductIds' => $this->reviewableProductIds($request),
            'reviewedProductIds' => $request->user()
                ? Review::query()->where('user_id', $request->user()->id)->pluck('product_id')
                : [],
            'filters' => $request->only('search', 'tipo', 'categoria', 'todos', 'ordenar', 'preco', 'desconto'),
        ]);
    }

    /**
     * Busca instantânea do topo (pedido 2026-10-15, como na Beauty Kora): ao
     * digitar aparece a lista com foto e nome. Mesma regra e ordem da busca
     * da lista; só os campos que a lista usa, para responder rápido.
     */
    public function sugestoes(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('q', ''));
        if (mb_strlen($search) < 2) {
            return response()->json(['produtos' => [], 'total' => 0]);
        }

        $query = Product::query()
            ->naKazaKora()
            ->comEstoque()
            ->whereNull('parent_product_id');
        self::filtrarBusca($query, mb_substr($search, 0, 100));

        $total = (clone $query)->count();
        $produtos = $query
            ->select(['id', 'parent_product_id', 'name', 'slug', 'price', 'discount_percentage', 'discount_amount', 'regra_preco_anterior', 'preco_anterior', 'preco_anterior_data', 'stock', 'categoria_frete'])
            ->comPrecoDaVariacao()
            ->with(['images' => fn ($images) => $images->select(['id', 'product_id', 'path', 'thumb_path', 'position', 'is_primary'])
                ->reorder()->orderByDesc('is_primary')->orderBy('position')->limit(1)])
            ->orderByRaw('CASE WHEN name LIKE ? THEN 0 WHEN name LIKE ? OR termos_busca LIKE ? THEN 1 ELSE 2 END', [$search.'%', '%'.$search.'%', '%'.$search.'%'])
            ->latest()
            ->take(8)
            ->get()
            ->map(fn (Product $produto) => [
                'nome' => $produto->name,
                'slug' => $produto->slug,
                'imagem' => $produto->images->first()?->thumb_url ?? $produto->images->first()?->url,
                // Preço único (26/11/2026): o número grande do card, com o cupom da Black Friday quando ela está no ar.
                // Produto com o preço de venda como principal (loja.blackfriday_preco_principal_produtos): o de venda.
                'preco' => (($cupom = ($maisBarata = $produto->variacaoMaisBarata())->preco_cupom) && $cupom['principal'] !== 'venda' ? $cupom['por'] : null) ?? $maisBarata->final_price,
                'preco_sem_cupom' => $maisBarata->final_price,
            ]);

        return response()->json(['produtos' => $produtos, 'total' => $total]);
    }

    /**
     * Busca (pedido 2026-10-10): cada palavra no nome, marca, modelo, SKU ou departamento, em qualquer ordem.
     * Desde 2026-11-19 também no slug: o Livro Falante (id 213) mudou de nome e sumia de "livro".
     * Desde 2026-11-26 também em termos_busca: o nome antigo, guardado ao trocar pelo título persuasivo.
     */
    private static function filtrarBusca($query, string $search): void
    {
        foreach (preg_split('/\s+/', trim($search)) as $palavra) {
            $termo = '%'.str_replace(['%', '_'], ['\%', '\_'], $palavra).'%';
            $query->where(fn ($q) => $q->where('name', 'like', $termo)
                ->orWhere('termos_busca', 'like', $termo)
                ->orWhere('brand', 'like', $termo)
                ->orWhere('model', 'like', $termo)
                ->orWhere('sku', 'like', $termo)
                ->orWhere('tags', 'like', $termo)
                ->orWhere('slug', 'like', $termo)
                ->orWhereHas('category', fn ($c) => $c->where('name', 'like', $termo)));
        }
    }

    /** O "X% OFF" do card (ProductCard.vue): preço final contra o riscado. */
    private static function descontoDoCard(Product $produto): int
    {
        $antes = $produto->emOferta()
            ? (float) $produto->preco_sem_oferta
            : ($produto->has_discount ? (float) ($produto->preco_de ?? $produto->price) : 0.0);

        return $antes > 0 ? max(1, (int) round((1 - $produto->final_price / $antes) * 100)) : 0;
    }

    /** Faixas de preço dos filtros (ofertas, departamentos e busca): chave => [mínimo, máximo). */
    private const FAIXAS_PRECO = [
        'ate-50' => [0, 50],
        '50-100' => [50, 100],
        '100-200' => [100, 200],
        '200-mais' => [200, PHP_INT_MAX],
    ];

    /**
     * Página de ofertas (pedido 2026-10-15, layout de filtros da Beauty
     * Kora): Ofertas Relâmpago no ar agora e Ofertas do Dia de hoje. São
     * poucas, então filtro e ordem rodam aqui mesmo, sem paginação. Tudo fica
     * na URL: departamento, desconto mínimo, faixa de preço, "termina em
     * breve" (menos de 2 h) e ordem (padrão: maior desconto).
     */
    public function ofertas(Request $request): Response
    {
        $ids = array_unique([...array_keys(OfertaDoDia::precosDeHoje()), ...array_keys(OfertaRelampago::ativasAgora())]);
        $agora = now();

        $todas = Product::query()
            ->forCard()
            ->naKazaKora()
            ->comEstoque()
            ->whereNull('parent_product_id')
            ->whereIn('id', $ids)
            ->with('category:id,name,slug')
            ->get()
            ->filter(fn (Product $produto) => $produto->emOferta())
            ->each(function (Product $produto) use ($agora) {
                // Anúncio com variação mostra a mais barata (pedido 2026-10-16);
                // se ela não estiver na oferta, o card fica com a oferta do pai.
                $card = $produto->variacaoMaisBarata();
                if (! $card->emOferta()) {
                    $produto->unsetRelation('variacoesAtivas');
                    $card = $produto;
                }
                $preco = (float) $card->final_price;
                $de = (float) $card->preco_sem_oferta;
                $relampago = $card->relampagoNoAr();
                $doDia = $card->precoOfertaDeHoje();
                // Termina quando acaba a oferta que dá o preço de agora.
                $fim = $relampago && ($doDia === null || $card->precoRelampago() <= $doDia)
                    ? $relampago->fim_em
                    : $agora->copy()->endOfDay();

                $produto->setAttribute('desconto_oferta', $de > 0 ? (int) round((1 - $preco / $de) * 100) : 0);
                $produto->setAttribute('oferta_termina_em', $fim->toIso8601String());
                $produto->setAttribute('preco_card', $preco);
            });

        $categoria = (string) $request->query('categoria', '');
        $desconto = (int) $request->query('desconto', 0);
        $faixa = self::FAIXAS_PRECO[(string) $request->query('preco', '')] ?? null;
        $acabando = $request->boolean('acabando');
        $ordenar = (string) $request->query('ordenar', '');

        // Filtros, menos o departamento: a contagem de cada departamento já
        // considera desconto, preço e "termina em breve".
        $filtradas = $todas
            ->when($desconto > 0, fn ($lista) => $lista->filter(fn (Product $p) => $p->desconto_oferta >= $desconto))
            ->when($faixa, fn ($lista) => $lista->filter(fn (Product $p) => $p->preco_card >= $faixa[0] && $p->preco_card < $faixa[1]))
            ->when($acabando, fn ($lista) => $lista->filter(fn (Product $p) => Carbon::parse($p->oferta_termina_em)->lte($agora->copy()->addHours(2))));

        $departamentos = $filtradas
            ->filter(fn (Product $p) => $p->category)
            ->groupBy(fn (Product $p) => $p->category->slug)
            ->map(fn ($lista) => ['slug' => $lista->first()->category->slug, 'name' => $lista->first()->category->name, 'total' => $lista->count()])
            ->sortBy('name')
            ->values();

        $produtos = $filtradas
            ->when($categoria !== '', fn ($lista) => $lista->filter(fn (Product $p) => $p->category?->slug === $categoria))
            ->sortBy(match ($ordenar) {
                'termina' => [['oferta_termina_em', 'asc'], ['desconto_oferta', 'desc']],
                'menor_preco' => [['preco_card', 'asc']],
                'maior_preco' => [['preco_card', 'desc']],
                default => [['desconto_oferta', 'desc'], ['preco_card', 'asc']],
            })
            ->values();

        $ids = $produtos->pluck('id');

        return Inertia::render('Catalog/Ofertas', [
            'produtos' => $produtos,
            'totalOfertas' => $todas->count(),
            'departamentos' => $departamentos,
            'filters' => $request->only('categoria', 'desconto', 'preco', 'acabando', 'ordenar'),
            'favoriteIds' => $request->user()
                ? Favorite::query()->where('user_id', $request->user()->id)->whereIn('product_id', $ids)->pluck('product_id')
                : [],
            'reviewableProductIds' => $this->reviewableProductIds($request),
            'reviewedProductIds' => $request->user()
                ? Review::query()->where('user_id', $request->user()->id)->whereIn('product_id', $ids)->pluck('product_id')
                : [],
        ]);
    }

    /** Departamentos da home — os mesmos do mega menu (ver MenuDaLoja). */
    private function departamentos(): array
    {
        return \App\Modules\Catalog\Support\MenuDaLoja::departamentos();
    }

    public function show(Request $request, Product $product): Response|RedirectResponse
    {
        // Produto tirado da vitrine (fora_da_vitrine_kz, 26/11/2026): 301 para o que ficou no
        // lugar, mantendo UTMs e fbclid dos anúncios.
        // Variação que virou opção do anúncio do pai (26/11/2026): 301 para o pai com ela escolhida.
        if ($redirecionamento = $product->redirecionamentoNaKazaKora()) {
            return redirect(Product::enderecoDoRedirecionamento($redirecionamento, $request->getQueryString()), 301);
        }
        // Prévia (departamento Pet, 28/11/2026): produto inativo abre só para a equipe
        // logada, com faixa de prévia e noindex, para revisar a página antes de ligar.
        $previa = ! $product->naKazaKora() && (bool) $request->user()?->isStaff();
        abort_unless($product->naKazaKora() || $previa, 404);

        $product->load([
            'category:id,name,slug',
            'images' => fn ($query) => $query->orderBy('position'),
            'quantityDiscounts',
            // Benefícios + descrição em blocos (pedido 2026-10-09).
            'adContent',
            'fiscalData',
            'parent.fiscalData',
        ]);
        $product->loadCount('reviews');
        $product->loadAvg('reviews', 'rating');

        // Página de produto v2 (layout de loja com box de compra fixo, pedido
        // 2026-10-09). A v1 continua no código: ?v=1 mostra a antiga, e pra
        // voltar de vez é só trocar PRODUCT_PAGE_VERSION para 1. A v1 segue
        // recebendo a lista inteira de avaliações.
        $version = in_array($request->query('v'), ['1', '2'], true)
            ? (int) $request->query('v')
            : self::PRODUCT_PAGE_VERSION;

        // Lentidão da página de produto (tarefa 3878, 06/11): vendidos, resumo
        // e primeira página de avaliações ficam 10 min em cache por produto.
        // Preço, estoque e variações nunca entram no cache: saem do banco a
        // cada abertura. Avaliação nova limpa o cache (Review::booted()).
        $publico = Cache::remember(self::chaveCacheDoProduto($product->id), now()->addMinutes(10), fn () => [
            'vendidos' => $this->vendidos($product),
            'resumo' => $this->resumoDasAvaliacoes($product),
            'avaliacoes' => $this->paginaDeAvaliacoes($product, 0, self::AVALIACOES_NA_PAGINA)->toArray(),
            'fotos' => $this->fotosDasAvaliacoes($product),
        ]);
        $salesCount = $publico['vendidos'];

        // Avaliações (pedido 2026-10-11): do produto E das variações dele (a
        // avaliação importada fica na variação vendida — Power Bank Rosa…).
        // A tela mostra 20 e o "Carregar mais" busca de 12 em 12 em
        // /produtos/{slug}/avaliacoes (antes iam todas: 700 KB na árvore).
        $reviews = $version === 1
            ? $this->paginaDeAvaliacoes($product, 0, null)
            : $publico['avaliacoes'];

        // Nota e contagem do topo batendo com a lista (variações incluídas).
        $product->setAttribute('reviews_count', $publico['resumo']['total']);
        // Ficha técnica (pedido 2026-10-24): sem SKU, categoria e variação.
        $product->setAttribute('ficha_tecnica', FichaTecnica::linhas($product));
        $product->setAttribute('dimensoes_embalagem', FichaTecnica::dimensoesEmbalagem($product));
        $product->setAttribute('medidas_embalagem', FichaTecnica::medidasEmbalagem($product));
        $product->setAttribute('reviews_avg_rating', $publico['resumo']['media']);
        // Botão de compra com a chamada do produto (2026-11-24); nulo = "Comprar agora".
        $product->setAttribute('texto_botao_compra', $product->textoBotaoCompra());

        $user = $request->user();

        // "Você também pode gostar" virou carrossel (pedido 2026-10-20):
        // 12 sugestões para ter o que passar para o lado no computador.
        $relatedProducts = $this->relacionados($product, 12);

        $relatedIds = $relatedProducts->pluck('id');

        // Pedido explícito 2026-08-17 (variações de produto, estilo
        // Shopee/Mercado Livre): outras variações do mesmo grupo, só as
        // ATIVAS (uma variação despublicada/desativada não pode aparecer
        // como opção clicável pro cliente) — inclui foto principal e
        // preço pra já dar pra montar o seletor sem outra viagem ao
        // banco. Vazio quando o produto não tem variação nenhuma
        // (variantGroupIds() sempre inclui o próprio id, então filtra
        // fora com o where('id','!=')).
        $variations = Product::query()
            ->whereIn('id', $product->variantGroupIds())
            ->where('id', '!=', $product->id)
            // Na prévia entram também as opções ainda desligadas (só a equipe vê).
            ->when($previa, fn ($query) => $query->where('so_ferrakora', false), fn ($query) => $query->naKazaKora())
            ->with([
                'images' => fn ($query) => $query->where(fn ($q) => $q->where('is_primary', true)->orWhere('is_variant', true))->reorder()->orderByDesc('is_variant')->limit(1),
                'quantityDiscounts',
                'fiscalData',
                'parent.fiscalData',
            ])
            ->orderBy('id')
            ->get()
            // Trocar de variação é na própria página, sem recarregar (pedido
            // 2026-10-15): cada uma leva preço final, SKU, estoque e desconto
            // por quantidade. Custo é dado interno.
            ->each(fn (Product $variation) => $variation->makeHidden('cost_price')->append(['preco_pix', 'precos_cupom'])->setAttribute('ficha_tecnica', FichaTecnica::linhas($variation))->setAttribute('dimensoes_embalagem', FichaTecnica::dimensoesEmbalagem($variation))->setAttribute('medidas_embalagem', FichaTecnica::medidasEmbalagem($variation)));

        // Galeria única do grupo de variações (pedido 2026-10-15): todas as
        // variações mostram as mesmas fotos, na mesma ordem (as do produto
        // pai, depois a foto principal de cada variação que o pai ainda não
        // tem). Escolher a variação só destaca a foto dela (`variant_id`),
        // sem reordenar. Produto sem variação segue com as próprias fotos.
        $galeria = null;
        if ($variations->isNotEmpty()) {
            $parentId = $product->parent_product_id ?? $product->id;
            $pai = $parentId === $product->id
                ? $product
                : Product::query()->with(['images' => fn ($query) => $query->orderBy('position')])->find($parentId);

            if ($pai) {
                // Foto do modelo: a marcada como da variação (a capa do pai
                // pode ser a montagem com todos os modelos), senão a principal.
                $fotoDaVariacao = fn ($images) => $images->firstWhere('is_variant', true)
                    ?? $images->firstWhere('is_primary', true)
                    ?? $images->first();

                $fotoDoPai = $fotoDaVariacao($pai->images);
                $galeria = $pai->images->map(fn ($image) => [
                    'url' => $image->url,
                    'thumb_url' => $image->thumb_url,
                    'media_url' => $image->media_url,
                    'mini_url' => $image->mini_url,
                    'variant_id' => $fotoDoPai && $image->id === $fotoDoPai->id ? $pai->id : null,
                ])->all();

                // [id => foto do modelo] de todas as variações, inclusive a da página.
                $irmas = $variations->mapWithKeys(fn ($v) => [$v->id => $fotoDaVariacao($v->images)]);
                $irmas->put($product->id, $fotoDaVariacao($product->images));

                foreach ($irmas->sortKeys() as $irmaId => $imagem) {
                    if ($irmaId === $pai->id || ! $imagem) {
                        continue;
                    }
                    // Foto já na galeria: só aponta a variação para ela, para
                    // escolher a variação ainda trocar a foto principal.
                    $naGaleria = collect($galeria)->search(fn ($item) => $item['url'] === $imagem->url);
                    if ($naGaleria !== false) {
                        $galeria[$naGaleria]['variant_id'] ??= $irmaId;

                        continue;
                    }
                    $galeria[] = ['url' => $imagem->url, 'thumb_url' => $imagem->thumb_url, 'media_url' => $imagem->media_url, 'mini_url' => $imagem->mini_url, 'variant_id' => $irmaId];
                }
            }
        }

        // Coluna Valor de Visitas ao site (2026-11-12): o preço que esta página
        // mostra ao abrir vai junto na visita (TrackSiteVisit).
        PrecoVisto::guardar($request, $product, $variations);

        // Quadros do sorteio e dos livros (Entregáveis) com a chave, a imagem
        // e os produtos de Vender › Promoções (2026-10-21), em cache.
        $promocoes = PromocoesDoProduto::paraPagina($product);

        // Cópia de apresentação: preserva o anúncio no banco e todos os preços.
        if ($version === 2 && $product->adContent) {
            $conteudoCard = clone $product->adContent;
            $conteudoCard->comparativo = FotosDoComparativo::comUrls(OfertaBlackFriday::comparativoPercentual(
                $conteudoCard->comparativo, collect([$product])->concat($variations),
            ));
            // Bloco com vídeo e link para outro kit (26/11/2026): o link abre a página dele na KazaKora.
            $conteudoCard->blocos = FotosDoComparativo::blocosComVideo($conteudoCard->blocos, function (int $id) {
                $outro = Product::query()->find($id);

                return $outro && $outro->naKazaKora() && $outro->slug ? route('produtos.ver', $outro->slug, false) : null;
            });
            $product->setRelation('adContent', $conteudoCard);
        }

        // Nome da loja no texto (pedido do Lira 26/11/2026): a descrição e o conteúdo são os mesmos
        // da FerraKora, então aqui "FerraKora" vira "KazaKora". Só na tela; o banco não muda.
        $product->setAttribute('description', MarcaDaLoja::paraKazaKora($product->description));
        $product->setAttribute('seo_description', MarcaDaLoja::paraKazaKora($product->seo_description));
        if ($product->adContent) {
            $conteudoDaLoja = clone $product->adContent;
            foreach (['destaques', 'chamada', 'blocos', 'comparativo', 'beneficios', 'duvidas', 'cta'] as $campo) {
                $conteudoDaLoja->{$campo} = MarcaDaLoja::paraKazaKora($conteudoDaLoja->{$campo});
            }
            $product->setRelation('adContent', $conteudoDaLoja);
        }

        return Inertia::render($version === 2 ? 'Catalog/ProductDetailV2' : 'Catalog/ProductDetail', [
            // Custo é dado interno: não vai no JSON da página pública.
            // preco_pix: valor no Pix com a conta do checkout (pedido 2026-10-23).
            // precos_cupom: Black Friday automática (2026-11-24), preço com o cupom por quantidade (kits).
            'product' => $product->makeHidden('cost_price')->append(['preco_pix', 'precos_cupom']),
            'variations' => $variations,
            // Prazo do fornecedor (28/11/2026): por id do produto e das variações,
            // com "Chega entre DD/MM e DD/MM"; vazio = produto com o prazo normal.
            'prazosFornecedor' => collect([$product])->concat($variations)
                ->mapWithKeys(fn (Product $item) => [$item->id => app(PrazoDoFornecedor::class)->paraTela(PrazoDoFornecedor::doProduto($item))])
                ->filter()
                ->all() ?: null,
            'previa' => $previa,
            // "Compre 1, o 2º sai por R$ X" fica SÓ no checkout (Lira 28/11/2026: "isso
            // não deve estar na tela do produto"). A página não recebe mais a oferta.
            'leveDois' => null,
            'galeria' => $galeria,
            'modelos' => $this->modelosLigados($product),
            'reviews' => $reviews,
            // Barras por estrela e total, contados no servidor (a lista vem em partes).
            'reviewsResumo' => $publico['resumo'],
            // Carrossel de fotos dos clientes no topo da seção de avaliações (01/12/2026).
            'fotosAvaliacoes' => $publico['fotos'],
            // Selo "Compra protegida pelo Mercado Pago" (05/12/2026): só quando ele é o gateway ativo.
            'mercadoPago' => PaymentGateway::active() === PaymentGateway::MERCADOPAGO,
            'shippingMethods' => ShippingMethod::query()
                ->where('is_active', true)
                ->orderBy('price')
                ->get(['id', 'name', 'estimated_days', 'price'])
                ->map(fn (ShippingMethod $method) => [
                    'id' => $method->id,
                    'name' => $method->name,
                    'estimated_days' => (int) $method->estimated_days,
                    'price' => 0.0,
                    'actual_price' => (float) $method->price,
                    'free_shipping' => true,
                ]),
            'isFavorite' => $user
                ? Favorite::query()->where('user_id', $user->id)->where('product_id', $product->id)->exists()
                : false,
            // Pedido explícito 2026-08-17 (variações de produto): comprou
            // a variação "10 Polegadas" tem que poder avaliar a variação
            // "8 Polegadas" da mesma página de produto — mesmo item
            // físico, só variação diferente. variantGroupIds() inclui o
            // próprio id quando o produto não tem variação nenhuma
            // (comportamento de sempre, sem regressão).
            'canReview' => $user ? (bool) array_intersect($product->variantGroupIds(), $this->reviewableProductIds($request)) : false,
            'hasReviewed' => $user
                ? Review::query()->where('user_id', $user->id)->where('product_id', $product->id)->exists()
                : false,
            // Entregáveis: sorteios, livros digitais (sem o PDF) e a imagem
            // dos tablets do quadro dos livros (null = padrão das costas).
            'sorteios' => $promocoes['sorteios'],
            'livrosDigitais' => $promocoes['livrosDigitais'],
            'livrosQuadro' => $promocoes['livrosQuadro'],
            // Card de Black Friday acima do preço em todo produto (14/11/2026): o padrão, para quem não
            // tem oferta própria no cadastro. Só afirma o que o checkout dá para este produto.
            'ofertaPadrao' => OfertaBlackFriday::padrao(
                $product,
                count($promocoes['livrosDigitais']),
            ),
            // Condições e botão para a página da promoção de cada quadro (2026-10-21).
            'quadrosPromocao' => $promocoes['quadros'],
            'relatedProducts' => $relatedProducts->values(),
            'relatedFavoriteIds' => $user
                ? Favorite::query()->where('user_id', $user->id)->whereIn('product_id', $relatedIds)->pluck('product_id')
                : [],
            // Mesmo raciocínio do canReview acima: um "relacionado" pode
            // ser justamente uma variação irmã do produto atual (mesma
            // categoria) — comprou uma variação, pode avaliar a outra.
            'relatedReviewableIds' => $user
                ? $relatedProducts
                    ->filter(fn (Product $related) => array_intersect($related->variantGroupIds(), $this->reviewableProductIds($request)))
                    ->pluck('id')
                    ->values()
                    ->all()
                : [],
            'relatedReviewedIds' => $user
                ? Review::query()->where('user_id', $user->id)->whereIn('product_id', $relatedIds)->pluck('product_id')
                : [],
            'salesCount' => $salesCount,
            // Faixa do topo com os benefícios deste produto (pedido do Lira 2026-11-24); sem conteúdo, as gerais.
            'faixa' => FaixaDoTopo::paraProduto($product->adContent),
            // Escada de kits (pedido do Lira 26/11/2026, oferta do Compressor 4 em 1 também na KazaKora):
            // os cartões de todos os kits, cada um com a página dele. null sem escada.
            'kits' => $version === 2 ? MarcaDaLoja::paraKazaKora(EscadaDeKits::paraKazaKora($product)) : null,
            // Opções do anúncio em cartões, no formato dos kits do Livro Falante (pedido do Lira 26/11/2026,
            // Compressor 4 em 1): products.cartoes_opcoes do pai; null = seletor de variação de sempre.
            'cartoesOpcoes' => $version === 2 && $variations->isNotEmpty()
                ? MarcaDaLoja::paraKazaKora(CartoesDeOpcoes::paraPagina($product, $variations->pluck('id')->push($product->id)->all()))
                : null,
            // Opção já escolhida ao abrir (?opcao=<id>, links antigos das opções, 26/11/2026).
            'opcaoInicial' => $variations->pluck('id')->push($product->id)->contains((int) $request->query('opcao')) ? (int) $request->query('opcao') : null,
            // Layout da página (pedido do Lira 24/11/2026): "brinquedo" liga os kits em
            // cartões, as seções coloridas e o "aeee"; "padrao" é a página de sempre.
            'layout' => LayoutDaPagina::para($product),
            // Conteúdo próprio da página de brinquedo (25/11/2026), do produto ou do pai.
            'paginaBrinquedo' => LayoutDaPagina::para($product) === LayoutDaPagina::BRINQUEDO
                ? PaginaBrinquedo::paraPagina($product)
                : null,
        ]);
    }

    /** Avaliações que a página do produto já traz; o resto vem de 12 em 12. */
    private const AVALIACOES_NA_PAGINA = 20;

    private const AVALIACOES_POR_VEZ = 12;

    /** Cache dos dados públicos da página (vendidos e avaliações), por produto. */
    public static function chaveCacheDoProduto(int $productId): string
    {
        // v2 (01/12/2026): o cache passou a guardar também as fotos do carrossel e o resumo em texto.
        // v3 (06/12/2026): avaliações boas primeiro (Review::boasPrimeiro); a ordem nova vale na hora do deploy.
        return "pagina-produto:{$productId}:avaliacoes:v3";
    }

    /**
     * "Carregar mais avaliações" da página do produto (tarefa 3878, 06/11):
     * a página traz as 20 primeiras e o botão busca as próximas aqui, na
     * mesma ordem.
     */
    public function avaliacoes(Request $request, Product $product): JsonResponse
    {
        abort_unless($product->naKazaKora(), 404);

        $pular = max(0, (int) $request->query('pular', 0));
        $ordem = in_array($request->query('ordem'), self::ORDENS, true) ? $request->query('ordem') : self::ORDEM_PADRAO;

        if ($ordem === self::ORDEM_PADRAO) {
            return response()->json([
                'avaliacoes' => $this->paginaDeAvaliacoes($product, $pular, self::AVALIACOES_POR_VEZ),
            ]);
        }

        // Seletor "Mais recentes" / "Com fotos" da seção de avaliações (01/12/2026).
        $quantidade = max(1, min(self::AVALIACOES_NA_PAGINA, (int) $request->query('quantidade', self::AVALIACOES_POR_VEZ)));
        $consulta = $this->consultaOrdenada($product, $ordem);

        return response()->json([
            'avaliacoes' => $this->rotular($product, (clone $consulta)->skip($pular)->take($quantidade)->get()),
            'total' => (clone $consulta)->count(),
        ]);
    }

    /** Ordens do seletor da seção de avaliações; a padrão é a da vitrine (com foto e comentário primeiro). */
    private const ORDEM_PADRAO = 'relevantes';

    private const ORDENS = ['relevantes', 'recentes', 'com_fotos'];

    /** Avaliações da página da mais nova para a mais antiga; "com_fotos" só as que têm foto ou vídeo. */
    private function consultaOrdenada(Product $product, string $ordem)
    {
        return Review::query()
            ->whereIn('product_id', self::idsDasAvaliacoes($product))
            ->with(['user:id,name', 'images'])
            ->when($ordem === 'com_fotos', fn ($query) => $query->has('images'))
            ->latest()
            ->orderByDesc('id');
    }

    /**
     * Nome oculto fora do JSON e etiqueta do produto avaliado (avaliacoes_de e palavras do texto),
     * igual às listas da página.
     */
    private function rotular(Product $product, $avaliacoes)
    {
        $rotulos = self::avaliacoesDeOutros($product);
        $porTexto = self::rotulosPorTexto($product);

        return $avaliacoes->each(function (Review $review) use ($rotulos, $porTexto) {
            if ($review->ocultar_nome) {
                $review->setRelation('user', null);
            }
            $rotulo = $rotulos[$review->product_id] ?? '';
            foreach ($porTexto[$review->product_id] ?? [] as $palavra => $outro) {
                if (mb_stripos((string) $review->comment, (string) $palavra) !== false) {
                    $rotulo = $outro;
                    break;
                }
            }
            if ($rotulo !== '') {
                $review->setAttribute('produto_rotulo', $rotulo);
            }
        })->values();
    }

    /** Fotos que o carrossel da seção de avaliações mostra (as mais bem avaliadas e recentes primeiro). */
    private const FOTOS_NO_CARROSSEL = 30;

    /**
     * Fotos e vídeos dos clientes para o carrossel do topo da seção (pedido do Lira 01/12/2026):
     * cada mídia leva a avaliação de onde veio (nome, nota e texto), que o lightbox mostra junto.
     *
     * @return list<array<string, mixed>>
     */
    private function fotosDasAvaliacoes(Product $product): array
    {
        $avaliacoes = Review::query()
            ->whereIn('product_id', self::idsDasAvaliacoes($product))
            ->has('images')
            ->with(['user:id,name', 'images'])
            ->orderByDesc('rating')
            ->latest()
            ->orderByDesc('id')
            ->limit(self::FOTOS_NO_CARROSSEL)
            ->get();

        $fotos = [];
        foreach ($avaliacoes as $review) {
            if ($review->ocultar_nome) {
                $review->setRelation('user', null);
            }
            foreach ($review->images as $imagem) {
                $fotos[] = [
                    'id' => $imagem->id,
                    'image_url' => $imagem->image_url,
                    'thumb_url' => $imagem->thumb_url,
                    'avaliacao' => [
                        'id' => $review->id,
                        'nome' => $review->reviewer_display_name,
                        'rating' => (int) $review->rating,
                        'comment' => $review->comment,
                    ],
                ];
                if (count($fotos) >= self::FOTOS_NO_CARROSSEL) {
                    return $fotos;
                }
            }
        }

        return $fotos;
    }

    /** Produto e variações dele: as avaliações e as vendas somam o grupo. */
    private static function idsDoGrupo(Product $product)
    {
        return Product::query()->where('id', $product->id)->orWhere('parent_product_id', $product->id)->select('id');
    }

    /**
     * Vendidos de verdade (pedido 2026-10-23, volta só na página do produto):
     * unidades em pedidos pagos, enviados ou entregues de todos os canais,
     * somando as variações e só venda efetiva (sem estorno nem nota avulsa).
     * A página só mostra a partir de 50.
     */
    private function vendidos(Product $product): int
    {
        return (int) OrderItem::query()
            ->whereIn('product_id', self::idsDoGrupo($product))
            ->whereHas('order', fn ($query) => $query->vendaEfetiva()->whereIn('status', [Order::STATUS_PAID, Order::STATUS_SHIPPED, Order::STATUS_COMPLETED]))
            ->sum('quantity');
    }

    /**
     * Total, média e quantidade por estrela de todas as avaliações do grupo,
     * contados no banco: a lista chega em partes e não serve mais para isso.
     *
     * @return array{total: int, media: float|null, estrelas: array<int, int>}
     */
    /**
     * Produtos cujas avaliações a página junta (products.avaliacoes_de, no produto ou no pai;
     * pedido do Lira 24/11/2026): [id => rótulo] de cada produto listado e das variações dele.
     *
     * @return array<int, string>
     */
    private static function avaliacoesDeOutros(Product $product): array
    {
        $lista = $product->avaliacoes_de ?: $product->parent?->avaliacoes_de;
        if (! is_array($lista) || ! $lista) {
            return [];
        }
        $rotulos = [];
        foreach ($lista as $item) {
            $id = (int) ($item['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            foreach (Product::withTrashed()->where('id', $id)->orWhere('parent_product_id', $id)->pluck('id') as $irmao) {
                $rotulos[(int) $irmao] ??= (string) ($item['rotulo'] ?? '');
            }
        }

        return $rotulos;
    }

    /** Ids das avaliações da página: o grupo do produto e os produtos de avaliacoes_de. */
    private static function idsDasAvaliacoes(Product $product): array
    {
        return array_values(array_unique(array_merge(
            self::idsDoGrupo($product)->pluck('id')->all(),
            array_keys(self::avaliacoesDeOutros($product)),
        )));
    }

    private function resumoDasAvaliacoes(Product $product): array
    {
        $porNota = Review::query()
            ->whereIn('product_id', self::idsDasAvaliacoes($product))
            ->comOrigem()
            ->selectRaw('rating, count(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $estrelas = [];
        foreach ([5, 4, 3, 2, 1] as $nota) {
            $estrelas[$nota] = (int) ($porNota[$nota] ?? 0);
        }

        $total = (int) $porNota->sum();
        $soma = $porNota->reduce(fn ($carry, $quantidade, $nota) => $carry + $nota * $quantidade, 0);

        return [
            'total' => $total,
            'media' => $total ? round($soma / $total, 4) : null,
            'estrelas' => $estrelas,
            // Quantas têm foto ou vídeo (opção "Com fotos" do seletor) e o resumo em texto (01/12/2026).
            'comFotos' => $total ? Review::query()->whereIn('product_id', self::idsDasAvaliacoes($product))->has('images')->count() : 0,
            'texto' => $total ? (trim((string) ($product->resumo_avaliacoes ?: $product->parent?->resumo_avaliacoes)) ?: null) : null,
        ];
    }

    /**
     * Avaliações do grupo na ordem da página (pedido 2026-10-20): as com
     * foto/vídeo primeiro e, dentro de cada grupo, da mais recente para a
     * mais antiga. `$quantidade` null traz todas (página v1).
     */
    private function paginaDeAvaliacoes(Product $product, int $pular, ?int $quantidade)
    {
        $rotulos = self::avaliacoesDeOutros($product);

        if (LayoutDaPagina::para($product) === LayoutDaPagina::BRINQUEDO) {
            return $this->avaliacoesDoBrinquedo($product, $rotulos, $pular, $quantidade);
        }

        return Review::query()
            ->whereIn('product_id', self::idsDasAvaliacoes($product))
            ->comOrigem()
            ->with(['user:id,name', 'images'])
            // Boas primeiro (06/12/2026): nota maior antes e, na mesma nota, sem reclamação no texto antes.
            ->boasPrimeiro()
            ->ordemDaVitrine()
            ->when($quantidade !== null, fn ($query) => $query->skip($pular)->take($quantidade))
            ->get()
            // Nome oculto: o usuário não vai no JSON da página.
            ->each(function (Review $review) use ($rotulos) {
                if ($review->ocultar_nome) {
                    $review->setRelation('user', null);
                }
                // Etiqueta do produto avaliado quando a página junta avaliações de outros produtos.
                if (isset($rotulos[$review->product_id]) && $rotulos[$review->product_id] !== '') {
                    $review->setAttribute('produto_rotulo', $rotulos[$review->product_id]);
                }
                // Reclamação no texto (06/12/2026): fica na lista, mas não vai para o quadro de destaque.
                $review->setAttribute('reclamacao', Review::temReclamacao($review->comment));
                // Sem selo "Comprado em outra loja" na página (pedido do Lira 07/11,
                // tarefa 3908): o canal da avaliação não vira selo na tela.
            })
            ->values();
    }

    /**
     * Avaliações da página de brinquedo (pedidos do Lira 25/11/2026): todas as reais, das 5 estrelas
     * para as de nota baixa (1 e 2 sempre no fim); dentro da mesma nota, intercaladas por produto do kit
     * (livro, lousa, quebra-cabeça, livro...) para cada linha da grade ter um de cada. A etiqueta pode
     * vir do texto: avaliacoes_de[].texto = {"lousa": "Lousa Mágica"} marca a avaliação daquele produto
     * que cita a palavra (sem expressão regular: o PCRE da produção é antigo).
     *
     * @param  array<int, string>  $rotulos
     */
    private function avaliacoesDoBrinquedo(Product $product, array $rotulos, int $pular, ?int $quantidade)
    {
        $porTexto = self::rotulosPorTexto($product);
        // Ordem dos grupos: o próprio produto, depois cada item de avaliacoes_de seguido das etiquetas por texto dele.
        $ordemDosGrupos = [''];
        foreach ((array) ($product->avaliacoes_de ?: $product->parent?->avaliacoes_de) as $item) {
            $ordemDosGrupos[] = (string) ($item['rotulo'] ?? '');
            foreach ((array) ($item['texto'] ?? []) as $etiqueta) {
                $ordemDosGrupos[] = (string) $etiqueta;
            }
        }
        $ordemDosGrupos = array_values(array_unique($ordemDosGrupos));

        $todas = Review::query()
            ->whereIn('product_id', self::idsDasAvaliacoes($product))
            ->comOrigem()
            ->with(['user:id,name', 'images'])
            ->withCount('images')
            ->orderByRaw('images_count > 0 desc')
            ->latest()
            ->orderByDesc('id')
            ->get()
            ->each(function (Review $review) use ($rotulos, $porTexto) {
                if ($review->ocultar_nome) {
                    $review->setRelation('user', null);
                }
                $rotulo = $rotulos[$review->product_id] ?? '';
                foreach ($porTexto[$review->product_id] ?? [] as $palavra => $outro) {
                    if (mb_stripos((string) $review->comment, (string) $palavra) !== false) {
                        $rotulo = $outro;
                        break;
                    }
                }
                if ($rotulo !== '') {
                    $review->setAttribute('produto_rotulo', $rotulo);
                }
            });

        $ordenadas = collect();
        foreach ([5, 4, 3, 2, 1] as $nota) {
            $grupos = $todas->filter(fn (Review $r) => (int) round((float) $r->rating) === $nota)
                ->groupBy(fn (Review $r) => (string) ($r->produto_rotulo ?? ''))
                ->sortBy(fn ($itens, $grupo) => ($i = array_search($grupo, $ordemDosGrupos, true)) === false ? 99 : $i)
                ->map(fn ($itens) => $itens->values())
                ->values();
            $maior = $grupos->max(fn ($itens) => $itens->count()) ?? 0;
            for ($i = 0; $i < $maior; $i++) {
                foreach ($grupos as $itens) {
                    if (isset($itens[$i])) {
                        $ordenadas->push($itens[$i]);
                    }
                }
            }
        }

        return ($quantidade === null ? $ordenadas->slice($pular) : $ordenadas->slice($pular, $quantidade))->values();
    }

    /** [id do produto => [palavra => etiqueta]] de avaliacoes_de[].texto (e das variações dele). */
    private static function rotulosPorTexto(Product $product): array
    {
        $lista = $product->avaliacoes_de ?: $product->parent?->avaliacoes_de;
        $mapa = [];
        foreach (is_array($lista) ? $lista : [] as $item) {
            $texto = $item['texto'] ?? null;
            $id = (int) ($item['id'] ?? 0);
            if (! is_array($texto) || $texto === [] || $id < 1) {
                continue;
            }
            foreach (Product::withTrashed()->where('id', $id)->orWhere('parent_product_id', $id)->pluck('id') as $irmao) {
                $mapa[(int) $irmao] = $texto;
            }
        }

        return $mapa;
    }

    /**
     * "Você também pode gostar": da mesma categoria, sorteados; faltando,
     * completa com os mais novos da loja.
     *
     * Tarefa 3878 (06/11): o sorteio era ORDER BY RAND() no banco, que
     * calculava a nota de todos os produtos da categoria para ficar com 12.
     * Agora os ids candidatos ficam 10 min em cache, o sorteio é em PHP a
     * cada abertura e só os escolhidos passam pelo forCard (que confere de
     * novo se seguem ativos e com estoque).
     */
    private function relacionados(Product $product, int $total)
    {
        $candidatos = Cache::remember("pagina-produto:{$product->id}:relacionados", now()->addMinutes(10), function () use ($product, $total) {
            $base = fn () => Product::query()
                ->naKazaKora()
                ->comEstoque()
                ->whereNull('parent_product_id')
                ->where('id', '!=', $product->id);

            return [
                'categoria' => $base()
                    ->when($product->category_id, fn ($query) => $query->where('category_id', $product->category_id))
                    ->pluck('id')
                    ->all(),
                'recentes' => $base()->latest()->take($total * 2)->pluck('id')->all(),
            ];
        });

        $escolhidos = collect($candidatos['categoria'])->shuffle()->take($total);
        $escolhidos = $escolhidos
            ->concat(collect($candidatos['recentes'])->diff($escolhidos)->take($total - $escolhidos->count()))
            ->values();

        if ($escolhidos->isEmpty()) {
            return collect();
        }

        $ordem = $escolhidos->flip();

        return Product::query()
            ->forCard()
            ->naKazaKora()
            ->comEstoque()
            ->whereIn('id', $escolhidos)
            ->get()
            ->sortBy(fn (Product $relacionado) => $ordem[$relacionado->id])
            ->values();
    }

    /**
     * Modelos ligados (pedido 2026-10-21, Caixa Sanfonada 85 e 168 peças):
     * anúncios SEPARADOS (sem pai/filho) com o mesmo `grupo_modelos` aparecem
     * como opções de "Modelo" na página uns dos outros, cada um com a foto
     * principal dele. Só ativos; com menos de 2 no grupo, nada aparece.
     * Uma consulta para os produtos e outra para as fotos (sem N+1).
     */
    private function modelosLigados(Product $product): array
    {
        if (blank($product->grupo_modelos)) {
            return [];
        }

        $modelos = Product::query()
            ->where('grupo_modelos', $product->grupo_modelos)
            ->naKazaKora()
            ->with(['images' => fn ($query) => $query->reorder()->orderByDesc('is_primary')->orderBy('position')->orderBy('id')])
            ->get(['id', 'name', 'slug', 'rotulo_modelo']);

        if ($modelos->count() < 2) {
            return [];
        }

        return $modelos
            ->map(function (Product $modelo) use ($product) {
                $foto = $modelo->images->first();

                return [
                    'id' => $modelo->id,
                    'slug' => $modelo->slug,
                    'rotulo' => $modelo->rotulo_modelo ?: $modelo->name,
                    'url' => route('produtos.ver', $modelo->slug, false),
                    'thumb_url' => $foto?->thumb_url,
                    'mini_url' => $foto?->mini_url,
                    'foto_url' => $foto?->media_url,
                    'atual' => $modelo->id === $product->id,
                ];
            })
            ->sortBy('rotulo', SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    public function shipping(Product $product): Response
    {
        abort_unless($product->naKazaKora(), 404);

        return Inertia::render('Catalog/ProductShipping', [
            'product' => $product->only('id', 'name', 'slug'),
        ]);
    }

    private function reviewableProductIds(Request $request): array
    {
        if (! $request->user()) {
            return [];
        }

        return OrderItem::query()
            ->whereHas('order', fn ($query) => $query->where('user_id', $request->user()->id)->where('status', Order::STATUS_COMPLETED))
            ->pluck('product_id')
            ->unique()
            ->values()
            ->all();
    }
}
