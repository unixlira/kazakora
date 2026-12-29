<?php

namespace Tests\Feature\Checkout;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Jobs\AvisarPlayKoraUpsellJob;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Checkout\Support\OrderPaymentFinalizer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Upsell do PlayKora (29/12/2026): carregador pago com origem PlayKora vira
 * webhook assinado para o PlayKora, em fila.
 */
class PlayKoraUpsellWebhookTest extends TestCase
{
    use RefreshDatabase;

    private Product $carregador;

    protected function setUp(): void
    {
        parent::setUp();
        $this->carregador = Product::factory()->create(['stock' => 10, 'is_active' => true]);
        config([
            'services.playkora.upsell_token' => 'segredo-teste',
            'services.playkora.upsell_webhook_url' => 'https://api.playkora.test/api/webhooks/kazakora-upsell',
            'services.playkora.upsell_produto_id' => $this->carregador->id,
        ]);
    }

    private function pedido(array $atributos = [], ?Product $produto = null): Order
    {
        $pedido = Order::create(array_merge([
            'status' => Order::STATUS_AWAITING_PAYMENT,
            'origin' => Order::ORIGIN_STORE,
            'shipping_name' => 'Cliente Teste',
            'shipping_email' => 'Assinante@Exemplo.com',
            'shipping_phone' => '11999999999',
            'shipping_zip' => '06010170',
            'shipping_street' => 'Rua Teste',
            'shipping_number' => '1',
            'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'Osasco',
            'shipping_state' => 'SP',
            'subtotal' => 89.90,
            'shipping_cost' => 0,
            'total' => 89.90,
            'utm_source' => 'playkora',
            'utm_medium' => 'upsell',
            'utm_content' => 'upsell',
        ], $atributos));
        $produto ??= $this->carregador;
        $pedido->items()->create(['product_id' => $produto->id, 'product_name' => 'Carregador', 'product_price' => 89.90, 'quantity' => 1, 'subtotal' => 89.90]);
        $pedido->payments()->create(['provider' => Payment::PROVIDER_MERCADOPAGO, 'method_type' => Payment::METHOD_PIX, 'amount' => $pedido->total, 'status' => Payment::STATUS_CAPTURED]);

        return $pedido->fresh();
    }

    public function test_pagamento_aprovado_do_upsell_dispara_o_job(): void
    {
        Queue::fake();
        $upsell = $this->pedido();
        $downsell = $this->pedido(['utm_source' => null, 'utm_medium' => null, 'utm_content' => null, 'coupon_code' => 'PLAYKORA10', 'total' => 79.90]);

        app(OrderPaymentFinalizer::class)->finalize($upsell);
        app(OrderPaymentFinalizer::class)->finalize($downsell);

        Queue::assertPushed(AvisarPlayKoraUpsellJob::class, 2);
    }

    public function test_pedido_sem_origem_playkora_ou_sem_carregador_nao_dispara(): void
    {
        Queue::fake();
        app(OrderPaymentFinalizer::class)->finalize($this->pedido(['utm_source' => 'facebook']));
        app(OrderPaymentFinalizer::class)->finalize($this->pedido([], Product::factory()->create()));

        Queue::assertNotPushed(AvisarPlayKoraUpsellJob::class);
    }

    public function test_job_manda_o_webhook_assinado(): void
    {
        Http::fake(['api.playkora.test/*' => Http::response(['ok' => true])]);
        $pedido = $this->pedido(['coupon_code' => 'playkora10', 'utm_content' => 'downsell', 'total' => 79.90]);
        $pedido->update(['status' => Order::STATUS_PAID]);

        (new AvisarPlayKoraUpsellJob($pedido->id))->handle();

        Http::assertSent(function (Request $r) use ($pedido) {
            $ts = $r->header('X-Kora-Timestamp')[0] ?? '';
            $dados = json_decode($r->body(), true);

            return $r->url() === 'https://api.playkora.test/api/webhooks/kazakora-upsell'
                && hash_equals(hash_hmac('sha256', $ts.'.'.$r->body(), 'segredo-teste'), $r->header('X-Kora-Assinatura')[0] ?? '')
                && $dados['evento'] === 'upsell.pago'
                && $dados['pedido'] === $pedido->id
                && $dados['email'] === 'assinante@exemplo.com'
                && $dados['valor_centavos'] === 7990
                && $dados['origem'] === 'downsell';
        });
    }

    public function test_job_nao_envia_pedido_ainda_nao_pago(): void
    {
        Http::fake();
        (new AvisarPlayKoraUpsellJob($this->pedido()->id))->handle();
        Http::assertNothingSent();
    }

    public function test_falha_do_playkora_lanca_para_a_fila_tentar_de_novo(): void
    {
        Http::fake(['api.playkora.test/*' => Http::response('erro', 500)]);
        $pedido = $this->pedido();
        $pedido->update(['status' => Order::STATUS_PAID]);

        $this->expectException(\Illuminate\Http\Client\RequestException::class);
        (new AvisarPlayKoraUpsellJob($pedido->id))->handle();
    }
}
