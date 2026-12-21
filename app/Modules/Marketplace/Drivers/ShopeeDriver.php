<?php

namespace App\Modules\Marketplace\Drivers;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Marketplace\Models\ChannelInvoiceSubmission;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Modules\Marketplace\Support\ProdutoDoAnuncio;
use App\Services\Shopee\Exceptions\ShopeeException;
use App\Services\Shopee\ShopeeClient;
use Carbon\CarbonInterface;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Shopee — API docs: https://open.shopee.com (Open Platform, partner approval required).
 *
 * OAuth2 authorization + HMAC-signed requests. Product publishing goes
 * through v2.product.add_item, images are uploaded first via
 * v2.media_space.upload_image and referenced by image id, stock through
 * v2.product.update_stock.
 */
class ShopeeDriver extends AbstractMarketplaceDriver
{
    public function __construct(private readonly ShopeeClient $client) {}

    public function channel(): string
    {
        return MarketplaceAccount::CHANNEL_SHOPEE;
    }

    /**
     * Lista todos os itens ativos (NORMAL) já publicados na loja Shopee,
     * direto pela API — usado por ShopeeProductImportService pra vincular
     * anúncios já existentes na Shopee (feitos fora do Kazakora) a produtos
     * locais, sem precisar cadastrar tudo nem republicar nada. Confirmado
     * contra a conta real 2026-08-06 (get_item_list + get_item_base_info,
     * paginado — a loja tinha 33 itens, has_next_page=true na primeira
     * página de 20).
     *
     * @return array<int, array{external_id: string, name: string, price: ?float, link: string}>
     */
    public function fetchOwnItems(): array
    {
        $shopId = $this->ensureConfigured()->seller_id;

        $itemIds = [];
        $offset = 0;
        $pageSize = 50;

        do {
            $page = $this->client->get('/api/v2/product/get_item_list', [
                'offset' => $offset,
                'page_size' => $pageSize,
                'item_status' => 'NORMAL',
            ]);

            $items = $page['response']['item'] ?? [];

            foreach ($items as $item) {
                if (isset($item['item_id'])) {
                    $itemIds[] = (int) $item['item_id'];
                }
            }

            $hasNext = (bool) ($page['response']['has_next_page'] ?? false);
            $offset += $pageSize;
        } while ($hasNext);

        $result = [];

        // get_item_base_info aceita no máximo 50 ids por chamada.
        foreach (array_chunk($itemIds, 50) as $chunk) {
            $base = $this->client->get('/api/v2/product/get_item_base_info', [
                'item_id_list' => implode(',', $chunk),
            ]);

            foreach ($base['response']['item_list'] ?? [] as $item) {
                $result[] = [
                    'external_id' => (string) $item['item_id'],
                    'name' => (string) ($item['item_name'] ?? ''),
                    'price' => isset($item['price_info'][0]['current_price'])
                        ? (float) $item['price_info'][0]['current_price']
                        : null,
                    'link' => "https://shopee.com.br/product/{$shopId}/{$item['item_id']}",
                ];
            }
        }

        return $result;
    }

    /**
     * SKU real cadastrado na Shopee (`item_sku`, campo padrão do
     * get_item_base_info, não precisa de response_optional_fields) pra um
     * lote de item_id — usado por ShopeeImportMissingProducts pra detectar
     * quando 2 anúncios diferentes são o MESMO produto físico (achado real
     * 2026-08-16: a loja tem 6 pares de anúncio com SKU idêntico, um deles
     * já vinculado a um produto local em cada par) e não criar um segundo
     * produto local pro que já existe. Devolve só os ids que realmente têm
     * SKU preenchido — Shopee permite item sem SKU (vem `""`), esses ficam
     * de fora do mapa em vez de virar uma chave com valor vazio.
     *
     * @param  array<int, string>  $externalIds
     * @return array<string, string> external_id => sku
     */
    public function fetchItemSkus(array $externalIds): array
    {
        $this->ensureConfigured();

        $skus = [];

        foreach (array_chunk($externalIds, 50) as $chunk) {
            $base = $this->client->get('/api/v2/product/get_item_base_info', [
                'item_id_list' => implode(',', $chunk),
            ]);

            foreach ($base['response']['item_list'] ?? [] as $item) {
                $sku = trim((string) ($item['item_sku'] ?? ''));

                if ($sku !== '' && isset($item['item_id'])) {
                    $skus[(string) $item['item_id']] = $sku;
                }
            }
        }

        return $skus;
    }

