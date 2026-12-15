<?php

namespace Tests\Feature\Checkout;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderBump;
use App\Modules\Checkout\Support\LeveJunto;
use App\Modules\Checkout\Support\LeveJuntoMudouException;
use App\Modules\Operacional\Models\ShippingMethod;
use App\Services\MercadoPago\MercadoPagoPaymentService;
use App\Support\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * "Leve junto" (order bump, pedido do Lira 15/12/2026): Mini Power Bank,
 * 1 unidade por R$ 49,90 ou 2 por R$ 79,90, acima do "Finalizar pedido".
 * O preço é sempre o do servidor; o item entra no pedido como item normal,
 * soma no total, no Pix e no cartão, e baixa o estoque.
 */
class LeveJuntoTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Product $produto;

    private Product $powerBank;

    private OrderBump $bump;

    protected function setUp(): void
    {
        parent::setUp();

        PaymentGateway::setActive(PaymentGateway::MERCADOPAGO);
        $this->user = User::factory()->create(['role' => User::ROLE_CUSTOMER, 'cpf' => '123.456.789-09']);
        $this->produto = Product::factory()->create(['price' => 105, 'stock' => 5, 'is_active' => true]);
        $this->powerBank = Product::factory()->create([
            'price' => 69.90, 'stock' => 10, 'is_active' => true,
            'discount_percentage' => null, 'discount_amount' => null,
        ]);
        $this->bump = OrderBump::create(['product_id' => $this->powerBank->id, 'titulo' => 'Mini Power Bank 10000mAh', 'preco_1' => 49.90, 'preco_2' => 79.90, 'ativo' => true]);
    }

    private function chegarNoPagamento(?Product $noCarrinho = null): void
    {
        $metodo = ShippingMethod::factory()->create(['price' => 10, 'is_active' => true]);

        $this->actingAs($this->user)->post('/carrinho', ['product_id' => ($noCarrinho ?? $this->produto)->id, 'quantity' => 1]);
        $this->actingAs($this->user)->post('/finalizacao/entrega', [
            'shipping_method_id' => $metodo->id,
            'new_address' => [
                'recipient_name' => 'Cliente Teste', 'phone' => '11999999999', 'zip' => '01000-000',
                'street' => 'Rua A', 'number' => '1', 'neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP',
            ],
        ])->assertRedirect(route('finalizacao.pagamento'));
    }

    /** Mock do Pix que guarda o valor cobrado. */
    private function pix(?float &$cobrado): void
    {
        $this->mock(MercadoPagoPaymentService::class, function ($mock) use (&$cobrado) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createPixPayment')->once()->andReturnUsing(function ($amount) use (&$cobrado) {
                $cobrado = $amount;

                return ['id' => 123, 'status' => 'pending', 'point_of_interaction' => ['transaction_data' => ['qr_code' => 'x']]];
            });
        });
    }

    private function semCobranca(): void
    {
        $this->mock(MercadoPagoPaymentService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldNotReceive('createPixPayment');
            $mock->shouldNotReceive('createOrder');
        });
    }

    public function test_sem_leve_junto_o_pedido_sai_como_sempre(): void
    {
        $this->chegarNoPagamento();
        $cobrado = null;
        $this->pix($cobrado);

        $this->actingAs($this->user)->post('/finalizacao/pagamento', ['payment_method' => 'pix', 'terms_accepted' => true])->assertSessionHasNoErrors();

        $order = Order::with('items')->firstOrFail();
        $this->assertCount(1, $order->items);
        $this->assertNull($order->items->first()->order_bump_id);
        $this->assertEquals(105.0, (float) $order->subtotal);
        $this->assertEquals(round(105 - 5.25 + (float) $order->shipping_cost, 2), (float) $order->total);
        $this->assertEquals((float) $order->total, $cobrado);
        $this->assertSame(10, $this->powerBank->fresh()->stock);
    }

    public function test_leve_junto_1_unidade_no_pix_soma_sem_desconto_do_pix(): void
    {
        $this->chegarNoPagamento();
        $cobrado = null;
        $this->pix($cobrado);

        $this->actingAs($this->user)->post('/finalizacao/pagamento', [
            'payment_method' => 'pix', 'terms_accepted' => true,
            'leve_junto' => $this->bump->id, 'leve_junto_quantidade' => 1, 'leve_junto_total' => 49.90,
        ])->assertSessionHasNoErrors();

        $order = Order::with('items')->firstOrFail();
        $item = $order->items->firstWhere('product_id', $this->powerBank->id);
        $this->assertNotNull($item);
        $this->assertSame(1, (int) $item->quantity);
        $this->assertEquals(49.90, (float) $item->product_price);
        $this->assertEquals(49.90, (float) $item->subtotal);
        $this->assertSame($this->bump->id, (int) $item->order_bump_id);
        // Desconto do Pix só sobre o produto do carrinho (5% de 105), nunca sobre a oferta.
        $this->assertEquals(5.25, (float) $order->pix_discount_amount);
        $this->assertEquals(154.90, (float) $order->subtotal);
        $this->assertEquals(round(105 + 49.90 - 5.25 + (float) $order->shipping_cost, 2), (float) $order->total);
        $this->assertEquals((float) $order->total, $cobrado);
        // Subtotal do pedido = soma dos itens (NF-e: vProd).
        $this->assertEquals((float) $order->subtotal, round((float) $order->items->sum('subtotal'), 2));
        $this->assertSame(9, $this->powerBank->fresh()->stock);
    }

    public function test_leve_junto_2_unidades_no_cartao_parcelado(): void
    {
        $this->chegarNoPagamento();
        $enviado = null;
        $this->mock(MercadoPagoPaymentService::class, function ($mock) use (&$enviado) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createOrder')->once()->andReturnUsing(function (array $payload) use (&$enviado) {
                $enviado = $payload;

                return ['id' => 'ORD1', 'transactions' => ['payments' => [['id' => 'PAY1', 'status' => 'processed', 'status_detail' => 'accredited']]]];
            });
        });

        $this->actingAs($this->user)->post('/finalizacao/pagamento', [
            'payment_method' => 'card', 'terms_accepted' => true,
            'mp_card_token' => 'tok_test', 'mp_card_installments' => 6, 'mp_payment_method_id' => 'master', 'mp_issuer_id' => '12518',
            'leve_junto' => $this->bump->id, 'leve_junto_quantidade' => 2, 'leve_junto_total' => '79.90',
        ])->assertSessionHasNoErrors();

        $order = Order::with('items')->firstOrFail();
        $item = $order->items->firstWhere('product_id', $this->powerBank->id);
        $this->assertSame(2, (int) $item->quantity);
        $this->assertEquals(39.95, (float) $item->product_price);
        $this->assertEquals(79.90, (float) $item->subtotal);
        $this->assertEquals(0.0, (float) $order->pix_discount_amount);
        $total = round(105 + 79.90 + (float) $order->shipping_cost, 2);
        $this->assertEquals($total, (float) $order->total);
        $this->assertSame(number_format($total, 2, '.', ''), $enviado['total_amount']);
        $this->assertSame(number_format($total, 2, '.', ''), $enviado['transactions']['payments'][0]['amount']);
        $this->assertSame(6, $enviado['transactions']['payments'][0]['payment_method']['installments']);
        $this->assertSame(8, $this->powerBank->fresh()->stock);
    }

    public function test_preco_vindo_da_tela_nunca_vale(): void
    {
        // Campo de preço inventado no request: ignorado, vale o preço do servidor.
        $this->chegarNoPagamento();
        $cobrado = null;
        $this->pix($cobrado);

        $this->actingAs($this->user)->post('/finalizacao/pagamento', [
            'payment_method' => 'pix', 'terms_accepted' => true,
            'leve_junto' => $this->bump->id, 'leve_junto_quantidade' => 1,
            'leve_junto_preco' => 0.01, 'product_price' => 0.01, 'subtotal' => 1,
        ])->assertSessionHasNoErrors();

        $item = Order::with('items')->firstOrFail()->items->firstWhere('product_id', $this->powerBank->id);
        $this->assertEquals(49.90, (float) $item->product_price);
    }

    public function test_total_adulterado_e_recusado_sem_cobrar(): void
    {
        $this->chegarNoPagamento();
        $this->semCobranca();

        $this->actingAs($this->user)->post('/finalizacao/pagamento', [
            'payment_method' => 'pix', 'terms_accepted' => true,
            'leve_junto' => $this->bump->id, 'leve_junto_quantidade' => 2, 'leve_junto_total' => 0.01,
        ])->assertRedirect(route('finalizacao.pagamento'))
            ->assertSessionHasErrors(['payment' => LeveJuntoMudouException::MENSAGEM]);

        $this->assertSame(0, Order::count());
        $this->assertSame(10, $this->powerBank->fresh()->stock);
    }

    public function test_quantidade_fora_de_1_ou_2_e_oferta_desligada_sao_recusadas(): void
    {
        $this->chegarNoPagamento();
        $this->semCobranca();

        $this->actingAs($this->user)->post('/finalizacao/pagamento', [
            'payment_method' => 'pix', 'terms_accepted' => true, 'leve_junto' => $this->bump->id, 'leve_junto_quantidade' => 5,
        ])->assertSessionHasErrors(['payment' => LeveJuntoMudouException::MENSAGEM]);

        $this->bump->update(['ativo' => false]);
        $this->actingAs($this->user)->post('/finalizacao/pagamento', [
            'payment_method' => 'pix', 'terms_accepted' => true, 'leve_junto' => $this->bump->id, 'leve_junto_quantidade' => 1,
        ])->assertSessionHasErrors(['payment' => LeveJuntoMudouException::MENSAGEM]);

        $this->assertSame(0, Order::count());
    }

    public function test_nao_oferece_quando_o_carrinho_ja_tem_o_produto(): void
    {
        $this->chegarNoPagamento($this->powerBank);
        $this->semCobranca();

        $this->assertNull(LeveJunto::paraCheckout(collect([['product' => $this->powerBank, 'quantity' => 1, 'subtotal' => 69.90]])));

        $this->actingAs($this->user)->post('/finalizacao/pagamento', [
            'payment_method' => 'pix', 'terms_accepted' => true, 'leve_junto' => $this->bump->id, 'leve_junto_quantidade' => 1,
        ])->assertSessionHasErrors(['payment' => LeveJuntoMudouException::MENSAGEM]);
    }

    public function test_oferta_para_a_tela_com_preco_riscado_e_estoque(): void
    {
        $oferta = LeveJunto::paraCheckout(collect([['product' => $this->produto, 'quantity' => 1, 'subtotal' => 105]]));

        $this->assertSame($this->bump->id, $oferta['id']);
        $this->assertSame('Mini Power Bank 10000mAh', $oferta['titulo']);
        $this->assertSame([
            ['quantidade' => 1, 'unitario' => 49.9, 'total' => 49.9, 'de' => 69.9],
            ['quantidade' => 2, 'unitario' => 39.95, 'total' => 79.9, 'de' => 139.8],
        ], $oferta['opcoes']);

        // Só 1 no estoque: some a opção de 2 unidades.
        $this->powerBank->update(['stock' => 1]);
        $oferta = LeveJunto::paraCheckout(collect([['product' => $this->produto, 'quantity' => 1, 'subtotal' => 105]]));
        $this->assertSame([1], array_column($oferta['opcoes'], 'quantidade'));

        // Sem estoque ou desligada: não mostra.
        $this->powerBank->update(['stock' => 0]);
        $this->assertNull(LeveJunto::paraCheckout(collect([['product' => $this->produto, 'quantity' => 1, 'subtotal' => 105]])));
    }

    public function test_nunca_mais_caro_que_o_preco_da_loja(): void
    {
        $this->powerBank->update(['price' => 45.00]);
        $oferta = LeveJunto::paraCheckout(collect([['product' => $this->produto, 'quantity' => 1, 'subtotal' => 105]]));

        $this->assertEquals(45.0, $oferta['opcoes'][0]['total']);
        $this->assertEquals(79.9, $oferta['opcoes'][1]['total']);
    }

    public function test_cupom_nao_desconta_da_oferta(): void
    {
        $this->chegarNoPagamento();
        \App\Modules\Checkout\Models\Coupon::create([
            'code' => 'DEZ', 'discount_type' => 'percentage', 'discount_value' => 10, 'is_active' => true,
        ]);
        $this->actingAs($this->user)->postJson('/finalizacao/cupom', ['code' => 'DEZ'])->assertOk();
        $this->mock(MercadoPagoPaymentService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createOrder')->once()->andReturn(['id' => 'ORD1', 'transactions' => ['payments' => [['id' => 'PAY1', 'status' => 'processed', 'status_detail' => 'accredited']]]]);
        });

        $this->actingAs($this->user)->post('/finalizacao/pagamento', [
            'payment_method' => 'card', 'terms_accepted' => true,
            'mp_card_token' => 'tok_test', 'mp_card_installments' => 1, 'mp_payment_method_id' => 'master',
            'leve_junto' => $this->bump->id, 'leve_junto_quantidade' => 1, 'leve_junto_total' => 49.90,
        ])->assertSessionHasNoErrors();

        $order = Order::firstOrFail();
        $this->assertEquals(10.5, (float) $order->discount_amount);
        $this->assertEquals(round(105 - 10.5 + 49.90 + (float) $order->shipping_cost, 2), (float) $order->total);
    }
}
