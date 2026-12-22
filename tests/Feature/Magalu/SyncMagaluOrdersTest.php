<?php

namespace Tests\Feature\Magalu;

use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Support\OrderImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Varredura da Magalu (22/12/2026): 4 vendas aprovadas ficaram só no painel
 * da Magalu porque não havia webhook nem cron. Só entra o que é aprovado ou
 * faturado e ainda não existe no admin.
 */
class SyncMagaluOrdersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.magalu.client_id' => 'c', 'services.magalu.client_secret' => 's']);
        MarketplaceAccount::query()->create(['channel' => 'magalu', 'status' => 'connected', 'access_token' => 'tok', 'refresh_token' => 'r', 'token_expires_at' => now()->addHour()]);
        $this->travelTo('2026-12-22 12:00:00');
    }

    private function entrega(string $id, string $codigo, string $status, string $compra = '2026-12-21T20:14:54Z'): array
    {
        return ['id' => $id, 'code' => "LU-{$codigo}-1", 'status' => $status, 'purchased_at' => $compra, 'order' => ['code' => $codigo]];
    }

    private function fakeLista(array $entregas): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.magalu.com/seller/v1/deliveries?*' => Http::response(['results' => $entregas])]);
    }

    public function test_importa_so_aprovada_ou_faturada_que_ainda_nao_existe(): void
    {
        $this->fakeLista([
            $this->entrega('uuid-nova-aprovada', '111', 'approved'),
            $this->entrega('uuid-nova-faturada', '222', 'invoiced'),
            $this->entrega('uuid-ja-existe', '333', 'invoiced'),
            $this->entrega('uuid-cancelada', '444', 'cancelled'),
            $this->entrega('uuid-sem-pagamento', '555', 'new'),
            $this->entrega('uuid-velha', '666', 'approved', '2026-12-01T10:00:00Z'),
        ]);
        Order::query()->forceCreate(['origin' => 'magalu', 'external_order_id' => '333', 'status' => 'paid', 'shipping_name' => 'X', 'shipping_phone' => 'x', 'shipping_zip' => '0', 'shipping_street' => 'x', 'shipping_number' => '1', 'shipping_neighborhood' => 'x', 'shipping_city' => 'x', 'shipping_state' => 'SP', 'subtotal' => 1, 'shipping_cost' => 0, 'total' => 1]);

        $import = $this->mock(OrderImportService::class);
        $import->shouldReceive('import')->once()->with('magalu', 'uuid-nova-aprovada', true)->andReturnNull();
        $import->shouldReceive('import')->once()->with('magalu', 'uuid-nova-faturada', true)->andReturnNull();

        $this->artisan('orders:sync-magalu')->assertSuccessful();
    }

    public function test_simular_nao_importa_nada(): void
    {
        $this->fakeLista([$this->entrega('uuid-nova', '111', 'approved')]);
        $this->mock(OrderImportService::class)->shouldNotReceive('import');

        $this->artisan('orders:sync-magalu --simular')
            ->expectsOutputToContain('[simular] entraria: LU-111')
            ->assertSuccessful();
    }

    public function test_falha_de_uma_venda_nao_para_as_outras(): void
    {
        $this->fakeLista([$this->entrega('uuid-a', '111', 'approved'), $this->entrega('uuid-b', '222', 'approved')]);
        $import = $this->mock(OrderImportService::class);
        $import->shouldReceive('import')->with('magalu', 'uuid-a', true)->andThrow(new RuntimeException('SKU desconhecido'));
        $import->shouldReceive('import')->once()->with('magalu', 'uuid-b', true)->andReturnNull();

        $this->artisan('orders:sync-magalu')->expectsOutputToContain('LU-111: SKU desconhecido')->assertSuccessful();
    }

    public function test_listagem_fora_do_ar_falha_o_comando(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.magalu.com/*' => Http::response('erro', 500)]);
        $this->mock(OrderImportService::class)->shouldNotReceive('import');

        $this->artisan('orders:sync-magalu')->assertFailed();
    }

    public function test_esta_agendado(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('orders:sync-magalu');
        $this->assertTrue(true);
        Mockery::close();
    }
}
