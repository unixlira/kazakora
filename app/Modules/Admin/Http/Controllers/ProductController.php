<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Models\AnuncioClaudePedido;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\AnuncioConteudoService;
use App\Modules\Catalog\Support\DuplicateProductGuard;
use App\Modules\Catalog\Support\LucroProduto;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Support\StockManager;
use App\Modules\Marketplace\Drivers\MarketplaceDriverManager;
use App\Modules\WhatsApp\Services\GeminiUnavailableException;
use App\Services\SkuGeneratorService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;


class ProductController extends Controller
{
    private const MAX_SKU_ATTEMPTS = 5;

    public function __construct(
        private readonly StockManager $stock,
        private readonly MarketplaceDriverManager $drivers,
        private readonly SkuGeneratorService $skuGenerator,
    ) {}

    public function index(): Response
    {
        return Inertia::render('Admin/Products/Index', [
            // withCount('children') pro front poder mostrar "N variações"
            // na linha do pai e recolher os filhos por padrão (pedido
            // explícito 2026-08-17, variações de produto) — sem isso a
            // listagem fica com 3 linhas soltas sem relação visível
            // nenhuma pro mesmo caso que motivou a feature (Ring Light
            // 8"/10" como 2 produtos desconectados).
            //
            // Só as colunas que a listagem mostra (Products/Index.vue), sem
            // os appends do model (video_url/final_price/has_discount) —
            // antes ia o produto inteiro (descrição, SEO, fiscal...), ~440 KB
            // de HTML medido em produção 2026-09-29, pra tela usar 9 campos.
            'products' => Product::query()
                // termos_busca (2026-11-26): a busca da tela também acha pelo nome antigo do produto.
                ->select(['id', 'name', 'sku', 'termos_busca', 'category_id', 'parent_product_id', 'price', 'cost_price', 'stock', 'is_active', 'created_at'])
                ->with(['category:id,name', 'parent:id,name'])
                ->withCount('children')
                ->latest()
                ->get()
                ->each(fn (Product $product) => $product->setAppends([])),
        ]);
    }

    public function create(Request $request): Response
    {
        // Colunas além de id/name: pré-preenchem a variação nova
        // (Create.vue) com o que faz sentido herdar do pai — categoria,
        // marca, modelo e descrição costumam ser idênticos entre
        // variações; cor/preço/estoque não (ficam em branco de propósito).
        $parent = $request->integer('parent_product_id')
            ? Product::query()->find($request->integer('parent_product_id'), ['id', 'name', 'category_id', 'brand', 'model', 'description', 'checkout_discount_percentage', 'checkout_discount_amount', 'origem_envio'])
            : null;

        return Inertia::render('Admin/Products/Create', [
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'parent' => $parent,
            'taxasLucro' => LucroProduto::taxas(),
            // Cupom que o checkout aplica sozinho (BEMVINDO, 2026-10-24): entra no resumo do lucro no Pix.
            'cupomAutomatico' => ['codigo' => \App\Support\CupomAutomatico::codigo(), 'percentual' => \App\Support\CupomAutomatico::percentualNaVitrine()],
        ]);
    }

