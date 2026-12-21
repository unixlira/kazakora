<?php

namespace Tests\Feature\Marketplace;

use App\Models\MercadoLivreToken;
use App\Modules\Catalog\Models\Product;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Marketplace\Drivers\MercadoLivreDriver;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Support\OrderImportService;
use App\Modules\Marketplace\Support\ProdutoDoAnuncio;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Pedido #6111 (2026-12-19, Mercado Livre MLB7217644920): o anúncio tinha um
 * vínculo antigo para um produto excluído e outro para o produto vivo (#805,
 * com dados fiscais). A importação pegava o vínculo do excluído e o
 * auto-import criava "ML-MLB7217644920-asdI" sem dados fiscais — e a NF-e
 * travava.
 */
class AutoImportNaoDuplicaProdutoTest extends TestCase
{
    use RefreshDatabase;

    private const ANUNCIO = 'MLB7217644920';

    private function conectarMercadoLivre(): void
    {
        MercadoLivreToken::query()->create([
            'id' => (string) Str::uuid(),
            'ml_user_id' => 654321,
            'ml_nickname' => 'LOJA_TESTE',
            'access_token' => 'fake-access-token',
            'refresh_token' => 'fake-refresh-token',
            'token_expires_at' => now()->addHours(6),
            'scopes' => ['offline_access', 'read', 'write'],
        ]);

        MarketplaceAccount::create([
            'channel' => MarketplaceAccount::CHANNEL_MERCADO_LIVRE,
            'status' => MarketplaceAccount::STATUS_CONNECTED,
            'seller_id' => '654321',
            'access_token' => 'fake-access-token',
            'refresh_token' => 'fake-refresh-token',
            'token_expires_at' => now()->addHours(4),
            'connected_at' => now(),
        ]);

        // Anúncio sem SELLER_SKU: cai no SKU sintético "ML-{id}".
        Http::fake(['*/items/'.self::ANUNCIO.'*' => Http::response([
            'id' => self::ANUNCIO,
            'title' => 'Organizador de Gaveta',
            'price' => 59.90,
            'available_quantity' => 8,
            'attributes' => [],
        ])]);
    }

    private function vincular(Product $product, ?string $modelId = null): ProductChannelListing
    {
        return ProductChannelListing::create([
            'product_id' => $product->id,
            'channel' => MarketplaceAccount::CHANNEL_MERCADO_LIVRE,
            'is_enabled' => true,
            'status' => ProductChannelListing::STATUS_PUBLISHED,
            'external_id' => self::ANUNCIO,
            'external_model_id' => $modelId,
        ]);
    }

    private function fiscal(Product $product): void
    {
        ProductFiscalData::create([
            'product_id' => $product->id,
            'ncm' => '39249000',
            'cfop' => '5102',
            'cfop_outros_estados' => '6102',
            'origem' => 0,
            'icms_situacao_tributaria' => '102',
            'unidade_tributavel' => 'UN',
        ]);
    }

    public function test_vinculo_de_produto_excluido_e_ignorado_e_o_produto_vivo_e_usado(): void
    {
        $excluido = Product::factory()->create(['sku' => 'RL10-ANTIGO']);
        $this->vincular($excluido);
        $excluido->delete();

        $vivo = Product::factory()->create(['sku' => 'ML-'.self::ANUNCIO]);
        $this->vincular($vivo);

        $this->assertSame($vivo->id, ProdutoDoAnuncio::existente(MarketplaceAccount::CHANNEL_MERCADO_LIVRE, self::ANUNCIO, null)?->id);
    }

    public function test_auto_import_reaproveita_o_produto_do_sku_sintetico_em_vez_de_criar_copia_com_sufixo(): void
    {
        $this->conectarMercadoLivre();

        $vivo = Product::factory()->create(['sku' => 'ML-'.self::ANUNCIO]);
        $this->fiscal($vivo);

        $produto = app(MercadoLivreDriver::class)->autoImportProduct(self::ANUNCIO, 1);

        $this->assertSame($vivo->id, $produto->id);
        $this->assertSame(0, Product::query()->where('sku', 'like', 'ML-'.self::ANUNCIO.'-%')->count(), 'não pode nascer cópia com sufixo');
    }

    public function test_auto_import_reaproveita_o_produto_do_vinculo_vivo(): void
    {
        $this->conectarMercadoLivre();

        $vivo = Product::factory()->create(['sku' => 'ORG-GAVETA-0001']);
        $this->vincular($vivo);

        $produto = app(MercadoLivreDriver::class)->autoImportProduct(self::ANUNCIO, 1);

        $this->assertSame($vivo->id, $produto->id);
        $this->assertSame(1, Product::query()->count());
    }

    public function test_produto_novo_herda_os_dados_fiscais_do_irmao_excluido_do_mesmo_anuncio(): void
    {
        $this->conectarMercadoLivre();

        $antigo = Product::factory()->create(['sku' => 'ML-'.self::ANUNCIO]);
        $this->fiscal($antigo);
        $this->vincular($antigo);
        $antigo->delete();

        $produto = app(MercadoLivreDriver::class)->autoImportProduct(self::ANUNCIO, 1);

        $this->assertNotSame($antigo->id, $produto->id);
        $this->assertTrue($antigo->fresh()->trashed(), 'o excluído continua excluído');
        $this->assertSame('39249000', $produto->fresh()->fiscalData?->ncm, 'nasce com o NCM do irmão');
        $this->assertSame('5102', $produto->fresh()->fiscalData?->cfop);
    }

    public function test_variacao_nova_nao_reaproveita_o_produto_de_outra_variacao(): void
    {
        $outraVariacao = Product::factory()->create(['sku' => 'ML-'.self::ANUNCIO]);
        $this->vincular($outraVariacao, '111');

        $this->assertNull(ProdutoDoAnuncio::existente(MarketplaceAccount::CHANNEL_MERCADO_LIVRE, self::ANUNCIO, '222'));
        $this->assertNull(ProdutoDoAnuncio::porSkuSintetico('ML-'.self::ANUNCIO, '222'));
    }

    public function test_pedido_do_canal_usa_o_produto_vivo_quando_o_primeiro_vinculo_e_de_produto_excluido(): void
    {
        Queue::fake();

        $excluido = Product::factory()->create(['sku' => 'RL10-ANTIGO']);
        $this->vincular($excluido);
        $excluido->delete();

        $vivo = Product::factory()->create(['sku' => 'ML-'.self::ANUNCIO, 'stock' => 5]);
        $this->vincular($vivo);

        $order = app(OrderImportService::class)->importNormalized(MarketplaceAccount::CHANNEL_MERCADO_LIVRE, [
            'external_order_id' => '2000000000006111',
            'status' => Order::STATUS_PAID,
            'channel_status' => 'paid',
            'buyer_name' => 'Cliente Teste',
            'buyer_document' => null,
            'buyer_phone' => null,
            'buyer_email' => null,
            'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X',
            'shipping_number' => '1',
            'shipping_complement' => null,
            'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo',
            'shipping_state' => 'SP',
            'subtotal' => 59.90,
            'shipping_cost' => 0,
            'total' => 59.90,
            'items' => [
                ['external_id' => self::ANUNCIO, 'external_model_id' => null, 'unit_price' => 59.90, 'quantity' => 1],
            ],
        ], dispatchShippingConfirmation: false);

        $this->assertSame($vivo->id, $order->items()->first()->product_id);
        $this->assertSame(2, Product::withTrashed()->count(), 'nenhum produto novo');
    }
}
