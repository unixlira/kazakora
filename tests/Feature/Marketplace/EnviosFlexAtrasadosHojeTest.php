<?php

namespace Tests\Feature\Marketplace;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Support\FlexControlService;
use App\Notifications\FlexShipmentAlertNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Envios Flex em 21/12: só os atrasados do dia no sino, no menu e na aba
 * padrão; com o app KoraFlex desligado, nada de bipar.
 */
class EnviosFlexAtrasadosHojeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        config([
            'services.koraflex.app_ativo' => false,
            'services.koraflex.rota_ate' => '17:00',
            'services.koraflex.entrega_ate' => '21:00',
            'services.koraflex.cutoff' => '12:00',
        ]);
        Cache::flush();
    }

    private function envio(array $envio = [], array $pedido = []): ChannelShipment
    {
        static $n = 0;
        $n++;

        $order = Order::create([
            'status' => $pedido['status'] ?? Order::STATUS_PAID,
            'origin' => Order::ORIGIN_MERCADO_LIVRE,
            'external_order_id' => 'VENDA-'.$n,
            'shipping_name' => 'Cliente Flex',
            'shipping_phone' => '11999999999',
            'shipping_zip' => '06010170',
            'shipping_street' => 'Rua Teste',
            'shipping_number' => '1',
            'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'Osasco',
            'shipping_state' => 'SP',
            'subtotal' => 100,
            'total' => 100,
        ]);
        $order->forceFill(array_diff_key($pedido, ['status' => 1]))->save();
        $order->items()->create(['product_name' => 'Travesseiro', 'product_price' => 100, 'quantity' => 1, 'subtotal' => 100]);

        return ChannelShipment::create(array_merge([
            'order_id' => $order->id,
            'channel' => 'mercado_livre',
            'external_shipment_id' => (string) (900000 + $n),
            'shipping_method' => ChannelShipment::METHOD_FLEX,
            'status' => ChannelShipment::STATUS_LABEL_DOWNLOADED,
            'channel_status' => 'ready_to_ship',
            'channel_substatus' => 'printed',
        ], $envio));
    }

    private function sino(): int
    {
        return $this->admin->notifications()->where('type', FlexShipmentAlertNotification::class)->count();
    }

    public function test_app_desligado_nao_alerta_nem_cobra_envio_nao_bipado(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00'));
        $controle = app(FlexControlService::class);

        // Entregue no ML sem nunca passar pelo KoraFlex.
        $entregue = $this->envio([
            'channel_status' => 'delivered', 'channel_substatus' => null,
            'channel_shipped_at' => Carbon::parse('2026-12-20 15:30'),
            'channel_delivered_at' => Carbon::parse('2026-12-20 18:00'),
            'promised_delivery_on' => '2026-12-20',
        ], ['created_at' => Carbon::parse('2026-12-20 09:00')]);

        // Venda de anteontem que não saiu (era o "Deveria ter saído", que tocava o sino).
        $parado = $this->envio(['promised_delivery_on' => '2026-12-19'], ['created_at' => Carbon::parse('2026-12-19 08:00')]);

        foreach ([$entregue, $parado] as $envio) {
            $controle->reavaliar($envio);
            $envio->refresh();
            $this->assertNull($envio->flex_alerts, 'app desligado: nada de alerta por não bipar');
            $this->assertFalse($controle->precisaJustificar($envio));
            $this->assertFalse($controle->linha($envio)['koraflex']['bipada']);
        }

        $this->assertSame(0, $this->sino());
        $this->assertSame(0, $controle->contagemDeAlertas());

        $this->actingAs($this->admin)
            ->get('/admin/envios-flex?aba=entregues&mes=2026-12')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('appAtivo', false)
                ->where('resumo.naFilaSemBipar', 0)
                ->where('resumo.entreguesSemBipar', 0)
                ->where('linhas.0.koraflex.precisaJustificar', false));
    }

    public function test_atrasado_de_hoje_alerta_e_notifica_uma_vez_so(): void
    {
        $controle = app(FlexControlService::class);
        $envio = $this->envio(['promised_delivery_on' => '2026-12-21'], ['created_at' => Carbon::parse('2026-12-19 18:04')]);

        // Antes da hora limite da rota ainda não está atrasado.
        Carbon::setTestNow(Carbon::parse('2026-12-21 16:30:00'));
        $controle->reavaliar($envio->refresh());
        $this->assertNull($envio->refresh()->flex_alerts);
        $this->assertSame(0, $this->sino());

        // 17:30 sem rota no ML: atrasado hoje.
        Carbon::setTestNow(Carbon::parse('2026-12-21 17:30:00'));
        Cache::flush();
        $controle->reavaliar($envio->refresh());
        $this->assertSame([FlexControlService::ALERTA_ATRASADO_HOJE], $envio->refresh()->flex_alerts);
        $this->assertSame(1, $this->sino());

        $controle->reavaliar($envio->refresh());
        $controle->reavaliar($envio->refresh());
        $this->assertSame(1, $this->sino(), 'uma notificação por envio, uma vez');

        $notificacao = $this->admin->notifications()->first();
        $this->assertSame(FlexControlService::ALERTA_ATRASADO_HOJE, $notificacao->data['codigo']);

        $this->assertSame(1, $controle->contagemDeAlertas());

        $this->actingAs($this->admin)
            ->get('/admin/envios-flex')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('filtros.aba', 'atrasados')
                ->where('resumo.atrasadosHoje', 1)
                ->has('linhas', 1)
                ->where('linhas.0.pedido', $envio->order_id)
                ->where('linhas.0.atrasadoHoje', true));
    }

    public function test_ml_marcando_atrasado_ou_entrega_sem_sucesso_conta_cedo(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 11:00:00'));
        $controle = app(FlexControlService::class);

        $atrasadoMl = $this->envio(['promised_delivery_on' => '2026-12-21', 'channel_status' => 'shipped', 'channel_substatus' => 'delayed',
            'channel_shipped_at' => Carbon::parse('2026-12-21 09:00')]);
        $semSucesso = $this->envio(['promised_delivery_on' => '2026-12-21', 'channel_status' => 'not_delivered', 'channel_substatus' => 'receiver_absent',
            'channel_shipped_at' => Carbon::parse('2026-12-21 08:00'), 'channel_not_delivered_at' => Carbon::parse('2026-12-21 10:40')]);
        $noPrazo = $this->envio(['promised_delivery_on' => '2026-12-21', 'channel_status' => 'shipped', 'channel_substatus' => 'out_for_delivery',
            'channel_shipped_at' => Carbon::parse('2026-12-21 09:00')]);
        $cancelada = $this->envio(['promised_delivery_on' => '2026-12-21', 'channel_status' => 'cancelled', 'channel_substatus' => 'delayed'],
            ['status' => Order::STATUS_CANCELLED]);

        $this->assertNotNull($controle->atrasoDeHoje($atrasadoMl));
        $this->assertNotNull($controle->atrasoDeHoje($semSucesso));
        $this->assertNull($controle->atrasoDeHoje($noPrazo));
        $this->assertNull($controle->atrasoDeHoje($cancelada));

        // Em rota e não entregue até 21:00.
        $this->assertNotNull($controle->atrasoDeHoje($noPrazo, Carbon::parse('2026-12-21 21:05')));

        $this->assertSame(2, $controle->contagemDeAlertas());
    }

    public function test_atrasado_de_ontem_nao_conta_hoje(): void
    {
        $controle = app(FlexControlService::class);
        $envio = $this->envio(['promised_delivery_on' => '2026-12-20'], ['created_at' => Carbon::parse('2026-12-19 18:00')]);

        Carbon::setTestNow(Carbon::parse('2026-12-20 18:00:00'));
        $controle->reavaliar($envio->refresh());
        $this->assertSame(1, $controle->contagemDeAlertas());
        $this->assertSame(1, $this->sino());

        // Virou o dia: sai do menu e da aba padrão, mesmo sem a rotina rodar.
        Carbon::setTestNow(Carbon::parse('2026-12-21 08:00:00'));
        $this->assertNull($controle->atrasoDeHoje($envio->refresh()));
        $this->assertSame(0, $controle->contagemDeAlertas());

        $this->actingAs($this->admin)
            ->get('/admin/envios-flex')
            ->assertInertia(fn ($page) => $page->where('resumo.atrasadosHoje', 0)->has('linhas', 0));

        $controle->reavaliar($envio->refresh());
        $this->assertSame(1, $this->sino(), 'não avisa de novo no dia seguinte');
    }

    public function test_app_ligado_mantem_bipar_e_justificar_como_antes(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-21 10:00:00'));
        $controle = app(FlexControlService::class);

        $envio = $this->envio([
            'channel_status' => 'delivered', 'channel_substatus' => null,
            'channel_shipped_at' => Carbon::parse('2026-12-20 15:30'),
            'channel_delivered_at' => Carbon::parse('2026-12-20 18:00'),
            'promised_delivery_on' => '2026-12-20',
        ], ['created_at' => Carbon::parse('2026-12-20 09:00')]);

        $controle->reavaliar($envio);
        $this->assertNull($envio->refresh()->flex_alerts);

        config(['services.koraflex.app_ativo' => true]);

        $this->assertTrue($controle->precisaJustificar($envio));
        $controle->reavaliar($envio->refresh());
        $this->assertSame(['entregue_sem_bipar'], $envio->refresh()->flex_alerts);
        $this->assertSame(0, $this->sino(), 'só o atrasado do dia vai pro sino');

        $envio->order->forceFill(['collected_at' => Carbon::parse('2026-12-20 14:00')])->save();
        $this->assertTrue($controle->bipada($envio->order->refresh()));
        $codigos = array_column($controle->alertas($envio->refresh()), 'codigo');
        $this->assertContains('sem_comprovante', $codigos, 'retirada sem foto volta a aparecer com o app ligado');
    }

    public function test_limpar_sino_apaga_so_o_que_nao_e_atraso_do_dia(): void
    {
        $pedido = $this->envio()->order;

        $this->admin->notify(new FlexShipmentAlertNotification($pedido, 'Deveria ter saído e ainda não saiu', 'antigo'));
        $this->admin->notify(new FlexShipmentAlertNotification($pedido, 'Atrasado hoje', 'novo', FlexControlService::ALERTA_ATRASADO_HOJE));

        $this->artisan('flex:limpar-sino', ['--seco' => true])->assertSuccessful();
        $this->assertSame(2, DatabaseNotification::query()->count(), 'seco não apaga');

        $this->artisan('flex:limpar-sino')->assertSuccessful();
        $this->assertSame(1, DatabaseNotification::query()->count());
        $this->assertSame(FlexControlService::ALERTA_ATRASADO_HOJE, DatabaseNotification::query()->first()->data['codigo']);
    }
}