    /**
     * Prévia do SKU em tempo real, chamada pelo front (ProductForm.vue)
     * assim que o usuário para de digitar categoria/nome/marca/modelo/cor/
     * variação — mesmo SkuGeneratorService::generate() usado de verdade em
     * store()/update(), só que sem criar nada no banco (não reserva o
     * número de sequência: um "PROD-0007" mostrado aqui pode não ser o
     * SKU final se outro produto for salvo primeiro, o real só é fixado
     * ao salvar de verdade — igual ao próprio texto do campo já avisa).
     */
    public function previewSku(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'category_id' => ['nullable', 'exists:categories,id'],
            'name' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:100'],
            'variation' => ['nullable', 'string', 'max:100'],
        ]);

        $category = $validated['category_id'] ?? null
            ? Category::query()->find($validated['category_id'])
            : null;

        return response()->json([
            'sku' => $this->skuGenerator->generate($this->skuPayload($validated, $category?->name)),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validated($request);

        // Pedido explícito 2026-08-17 (variações de produto): cadastro de
        // uma variação nova reusa a tela de criação inteira (Create.vue
        // com ?parent_product_id= na URL) — só precisa aceitar e gravar
        // esse vínculo, nenhuma outra mudança no fluxo (SKU/slug/estoque
        // continuam gerados exatamente como pra um produto standalone).
        // ignoreId nulo de propósito: parent_product_id só existe em
        // store() (create), nunca teria outro produto pra ignorar aqui.
        $validated['parent_product_id'] = $request->validate([
            'parent_product_id' => ['nullable', 'integer', Rule::exists('products', 'id')],
        ])['parent_product_id'] ?? null;

        // Trava de duplicado (2026-10-15): mesmo nome de outro produto só
        // entra como variação do próprio produto.
        $igual = app(DuplicateProductGuard::class)->productWithSameName($validated['name'], $validated['parent_product_id']);
        if ($igual) {
            throw ValidationException::withMessages([
                'name' => "Já existe um produto com esse nome (#{$igual->id}, SKU {$igual->sku}). Edite o existente ou cadastre como variação dele.",
            ]);
        }

        $validated['slug'] = $this->uniqueSlug($validated['name']);

        // Variação nova sem origem escolhida herda a do pai (04/12/2026).
        if (! isset($validated['origem_envio']) && $validated['parent_product_id']) {
            $validated['origem_envio'] = Product::query()->whereKey($validated['parent_product_id'])->value('origem_envio') ?? Product::ORIGEM_ESTOQUE_LOCAL;
        }

        // Sem categoria no envio (cadastro pela API/teste) vale como nenhuma.
        $category = ! empty($validated['category_id'])
            ? Category::query()->find($validated['category_id'])
            : null;

        $product = $this->createWithGeneratedSku($validated, $category?->name);

        $this->gerarConteudoAnuncioDepois($product);

        return redirect()
            ->route('admin.produtos.editar', $product)
            ->with('success', 'Produto criado com sucesso. Agora complete os dados fiscais, fotos, vídeo e canais de venda.');
    }

    public function edit(Product $product): Response
    {
        // Pedido explícito 2026-08-17 (variações de produto): aba
        // "Variações" precisa saber se este produto É uma variação (pai +
        // IRMÃOS, não os próprios filhos dele — árvore é de só 2 níveis,
        // attachVariation() já garante que um filho nunca tem filho) ou
        // se É um pai/standalone (filhos, se houver). Reusa
        // Product::images() já existente pra miniatura de cada
        // variação/irmão — mesma relação de sempre, sem tabela nova.
        // 'orphans' só carrega quando faz sentido oferecer "vincular
        // produto existente" (produto sem filhos e sem pai — não dá pra
        // vincular uma variação já vinculada em outro lugar, nem virar
        // filho de um produto que já é ele mesmo filho de outro).
        $siblingsQuery = fn () => Product::query()
            ->where('parent_product_id', $product->parent_product_id ?? $product->id)
            ->whereKeyNot($product->id)
            ->with(['images' => fn ($query) => $query->select(['id', 'product_id', 'path', 'thumb_path', 'medium_path', 'mini_path', 'is_primary', 'is_variant', 'position'])->orderBy('position')])
            ->get(['id', 'name', 'sku', 'variation', 'stock'])
            ->each(fn (Product $sibling) => $sibling->setAppends([]));

        $variationsPayload = [
            // Fotos do pai entram para escolher a foto da variação dele também.
            'parent' => $product->parent()->select(['id', 'name', 'sku', 'variation'])
                ->with(['images' => fn ($query) => $query->select(['id', 'product_id', 'path', 'thumb_path', 'medium_path', 'mini_path', 'is_primary', 'is_variant', 'position'])->orderBy('position')])
                ->first()?->setAppends([]),
            'siblings' => $siblingsQuery(),
        ];

        $orphans = [];

        if (! $product->parent_product_id && $product->children()->doesntExist()) {
            $orphans = Product::query()
                ->whereKeyNot($product->id)
                ->whereNull('parent_product_id')
                ->whereDoesntHave('children')
                ->orderBy('name')
                ->get(['id', 'name', 'sku'])
                // Sem os appends do model (preço, oferta, vídeo): a lista só
                // usa id/nome/SKU. Com eles ia ~280 B por produto, e no
                // homolog a lista passava de 120 KB (2026-10-18).
                ->each(fn (Product $orphan) => $orphan->setAppends([]));
        }

        return Inertia::render('Admin/Products/Edit', [
            'product' => $product->makeVisible(['fornecedor', 'fornecedor_link']),
            'adContent' => $product->adContent()->first(['id', 'fonte', 'gerado_em', 'destaques', 'blocos']),
            'categories' => Category::query()->orderBy('name')->get(['id', 'name']),
            'fiscalData' => $product->fiscalData,
            'images' => $product->images,
            'channels' => $this->drivers->channels(),
            'channelListings' => $product->channelListings,
            'stockMovements' => $product->stockMovements()->latest()->limit(10)->get(),
            'quantityDiscounts' => $product->quantityDiscounts,
            'variations' => $variationsPayload,
            'linkableOrphans' => $orphans,
            'taxasLucro' => LucroProduto::taxas(),
            // Cupom que o checkout aplica sozinho (BEMVINDO, 2026-10-24): entra no resumo do lucro no Pix.
            'cupomAutomatico' => ['codigo' => \App\Support\CupomAutomatico::codigo(), 'percentual' => \App\Support\CupomAutomatico::percentualNaVitrine()],
        ]);
    }

    /**
     * BUG REAL 2026-08-17 ("atualizando produtos... alterando o número de
     * estoque sem querer"): o campo Estoque desta tela mandava um valor
     * ABSOLUTO pré-carregado quando a página abriu — se uma venda de
     * verdade descontasse o estoque enquanto a tela ficava aberta (edição
     * de foto/preço/descrição demorada, ou aba esquecida aberta), salvar
     * o formulário sobrescrevia o estoque real pelo valor antigo da tela,
     * gerando um "ajuste manual" enorme e não intencional (achados reais
     * ao vivo: -51, -167, -182, -240 unidades numa tacada só, mesmo dia
     * de vendas reais registradas pro mesmo produto). Nenhum valor
     * "congelado" na tela pode voltar a ser tratado como estado atual do
     * estoque.
     *
     * Fix: o campo agora manda um AJUSTE (stock_adjustment, +/-, default
     * 0) em vez de um valor absoluto — campo não tocado = 0 = nenhuma
     * mudança, sempre, não importa há quanto tempo a página foi
     * carregada. Aplicado direto sobre o estoque ATUAL do banco (ver
     * abaixo), nunca contra um valor antigo comparado aqui.
     */
    public function update(Request $request, Product $product): RedirectResponse
    {
        $validated = $this->validated($request, $product->id, includeStock: false);

        $adjustment = (int) ($request->validate([
            'stock_adjustment' => ['nullable', 'integer'],
        ])['stock_adjustment'] ?? 0);

        // Validado à parte do resto (não no validated() compartilhado com
        // store()): lá o campo é sempre sobrescrito por
        // createWithGeneratedSku() e ignorado, então uma checagem de
        // unicidade ali só arriscaria rejeitar por engano um valor de
        // prévia que colidiu com um SKU real criado por outra requisição
        // enquanto o usuário digitava — algo que o próprio
        // createWithGeneratedSku() já resolve sozinho, gerando outro.
        // Aqui em update() é o valor de verdade que será salvo, então a
        // checagem de unicidade importa de verdade.
        // `?? null`: validate() só devolve as chaves presentes na requisição
        // — um envio SEM o campo sku (cliente que não manda o campo) dava
        // "Undefined array key" e 500 ANTES do ajuste de estoque ser
        // aplicado. Campo ausente = mesmo tratamento de campo em branco
        // abaixo (mantém o SKU existente).
        $validated['sku'] = $request->validate([
            'sku' => ['nullable', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product->id)],
        ])['sku'] ?? null;

        if ($validated['name'] !== $product->name) {
            $validated['slug'] = $this->uniqueSlug($validated['name'], $product->id);
        }

        // Pedido explícito 2026-08-10: SKU passa a ser editável na tela de
        // edição (campo + botão "Gerar novo" que só sugere um valor no
        // front, via previewSku() — quem grava de verdade é este update()
        // normal). Um envio em branco NUNCA apaga o SKU existente (só
        // preenche automaticamente se o produto de fato não tinha nenhum
        // ainda, legado) — o usuário limpar o campo sem querer não pode
        // resultar num produto sem SKU.
        if (blank($validated['sku'] ?? null)) {
            if (blank($product->sku)) {
                $category = $validated['category_id']
                    ? Category::query()->find($validated['category_id'])
                    : null;

                $validated['sku'] = $this->skuGenerator->generate($this->skuPayload($validated, $category?->name));
            } else {
                unset($validated['sku']);
            }
        } else {
            $validated['sku'] = strtoupper(trim($validated['sku']));
        }

        $origemAntes = $product->origem_envio;
        $product->update($validated);
        $this->gerarConteudoAnuncioDepois($product);

        // Origem do envio trocada no pai vale para as variações (04/12/2026);
        // depois dá para trocar uma variação sozinha na tela dela.
        if (! $product->parent_product_id && isset($validated['origem_envio']) && $validated['origem_envio'] !== $origemAntes) {
            $product->children()->update(['origem_envio' => $validated['origem_envio']]);
        }

        // $product->stock aqui já é o valor ATUAL do banco (route model
        // binding busca fresco no início desta requisição, e $validated
        // não inclui 'stock' — update() acima não o toca) — soma direto
        // sobre ele, nunca contra um valor absoluto vindo do front.
        if ($adjustment !== 0) {
            $this->stock->adjust($product, $adjustment, StockMovement::TYPE_ADJUSTMENT, reason: 'Ajuste manual no cadastro do produto');
        }

        return redirect()->route('admin.produtos.listar')->with('success', 'Produto atualizado com sucesso.');
    }

    public function destroy(Product $product): RedirectResponse
    {
        $product->delete();

        return back()->with('success', 'Produto removido com sucesso.');
    }

    /**
     * Vincula um produto EXISTENTE e órfão (sem pai, sem filho) como
     * variação deste — pedido explícito 2026-08-17, resolve o caso real
     * que motivou a feature: um 2º anúncio Shopee duplicado pro mesmo item
     * físico gerou um produto novo desconectado (sem foto, SKU parecido
     * mas diferente) em vez de virar variação do já existente. Guard
     * contra árvore de 2 níveis (variação de variação) — o alvo não pode
     * já ter pai nem já ter filho, e não pode ser o próprio produto.
     */
    public function attachVariation(Request $request, Product $product): RedirectResponse
    {
        $validated = $request->validate([
            'variation_product_id' => ['required', 'integer', Rule::exists('products', 'id')],
        ]);

        $variation = Product::query()->findOrFail($validated['variation_product_id']);

        if ($variation->is($product) || $product->parent_product_id) {
            return back()->with('error', 'Não é possível vincular esse produto como variação.');
        }

        if ($variation->parent_product_id || $variation->children()->exists()) {
            return back()->with('error', 'Esse produto já faz parte de outro grupo de variações.');
        }

        $variation->update(['parent_product_id' => $product->id]);

        return back()->with('success', "\"{$variation->name}\" vinculado como variação de \"{$product->name}\".");
    }

    /**
     * Desfaz o vínculo — a variação volta a ser um produto standalone
     * comum (nada nela muda além do parent_product_id, ela já tinha
     * SKU/estoque/fotos próprios o tempo todo).
     */
    public function detachVariation(Product $product): RedirectResponse
    {
        $product->update(['parent_product_id' => null]);

        return back()->with('success', "\"{$product->name}\" desvinculado — voltou a ser um produto independente.");
    }

    /**
     * Creates the product with a freshly generated SKU, retrying with a new
     * SKU if a race with another request causes a unique constraint hit.
     */
    private function createWithGeneratedSku(array $validated, ?string $categoryName): Product
    {
        $attempts = 0;

        do {
            $attempts++;
            $validated['sku'] = $this->skuGenerator->generate($this->skuPayload($validated, $categoryName));

            try {
                return Product::create($validated);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempts >= self::MAX_SKU_ATTEMPTS) {
                    throw $exception;
                }
            }
        } while (true);
    }

    private function skuPayload(array $validated, ?string $categoryName): array
    {
        return [
            'categoria' => $categoryName,
            'produto' => $validated['name'] ?? null,
            'marca' => $validated['brand'] ?? null,
            'modelo' => $validated['model'] ?? null,
            'cor' => $validated['color'] ?? null,
            'variacao' => $validated['variation'] ?? null,
        ];
    }

    /**
     * $includeStock=false pro fluxo de update() desde 2026-08-17 (ver
     * comentário completo em update()) — o estoque na edição passou a ser
     * um AJUSTE separado (stock_adjustment), não mais um valor absoluto
     * validado/aplicado aqui junto com o resto do formulário.
     */
    private function validated(Request $request, ?int $ignoreId = null, bool $includeStock = true): array
    {
        $rules = [
            'category_id' => ['nullable', 'exists:categories,id'],
            'name' => ['required', 'string', 'max:255'],
            // Nome da NF-e e da separação (18/11/2026): o name é título de
            // vitrine; vazio = usa o name. Ver Product::nomeParaPedido().
            'nome_interno' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'color' => ['nullable', 'string', 'max:100'],
            'variation' => ['nullable', 'string', 'max:100'],
            // Modelos ligados (2026-10-21): anúncios separados com o mesmo
            // grupo aparecem como opções de "Modelo" na página uns dos outros.
            'grupo_modelos' => ['nullable', 'string', 'max:100'],
            'rotulo_modelo' => ['nullable', 'string', 'max:100'],
            'price' => ['required', 'numeric', 'min:0'],
            'cost_price' => ['nullable', 'numeric', 'min:0'],
            // Onde o produto é comprado (28/11/2026): dado interno, fora da página pública.
            'fornecedor' => ['nullable', 'string', 'max:255'],
            'fornecedor_link' => ['nullable', 'string', 'max:1000'],
            // Prazo do fornecedor em dias úteis (28/11/2026): preenchido, a loja promete
            // "Chega entre DD/MM e DD/MM" por ele (PrazoDoFornecedor). Vazio = prazo normal.
            'prazo_fornecedor_min' => ['nullable', 'integer', 'min:1', 'max:180'],
            'prazo_fornecedor_max' => ['nullable', 'integer', 'min:1', 'max:180'],
            // Origem do envio (04/12/2026): estoque local ou dropshipping. Ausente = não muda.
            'origem_envio' => ['sometimes', 'required', Rule::in(Product::ORIGENS_ENVIO)],
            // "Desconto Site (%)" e "Desconto Checkout (%)" (Pix), pedido 2026-10-18.
            'discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // "Desconto Site" em valor fixo (R$), no lugar do % (pedido 2026-10-18).
            'discount_amount' => ['nullable', 'numeric', 'min:0'],
            'checkout_discount_percentage' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // "Desconto Checkout" em valor fixo (R$ por unidade), no lugar do %.
            'checkout_discount_amount' => ['nullable', 'numeric', 'min:0'],
            'is_active' => ['boolean'],
            'is_featured' => ['boolean'],
            'is_new_release' => ['boolean'],
            // SEO só do site (kazakora.com); marketplaces seguem usando name.
            'seo_title' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:320'],
            // Texto do botão de compra da página (2026-11-24); vazio = gerado pela IA.
            'cta_compra' => ['nullable', 'string', 'max:28'],
            'tags' => ['nullable', 'string', 'max:1000'],
        ];

        if ($includeStock) {
            $rules['stock'] = ['required', 'integer', 'min:0'];
        }

        $dados = $request->validate($rules);

        // Tags chegam como texto separado por vírgula e ficam como lista.
        if (array_key_exists('tags', $dados)) {
            $lista = collect(explode(',', (string) $dados['tags']))->map(fn ($t) => trim($t))->filter()->unique()->values()->all();
            $dados['tags'] = $lista ?: null;
        }
        foreach (['nome_interno', 'seo_title', 'seo_description', 'cta_compra', 'fornecedor', 'fornecedor_link'] as $campo) {
            if (array_key_exists($campo, $dados)) {
                $dados[$campo] = filled($dados[$campo]) ? trim($dados[$campo]) : null;
            }
        }

        // Prazo do fornecedor: um só preenchido vale para os dois; invertidos, troca.
        if (array_key_exists('prazo_fornecedor_min', $dados) || array_key_exists('prazo_fornecedor_max', $dados)) {
            $prazo = \App\Modules\Checkout\Support\PrazoDoFornecedor::normalizar($dados['prazo_fornecedor_min'] ?? null, $dados['prazo_fornecedor_max'] ?? null);
            $dados['prazo_fornecedor_min'] = $prazo['min'] ?? null;
            $dados['prazo_fornecedor_max'] = $prazo['max'] ?? null;
        }

        // Grupo de modelos normalizado ("Caixa Sanfonada" = "caixa-sanfonada"),
        // para um espaço ou maiúscula a mais não separar os anúncios.
        if (array_key_exists('grupo_modelos', $dados)) {
            $dados['grupo_modelos'] = filled($dados['grupo_modelos']) ? (Str::slug($dados['grupo_modelos']) ?: null) : null;
        }

        // Desconto Site é em % OU em R$: com o % preenchido, o valor sai.
        if (filled($dados['discount_percentage'] ?? null)) {
            $dados['discount_amount'] = null;
        }

        // Desconto Checkout é em % OU em R$: com o % preenchido, o valor sai.
        if (filled($dados['checkout_discount_percentage'] ?? null)) {
            $dados['checkout_discount_amount'] = null;
        }

        return $dados;
    }

    /**
     * Conteúdo do anúncio (benefícios + descrição em blocos, pedido
     * 2026-10-09): gera depois de responder, só se nome/descrição/fotos
     * mudaram. Se falhar aqui, o agendador tenta de novo em 15 minutos.
     */
    private function gerarConteudoAnuncioDepois(Product $product): void
    {
        $id = $product->id;

        dispatch(static function () use ($id) {
            $product = Product::query()->find($id);
            $servico = app(AnuncioConteudoService::class);

            if ($product && $servico->precisaGerar($product)) {
                $servico->gerar($product);
            }

            // Texto do botão de compra (2026-11-24): só quando ninguém escreveu um.
            if ($product) {
                $servico->preencherBotaoCompra($product);
            }
        })->afterResponse();
    }

    /** Botão "Gerar de novo" na edição do produto. */
    public function regenerateAdContent(Product $product): RedirectResponse
    {
        $conteudo = app(AnuncioConteudoService::class)->gerar($product, forcar: true);

        return back()->with('success', match (true) {
            $conteudo->porIa() => 'Conteúdo do anúncio gerado com IA.',
            AnuncioClaudePedido::emAberto($product->id, AnuncioClaudePedido::TIPO_CONTEUDO) !== null => 'O Gemini não respondeu: o Claude está escrevendo o conteúdo e ele entra aqui em alguns minutos. Por enquanto ficou o da regra automática.',
            default => 'A IA não respondeu agora; o conteúdo foi montado pela regra automática a partir da descrição.',
        });
    }

    /**
     * Botão "Gerar descrição com IA pelas fotos" (2026-10-14): devolve a
     * descrição e o conteúdo para revisar; nada é gravado no produto.
     */
    public function descricaoPelasFotos(Product $product): JsonResponse
    {
        try {
            $dados = app(AnuncioConteudoService::class)->descricaoPelasFotos($product);

            // Gemini sem resposta: foi para o Claude, o admin consulta até ficar pronto.
            return isset($dados['claude'])
                ? response()->json(['claude' => $dados['claude'], 'message' => 'O Gemini não respondeu. O Claude está escrevendo a descrição; leva alguns minutos.'], 202)
                : response()->json($dados);
        } catch (GeminiUnavailableException) {
            return response()->json(['message' => 'A IA está sem cota ou ocupada agora. Tente de novo em 1 minuto.'], 503);
        } catch (\Throwable $exception) {
            report($exception);

            return response()->json(['message' => Str::limit($exception->getMessage(), 300)], 422);
        }
    }

    /** Consulta do pedido do botão acima que foi para o Claude (2026-10-25). */
    public function descricaoPelasFotosClaude(Product $product, int $pedido): JsonResponse
    {
        return response()->json(app(AnuncioConteudoService::class)->statusDescricaoClaude($product, $pedido));
    }

    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name);
        $slug = $base;
        $suffix = 1;

        while (
            Product::query()
                ->where('slug', $slug)
                ->when($ignoreId, fn ($query) => $query->whereKeyNot($ignoreId))
                ->exists()
        ) {
            $slug = "{$base}-".++$suffix;
        }

        return $slug;
    }
}
