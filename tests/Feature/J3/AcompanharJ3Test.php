<?php

namespace Tests\Feature\J3;

use App\Models\User;
use App\Modules\Admin\Models\AlertaAdmin;
use App\Modules\Checkout\Jobs\EnviarEmailPedidoEnviadoJob;
use App\Modules\Checkout\Jobs\SendOrderDeliveredWhatsAppJob;
use App\Modules\Checkout\Jobs\SendOrderShippedWhatsAppJob;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\ChannelShipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** Status da J3 refletido no pedido do site (11/12/2026, caso #5556). */
class AcompanharJ3Test extends TestCase
{
    use RefreshDatabase;

    private const RASTREIO = 'J32600467767';

    private ?array $status = null;

    private int $consultas = 0;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Cache::flush();
        config([
            'services.j3.api_key' => 'chave',
            'services.j3.base_url' => 'https://j3.test',
            'services.j3.webhook_secret' => 'segredo-j3',
        ]);
        Http::fake([
            'j3.test/api/auth/*' => Http::response(['accessToken' => 'jwt']),
            'j3.test/api/orders/status/*' => function () {
                $this->consultas++;

                return $this->status === null ? Http::response(['message' => 'não achei'], 404) : Http::response($this->status);
            },
            'j3.test/api/store/update' => Http::response(['success' => true, 'message' => null, 'error' => null]),
        ]);
    }

    private function pedido(string $status = Order::STATUS_PAID): Order
    {
        $order = Order::create([
            'user_id' => User::factory()->create()->id, 'status' => $status, 'origin' => Order::ORIGIN_STORE,
            'external_order_id' => '261211SEL', 'shipping_name' => 'Selma Teste', 'shipping_phone' => '11999990000',
            'shipping_zip' => '03187-040', 'shipping_street' => 'Rua X', 'shipping_number' => '20',
            'shipping_neighborhood' => 'Mooca', 'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'shipping_cost' => 0, 'subtotal' => 178.59, 'total' => 178.59,
        ]);
        ChannelShipment::create([
            'order_id' => $order->id, 'channel' => Order::ORIGIN_STORE, 'tracking_code' => self::RASTREIO,
            'j3_tracking_number' => self::RASTREIO, 'external_shipment_id' => '261211SEL',
            'shipping_method' => 'J3 Flex', 'status' => 'label_ready',
        ]);

        return $order;
    }

    private function historico(array $passos): array
    {
        $anterior = 'Pending';
        $h = [];
        foreach ($passos as $novo => $quando) {
            $h[] = ['previousStatus' => $anterior, 'newStatus' => $novo, 'timestamp' => $quando];
            $anterior = $novo;
        }

        return ['status' => $anterior, 'statusCode' => 0, 'subStatus' => null, 'history' => $h];
    }

    public function test_coletado_vira_enviado_com_email_e_whatsapp(): void
    {
        $this->travel(0)->seconds();
        $order = $this->pedido();
        $this->status = $this->historico(['Collected' => now()->subHour()->utc()->toIso8601String()]);

        $this->artisan('j3:acompanhar')->assertSuccessful();

        $this->assertSame(Order::STATUS_SHIPPED, $order->fresh()->status);
        $this->assertNotNull(ChannelShipment::first()->channel_shipped_at);
        $this->assertSame('Collected', ChannelShipment::first()->channel_status);
        Queue::assertPushed(EnviarEmailPedidoEnviadoJob::class, fn ($j) => $j->orderId === $order->id);
        Queue::assertPushed(SendOrderShippedWhatsAppJob::class, fn ($j) => $j->orderId === $order->id);
        Queue::assertNotPushed(SendOrderDeliveredWhatsAppJob::class);
    }

    public function test_entregue_conclui_com_a_hora_da_j3_e_avisa_no_whatsapp(): void
    {
        $order = $this->pedido();
        $entregue = now()->subMinutes(20)->startOfSecond();
        $this->status = $this->historico([
            'Collected' => now()->subHours(5)->utc()->toIso8601String(),
            'Delivering' => now()->subHour()->utc()->toIso8601String(),
            'Delivered' => $entregue->copy()->utc()->toIso8601String(),
        ]);

        $this->artisan('j3:acompanhar')->assertSuccessful();

        $order->refresh();
        $this->assertSame(Order::STATUS_COMPLETED, $order->status);
        $this->assertSame($entregue->toDateTimeString(), $order->entregue_em->toDateTimeString());
        $this->assertNotNull(ChannelShipment::first()->channel_delivered_at);
        Queue::assertPushed(SendOrderDeliveredWhatsAppJob::class, fn ($j) => $j->orderId === $order->id);

        // Entregue não é consultado de novo.
        $antes = $this->consultas;
        $this->artisan('j3:acompanhar')->assertSuccessful();
        $this->assertSame($antes, $this->consultas);
    }

    public function test_entrega_antiga_conclui_sem_whatsapp(): void
    {
        $order = $this->pedido();
        $this->status = $this->historico(['Collected' => now()->subDays(6)->utc()->toIso8601String(), 'Delivered' => now()->subDays(5)->utc()->toIso8601String()]);

        $this->artisan('j3:acompanhar')->assertSuccessful();

        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        Queue::assertNotPushed(SendOrderDeliveredWhatsAppJob::class);
    }

    public function test_pendente_na_j3_nao_muda_o_pedido(): void
    {
        $order = $this->pedido();
        $this->status = ['status' => 'Pending', 'statusCode' => 1, 'subStatus' => null, 'history' => []];

        $this->artisan('j3:acompanhar')->assertSuccessful();

        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_falha_na_entrega_abre_alerta_no_admin(): void
    {
        $order = $this->pedido(Order::STATUS_SHIPPED);
        $this->status = $this->historico(['Collected' => now()->subHours(3)->utc()->toIso8601String(), 'FailedDelivery' => now()->subHour()->utc()->toIso8601String()]);

        $this->artisan('j3:acompanhar')->assertSuccessful();

        $this->assertSame(Order::STATUS_SHIPPED, $order->fresh()->status);
        $alerta = AlertaAdmin::query()->where('tipo', 'j3_entrega')->first();
        $this->assertNotNull($alerta);
        $this->assertStringContainsString("#{$order->id}", $alerta->titulo);
    }

    public function test_webhook_com_segredo_errado_da_404_e_nao_consulta(): void
    {
        $this->pedido();
        $this->status = $this->historico(['Delivered' => now()->utc()->toIso8601String()]);

        $this->postJson('/api/j3/webhook/errado', ['trackingNumber' => self::RASTREIO])->assertNotFound();

        $this->assertSame(0, $this->consultas);
    }

    public function test_webhook_le_o_rastreio_e_confere_o_status_na_api(): void
    {
        $order = $this->pedido();
        $this->status = $this->historico(['Collected' => now()->subHours(2)->utc()->toIso8601String(), 'Delivered' => now()->subMinutes(5)->utc()->toIso8601String()]);

        // Corpo diz "Pending", mas vale o que a API da J3 responde.
        $this->postJson('/api/j3/webhook/segredo-j3', ['data' => ['order' => ['trackingNumber' => self::RASTREIO, 'status' => 'Pending']]])
            ->assertOk()->assertJsonPath("resultados.{$order->id}", 'entregues');

        $this->assertSame(1, $this->consultas);
        $this->assertSame(Order::STATUS_COMPLETED, $order->fresh()->status);
        Queue::assertPushed(SendOrderDeliveredWhatsAppJob::class);
    }

    public function test_webhook_sem_rastreio_conhecido_responde_ok(): void
    {
        $this->getJson('/api/j3/webhook/segredo-j3')->assertOk();
        $this->postJson('/api/j3/webhook/segredo-j3', ['teste' => true])->assertOk();
        $this->postJson('/api/j3/webhook/segredo-j3', ['trackingNumber' => 'OUTRO123'])->assertOk()->assertJsonPath('resultados', []);
        $this->assertSame(0, $this->consultas);
    }

    public function test_cadastrar_webhook_manda_a_url_para_a_loja_da_j3(): void
    {
        $this->artisan('j3:cadastrar-webhook')->assertSuccessful();

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/api/store/update') && $r->method() === 'PATCH'
            && $r['document'] === '65604590000107'
            && str_ends_with($r['orderStatusWebhookUrl'], '/api/j3/webhook/segredo-j3'));
    }

    public function test_aviso_de_entregue_diz_qual_transportadora_entregou(): void
    {
        $order = $this->pedido();
        $this->assertSame('J3', \App\Modules\Checkout\Jobs\SendOrderDeliveredWhatsAppJob::transportadora($order));

        ChannelShipment::query()->delete();
        $this->assertSame('Correios', \App\Modules\Checkout\Jobs\SendOrderDeliveredWhatsAppJob::transportadora($order));

        foreach (['.Package' => 'Jadlog', 'JeT Standard' => 'J&T Express', 'SEDEX' => 'Correios', 'PAC' => 'Correios', 'Loggi Express' => 'Loggi'] as $servico => $esperado) {
            \App\Modules\Marketplace\Models\MelhorEnvioEnvio::query()->updateOrCreate(['order_id' => $order->id], ['status' => 'gerada', 'servico' => $servico]);
            $this->assertSame($esperado, \App\Modules\Checkout\Jobs\SendOrderDeliveredWhatsAppJob::transportadora($order->fresh()), $servico);
        }
    }
}
