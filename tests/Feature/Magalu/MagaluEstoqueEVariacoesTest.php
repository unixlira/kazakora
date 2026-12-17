<?php

namespace Tests\Feature\Magalu;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Support\StockManager;
use App\Modules\Marketplace\Drivers\MagaluDriver;
use App\Modules\Marketplace\Jobs\SyncMagaluStockJob;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\MarketplaceSkuAlias;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Modules\Marketplace\Support\MagaluEstoqueSync;
use App\Modules\Marketplace\Support\OrderImportService;
use App\Services\Magalu\Exceptions\MagaluException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MagaluEstoqueEVariacoesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.magalu.pausa_ms' => 0, 'services.magalu.sync_estoque_real' => false]);
    }

    private function conectar(): void
    {
        config(['services.magalu.client_id' => 'c', 'services.magalu.client_secret' => 's']);
        MarketplaceAccount::query()->create(['channel' => 'magalu', 'status' => 'connected', 'access_token' => 'tok', 'refresh_token' => 'r', 'token_expires_at' => now()->addHour()]);
    }

    /** Interruptor com as 8 variações da Magalu, como em produção. */
    private function interruptor(int $estoque = 93): Product
    {
        $produto = Product::factory()->create(['sku' => 'UTE-INT-SEM-TOU-PRE-0001', 'stock' => $estoque]);

        ProductChannelListing::query()->create(['product_id' => $produto->id, 'channel' => 'magalu', 'is_enabled' => true, 'status' => 'published', 'external_id' => 'TUYA-INTER-P-1']);

        foreach (['P', 'B'] as $cor) {
            foreach ([1, 2, 3, 4] as $n) {
                MarketplaceSkuAlias::query()->create(['channel' => 'magalu', 'external_sku' => "TUYA-INTER-{$cor}-{$n}", 'product_id' => $produto->id]);
            }
        }

        return $produto;
    }

    /** @return array<string, mixed> */
    private function pedido(string $sku, int $qtd = 2): array
    {
        return [
            'external_order_id' => 'MG-'.$sku, 'status' => Order::STATUS_PAID, 'channel_status' => 'approved',
            'buyer_name' => 'Cliente Teste', 'buyer_document' => null, 'buyer_phone' => null, 'buyer_email' => null,
            'shipping_zip' => '01000000', 'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_complement' => null,
            'shipping_neighborhood' => 'Centro', 'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 93.36, 'shipping_cost' => 0, 'total' => 93.36,
            'items' => [['external_id' => $sku, 'external_name' => 'Interruptor 3 Teclas Branco', 'unit_price' => 46.68, 'quantity' => $qtd]],
        ];
    }

    public function test_variacao_b3_resolve_o_produto_200_e_baixa_o_estoque(): void
    {
        Queue::fake();
        $produto = $this->interruptor(93);

        $order = app(OrderImportService::class)->importNormalized('magalu', $this->pedido('TUYA-INTER-B-3'), dispatchShippingConfirmation: false);

        $this->assertSame($produto->id, $order->items->first()->product_id);
        $this->assertSame(91, $produto->fresh()->stock);
        $this->assertSame(-2, StockMovement::query()->where('product_id', $produto->id)->where('type', StockMovement::TYPE_SALE)->sum('quantity'));
    }

    public function test_auto_import_da_magalu_acha_a_variacao_pelo_apelido(): void
    {
        $produto = $this->interruptor();

        $this->assertSame($produto->id, app(MagaluDriver::class)->autoImportProduct('TUYA-INTER-B-4')?->id);
        $this->assertNull(app(MagaluDriver::class)->autoImportProduct('TUYA-INTER-X-9'));
    }

    public function test_alvo_protecao_so_zera_e_modo_real_manda_o_estoque(): void
    {
        $this->assertSame(0, MagaluEstoqueSync::alvo(0, 32, false));
        $this->assertNull(MagaluEstoqueSync::alvo(10, 32, false));
        $this->assertNull(MagaluEstoqueSync::alvo(0, 0, false));
        $this->assertSame(10, MagaluEstoqueSync::alvo(10, 32, true));
        $this->assertNull(MagaluEstoqueSync::alvo(10, 10, true));
        $this->assertSame(0, MagaluEstoqueSync::alvo(-3, 5, true));
    }

    public function test_zerou_no_kz_zera_todas_as_variacoes_na_magalu(): void
    {
        $this->conectar();
        $produto = $this->interruptor(2);
        $outro = Product::factory()->create(['sku' => 'OUTRO-1', 'stock' => 0]);

        $skus = ['TUYA-INTER-P-1', 'TUYA-INTER-P-2', 'TUYA-INTER-P-3', 'TUYA-INTER-P-4', 'TUYA-INTER-B-1', 'TUYA-INTER-B-2', 'TUYA-INTER-B-3', 'TUYA-INTER-B-4', 'OUTRO-1'];
        Http::preventStrayRequests();
        Http::fake([
            'https://api.magalu.com/seller/v1/portfolios/skus*' => Http::response(['results' => array_map(fn ($s) => ['sku' => $s, 'active' => true], $skus)]),
            'https://api.magalu.com/seller/v1/portfolios/stocks/*' => Http::response([], 202),
        ]);

        // Venda das 2 últimas unidades: o job sai e zera as 8 variações.
        app(StockManager::class)->adjust($produto, -2, StockMovement::TYPE_SALE, 'teste');

        $enviados = collect(Http::recorded())->map(fn ($par) => $par[0])->filter(fn (Request $r) => $r->method() === 'POST');
        $this->assertCount(8, $enviados);
        $this->assertTrue($enviados->every(fn (Request $r) => $r['quantity'] === 0 && $r['type'] === 'AVAILABLE' && $r['channel']['id'] === '9fe0d853-732b-4e4a-a0b0-cff988ed043d'));
        $this->assertTrue($enviados->contains(fn (Request $r) => str_ends_with($r->url(), '/stocks/TUYA-INTER-B-3')));
        $this->assertFalse($enviados->contains(fn (Request $r) => str_ends_with($r->url(), '/stocks/OUTRO-1')));
    }

    public function test_protecao_nao_mexe_quando_o_estoque_so_diminui(): void
    {
        $this->conectar();
        Queue::fake();
        $produto = $this->interruptor(10);

        app(StockManager::class)->adjust($produto, -1, StockMovement::TYPE_SALE, 'teste');
        Queue::assertNotPushed(SyncMagaluStockJob::class);

        app(StockManager::class)->adjust($produto, -9, StockMovement::TYPE_SALE, 'teste');
        Queue::assertPushed(SyncMagaluStockJob::class, fn ($job) => $job->antes === 9 && $job->depois === 0);

        app(StockManager::class)->adjust($produto, 5, StockMovement::TYPE_RESTOCK, 'reposição');
        Queue::assertPushed(SyncMagaluStockJob::class, fn ($job) => $job->antes === 0 && $job->depois === 5);
    }

    public function test_sem_magalu_conectada_nao_dispara_nada(): void
    {
        Queue::fake();
        $produto = $this->interruptor(1);

        app(StockManager::class)->adjust($produto, -1, StockMovement::TYPE_SALE, 'teste');

        Queue::assertNotPushed(SyncMagaluStockJob::class);
    }

    public function test_comando_simular_nao_envia_e_real_envia(): void
    {
        $this->conectar();
        Product::factory()->create(['sku' => 'ZERADO-1', 'stock' => 0]);
        Product::factory()->create(['sku' => 'TEM-10', 'stock' => 10]);

        Http::preventStrayRequests();
        Http::fake([
            'https://api.magalu.com/seller/v1/portfolios/skus*' => Http::response(['results' => [['sku' => 'ZERADO-1', 'active' => true], ['sku' => 'TEM-10', 'active' => true], ['sku' => 'SEM-KZ', 'active' => true]]]),
            'https://api.magalu.com/seller/v1/portfolios/stocks/*' => function (Request $r) {
                return $r->method() === 'GET'
                    ? Http::response(['results' => [['type' => 'AVAILABLE', 'quantity' => 32]]])
                    : Http::response([], 202);
            },
        ]);

        $this->artisan('magalu:sync-estoque', ['--simular' => true])->assertSuccessful();
        $this->assertFalse(collect(Http::recorded())->contains(fn ($par) => $par[0]->method() !== 'GET'));

        $this->artisan('magalu:sync-estoque')->assertSuccessful();
        $posts = collect(Http::recorded())->map(fn ($par) => $par[0])->filter(fn (Request $r) => $r->method() === 'POST')->values();
        $this->assertCount(1, $posts);
        $this->assertStringEndsWith('/stocks/ZERADO-1', $posts[0]->url());
        $this->assertSame(0, $posts[0]['quantity']);

        $this->artisan('magalu:sync-estoque', ['--real' => true])->assertSuccessful();
        $posts = collect(Http::recorded())->map(fn ($par) => $par[0])->filter(fn (Request $r) => $r->method() === 'POST')->values();
        $this->assertCount(3, $posts);
        $this->assertSame(10, $posts[2]['quantity']);
    }

    public function test_post_recusado_cai_no_patch(): void
    {
        $this->conectar();
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => $r->method() === 'POST' ? Http::response(['message' => 'already exists'], 409) : Http::response([], 202));

        app(MagaluEstoqueSync::class)->enviar('TUYA-INTER-B-3', 7);

        Http::assertSent(fn (Request $r) => $r->method() === 'PATCH' && $r['quantity'] === 7);
    }

    public function test_patch_409_com_a_mesma_quantidade_nao_e_erro(): void
    {
        $this->conectar();
        Http::preventStrayRequests();
        Http::fake(fn (Request $r) => match ($r->method()) {
            'GET' => Http::response(['results' => [['type' => 'AVAILABLE', 'quantity' => 0]]]),
            default => Http::response(['message' => 'Stock cannot be saved because it already exists'], 409),
        });

        app(MagaluEstoqueSync::class)->enviar('TUYA-INTER-B-3', 0);

        $this->expectException(MagaluException::class);
        app(MagaluEstoqueSync::class)->enviar('TUYA-INTER-B-3', 5);
    }
}
