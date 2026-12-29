<?php

namespace Tests\Feature\Magalu;

use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\CancelamentoDoPedido;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Support\OrderImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use App\Models\User;
use App\Notifications\OrderImportFailedNotification;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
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
        $this->pedidoLocal('333');

        $import = $this->mock(OrderImportService::class);
        $import->shouldReceive('import')->once()->with('magalu', 'uuid-nova-aprovada', true)->andReturnNull();
        $import->shouldReceive('import')->once()->with('magalu', 'uuid-nova-faturada', true)->andReturnNull();

        $this->artisan('orders:sync-magalu')->assertSuccessful();
    }

    private function pedidoLocal(string $codigo, string $status = 'paid'): Order
    {
        return Order::query()->forceCreate(['origin' => 'magalu', 'external_order_id' => $codigo, 'status' => $status, 'shipping_name' => 'X', 'shipping_phone' => 'x', 'shipping_zip' => '0', 'shipping_street' => 'x', 'shipping_number' => '1', 'shipping_neighborhood' => 'x', 'shipping_city' => 'x', 'shipping_state' => 'SP', 'subtotal' => 1, 'shipping_cost' => 0, 'total' => 1]);
    }

    /** Regra do Lira 22/12: cancelou na Magalu, cancela no KZ (e a nota pelo fluxo normal). */
    public function test_cancelada_na_magalu_com_pedido_aberto_no_kz_e_relida_para_cancelar(): void
    {
        $this->fakeLista([
            $this->entrega('uuid-cancelada-aberta', '111', 'cancelled'),
            $this->entrega('uuid-cancelada-ja-cancelada', '222', 'cancelled'),
            $this->entrega('uuid-cancelada-nunca-entrou', '333', 'cancelled'),
        ]);
        $this->pedidoLocal('111');
        $this->pedidoLocal('222', 'cancelled');

        $import = $this->mock(OrderImportService::class);
        $import->shouldReceive('import')->once()->with('magalu', 'uuid-cancelada-aberta', true)->andReturnNull();
        $cancelamento = $this->mock(CancelamentoDoPedido::class);
        $cancelamento->shouldReceive('cancelar')->once()->andReturn(['ok' => true, 'erro' => null, 'avisos' => []]);

        $this->artisan('orders:sync-magalu')->assertSuccessful();
    }

    /**
     * 29/12/2026: #6349–#6352 (comprados 18–21/12) foram cancelados pela
     * Magalu e seguiram pagos no KoraSync: a janela de 7 dias não os via e a
     * releitura pela API dava 403. Agora a janela recua até o pedido aberto
     * mais antigo e, se a releitura falhar, cancela pelo fluxo do admin.
     */
    public function test_cancelado_na_magalu_fora_da_janela_e_com_api_bloqueada_e_cancelado_no_kz(): void
    {
        $this->travelTo('2026-12-29 15:00:00');
        MarketplaceAccount::query()->where('channel', 'magalu')->update(['token_expires_at' => now()->addHour()]);
        $velho = $this->pedidoLocal('1596570117865318');
        $velho->forceFill(['created_at' => '2026-12-20 17:26:41'])->save();

        $this->fakeLista([
            $this->entrega('uuid-velha-cancelada', '1596570117865318', 'cancelled', '2026-12-20T20:26:41Z'),
            $this->entrega('uuid-velha-aprovada', '999', 'approved', '2026-12-19T10:00:00Z'),
        ]);

        $import = $this->mock(OrderImportService::class);
        $import->shouldReceive('import')->once()->with('magalu', 'uuid-velha-cancelada', true)->andThrow(new RuntimeException('HTTP 403 Akamai'));
        $import->shouldNotReceive('import')->with('magalu', 'uuid-velha-aprovada', true);

        $this->artisan('orders:sync-magalu --dias=7')->assertSuccessful();

        $this->assertSame(Order::STATUS_CANCELLED, $velho->fresh()->status);
        $this->assertStringContainsString('Magalu', (string) $velho->fresh()->motivo_cancelamento);
    }

    public function test_lista_pode_vir_de_arquivo_quando_a_vps_esta_bloqueada(): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://api.magalu.com/*' => Http::response('bloqueado', 403)]);
        $pedido = $this->pedidoLocal('1596870117980487');
        $arquivo = tempnam(sys_get_temp_dir(), 'mgl');
        file_put_contents($arquivo, json_encode(['results' => [$this->entrega('uuid-arquivo', '1596870117980487', 'cancelled')]]));

        $import = $this->mock(OrderImportService::class);
        $import->shouldReceive('import')->once()->andThrow(new RuntimeException('HTTP 403'));

        $this->artisan('orders:sync-magalu', ['--entregas' => $arquivo])->assertSuccessful();

        $this->assertSame(Order::STATUS_CANCELLED, $pedido->fresh()->status);
        @unlink($arquivo);
    }

    /** Fluxo real: entrega cancelada na Magalu cancela o pedido e dispara o cancelamento da NF-e. */
    public function test_cancelamento_da_magalu_cancela_o_pedido_e_dispara_o_cancelamento_da_nota(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        $pedido = $this->pedidoLocal('1596870117980487');
        $entrega = $this->entrega('2d7c3049-b69d-49e9-8f7c-8042ffe2f9a0', '1596870117980487', 'cancelled') + ['amounts' => ['total' => 5597, 'normalizer' => 100], 'items' => []];

        Http::preventStrayRequests();
        Http::fake([
            'https://api.magalu.com/seller/v1/deliveries/*' => Http::response($entrega),
            'https://api.magalu.com/seller/v1/orders*' => Http::response(['results' => []]),
        ]);

        app(OrderImportService::class)->import('magalu', '2d7c3049-b69d-49e9-8f7c-8042ffe2f9a0');

        $this->assertSame(Order::STATUS_CANCELLED, $pedido->fresh()->status);
        $this->assertSame(1, Order::query()->where('origin', 'magalu')->count());
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Modules\Fiscal\Jobs\CancelarNotaDoPedidoCanceladoJob::class, fn ($job) => true);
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

    public function test_403_da_vps_na_listagem_nunca_manda_email(): void
    {
        config(['services.magalu.alerta_email' => true, 'services.alerts.email' => 'alerta@example.com']);
        Notification::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.magalu.com/*' => Http::response('<html>Access Denied</html>', 403)]);
        $this->mock(OrderImportService::class)->shouldNotReceive('import');

        for ($i = 0; $i < 8; $i++) {
            $this->artisan('orders:sync-magalu')->assertFailed();
            $this->travel(70)->minutes();
        }

        Notification::assertNothingSent();
    }

    public function test_email_da_magalu_desligado_por_padrao(): void
    {
        config(['services.alerts.email' => 'alerta@example.com']);
        User::factory()->create(['role' => User::ROLE_ADMIN]);
        Notification::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.magalu.com/*' => Http::response('erro', 500)]);

        for ($i = 0; $i < 3; $i++) {
            $this->artisan('orders:sync-magalu')->assertFailed();
            $this->travel(70)->minutes();
        }

        Notification::assertNothingSent();
    }

    public function test_email_da_magalu_volta_com_a_flag_ligada(): void
    {
        config(['services.magalu.alerta_email' => true, 'services.alerts.email' => 'alerta@example.com']);
        Notification::fake();
        Http::preventStrayRequests();
        Http::fake(['https://api.magalu.com/*' => Http::response('erro', 500)]);

        $this->artisan('orders:sync-magalu')->assertFailed();
        $this->travel(40)->minutes();
        $this->artisan('orders:sync-magalu')->assertFailed();

        Notification::assertSentOnDemand(OrderImportFailedNotification::class);
    }

    public function test_esta_agendado(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('orders:sync-magalu');
        $this->assertTrue(true);
        Mockery::close();
    }
}
