<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Notifications\Push\TokensDoApp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

/**
 * Pedido do site pago depois de criado (pedido do Lira 04/12/2026, #4880:
 * boleto gerado em 01/12 e pago em 04/12 não contava hoje no KoraSync nem no
 * app de vendas): conta e aparece no dia do PAGAMENTO, sem mexer no
 * created_at.
 */
class PedidoPagoDepoisContaNoDiaDoPagamentoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-01 08:29:00'));
        Cache::flush();
        config([
            'services.meta_ads.access_token' => '',
            'services.meta_ads.ad_account_id' => '',
            'services.meta_ads.ferrakora_ad_account_id' => '',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pedido(array $atributos = []): Order
    {
        $order = Order::create(array_merge([
            'user_id' => User::factory()->create(['role' => User::ROLE_CUSTOMER])->id,
            'status' => Order::STATUS_AWAITING_PAYMENT,
            'origin' => Order::ORIGIN_STORE,
            'external_order_id' => 'PED-'.uniqid(),
            'shipping_name' => 'Silvia Teste',
            'shipping_phone' => '11999999999',
            'shipping_zip' => '04620-010',
            'shipping_street' => 'Rua X',
            'shipping_number' => '1',
            'shipping_neighborhood' => 'Campo Belo',
            'shipping_city' => 'São Paulo',
            'shipping_state' => 'SP',
            'subtotal' => 195.98,
            'total' => 195.98,
        ], $atributos));
        $order->items()->create(['product_name' => 'Brinquedo', 'product_price' => 97.99, 'quantity' => 2, 'subtotal' => 195.98]);
        $order->payments()->create([
            'provider' => Payment::PROVIDER_MERCADOPAGO,
            'method_type' => Payment::METHOD_BOLETO,
            'amount' => 195.98,
            'status' => Payment::STATUS_REQUIRES_CONFIRMATION,
        ]);

        return $order;
    }

    /** Boleto gerado em 01/12 e pago em 04/12 às 12:12. */
    private function boletoPagoHoje(): Order
    {
        $order = $this->pedido();

        Carbon::setTestNow(Carbon::parse('2026-12-04 12:12:02'));
        $order->payments()->first()->update(['status' => Payment::STATUS_CAPTURED]);
        $order->update(['status' => Order::STATUS_PAID]);
        Carbon::setTestNow(Carbon::parse('2026-12-04 15:00:00'));

        return $order->fresh();
    }

    public function test_pedido_do_site_grava_pago_em_quando_vira_pago_e_mantem_o_created_at(): void
    {
        $order = $this->boletoPagoHoje();

        $this->assertSame('2026-12-01 08:29:00', $order->created_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-04 12:12:02', $order->pago_em->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-04', $order->dataDaVenda()->toDateString());

        // Mudar de pago para enviado não mexe no pago_em.
        Carbon::setTestNow(Carbon::parse('2026-12-05 09:00:00'));
        $order->update(['status' => Order::STATUS_SHIPPED]);
        $this->assertSame('2026-12-04 12:12:02', $order->fresh()->pago_em->format('Y-m-d H:i:s'));
    }

    public function test_pedido_que_nasce_pago_e_pedido_de_marketplace_ficam_sem_pago_em(): void
    {
        $nascePago = $this->pedido(['status' => Order::STATUS_PAID]);
        $this->assertNull($nascePago->fresh()->pago_em);

        // Marketplace já entra com a data da venda no canal (created_at).
        $shopee = $this->pedido(['origin' => Order::ORIGIN_SHOPEE, 'status' => Order::STATUS_PENDING]);
        Carbon::setTestNow(Carbon::parse('2026-12-04 10:00:00'));
        $shopee->update(['status' => Order::STATUS_PAID]);
        $this->assertNull($shopee->fresh()->pago_em);
    }

    public function test_korasync_conta_a_venda_no_dia_do_pagamento_e_a_fila_mostra_como_de_hoje(): void
    {
        $order = $this->boletoPagoHoje();
        $headers = ['Authorization' => 'Bearer test-print-agent-token'];

        $this->withHeaders($headers)->getJson('/api/print-agent/dashboard/metrics')
            ->assertOk()
            ->assertJsonPath('sales_today', 1)
            ->assertJsonPath('sales_yesterday', 0)
            ->assertJsonPath('revenue_today', 195.98);

        $loja = collect($this->withHeaders($headers)->getJson('/api/print-agent/dashboard/channels')->assertOk()->json('channels'))
            ->firstWhere('channel', Order::ORIGIN_STORE);
        $this->assertSame(1, $loja['orders_today']);
        $this->assertEquals(195.98, $loja['revenue_today']);

        $card = collect($this->withHeaders($headers)->getJson('/api/print-agent/dashboard/queue')->assertOk()->json('queue'))
            ->firstWhere('id', $order->id);
        $this->assertNotNull($card, 'pedido pago hoje tem que estar na fila');
        // O KoraSync divide hoje/atrasados por created_at_marketplace quando vem.
        $this->assertSame('2026-12-04', Carbon::parse($card['created_at_marketplace'])->setTimezone(config('app.timezone'))->toDateString());
        $this->assertSame('2026-12-01', Carbon::parse($card['created_at'])->setTimezone(config('app.timezone'))->toDateString());
    }

    public function test_app_de_vendas_conta_o_pedido_hoje_e_mostra_no_topo(): void
    {
        $antigo = $this->pedido(['status' => Order::STATUS_PAID]);
        $antigo->forceFill(['created_at' => Carbon::parse('2026-12-03 10:00:00')])->save();
        $order = $this->boletoPagoHoje();

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $token = TokensDoApp::emitir($admin, 'kazakora')['token'];

        $r = $this->withToken($token)->getJson('/api-apps-vendas/kazakora/metricas?periodo=hoje')->assertOk()
            ->assertJsonPath('pedidos.valor', 1)
            ->assertJsonPath('faturamento.valor', 195.98)
            ->assertJsonPath('ultimos_pedidos.0.id', $order->id);
        $this->assertSame(1, collect($r->json('serie'))->firstWhere('rotulo', '12h')['pedidos']);

        $this->withToken($token)->getJson('/api-apps-vendas/kazakora/pedidos')->assertOk()
            ->assertJsonPath('pedidos.0.id', $order->id)
            ->assertJsonPath('pedidos.1.id', $antigo->id);
        $this->assertNotNull($this->withToken($token)->getJson('/api-apps-vendas/kazakora/pedidos/'.$order->id)->json('pago_em'));
    }
}