    /**
     * Mesma chamada base de fetchOwnItems(), só que pra 1 item_id — usado
     * quando um pedido chega com um item ainda não vinculado a nenhum
     * produto local (anúncio feito direto na Shopee, nunca trazido pro
     * Kazakora) e precisa dos dados reais pra importar na hora, sem
     * esperar o próximo `php artisan shopee:import-products` manual. Não
     * lança exceção — item sumido/erro de rede vira null, quem chama
     * decide o que fazer (OrderImportService deixa o pedido sem produto
     * vinculado igual já fazia antes, só não trava o import).
     *
     * Pede o máximo de campo útil que dá numa chamada só (achado real
     * 2026-08-08, pedido #188: a versão anterior só pedia o básico
     * nome/preço, achando por cautela que o resto — principalmente
     * `tax_info` — "a Shopee não manda isso". Errado: ela manda sim quando
     * o vendedor já preencheu no Seller Center, só não vem por padrão sem
     * pedir explicitamente). `weight`/`dimension` e imagens ficam de fora
     * de propósito, não por falta de pedir: `weight` volta sem unidade
     * confirmada (kg vs g ambíguo pro schema documentado) e um valor
     * errado ali estraga cotação de frete real silenciosamente — pior que
     * deixar em branco (o formulário de Logística já lista esses 4 campos
     * como obrigatórios, então a lacuna fica visível); imagens exigem
     * baixar+re-hospedar arquivo de verdade, fora do escopo de "puxar
     * dados do item", tratar como feature própria se for pedida depois.
     *
     * @return ?array{external_id: string, name: string, price: ?float, description: ?string, stock: ?int, tax_info: ?array<string, mixed>, sku: ?string}
     */
    public function fetchItemDetail(string $externalId, ?string $externalModelId = null): ?array
    {
        $this->ensureConfigured();

        try {
            $base = $this->client->get('/api/v2/product/get_item_base_info', [
                'item_id_list' => $externalId,
                'need_tax_info' => 'true',
                'response_optional_fields' => 'tax_info,description,stock_info_v2,price_info,item_sku',
            ]);
        } catch (ShopeeException $exception) {
            Log::channel('shopee')->warning('shopee.item_detail.lookup_failed', [
                'external_id' => $externalId,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }

        $item = $base['response']['item_list'][0] ?? null;

        if (! $item) {
            return null;
        }

        $model = null;

        // Anúncios Shopee com variação real mandam `model_id` no pedido.
        // O SKU correto da cor fica em get_model_list.model[].model_sku,
        // não em get_item_base_info.item_sku. Sem ler o model, um segundo
        // anúncio multivariação do mesmo power bank cai no SKU genérico do
        // anúncio e pode auto-importar produto duplicado ou puxar imagem da
        // cor errada. Mantém o fallback antigo para anúncios sem variação.
        if ($externalModelId !== null) {
            try {
                $models = $this->client->get('/api/v2/product/get_model_list', [
                    'item_id' => $externalId,
                ]);

                $model = collect($models['response']['model'] ?? [])
                    ->first(fn (array $candidate) => (string) ($candidate['model_id'] ?? '') === (string) $externalModelId);
            } catch (ShopeeException $exception) {
                Log::channel('shopee')->warning('shopee.model_detail.lookup_failed', [
                    'external_id' => $externalId,
                    'external_model_id' => $externalModelId,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $price = $model['price_info'][0]['current_price']
            ?? $item['price_info'][0]['current_price']
            ?? null;
        $stock = $model['stock_info_v2']['summary_info']['total_available_stock']
            ?? $item['stock_info_v2']['summary_info']['total_available_stock']
            ?? null;
        $sku = trim((string) ($model['model_sku'] ?? '')) ?: trim((string) ($item['item_sku'] ?? ''));

        return [
            'external_id' => (string) $item['item_id'],
            'name' => (string) ($item['item_name'] ?? ''),
            'price' => $price !== null ? (float) $price : null,
            'description' => $item['description'] ?? null,
            'stock' => $stock !== null ? (int) $stock : null,
            'tax_info' => $item['tax_info'] ?? null,
            // SKU real cadastrado na Shopee. Em anúncio com variação, usa o
            // model_sku da cor comprada; em anúncio simples, usa item_sku.
            'sku' => $sku !== '' ? $sku : null,
        ];
    }

    /**
     * Cria um produto local do zero a partir de 1 item da Shopee — chamado
     * por OrderImportService quando um pedido chega pra um anúncio que
     * nunca foi trazido pro catálogo (feito direto na Shopee, fora do
     * Kazakora; ShopeeProductImportService::import() só vincula anúncios a
     * produtos locais JÁ existentes por similaridade de nome, não cria
     * nenhum). Entra sempre como rascunho (is_active=false — preço/categoria
     * ainda precisam de revisão manual). Os dados fiscais (NCM/CFOP/CSOSN
     * etc.) vêm do `tax_info` da Shopee quando o vendedor já preencheu isso
     * lá (ver fetchItemDetail()) — é dado real que o próprio usuário já
     * cadastrou pra emitir nota, não uma invenção; só fica sem dados
     * fiscais mesmo (e soma o aviso pra revisão manual, ver
     * ProductAutoImportedNotification) se a Shopee não tiver NCM preenchido
     * pra esse anúncio.
     *
     * Retorna null (sem lançar) se a Shopee não devolver o item — quem
     * chama já sabia lidar com "sem produto vinculado" antes disso existir,
     * um retorno null só mantém esse mesmo comportamento em vez de travar
     * o pedido inteiro.
     *
     * BUG REAL 2026-08-21: criava produto NOVO (SKU sintético
     * "SHOPEE-{id}") mesmo quando o produto certo já existia no catálogo
     * local com o SKU de verdade (`item_sku`) cadastrado — nunca checava
     * isso antes de criar. Gerava produto duplicado com estoque
     * desconectado do produto real (a baixa de estoque de uma venda caía
     * no duplicado, nunca no produto de verdade). Casa pelo SKU real da
     * Shopee primeiro — só cai pro SKU sintético (cria produto novo mesmo)
     * quando a Shopee não tem SKU cadastrado pra esse anúncio ou quando não
     * existe produto local com esse SKU ainda.
     */
    public function autoImportProduct(string $externalId, int $quantitySold = 0, ?string $externalModelId = null): ?Product
    {
        $item = $this->fetchItemDetail($externalId, $externalModelId);

        if (! $item || $item['name'] === '' || $item['price'] === null) {
            return null;
        }

        if ($item['sku'] && $existing = Product::where('sku', $item['sku'])->first()) {
            // Mesmo bug real 2026-08-22 achado/corrigido em
            // MercadoLivreDriver::autoImportProduct() — ver o comentário
            // completo lá. product_channel_listings só permite 1 linha por
            // (product_id, channel); um segundo anúncio duplicado do mesmo
            // SKU na Shopee faria o firstOrCreate() abaixo tentar inserir
            // uma segunda linha e estourar a constraint única, derrubando
            // o pedido inteiro.
            //
            // Achado real 2026-09-15: a Shopee pode devolver a venda do mesmo
            // item sem model_id (0/vazio), mesmo com o anúncio já vinculado no
            // KazaKora por external_model_id. Como a tabela tem unique por
            // (product_id, channel), tentar criar outro vínculo para o mesmo
            // produto/canal derruba a importação do pedido antes da NF-e.
            // Se já existe qualquer vínculo desse produto com a Shopee,
            // reaproveita o produto e não tenta criar outro registro.
            $existingListing = ProductChannelListing::query()
                ->where('product_id', $existing->id)
                ->where('channel', MarketplaceAccount::CHANNEL_SHOPEE)
                ->first();

            if ($existingListing) {
                if ((string) $existingListing->external_id !== $externalId || (string) ($existingListing->external_model_id ?? '') !== (string) ($externalModelId ?? '')) {
                    Log::channel('shopee')->warning('shopee.order_import.reusing_existing_product_listing', [
                        'product_id' => $existing->id,
                        'sku' => $item['sku'],
                        'existing_external_id' => $existingListing->external_id,
                        'existing_external_model_id' => $existingListing->external_model_id,
                        'new_external_id' => $externalId,
                        'new_external_model_id' => $externalModelId,
                    ]);
                }
            } else {
                ProductChannelListing::query()->firstOrCreate(
                    ['channel' => MarketplaceAccount::CHANNEL_SHOPEE, 'external_id' => $externalId, 'external_model_id' => $externalModelId],
                    ['product_id' => $existing->id, 'is_enabled' => true, 'status' => ProductChannelListing::STATUS_PUBLISHED, 'last_synced_at' => now()],
                );
            }

            return $existing;
        }

        $sku = 'SHOPEE-'.$externalId;

        // Mesmo bug do ML (pedido #6111, 2026-12-19): anúncio que já tem
        // produto vivo não ganha outra cópia. Ver ProdutoDoAnuncio.
        $reaproveitado = ProdutoDoAnuncio::existente(MarketplaceAccount::CHANNEL_SHOPEE, $externalId, $externalModelId)
            ?? ProdutoDoAnuncio::porSkuSintetico($sku, $externalModelId);

        if ($reaproveitado) {
            Log::channel('shopee')->info('shopee.order_import.produto_reaproveitado', [
                'product_id' => $reaproveitado->id,
                'external_id' => $externalId,
                'external_model_id' => $externalModelId,
            ]);

            return $reaproveitado;
        }

        $slugBase = Str::slug($item['name']);

        // $item['stock'] é o disponível ATUAL na Shopee (já líquido desta
        // própria venda, que acabou de acontecer lá) — soma $quantitySold
        // de volta antes de gravar, porque OrderImportService ainda vai
        // debitar essa mesma quantidade logo em seguida (fluxo normal, sem
        // caso especial); sem isso a venda seria contada 2x. Sem estoque
        // pra puxar (Shopee não devolveu), fica 0 e a baixa seguinte deixa
        // negativo/clampado, disparando OversellDetectedNotification
        // sozinho — mesma rede de segurança de sempre.
        $initialStock = $item['stock'] !== null ? max(0, $item['stock'] + $quantitySold) : 0;

        // BUG REAL 2026-08-17 (pedido 260817JCXFKP1R, Fernando Prado, nunca
        // importado): a causa de verdade não era só a corrida do webhook
        // duplicado (isso também existia, ver ProcessShopeeWebhook) — é que
        // o Product #46 pra esse exato item Shopee (SKU SHOPEE-58265922084)
        // já tinha sido auto-importado antes e foi EXCLUÍDO (soft delete,
        // Product usa SoftDeletes) em 2026-08-16. A linha soft-deletada
        // continua ocupando sku/slug na constraint única do MySQL —
        // invisível pra `Product::where(...)->exists()` (o scope do
        // SoftDeletes filtra trashed por padrão), mas bem real pro
        // `Product::create()`, que sempre falhava. O `while(exists())` de
        // antes pro slug tinha o mesmo ponto cego, e ainda era um
        // `exists()`-então-`create()` TOCTOU (a Shopee reentregou o mesmo
        // webhook 2x em 11s, ambas as execuções passaram no `exists()`
        // antes de qualquer uma comitar). Fix: nunca mais um pré-check —
        // reage à constraint de verdade (sku OU slug) e regenera os dois
        // juntos com um sufixo aleatório, quantas vezes for preciso. Nunca
        // reaproveita/restaura o Product antigo (às vezes uma exclusão foi
        // deliberada) — sempre um SKU e slug novos e válidos.
        $product = null;

        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $suffix = $attempt === 1 ? '' : '-'.Str::random(4);

            try {
                $product = Product::create([
                    'sku' => $sku.$suffix,
                    'name' => $item['name'],
                    'slug' => $slugBase.$suffix,
                    'description' => $item['description'] ?: null,
                    // Preço da loja = preço do canal (pedido 2026-10-18: sem o +5% do Pix).
                    'price' => (float) $item['price'],
                    'stock' => $initialStock,
                    'is_active' => false,
                ]);

                break;
            } catch (QueryException $exception) {
                // MySQL (produção) cita o nome do índice
                // (products_sku_unique); SQLite (testes) cita a coluna
                // ("UNIQUE constraint failed: products.slug") — sem o 2º
                // formato a colisão nunca era reconhecida fora do MySQL.
                $isUniqueCollision = str_contains($exception->getMessage(), 'products_sku_unique')
                    || str_contains($exception->getMessage(), 'products_slug_unique')
                    || str_contains($exception->getMessage(), 'products.sku')
                    || str_contains($exception->getMessage(), 'products.slug');

                if ($attempt === 5 || ! $isUniqueCollision) {
                    throw $exception;
                }
            }
        }

        ProductChannelListing::query()->create([
            'product_id' => $product->id,
            'channel' => MarketplaceAccount::CHANNEL_SHOPEE,
            'is_enabled' => true,
            'status' => ProductChannelListing::STATUS_PUBLISHED,
            'external_id' => $externalId,
            'external_model_id' => $externalModelId,
            'last_synced_at' => now(),
        ]);

        // MELHOR-ESFORÇO, e essa é a lição cara de 2026-09-10: dado fiscal
        // do produto NUNCA pode derrubar a importação da venda.
        //
        // A venda 260910M2M4KAK5 se perdeu porque uma exception aqui dentro
        // (método inexistente) subiu pela transação de
        // OrderImportService::createOrder() e matou o pedido INTEIRO —
        // Order, OrderItem, Product, tudo desfeito, nas 3 tentativas do
        // webhook. Resultado: venda sem nota, sem etiqueta, invisível no
        // sistema, descoberta só no painel da Shopee. O mesmo formato de
        // estrago já tinha acontecido em 2026-08-08 (ver o comentário sobre
        // tipo_operacao dentro de importFiscalData) — duas vezes é padrão,
        // não azar.
        //
        // Produto sem dado fiscal é um problema pequeno e VISÍVEL: a nota
        // fica pendente por falta de NCM e aparece na tela fiscal. Venda
        // que nunca entrou é um problema grande e INVISÍVEL. Entre os dois,
        // fica sempre com o visível.
        try {
            $this->importFiscalData($product, $item['tax_info'] ?? null);
        } catch (Throwable $exception) {
            Log::channel('shopee')->error('shopee.fiscal_data.import_failed', [
                'product_id' => $product->id,
                'external_id' => $externalId,
                'message' => $exception->getMessage(),
            ]);
        }

        // Shopee sem dado fiscal no anúncio: usa o do irmão do mesmo anúncio.
        ProdutoDoAnuncio::herdarDadosFiscais($product, $externalId, $sku);

        return $product;
    }

    /**
     * Pedido explícito 2026-08-21: reaproveitado por
     * ShopeeSyncFiscalData (`shopee:sync-fiscal-data`) pra fazer o mesmo
     * preenchimento em produtos JÁ existentes (não só recém-auto-importados
     * por autoImportProduct() acima) — mesma regra, mesmo comportamento
     * testado, só exposto como público e devolvendo se deu certo (tem NCM
     * na Shopee) pra quem chama poder reportar quais produtos ficaram sem
     * dado fiscal por falta dele lá na origem.
     *
     * @param  ?array<string, mixed>  $taxInfo
     */
    public function importFiscalData(Product $product, ?array $taxInfo): bool
    {
        $ncm = trim((string) ($taxInfo['ncm'] ?? ''));

        // Sem NCM não tem nota fiscal — os outros campos sozinhos não
        // servem pra nada (mesma checagem que NFeXmlBuilderService faria).
        if ($ncm === '') {
            return false;
        }

        // Empresa enquadrada como MEI: os campos fiscais recorrentes
        // ficam padronizados no KazaKora, mesmo quando a Shopee manda CFOP,
        // CSOSN ou unidade diferentes. NCM/CEST continuam vindo da origem
        // porque são específicos do produto.
        $defaultFiscalAttributes = ProductFiscalData::defaultMeiAttributes();

        ProductFiscalData::query()->updateOrCreate(['product_id' => $product->id], [
            'ncm' => $ncm,
            ...$defaultFiscalAttributes,
            'cest' => trim((string) ($taxInfo['cest'] ?? '')) ?: null,
            // BUG REAL 2026-08-08 (venda travada, pedido nunca nem chegou a
            // ser criado): product_fiscal_data.tipo_operacao é NOT NULL
            // (default 1 na migration) — mandar null explícito aqui vence o
            // default da coluna, e o INSERT inteiro falhava com "Column
            // 'tipo_operacao' cannot be null" sempre que a Shopee não
            // mandava operation_type. Como isso roda DENTRO da mesma
            // transação de OrderImportService::createOrder() (autoImport
            // de produto acontece no meio do processamento do pedido), o
            // erro derrubava o pedido INTEIRO — nada era criado (Order,
            // OrderItem, Product, tudo), e o retry do webhook sempre caía
            // no branch de "corrida de duplicidade" (firstOrFail não achava
            // nada, porque o pedido nunca existiu de verdade), mascarando
            // o erro real como ModelNotFoundException. 1 é o mesmo default
            // que a coluna já usa — nunca manda null.
            'tipo_operacao' => is_numeric($taxInfo['operation_type'] ?? null) ? (int) $taxInfo['operation_type'] : 1,
            'recopi_numero' => trim((string) ($taxInfo['recopi_num'] ?? '')) ?: null,
            'ex_tipi' => trim((string) ($taxInfo['ex_tipi'] ?? '')) ?: null,
            'fci_numero' => trim((string) ($taxInfo['fci_num'] ?? '')) ?: null,
            'informacoes_adicionais' => trim((string) ($taxInfo['additional_info'] ?? '')) ?: null,
        ]);

        return true;
    }

    /**
     * Fotos e vídeo cadastrados no anúncio da Shopee — pedido explícito
     * 2026-08-16: importar pro catálogo local os produtos que ainda não
     * têm nenhuma foto/vídeo próprio (ver App\Console\Commands\
     * ImportShopeeProductMedia). Mesma chamada base de fetchItemDetail(),
     * pedindo os campos opcionais `image`/`video_info` em vez de
     * `tax_info,description,stock_info_v2` — a Shopee só devolve o que for
     * pedido explicitamente em response_optional_fields.
     *
     * video_info vem como lista (Shopee permite mais de um vídeo por
     * anúncio em algumas contas) — usa só o primeiro, já que Product só
     * tem 1 vídeo (video_path). Não lança exceção: item sem mídia, ou
     * chamada com erro, vira listas vazias — quem chama decide se isso é
     * "nada a importar" ou tenta de novo depois.
     *
     * @return array{images: array<int, string>, video: ?array{url: string, duration: ?int}}
     */
    /**
     * Só a fatia de imagens do fetchItemMedia() abaixo, pro contrato comum
     * que ProductMediaBackfillService usa em todos os canais.
     *
     * @return array<int, string>
     */
    public function fetchItemImages(string $externalId, ?string $externalModelId = null): array
    {
        return array_values($this->fetchItemMedia($externalId)['images'] ?? []);
    }

    public function fetchItemMedia(string $externalId): array
    {
        $this->ensureConfigured();

        try {
            $base = $this->client->get('/api/v2/product/get_item_base_info', [
                'item_id_list' => $externalId,
                'response_optional_fields' => 'image,video_info',
            ]);
        } catch (ShopeeException $exception) {
            Log::channel('shopee')->warning('shopee.item_media.lookup_failed', [
                'external_id' => $externalId,
                'message' => $exception->getMessage(),
            ]);

            return ['images' => [], 'video' => null];
        }

        $item = $base['response']['item_list'][0] ?? null;

        if (! $item) {
            return ['images' => [], 'video' => null];
        }

        $images = array_values(array_filter((array) ($item['image']['image_url_list'] ?? [])));

        $video = null;
        $videoInfo = $item['video_info'][0] ?? null;

        if ($videoInfo && ! empty($videoInfo['video_url'])) {
            $video = [
                'url' => (string) $videoInfo['video_url'],
                'duration' => isset($videoInfo['duration']) ? (int) $videoInfo['duration'] : null,
            ];
        }

        return ['images' => $images, 'video' => $video];
    }

    /**
     * Conteúdo do anúncio pra completar um produto criado a partir de uma
     * venda (ver ProductCompletionService): descrição, marca, cor da
     * variação vendida e o vídeo. Nunca lança: sem dado, [].
     *
     * @return array{description?: string, brand?: string, color?: string, video?: array{url: string, duration: ?int}}
     */
    public function fetchItemContent(string $externalId, ?string $externalModelId = null): array
    {
        if (! $this->isConfigured()) {
            return [];
        }

        try {
            $item = $this->client->get('/api/v2/product/get_item_base_info', [
                'item_id_list' => $externalId,
                'response_optional_fields' => 'description,video_info',
            ])['response']['item_list'][0] ?? null;
        } catch (ShopeeException $exception) {
            Log::channel('shopee')->warning('shopee.item_content.lookup_failed', ['external_id' => $externalId, 'message' => $exception->getMessage()]);

            return [];
        }

        if (! $item) {
            return [];
        }

        $brand = trim((string) ($item['brand']['original_brand_name'] ?? ''));
        $videoInfo = $item['video_info'][0] ?? null;

        return array_filter([
            'description' => trim((string) ($item['description'] ?? '')),
            // "NoBrand" é o que a Shopee grava quando o vendedor não escolhe marca.
            'brand' => strcasecmp($brand, 'NoBrand') === 0 ? '' : $brand,
            'color' => $externalModelId !== null ? $this->modelOptionName($externalId, $externalModelId) : null,
            'video' => ! empty($videoInfo['video_url'])
                ? ['url' => (string) $videoInfo['video_url'], 'duration' => isset($videoInfo['duration']) ? (int) $videoInfo['duration'] : null]
                : null,
        ], fn ($valor) => $valor !== null && $valor !== '');
    }

    /** Nome da opção da variação ("Rosa", "8 polegadas") a partir do tier_index do model. */
    private function modelOptionName(string $externalId, string $externalModelId): ?string
    {
        try {
            $response = $this->client->get('/api/v2/product/get_model_list', ['item_id' => $externalId])['response'] ?? [];
        } catch (ShopeeException) {
            return null;
        }

        $model = collect($response['model'] ?? [])->first(fn ($candidate) => (string) ($candidate['model_id'] ?? '') === $externalModelId);
        $tier = $model['tier_index'][0] ?? null;
        $option = $tier !== null ? ($response['tier_variation'][0]['option_list'][$tier]['option'] ?? null) : null;

        return $option !== null && trim((string) $option) !== '' ? trim((string) $option) : null;
    }

    public function publishProduct(Product $product, ProductChannelListing $listing): string
    {
        $this->ensureConfigured();
        $product->loadMissing(['images', 'fiscalData']);

        if ($listing->external_id) {
            $this->updateStock($product, $listing);

            return (string) $listing->external_id;
        }

        $existingId = $this->findExistingItemIdBySku($product->sku);

        if ($existingId !== null) {
            $listing->update([
                'status' => ProductChannelListing::STATUS_PUBLISHED,
                'external_id' => $existingId,
                'last_error' => null,
                'last_synced_at' => now(),
                'attributes' => array_merge($listing->attributes ?? [], [
                    'source' => 'shopee_existing_sku_link',
                ]),
            ]);

            return $existingId;
        }

        $payload = $this->buildAddItemPayload($product, $listing);
        $response = $this->client->post('/api/v2/product/add_item', $payload);
        $externalId = (string) ($response['response']['item_id'] ?? '');

        if ($externalId === '') {
            throw new RuntimeException('Shopee add_item não retornou item_id.');
        }

        $listing->update([
            'attributes' => array_merge($listing->attributes ?? [], [
                'source' => 'shopee_add_item',
                'payload_summary' => $this->payloadSummary($payload),
            ]),
        ]);

        return $externalId;
    }

    public function updateStock(Product $product, ProductChannelListing $listing): void
    {
        $this->ensureConfigured();

        if (! $listing->external_id) {
            throw new RuntimeException('Anúncio Shopee sem external_id para atualizar estoque.');
        }

        $stock = max(0, (int) $product->stock);

        $this->client->post('/api/v2/product/update_stock', [
            'item_id' => (int) $listing->external_id,
            'stock_list' => [
                [
                    'seller_stock' => [
                        ['stock' => $stock],
                    ],
                ],
            ],
        ]);
    }

    public function unpublishProduct(ProductChannelListing $listing): void
    {
        $this->ensureConfigured();

        if (! $listing->external_id) {
            throw new RuntimeException('Anúncio Shopee sem external_id para remover.');
        }

        $this->client->post('/api/v2/product/unlist_item', [
            'item_list' => [
                [
                    'item_id' => (int) $listing->external_id,
                    'unlist' => true,
                ],
            ],
        ]);
    }

    /**
     * Peso e medidas do PACOTE declarados no anúncio da Shopee — usados
     * quando o produto não tem esses dados aqui e a pré-postagem dos
     * Correios precisa deles (ver PackageDataResolver). `weight` e
     * `dimension` vêm por padrão no get_item_base_info (não são campo
     * opcional).
     *
     * Unidade: a doc da v2 diz kg pro `weight` — mas o docblock de
     * fetchItemDetail() registra a dúvida kg x g. Valor acima de 30 (o teto
     * de peso dos Correios em kg) só faz sentido em gramas, então é
     * convertido; abaixo disso, kg. Nunca lança: sem dado, null.
     *
     * @return ?array{peso_bruto: ?float, altura_cm: ?float, largura_cm: ?float, profundidade_cm: ?float}
     */
    public function fetchPackageData(string $externalId): ?array
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            $item = $this->client->get('/api/v2/product/get_item_base_info', ['item_id_list' => $externalId])['response']['item_list'][0] ?? null;
        } catch (ShopeeException $exception) {
            Log::channel('shopee')->warning('shopee.package_data.lookup_failed', ['external_id' => $externalId, 'message' => $exception->getMessage()]);

            return null;
        }

        if (! $item) {
            return null;
        }

        $peso = (float) ($item['weight'] ?? 0);
        $dimension = $item['dimension'] ?? [];

        return [
            'peso_bruto' => $peso > 0 ? ($peso > 30 ? $peso / 1000 : $peso) : null,
            'altura_cm' => (float) ($dimension['package_height'] ?? 0) ?: null,
            'largura_cm' => (float) ($dimension['package_width'] ?? 0) ?: null,
            'profundidade_cm' => (float) ($dimension['package_length'] ?? 0) ?: null,
        ];
    }

    /** Anúncio da Shopee com este SKU — varre os anúncios ativos (caro: só como último recurso). */
    public function findItemIdBySku(string $sku): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        try {
            return $this->findExistingItemIdBySku($sku);
        } catch (ShopeeException $exception) {
            Log::channel('shopee')->warning('shopee.item_by_sku.lookup_failed', ['sku' => $sku, 'message' => $exception->getMessage()]);

            return null;
        }
    }

    private function findExistingItemIdBySku(?string $sku): ?string
    {
        $sku = trim((string) $sku);

        if ($sku === '') {
            return null;
        }

        $items = $this->fetchOwnItems();
        $skuMap = $this->fetchItemSkus(array_column($items, 'external_id'));
        $externalId = array_search($sku, $skuMap, true);

        return $externalId === false ? null : (string) $externalId;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildAddItemPayload(Product $product, ProductChannelListing $listing): array
    {
        $categoryId = $this->resolvePublishCategoryId($listing);
        $imageIds = $this->resolveShopeeImageIds($product, $listing);
        $dimension = $this->resolvePackageDimension($product);
        $weight = $this->resolvePackageWeight($product);
        $logisticInfo = $this->resolveLogisticInfo($dimension, $weight);
        $attributeList = $this->resolveAttributeList($categoryId, $listing);
        $price = round($listing->precoDeVenda($product), 2);

        if ($price <= 0) {
            throw new RuntimeException('Produto sem preço final válido para publicar na Shopee.');
        }

        return [
            'category_id' => $categoryId,
            'item_name' => mb_substr($product->name, 0, 120),
            'description' => (string) $product->description,
            'item_sku' => (string) $product->sku,
            'brand' => ['brand_id' => 0, 'original_brand_name' => 'NoBrand'],
            'condition' => 'NEW',
            'image' => ['image_id_list' => $imageIds],
            'original_price' => $price,
            'seller_stock' => [['stock' => max(0, (int) $product->stock)]],
            'weight' => $weight,
            'dimension' => $dimension,
            'logistic_info' => $logisticInfo,
            'attribute_list' => $attributeList,
        ];
    }

    private function resolvePublishCategoryId(ProductChannelListing $listing): int
    {
        $categoryId = (int) (($listing->attributes ?? [])['category_id'] ?? 0);

        if ($categoryId <= 0) {
            throw new RuntimeException('Informe o category_id da Shopee no JSON de atributos antes de publicar.');
        }

        return $categoryId;
    }

    /**
     * @return array<int, string>
     */
    private function resolveShopeeImageIds(Product $product, ProductChannelListing $listing): array
    {
        $attributes = $listing->attributes ?? [];
        $imageIds = array_values(array_filter((array) ($attributes['uploaded_image_ids'] ?? [])));

        if ($imageIds) {
            return array_slice(array_map('strval', $imageIds), 0, 9);
        }

        $product->loadMissing('images');
        $images = $product->images->sortBy([['is_primary', 'desc'], ['position', 'asc']])->take(9);

        foreach ($images as $image) {
            $download = Http::timeout(60)->get($image->url);

            if (! $download->successful()) {
                throw new RuntimeException('Falha ao baixar imagem do produto para upload Shopee.');
            }

            $filename = basename(parse_url($image->url, PHP_URL_PATH) ?: ('product-'.$product->id.'.jpg'));
            $uploaded = $this->client->postMultipart('/api/v2/media_space/upload_image', [], [
                'contents' => $download->body(),
                'filename' => $filename,
            ], 'image');
            $imageId = $uploaded['response']['image_info']['image_id'] ?? null;

            if (! $imageId) {
                throw new RuntimeException('Upload de imagem Shopee não retornou image_id.');
            }

            $imageIds[] = (string) $imageId;
        }

        if (! $imageIds) {
            throw new RuntimeException('Produto sem imagem para publicar na Shopee.');
        }

        $listing->update([
            'attributes' => array_merge($attributes, ['uploaded_image_ids' => $imageIds]),
        ]);

        return $imageIds;
    }

    /**
     * @return array{package_length: float, package_width: float, package_height: float}
     */
    private function resolvePackageDimension(Product $product): array
    {
        $fiscal = $product->fiscalData;
        $values = array_filter([
            (float) ($fiscal?->altura_cm ?? 0),
            (float) ($fiscal?->largura_cm ?? 0),
            (float) ($fiscal?->profundidade_cm ?? 0),
        ], fn (float $value) => $value > 0);

        if (count($values) !== 3) {
            throw new RuntimeException('Dimensões de pacote ausentes no cadastro fiscal do produto.');
        }

        rsort($values, SORT_NUMERIC);

        return [
            'package_length' => (int) ceil($values[0]),
            'package_width' => (int) ceil($values[1]),
            'package_height' => (int) ceil($values[2]),
        ];
    }

    private function resolvePackageWeight(Product $product): float
    {
        $weight = (float) ($product->fiscalData?->peso_bruto ?? 0);

        if ($weight <= 0) {
            throw new RuntimeException('Peso bruto ausente no cadastro fiscal do produto.');
        }

        return $weight;
    }

    /**
     * @param  array{package_length: float, package_width: float, package_height: float}  $dimension
     * @return array<int, array{logistic_id: int, enabled: bool}>
     */
    private function resolveLogisticInfo(array $dimension, float $weight): array
    {
        $response = $this->client->get('/api/v2/logistics/get_channel_list');
        $channels = array_values(array_filter(
            $response['response']['logistics_channel_list'] ?? [],
            fn (array $channel) => ! empty($channel['enabled'])
        ));
        $logistics = [];
        $dimensionSum = array_sum($dimension);

        foreach ($channels as $channel) {
            $id = (int) ($channel['logistics_channel_id'] ?? 0);
            $dimensionLimit = $channel['item_max_dimension'] ?? [];
            $weightLimit = $channel['weight_limit'] ?? [];

            if ($id <= 0) {
                continue;
            }

            if (isset($weightLimit['item_min_weight']) && $weight < (float) $weightLimit['item_min_weight']) {
                continue;
            }

            if (isset($weightLimit['item_max_weight']) && $weight > (float) $weightLimit['item_max_weight']) {
                continue;
            }

            if (($dimensionLimit['dimension_sum'] ?? 0) > 0 && $dimensionSum > (float) $dimensionLimit['dimension_sum']) {
                continue;
            }

            if (($dimensionLimit['length'] ?? 0) > 0 && $dimension['package_length'] > (float) $dimensionLimit['length']) {
                continue;
            }

            if (($dimensionLimit['width'] ?? 0) > 0 && $dimension['package_width'] > (float) $dimensionLimit['width']) {
                continue;
            }

            if (($dimensionLimit['height'] ?? 0) > 0 && $dimension['package_height'] > (float) $dimensionLimit['height']) {
                continue;
            }

            $logistics[] = ['logistic_id' => $id, 'enabled' => true];
        }

        if (! $logistics) {
            throw new RuntimeException('Nenhum canal logístico Shopee habilitado aceita o peso/dimensões do produto.');
        }

        return $logistics;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function resolveAttributeList(int $categoryId, ProductChannelListing $listing): array
    {
        $attributes = $listing->attributes ?? [];

        if (! empty($attributes['attribute_list']) && is_array($attributes['attribute_list'])) {
            return $attributes['attribute_list'];
        }

        $response = $this->client->get('/api/v2/product/get_attribute_tree', [
            'category_id_list' => (string) $categoryId,
            'language' => 'pt-br',
        ]);
        $mandatory = collect($response['response']['list'][0]['attribute_tree'] ?? [])
            ->where('mandatory', true)
            ->values();
        $unsupported = $mandatory->reject(fn (array $attribute) => (int) ($attribute['attribute_id'] ?? 0) === 100730);

        if ($unsupported->isNotEmpty()) {
            throw new RuntimeException('A categoria Shopee possui atributos obrigatórios ainda não mapeados: '.$unsupported->pluck('attribute_id')->implode(', '));
        }

        if ($mandatory->isEmpty() || empty($attributes['assembly_required'])) {
            return [];
        }

        return [[
            'attribute_id' => 100730,
            'attribute_value_list' => [[
                'value_id' => 3823,
                'original_value_name' => 'Assembly Required',
            ]],
        ]];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function payloadSummary(array $payload): array
    {
        return [
            'price' => $payload['original_price'] ?? null,
            'stock' => $payload['seller_stock'][0]['stock'] ?? null,
            'image_count' => count($payload['image']['image_id_list'] ?? []),
            'weight' => $payload['weight'] ?? null,
            'dimension' => $payload['dimension'] ?? null,
            'logistics' => array_column($payload['logistic_info'] ?? [], 'logistic_id'),
        ];
    }

    /**
     * order_sn de todos os pedidos num intervalo de datas — usado pelo
     * backfill (App\Console\Commands\SyncShopeeOrders, 2026-08-06, refeito
     * no mesmo dia pra escopar por data em vez de trazer o histórico
     * inteiro — pedido explícito do usuário). get_order_list só aceita
     * janelas de até 15 dias por chamada (confirmado ao vivo — erro
     * explícito da API acima disso), então varre $from..$to em fatias de
     * 15 dias. Paginação dentro de cada fatia via next_cursor/more.
     *
     * @return array<int, string>
     */
    public function listOrderSns(CarbonInterface $from, CarbonInterface $to): array
    {
        $this->ensureConfigured();

        $sns = [];
        $sliceStart = $from->copy();

        while ($sliceStart->lt($to)) {
            $sliceEnd = $sliceStart->copy()->addDays(15)->min($to);
            $cursor = '';

            do {
                $page = $this->client->get('/api/v2/order/get_order_list', array_filter([
                    'time_range_field' => 'create_time',
                    'time_from' => $sliceStart->timestamp,
                    'time_to' => $sliceEnd->timestamp,
                    'page_size' => 50,
                    'cursor' => $cursor,
                ], fn ($value) => $value !== ''));

                $orders = $page['response']['order_list'] ?? [];

                foreach ($orders as $order) {
                    if (isset($order['order_sn'])) {
                        $sns[] = (string) $order['order_sn'];
                    }
                }

                $more = (bool) ($page['response']['more'] ?? false);
                $cursor = (string) ($page['response']['next_cursor'] ?? '');
            } while ($more && $cursor !== '');

            $sliceStart = $sliceEnd;
        }

        return array_values(array_unique($sns));
    }

    /**
     * `v2.order.get_order_detail` — confirmado ao vivo 2026-08-06 contra
     * 93 pedidos reais da loja conectada; os nomes de campo abaixo batem
     * com o payload de verdade, não só com a doc.
     */
    public function importOrder(string $externalOrderId): array
    {
        $this->ensureConfigured();

        $response = $this->client->get('/api/v2/order/get_order_detail', [
            'order_sn_list' => $externalOrderId,
            // buyer_cpf_id adicionado 2026-08-06 — achado real: pedidos
            // Shopee reais ficavam presos pra sempre no pipeline (nota
            // fiscal nunca emitida por falta de CPF/CNPJ do comprador,
            // etiqueta nunca liberada por consequência, já que a Shopee
            // exige a nota antes — ver ConfirmChannelShippingJob) porque
            // esse campo nunca era pedido à API, mesmo a Shopee mandando o
            // CPF de verdade quando solicitado (confirmado ao vivo contra
            // um pedido real).
            'response_optional_fields' => 'buyer_username,recipient_address,item_list,total_amount,order_status,estimated_shipping_fee,actual_shipping_fee,buyer_cpf_id',
        ]);

        $order = $response['response']['order_list'][0] ?? null;

        if (! $order) {
            throw new RuntimeException("Pedido {$externalOrderId} não encontrado na Shopee.");
        }

        $address = $order['recipient_address'] ?? [];
        $itemsSubtotal = 0.0;
        $items = [];

        foreach ($order['item_list'] ?? [] as $item) {
            $externalItemId = (string) ($item['item_id'] ?? '');
            $quantity = (int) ($item['model_quantity_purchased'] ?? 0);
            $unitPrice = (float) ($item['model_discounted_price'] ?? $item['model_original_price'] ?? 0);

            if ($externalItemId === '' || $quantity < 1) {
                continue;
            }

            $itemsSubtotal += $unitPrice * $quantity;
            // external_name é o nome real do anúncio na Shopee (item_name)
            // + a variação (model_name, quando existe e não é o valor
            // padrão "-" que a Shopee usa pra produto sem variação de
            // verdade) — usado como fallback pelo OrderImportService
            // quando o item ainda não tem produto local mapeado (achado
            // real 2026-08-06, mesmo gap existia no driver do Mercado
            // Livre — corrigido nos dois juntos).
            $itemName = (string) ($item['item_name'] ?? '');
            $modelName = (string) ($item['model_name'] ?? '');
            $externalName = $modelName !== '' && $modelName !== '-'
                ? trim("{$itemName} - {$modelName}")
                : ($itemName ?: null);

            // Achado real 2026-08-15 (Ring Light 8" vs 10", pedido #376):
            // item_id é o anúncio INTEIRO — quando ele tem variação de
            // verdade, a Shopee manda model_id/model_sku por item do
            // PEDIDO (não por anúncio), únicos por variação. Sem isso,
            // qualquer anúncio com variação sempre resolvia pro mesmo
            // produto local (o que por acaso tinha o listing cadastrado),
            // não importa qual variação o cliente realmente comprou —
            // errava SKU, imagem e (mais grave) baixava estoque do produto
            // errado. "0" é o valor da Shopee pra "sem variação de
            // verdade" (mesmo padrão de model_name="-"), tratado como null
            // pra não criar um external_model_id falso em produto sem
            // variação nenhuma.
            $modelId = (string) ($item['model_id'] ?? '0');

            $items[] = [
                'external_id' => $externalItemId,
                'external_model_id' => $modelId !== '' && $modelId !== '0' ? $modelId : null,
                'external_name' => $externalName,
                // Variação escolhida (10/12/2026), separada do título para
                // o KoraSync mostrar em destaque.
                'variacao' => $modelName,
                'quantity' => $quantity,
                'unit_price' => $unitPrice,
            ];
        }

        $shippingCost = (float) ($order['actual_shipping_fee'] ?? $order['estimated_shipping_fee'] ?? 0);

        // Achado real 2026-08-06 (rejeição 610 da SEFAZ investigando o
        // pedido #180 revelou isso): total_amount da Shopee é só o valor
        // dos ITENS, nunca inclui o frete (confirmado contra o payload
        // real — total_amount idêntico ao subtotal dos itens mesmo com
        // actual_shipping_fee > 0). O código antes preferia total_amount
        // (sempre presente, então o fallback nunca disparava) e todo
        // pedido Shopee com frete ficava sub-contado no total — impacto
        // financeiro real, não só um detalhe de nota fiscal. Sempre
        // recalculamos aqui, nunca confiamos em total_amount pra isso.
        $total = round($itemsSubtotal + $shippingCost, 2);

        // Pedido explícito 2026-08-09: taxa real da Shopee (comissão +
        // taxa de serviço) pro painel de lucro líquido — confirmado ao vivo
        // contra v2.payment.get_escrow_detail (pedido real 260810009CGXBN:
        // commission_fee=8.82, service_fee=4.98). O escrow só fecha depois
        // que a Shopee processa o pedido — pedido recém-criado (READY_TO_
        // SHIP) pode não ter isso pronto ainda, e como este método roda de
        // novo a cada sync horário (ver SyncShopeeOrders), uma falha aqui
        // não é definitiva: só tenta de novo na próxima passada. Nunca
        // inventa um valor — sem key 'marketplace_fee' no retorno, o
        // OrderImportService simplesmente não grava OrderChannelFee ainda
        // pra este pedido (mesmo padrão que os outros campos "quando
        // disponível" deste driver).
        $feeBreakdown = $this->resolveFeeBreakdown((string) ($order['order_sn'] ?? $externalOrderId), round($itemsSubtotal, 2));
        $marketplaceFee = $feeBreakdown['fee_amount'] ?? null;

        return [
            'external_order_id' => (string) ($order['order_sn'] ?? $externalOrderId),
            'status' => $this->mapOrderStatus((string) ($order['order_status'] ?? '')),
            // Status BRUTO da Shopee, sem passar por mapOrderStatus() —
            // achado real 2026-08-15: TO_RETURN (devolução de verdade,
            // produto já enviado) colapsa pro mesmo Order::STATUS_CANCELLED
            // genérico (decisão certa pro ciclo de vida do pedido, ver
            // comentário em mapOrderStatus()), mas isso sozinho deixava o
            // card "Devoluções do mês" cego pra qualquer devolução da
            // Shopee — repassado pra OrderImportService poder registrar
            // isso separadamente (ver recordReturnClaimIfNeeded()) sem
            // duplicar/mexer no mapeamento de status em si.
            'channel_status' => (string) ($order['order_status'] ?? ''),
            'subtotal' => round($itemsSubtotal, 2),
            'shipping_cost' => round($shippingCost, 2),
            'total' => round($total, 2),
            'buyer_name' => $address['name'] ?? ($order['buyer_username'] ?? 'Comprador Shopee'),
            'buyer_phone' => $address['phone'] ?? null,
            // Sem isso, InvoiceService::issue() sempre falhava com "não foi
            // possível identificar o CPF/CNPJ do comprador" — nunca emitia
            // nota, nunca liberava etiqueta na Shopee (achado real
            // 2026-08-06, ver comentário em response_optional_fields acima).
            'buyer_document' => isset($order['buyer_cpf_id']) ? preg_replace('/\D/', '', (string) $order['buyer_cpf_id']) : null,
            // BUG REAL 2026-08-15 (pedido #370): `??` só cai no fallback
            // quando a chave é null/ausente — a Shopee mandou 'district'
            // como STRING VAZIA (não ausente) pra esse pedido, então
            // "Não informado" nunca entrava, shipping_neighborhood ficava
            // realmente vazio, e a NF-e rejeitava na hora de montar o XML
            // ("Preenchimento Obrigatório! [xBairro]") — pedido nunca
            // conseguia nota nem etiqueta. Trocado pra `(?? '') ?:` nos
            // campos de endereço — vazio E ausente caem no mesmo fallback
            // agora (só `?:` sozinho geraria warning de índice ausente
            // quando a chave nem existe, por isso o `?? ''` antes) — mesma
            // classe de bug já vista aqui antes (telefone mascarado,
            // buyer_cpf_id ausente).
            'shipping_zip' => ($address['zipcode'] ?? '') ?: '00000000',
            'shipping_street' => ($address['full_address'] ?? '') ?: 'Não informado',
            'shipping_number' => 'S/N',
            'shipping_complement' => null,
            'shipping_neighborhood' => ($address['district'] ?? '') ?: 'Não informado',
            'shipping_city' => ($address['city'] ?? '') ?: 'Não informado',
            'shipping_state' => $this->extractState(($address['state'] ?? '') ?: 'NA'),
            'external_shipment_id' => null,
            // Mesmo motivo do MercadoLivreDriver — create_time é a data real
            // da venda na Shopee (unix timestamp, campo base do
            // get_order_detail), usado como created_at real do pedido em vez
            // de now() no backfill.
            //
            // Segundo argumento (timezone) NÃO é opcional na prática: achado
            // real 2026-08-13, Carbon::createFromTimestamp() (Carbon 3, ver
            // Traits\Timestamp) só converte pro timezone padrão do PHP
            // quando você passa um — sem ele, o objeto fica em UTC e é
            // gravado assim (Eloquent formata na timezone que o Carbon já
            // tem, nunca converte sozinho), 3h à FRENTE da hora real de São
            // Paulo. Resultado ao vivo: pedido feito ontem à noite virava
            // "hoje de madrugada" no banco e vazava pra fila "só hoje" do
            // KoraSync (DashboardAgentController::queue()) — provavelmente a
            // origem real dos pedidos de outro dia aparecendo na fila,
            // já que Shopee é canal ativo (ao contrário do Amazon, ainda em
            // sandbox).
            'placed_at' => isset($order['create_time'])
                ? Carbon::createFromTimestamp((int) $order['create_time'], config('app.timezone'))
                : null,
            'items' => $items,
            ...($marketplaceFee !== null ? ['marketplace_fee' => $marketplaceFee, 'marketplace_fee_breakdown' => $feeBreakdown] : []),
        ];
    }

    /**
     * `commission_fee` + `service_fee` do escrow — os dois valores que a
     * Shopee de fato desconta do vendedor por usar a plataforma (frete e
     * promoções são componentes separados, não entram aqui). Retorna null
     * (nunca 0.0) quando o escrow ainda não fechou ou a chamada falha —
     * distinção importante pro chamador saber "sem dado" de "taxa zero".
     *
     * Público (era privado) desde 2026-08-14 — pedido explícito do
     * usuário auditando o dashboard financeiro: achado real que 57
     * pedidos Shopee (integração de taxa real só entrou em 2026-08-09,
     * ver OrderImportService) nunca tiveram taxa gravada, inflando o
     * lucro líquido mostrado. O escrow continua disponível pra pedido
     * antigo já liquidado (confirmado ao vivo) — reaproveitado por
     * BackfillShopeeOrderFeesCommand pra buscar a taxa real retroativa em
     * vez de estimar.
     */
    public function resolveMarketplaceFee(string $orderSn): ?float
    {
        $income = $this->escrowIncome($orderSn);

        if (! $income || ! isset($income['commission_fee'], $income['service_fee'])) {
            return null;
        }

        return round((float) $income['commission_fee'] + (float) $income['service_fee'], 2);
    }

    /**
     * Quebra real da taxa a partir do extrato do pedido (get_escrow_detail),
     * pedido do usuário 2026-10-06 ("margem oficial e fidedigna"). Conferido
     * no pedido real #2802: venda 89,99, comissão 11,34, serviço 17,26,
     * frete 13,25 coberto pela Shopee, repasse (escrow_amount) 61,39.
     *
     * A taxa total passa a ser venda − repasse: é o dinheiro que de fato não
     * cai na conta, e pega junto o que comissão + serviço não cobriam (cupom
     * bancado pela loja, frete que a Shopee não subsidiou, ajustes). Sem
     * repasse ainda (escrow aberto), cai pra comissão + serviço como antes.
     *
     * @return array{fee_amount: float, commission_fee: ?float, service_fee: ?float, shipping_fee: ?float, seller_discount: ?float, platform_discount: ?float, payout_amount: ?float, breakdown: array<string, float>}|null
     */
    public function resolveFeeBreakdown(string $orderSn, float $subtotal): ?array
    {
        $income = $this->escrowIncome($orderSn);

        if (! $income || ! isset($income['commission_fee'], $income['service_fee'])) {
            return null;
        }

        $valor = fn (string ...$chaves) => round(array_sum(array_map(fn ($c) => (float) ($income[$c] ?? 0), $chaves)), 2);

        $comissao = $valor('commission_fee');
        $servico = $valor('service_fee');
        // Frete que a loja paga: o que a Shopee cobrou do envio menos o que
        // ela mesma subsidiou e o que o comprador pagou.
        $frete = max(0.0, round($valor('actual_shipping_fee') - $valor('shopee_shipping_rebate', 'buyer_paid_shipping_fee', 'shipping_fee_discount_from_3pl'), 2));
        // Repasse depois dos ajustes (auditoria de 03/12/2026): a Shopee lança
        // ajuste de devolução/reembolso depois do escrow (#3333: escrow 35,42,
        // ajuste −82,79, carteira −47,37) e o escrow_amount sozinho não muda.
        $repasse = isset($income['escrow_amount']) && (float) $income['escrow_amount'] > 0
            ? (isset($income['escrow_amount_after_adjustment']) ? $valor('escrow_amount_after_adjustment') : $valor('escrow_amount'))
            : null;

        return [
            'fee_amount' => $repasse !== null ? round($subtotal - $repasse, 2) : round($comissao + $servico, 2),
            'commission_fee' => $comissao,
            'service_fee' => $servico,
            'shipping_fee' => $frete,
            'seller_discount' => $valor('voucher_from_seller', 'seller_coin_cash_back'),
            // Só informativo: desconto que a Shopee bancou, não sai do repasse.
            'platform_discount' => $valor('voucher_from_shopee', 'shopee_discount', 'pix_discount', 'coins', 'credit_card_promotion'),
            'payout_amount' => $repasse,
            'breakdown' => array_map('floatval', array_filter($income, fn ($v) => is_numeric($v) && (float) $v != 0)),
        ];
    }

    /** @return array<string, mixed>|null */
    private function escrowIncome(string $orderSn): ?array
    {
        try {
            $response = $this->client->get('/api/v2/payment/get_escrow_detail', ['order_sn' => $orderSn]);

            return $response['response']['order_income'] ?? null;
        } catch (ShopeeException $exception) {
            Log::channel('shopee')->warning('shopee.escrow_detail.lookup_failed', ['order_sn' => $orderSn, 'message' => $exception->getMessage()]);

            return null;
        }
    }

    /**
     * Vocabulário real de `order_status` da Shopee: UNPAID, READY_TO_SHIP,
     * PROCESSED, SHIPPED, TO_CONFIRM_RECEIVE, COMPLETED, CANCELLED,
     * TO_RETURN, IN_CANCEL, INVOICE_PENDING, RETRY_SHIP. Mapeamento conservador — qualquer coisa não
     * reconhecida cai em "aguardando pagamento" em vez de assumir que já
     * foi pago (mesma cautela que MercadoLivreDriver::mapOrderStatus() já
     * aplica).
     *
     * BUG REAL corrigido 2026-08-07: `TO_CONFIRM_RECEIVE` estava mapeado
     * pra `STATUS_PAID` — errado, esse status só existe DEPOIS do produto
     * já ter sido enviado (é o comprador confirmando que recebeu, não uma
     * venda nova). Pro pedido #158 (real), esse webhook chegou depois do
     * pedido já estar `shipped`, e o mapeamento pra `paid` fez o status
     * REGREDIR (shipped → paid) — como OrderImportService::syncStatus()
     * dispara ConfirmChannelShippingJob/GenerateInvoiceJob sempre que o
     * status novo é `paid` e o antigo não era, isso reprocessou envio e
     * nota fiscal de um pedido que já tinha etiqueta impressa há dias.
     * Corrigido pro mapeamento certo (`SHIPPED`) — ver também a trava geral
     * em OrderImportService::syncStatus() contra qualquer regressão de
     * status, que blinda esse mesmo tipo de bug pra qualquer canal, não só
     * a Shopee.
     */
    private function mapOrderStatus(string $status): string
    {
        // BUG REAL 2026-09-29 (revisão de código):
        // - IN_CANCEL é só o comprador PEDINDO o cancelamento — o vendedor
        //   pode recusar e a venda segue. Mapear pra cancelado devolvia o
        //   estoque e tirava o pedido da fila por uma venda que continua de
        //   pé. Fica pago; se a Shopee aceitar, o status vira CANCELLED de
        //   verdade e aí sim cancela (syncStatus). Pedido já enviado não
        //   regride (trava isStaleStatus()).
        // - INVOICE_PENDING (específico do Brasil: pago, esperando a NOSSA
        //   NF-e pra liberar o envio) e RETRY_SHIP (reenvio) caíam no default
        //   "aguardando pagamento" — e a Shopee em aguardando pagamento nem
        //   vira Order (OrderImportService::importNormalized), então pedido
        //   em INVOICE_PENDING nunca era importado e a nota nunca saía.
        // - TO_RETURN continua cancelado (ciclo de vida do pedido), mas
        //   syncStatus() não devolve estoque se o pedido já tinha sido
        //   enviado — o produto ainda está com o comprador.
        return match ($status) {
            'READY_TO_SHIP', 'PROCESSED', 'INVOICE_PENDING', 'RETRY_SHIP', 'IN_CANCEL' => Order::STATUS_PAID,
            'SHIPPED', 'TO_CONFIRM_RECEIVE' => Order::STATUS_SHIPPED,
            'COMPLETED' => Order::STATUS_COMPLETED,
            'CANCELLED', 'TO_RETURN' => Order::STATUS_CANCELLED,
            default => Order::STATUS_AWAITING_PAYMENT,
        };
    }

    /**
     * `shipping_state` na tabela orders é varchar(2) (limite que já mordeu
     * o Mercado Livre uma vez, que devolvia "BR-SP" em vez da sigla — ver
     * histórico). Achado real 2026-08-06, rodando o backfill contra pedidos
     * reais: a Shopee devolve o NOME COMPLETO do estado ("São Paulo"), não
     * a sigla — e `substr($state, 0, 2)` num nome acentuado corta no meio
     * do caractere multi-byte de "ã"/"é"/etc., gerando um byte UTF-8
     * inválido que o MySQL rejeita na hora do insert (33 de 93 pedidos
     * reais falharam com "Incorrect string value" antes desse fix). Mapa
     * nome completo → sigla, comparado sem acento (evita depender de a
     * Shopee mandar sempre com a acentuação "certa"); mb_substr como
     * fallback pra qualquer coisa não reconhecida, pelo menos não quebra
     * o insert mesmo se vier um valor novo/inesperado.
     */
    public const STATE_NAMES_TO_UF = [
        'ACRE' => 'AC', 'ALAGOAS' => 'AL', 'AMAPA' => 'AP', 'AMAZONAS' => 'AM',
        'BAHIA' => 'BA', 'CEARA' => 'CE', 'DISTRITO FEDERAL' => 'DF',
        'ESPIRITO SANTO' => 'ES', 'GOIAS' => 'GO', 'MARANHAO' => 'MA',
        'MATO GROSSO' => 'MT', 'MATO GROSSO DO SUL' => 'MS', 'MINAS GERAIS' => 'MG',
        'PARA' => 'PA', 'PARAIBA' => 'PB', 'PARANA' => 'PR', 'PERNAMBUCO' => 'PE',
        'PIAUI' => 'PI', 'RIO DE JANEIRO' => 'RJ', 'RIO GRANDE DO NORTE' => 'RN',
        'RIO GRANDE DO SUL' => 'RS', 'RONDONIA' => 'RO', 'RORAIMA' => 'RR',
        'SANTA CATARINA' => 'SC', 'SAO PAULO' => 'SP', 'SERGIPE' => 'SE',
        'TOCANTINS' => 'TO',
    ];

    private function extractState(string $state): string
    {
        $normalized = strtoupper(trim(Str::ascii($state)));

        if (isset(self::STATE_NAMES_TO_UF[$normalized])) {
            return self::STATE_NAMES_TO_UF[$normalized];
        }

        return mb_substr($normalized, 0, 2) ?: 'NA';
    }

    /**
     * `v2.order.upload_invoice_doc` (POST /api/v2/order/upload_invoice_doc),
     * multipart: order_sn, file_type=4 (XML), file. Aceita o XML da NF-e
     * direto, sem precisar do DANFE. Endpoint específico BR (e PH),
     * confirmado no schema oficial da Open Platform.
     */
    public function submitInvoice(Order $order, Invoice $invoice): array
    {
        $this->ensureConfigured();

        if (! $invoice->xml_path) {
            throw new RuntimeException('Nota fiscal sem XML disponível para envio.');
        }

        $xml = Storage::disk('local')->get($invoice->xml_path);
        $filename = "nfe-{$invoice->chave_acesso}.xml";

        try {
            $response = $this->client->postMultipart(
                '/api/v2/order/upload_invoice_doc',
                ['order_sn' => $order->external_order_id, 'file_type' => 4],
                ['contents' => $xml, 'filename' => $filename],
            );

            return ['status' => 'sent', 'external_reference' => $order->external_order_id, 'response' => $response];
        } catch (ShopeeException $exception) {
            if ($this->shopeeJaTemANota($order, $invoice)) {
                return ['status' => 'sent', 'external_reference' => $order->external_order_id, 'response' => ['ja_estava_no_canal' => true, 'recusa' => $exception->getMessage()]];
            }

            return ['status' => 'error', 'external_reference' => null, 'response' => ['error' => $exception->getMessage(), 'context' => $exception->context]];
        }
    }

    /**
     * Recusa do upload nem sempre é falta de nota: depois que o envio é
     * organizado a Shopee recusa qualquer upload ("Upload is not accepted
     * after shipment is arranged") mesmo já tendo a NOSSA nota (caso
     * #3140-#3142, 2026-10-15). Se o pedido lá já traz a mesma chave e ela
     * não está inválida, a nota está entregue.
     */
    private function shopeeJaTemANota(Order $order, Invoice $invoice): bool
    {
        if (! $invoice->chave_acesso) {
            return false;
        }

        try {
            $detalhe = $this->client->get('/api/v2/order/get_order_detail', [
                'order_sn_list' => $order->external_order_id,
                'response_optional_fields' => 'invoice_data',
            ]);
        } catch (\Throwable) {
            return false;
        }

        $nota = $detalhe['response']['order_list'][0]['invoice_data'] ?? null;

        return is_array($nota)
            && ($nota['access_key'] ?? null) === $invoice->chave_acesso
            && strtolower((string) ($nota['status'] ?? '')) !== 'invalid';
    }

    /**
     * Padrão aceito como "Expresso" no nome do transportador que a Shopee
     * devolve em `shipping_carrier` (ex: "SPX Express", "Entrega Expressa").
     * A loja só opera com Shopee Express habilitado no Seller Center — o
     * comprador escolhe a transportadora no checkout da Shopee, o vendedor
     * não escolhe via API (get_shipping_parameter só junta o que falta pra
     * UM transportador já decidido, não deixa trocar). Esse regex é uma
     * checagem defensiva de que a suposição continua válida, não uma
     * seleção — se um pedido vier com outro transportador, o envio ainda é
     * confirmado normalmente (não vale travar uma venda real por causa
     * disso), só fica registrado no log e na linha do tempo do pedido pra
     * o usuário perceber e investigar no Seller Center.
     */
    private const EXPRESS_CARRIER_PATTERN = '/express|expresso|expressa|spx/i';

    /**
     * get_shipping_parameter diz quais métodos o pedido suporta e, pro
     * dropoff, devolve os branch_id disponíveis — usa o primeiro (conta com
     * um único ponto de coleta configurado não precisa de escolha real).
     * ship_order confirma de fato o método.
     *
     * BUG REAL corrigido 2026-08-07 (pedido #183, achado ao vivo — venda
     * ficou travada sem etiqueta, painel da Shopee mostrando "Organizar
     * Envio" ainda pendente enquanto o Kazakora achava que já estava
     * confirmado): a versão anterior deste método pulava ship_order sempre
     * que `logistics_status` não era `LOGISTICS_PENDING` — heurística
     * criada a partir de 3 vendas anteriores (#180/#181/#182) onde
     * `LOGISTICS_READY`/`LOGISTICS_REQUEST_CREATED` de fato já significavam
     * "feito". Pro pedido #183 isso era falso: `logistics_status` veio
     * `LOGISTICS_READY` MESMO SEM ship_order nunca ter sido chamado —
     * chamando manualmente ao vivo pra diagnosticar, o status só avançou
     * de verdade pra `LOGISTICS_REQUEST_CREATED` depois disso. Ou seja,
     * `LOGISTICS_READY` não é garantia de nada, invalidando a heurística.
     *
     * Correção: chama ship_order SEMPRE, sem pular com base em status. Pro
     * caso em que já estava mesmo feito (as 3 vendas originais que
     * motivaram a heurística errada), a Shopee rejeita a chamada
     * ("nenhum branch_id disponível"/"not eligible for rescheduling") —
     * isso é tratado como não-erro aqui (só loga), porque quem realmente
     * decide se a etiqueta sai ou não é get_shipping_document_result via
     * CheckShipmentLabelJob, não esse retorno.
     */
    public function confirmShipping(Order $order): array
    {
        $this->ensureConfigured();

        // Achado real 2026-08-08 (pedido #188): a Shopee exige a NF-e já
        // enviada pra liberar o envio de verdade — confirmado no próprio
        // texto que ela devolve quando isso falta ("...flagged as invalid
        // by SEFAZ. Correction is required to release the shipment"), que
        // o código antigo tratava como "ship_order redundante" igual às 3
        // vendas que motivaram aquela heurística (ver comentário abaixo),
        // silenciando o erro real e deixando CheckShipmentLabelJob tentando
        // buscar uma etiqueta que nunca ia existir por até 4h sem avisar
        // ninguém. Checar isso ANTES de chamar ship_order evita depender de
        // reconhecer o texto exato do erro da Shopee (o mesmo tipo de
        // heurística frágil que já deu errado uma vez, ver #183 abaixo) —
        // é uma regra de negócio já confirmada, não um palpite sobre a
        // mensagem de erro. ChannelShippingService::confirm() já sabe
        // tratar essa exceção (marca o shipment como erro e NÃO dispara
        // CheckShipmentLabelJob) e ConfirmChannelShippingJob já tem retry
        // de até ~3h com backoff crescente — janela suficiente pra nota
        // fiscal terminar de processar em paralelo.
        $invoiceSubmitted = ChannelInvoiceSubmission::query()
            ->where('order_id', $order->id)
            ->where('channel', $this->channel())
            ->where('status', ChannelInvoiceSubmission::STATUS_SENT)
            ->exists();

        if (! $invoiceSubmitted) {
            throw new RuntimeException("Shopee exige a nota fiscal enviada antes de liberar o envio do pedido #{$order->id}, e ela ainda não foi enviada ao canal.");
        }

        $carrier = $this->resolveShippingCarrier($order);

        // BUG REAL 2026-08-08 (pedido #200): confirmShipping() pode ser
        // chamado mais de uma vez pro mesmo pedido de propósito (retry do
        // próprio job + o gatilho novo de "reconfirma assim que a nota é
        // aceita", ver commit 831521b) — isso é intencional (idempotente
        // por design, ship_order redundante já é tolerado logo abaixo).
        // Mas get_shipping_parameter (chamada ANTES de ship_order) não
        // tinha essa tolerância: numa segunda chamada, depois que o envio
        // já estava totalmente arranjado, a Shopee rejeitava com "Package
        // ... not eligible for rescheduling" — isso não é try/catch'd, o
        // erro subia inteiro, ChannelShippingService::confirm() marcava o
        // shipment como 'error' (sobrescrevendo o 'confirmed' que já
        // existia de verdade), mesmo o envio já estando 100% arranjado do
        // lado da Shopee. Mesma tolerância do ship_order abaixo: se essa
        // consulta falhar, segue sem escolha de branch (a Shopee decide
        // sozinha, mesmo comportamento de quando branch_list vem vazio,
        // ver comentário de 2026-08-07 logo abaixo) em vez de travar tudo.
        try {
            $params = $this->client->get('/api/v2/logistics/get_shipping_parameter', [
                'order_sn' => $order->external_order_id,
            ]);
        } catch (ShopeeException $exception) {
            Log::channel('shopee')->info('shopee.get_shipping_parameter.rejected_likely_already_done', [
                'order_id' => $order->id,
                'order_sn' => $order->external_order_id,
                'message' => $exception->getMessage(),
            ]);

            $params = [];
        }

        $branchId = $params['response']['info_needed']['dropoff']['branch_list'][0]['branch_id'] ?? null;

        // Achado real 2026-08-07 (pedido #182): branch_list vem null/vazio
        // quando não há ponto de coleta pra escolher — não é um erro, é só
        // que essa venda/transportadora não precisa de escolha de branch
        // (confirmado testando ao vivo: ship_order com dropoff VAZIO
        // funciona igual, a Shopee que decide o ponto sozinha). Antes disso
        // travava aqui achando que faltava dado, quando na verdade só
        // faltava mandar o dropoff sem branch_id.
        $dropoff = $branchId ? ['branch_id' => $branchId] : new \stdClass;

        try {
            $this->client->post('/api/v2/logistics/ship_order', [
                'order_sn' => $order->external_order_id,
                'dropoff' => $dropoff,
            ]);
        } catch (ShopeeException $exception) {
            // Sinal conhecido de "já estava feito" (as 3 vendas que
            // motivaram a heurística errada acima sempre caíam aqui) — não
            // é uma falha real do envio, só ship_order sendo redundante.
            Log::channel('shopee')->info('shopee.ship_order.rejected_likely_already_done', [
                'order_id' => $order->id,
                'order_sn' => $order->external_order_id,
                'message' => $exception->getMessage(),
            ]);
        }

        return [
            'external_shipment_id' => $order->external_order_id,
            'tracking_code' => $this->resolveTrackingNumber($order),
            'shipping_method' => $carrier ?? 'drop_off',
            'status' => 'confirmed',
        ];
    }

    /**
     * Endpoint dedicado (não é o mesmo que get_tracking_info, que só traz o
     * status/histórico) — pedido explícito 2026-08-06: arquivar o zip da
     * etiqueta localmente usando o código de rastreio como nome do arquivo.
     * Não lança exceção: o rastreio pode ainda não existir no instante em
     * que ship_order acabou de confirmar (Shopee gera de forma assíncrona
     * em alguns casos) — nesse caso fica null e o arquivamento local só
     * ganha o nome real na próxima vez que confirmShipping rodar pra esse
     * pedido (CheckShipmentLabelJob mantém tentando via retry).
     */
    private function resolveTrackingNumber(Order $order): ?string
    {
        try {
            $response = $this->client->get('/api/v2/logistics/get_tracking_number', [
                'order_sn' => $order->external_order_id,
            ]);

            return $response['response']['tracking_number'] ?? null;
        } catch (ShopeeException $exception) {
            Log::channel('shopee')->warning('shopee.tracking_number.lookup_failed', [
                'order_id' => $order->id,
                'order_sn' => $order->external_order_id,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Consulta `shipping_carrier` no detalhe do pedido e loga um alerta se
     * não bater com o padrão "Expresso" esperado — ver comentário de
     * EXPRESS_CARRIER_PATTERN. Nunca lança exceção: uma falha aqui (campo
     * ausente, erro de rede) não pode derrubar a confirmação de envio real,
     * só faz a verificação virar "não verificado" em vez de travar o
     * pedido.
     */
    private function resolveShippingCarrier(Order $order): ?string
    {
        try {
            $response = $this->client->get('/api/v2/order/get_order_detail', [
                'order_sn_list' => $order->external_order_id,
                'response_optional_fields' => 'shipping_carrier',
            ]);

            $carrier = $response['response']['order_list'][0]['shipping_carrier'] ?? null;
        } catch (ShopeeException $exception) {
            Log::channel('shopee')->warning('shopee.shipping_carrier.lookup_failed', [
                'order_id' => $order->id,
                'order_sn' => $order->external_order_id,
                'message' => $exception->getMessage(),
            ]);

            return null;
        }

        if ($carrier && ! preg_match(self::EXPRESS_CARRIER_PATTERN, $carrier)) {
            Log::channel('shopee')->warning('shopee.shipping_carrier.not_express', [
                'order_id' => $order->id,
                'order_sn' => $order->external_order_id,
                'carrier' => $carrier,
            ]);
        }

        return $carrier;
    }

    /**
     * 3 chamadas: create_shipping_document cria a tarefa (só na PRIMEIRA
     * tentativa) → get_shipping_document_result até status=READY
     * (processamento assíncrono do lado da Shopee) → download_shipping_document
     * devolve o binário. `ready: false` enquanto ainda está PROCESSING.
     *
     * Achado real 2026-08-07 (pedido #182): create_shipping_document NÃO é
     * seguro chamar de novo depois que o documento já existe — descrito
     * como "idempotente" mas repetir a chamada (CheckShipmentLabelJob tenta
     * de 5 em 5s) quebrava um documento que já estava com status=READY,
     * sempre devolvendo "package_can_not_print"/"All failed" mesmo com o
     * documento pronto pra baixar. Confirmado ao vivo: chamando só
     * get_shipping_document_result (sem create) direto, o status já vinha
     * READY e o download funcionou na hora. Agora só chama create quando
     * get_shipping_document_result falha (documento ainda nem existe).
     */
    public function fetchLabel(Order $order): array
    {
        $this->ensureConfigured();

        try {
            $result = $this->client->post('/api/v2/logistics/get_shipping_document_result', [
                'order_list' => [['order_sn' => $order->external_order_id]],
            ]);
        } catch (ShopeeException) {
            // Documento ainda não existe — cria a tarefa e volta "não
            // pronto ainda" pra esse ciclo, deixa o retry natural do
            // CheckShipmentLabelJob (5s) consultar de novo em seguida, sem
            // criar duas vezes.
            //
            // BUG REAL 2026-08-12 (pedido #247): esse create_shipping_document
            // também pode ser rejeitado pela Shopee (confirmado ao vivo:
            // "common.batch_api_all_failed" / "tracking_number_invalid" —
            // o rastreio ainda não tinha sido atribuído nesse instante,
            // condição transitória, não permanente). Sem try/catch aqui,
            // essa segunda chamada propagava um ShopeeException cru pra
            // fora de fetchLabel(), em vez do "não pronto ainda" limpo que
            // o resto do pipeline já sabe tratar — o retry natural do
            // CheckShipmentLabelJob ainda acontecia (Throwable genérico não
            // impede o backoff do Laravel), só com um erro mais confuso nos
            // logs/failed_jobs no meio do caminho. Trata igual: se a
            // criação também falhar, ainda é "não pronto", não um erro
            // definitivo.
            //
            // BUG REAL 2026-12-15 (pedido #5574): pedida só com o order_sn, a
            // criação voltava "All failed" para sempre e a etiqueta nunca saiu
            // (pedido 4 dias parado, prazo de postagem vencido). Com o rastreio
            // e o tipo do documento, como já fazia o caminho do FAILED abaixo,
            // a Shopee aceitou na hora.
            $this->criarDocumentoDeEnvio($order);

            return ['ready' => false, 'contents' => null, 'content_type' => null];
        }

        $status = $result['response']['result_list'][0]['status'] ?? null;

        // BUG REAL 2026-12-02 (pedido #4920): a Shopee devolveu o documento
        // de envio como FAILED e a gente só esperava READY, sem nunca pedir
        // de novo — 4h de tentativas e nenhuma etiqueta. FAILED não resolve
        // sozinho: pede para gerar outra vez (com o rastreio) e a próxima
        // tentativa do CheckShipmentLabelJob baixa quando ficar READY.
        if ($status === 'FAILED') {
            Log::channel('shopee')->warning('shopee.shipping_document.failed_recriando', ['order_sn' => $order->external_order_id]);

            $this->criarDocumentoDeEnvio($order);

            return ['ready' => false, 'contents' => null, 'content_type' => null];
        }

        if ($status !== 'READY') {
            return ['ready' => false, 'contents' => null, 'content_type' => null];
        }

        $label = $this->client->getBinary('/api/v2/logistics/download_shipping_document', [
            'order_list' => [['order_sn' => $order->external_order_id]],
            'shipping_document_type' => 'THERMAL_AIR_WAYBILL',
        ]);

        return ['ready' => true, 'contents' => $label['contents'], 'content_type' => $label['content_type']];
    }

    /**
     * Pede à Shopee para gerar o documento de envio, sempre com o rastreio e
     * o tipo térmico. Falha aqui é "ainda não pronto" (rastreio pode não ter
     * sido atribuído): o próximo ciclo tenta de novo.
     */
    private function criarDocumentoDeEnvio(Order $order): void
    {
        try {
            $tracking = $this->client->get('/api/v2/logistics/get_tracking_number', ['order_sn' => $order->external_order_id]);
            $this->client->post('/api/v2/logistics/create_shipping_document', [
                'order_list' => [array_filter([
                    'order_sn' => $order->external_order_id,
                    'tracking_number' => $tracking['response']['tracking_number'] ?? null,
                    'shipping_document_type' => 'THERMAL_AIR_WAYBILL',
                ])],
            ]);
        } catch (ShopeeException) {
            // Ignorado de propósito — ver comentário acima.
        }
    }

    // fetchContentDeclaration() removido 2026-08-21 (mesmo dia): era um
    // chute (shipping_document_type=NON_INTEGRATED_INVOICE numa 2ª chamada
    // à API, sem confirmação contra doc oficial) pra baixar a declaração
    // separada. Confirmado pelo usuário que NÃO precisa disso — o zip que
    // fetchLabel() já baixa (download_shipping_document normal, ver acima)
    // VEM com os dois arquivos juntos: o .txt do ZPL da etiqueta térmica E
    // um PDF da declaração de conteúdo, no mesmo zip. Ver
    // LabelFetchService::extractShopeeZipContents() — extrai os dois do
    // mesmo download, sem chamada extra nenhuma.

    /**
     * `v2.product.get_comment` — nota (rating_star, 1-5), comentário, nome
     * do comprador (buyer_username, já vem mascarado pela própria Shopee
     * quando aplicável — não é mascaramento nosso) e mídia anexada
     * (media.image_url_list/video_url_list) por item_id. Paginação por
     * cursor, mesmo padrão de listOrderSns() (more/next_cursor).
     *
     * Uma falha de rede numa página no meio da varredura devolve o que já
     * foi coletado até ali em vez de derrubar tudo — a próxima execução do
     * cron (reviews:sync) completa o resto; melhor um resultado parcial
     * hoje do que nada até a próxima falha não acontecer de novo.
     */
    public function fetchReviews(string $externalId): array
    {
        $this->ensureConfigured();

        $reviews = [];
        $cursor = '';

        do {
            try {
                $page = $this->client->get('/api/v2/product/get_comment', array_filter([
                    'item_id' => $externalId,
                    'cursor' => $cursor,
                    'page_size' => 100,
                ], fn ($value) => $value !== ''));
            } catch (ShopeeException $exception) {
                Log::channel('shopee')->warning('shopee.get_comment.failed', [
                    'external_id' => $externalId,
                    'message' => $exception->getMessage(),
                ]);

                break;
            }

            foreach ($page['response']['item_comment_list'] ?? [] as $comment) {
                $commentId = (string) ($comment['comment_id'] ?? '');
                $rating = (int) ($comment['rating_star'] ?? 0);

                if ($commentId === '' || $rating < 1 || $rating > 5) {
                    continue;
                }

                $reviews[] = [
                    'external_id' => $commentId,
                    'rating' => $rating,
                    'comment' => trim((string) ($comment['comment'] ?? '')) ?: null,
                    'reviewer_name' => trim((string) ($comment['buyer_username'] ?? '')) ?: 'Cliente Shopee',
                    // Pedido que gerou a avaliação: dá a UF real do cliente (carrossel do checkout).
                    'order_sn' => trim((string) ($comment['order_sn'] ?? '')) ?: null,
                    'images' => array_values(array_filter((array) ($comment['media']['image_url_list'] ?? []))),
                    // Achado real 2026-08-16: um item_id só (anúncio inteiro)
                    // pode ter mais de um produto local vinculado quando tem
                    // variação de verdade (ver external_model_id em
                    // product_channel_listings, mesmo caso do Ring Light
                    // 8"/10" já documentado em ShopeeDriver::importOrder()).
                    // As avaliações da Shopee são por ITEM, não por
                    // variação — model_id_list diz quais variações a compra
                    // que gerou o comentário incluía, usado por
                    // ReviewImportService::resolveProductId() pra rotear a
                    // avaliação pro produto local certo em vez de sempre
                    // cair no último processado.
                    // A API já foi vista retornando `model_id` singular em vez
                    // de `model_id_list`; sem isso avaliações de anúncios com
                    // variação (Ring Light 8/10) ficam ambíguas, não entram no
                    // banco e não passam pelo auto-reply local.
                    'model_ids' => array_values(array_unique(array_filter(array_map('strval', array_merge(
                        (array) ($comment['model_id_list'] ?? []),
                        isset($comment['model_id']) ? [$comment['model_id']] : [],
                    )), fn ($modelId) => $modelId !== '' && $modelId !== '0'))),
                    'created_at' => isset($comment['create_time'])
                        ? Carbon::createFromTimestamp((int) $comment['create_time'], config('app.timezone'))
                        : null,
                ];
            }

            $more = (bool) ($page['response']['more'] ?? false);
            $cursor = (string) ($page['response']['next_cursor'] ?? '');
        } while ($more && $cursor !== '');

        return $reviews;
    }

    /**
     * `v2.product.reply_comment` — responde publicamente uma avaliação da
     * Shopee. O controle de quando usar fica no AutoReplyShopeeReviewsService:
     * aqui só envia a chamada oficial, validando limite de 1 a 500 caracteres.
     */
    public function replyReview(string $externalId, string $comment): array
    {
        $this->ensureConfigured();

        $comment = trim($comment);

        if ($comment === '' || mb_strlen($comment) > 500) {
            throw new \InvalidArgumentException('Resposta da avaliação Shopee precisa ter de 1 a 500 caracteres.');
        }

        return $this->client->post('/api/v2/product/reply_comment', [
            'comment_list' => [[
                'comment_id' => (int) $externalId,
                'comment' => $comment,
            ]],
        ]);
    }
}
