<?php

namespace Tests\Feature\Checkout;

use App\Models\User;
use App\Modules\Admin\Models\AlertaAdmin;
use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Auth\Mail\WelcomeEmail;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Jobs\CotarFreteDoPedidoJob;
use App\Modules\Checkout\Jobs\SendOrderApprovedWhatsAppJob;
use App\Modules\Checkout\Mail\CompletarDadosDeEntregaMail;
use App\Modules\Checkout\Models\Coupon;
use App\Modules\Checkout\Models\Lead;
use App\Modules\Checkout\Models\LeadCheckout;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderBump;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Checkout\Support\CheckoutVariante;
use App\Modules\Checkout\Support\CompletarDadosDeEntrega;
use App\Modules\Fiscal\Jobs\GenerateInvoiceJob;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Marketplace\Jobs\ConfirmChannelShippingJob;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Support\ChannelShippingService;
use App\Services\MercadoPago\MercadoPagoPaymentService;
use App\Support\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Checkout "pagamento primeiro" (V2 experimental, pedido do Lira 15/12/2026):
 * paga primeiro (Pix com CPF + e-mail; cartão do Mercado Pago), o pedido nasce
 * pago e "aguardando dados de entrega" sem NF-e, etiqueta nem separação; nome,
 * WhatsApp e endereço liberam o fluxo normal.
 */
class CheckoutPagamentoPrimeiroTest extends TestCase
{
    use RefreshDatabase;

    private Product $produto;

    private const INERTIA = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest'];

    protected function setUp(): void
    {
        parent::setUp();

        PaymentGateway::setActive(PaymentGateway::MERCADOPAGO);
        Mail::fake();
        Notification::fake();
        Queue::fake();
        $this->produto = Product::factory()->create(['price' => 105, 'stock' => 5, 'is_active' => true]);
    }

    private function noCarrinho(?Product $produto = null, int $quantidade = 1): void
    {
        $this->post('/carrinho', ['product_id' => ($produto ?? $this->produto)->id, 'quantity' => $quantidade]);
    }

    /** Pix aprovado na consulta de status; guarda o valor e o pagador enviados. */
    private function pixAprovado(?float &$cobrado = null, ?array &$pagador = null): void
    {
        $this->mock(MercadoPagoPaymentService::class, function ($mock) use (&$cobrado, &$pagador) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createPixPayment')->once()->andReturnUsing(function ($valor, $payer) use (&$cobrado, &$pagador) {
                $cobrado = $valor;
                $pagador = $payer;

                return ['id' => 777, 'status' => 'pending', 'point_of_interaction' => ['transaction_data' => ['qr_code' => 'pix-copia-e-cola']]];
            });
            $mock->shouldReceive('retrievePayment')->andReturn(['id' => 777, 'status' => 'approved']);
        });
    }

    private function pagarNoPix(array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->withHeaders(self::INERTIA)->post('/finalizacao/v2/pagamento', [
            'payment_method' => 'pix',
            'terms_accepted' => true,
            'cpf' => '123.456.789-09',
            'email' => 'comprador@gmail.com',
            ...$extra,
        ]);
    }

    private function dadosDeEntrega(array $extra = []): array
    {
        return [
            'nome' => 'Maria Aparecida Souza',
            'telefone' => '11988887777',
            'email' => 'comprador@gmail.com',
            'cep' => '01001-000',
            'numero' => '120',
            'complemento' => 'apto 5',
            'rua' => 'Praça da Sé',
            'bairro' => 'Sé',
            'cidade' => 'São Paulo',
            'uf' => 'SP',
            ...$extra,
        ];
    }

    public function test_pix_aprovado_cria_pedido_pago_aguardando_dados_sem_nota_nem_etiqueta(): void
    {
        $this->noCarrinho();
        $cobrado = null;
        $pagador = null;
        $this->pixAprovado($cobrado, $pagador);

        $this->pagarNoPix()->assertSessionHasNoErrors();

        $order = Order::query()->firstOrFail();
        $this->assertTrue($order->aguardandoDadosDeEntrega());
        $this->assertNull($order->address_id);
        $this->assertSame('', $order->shipping_zip);
        $this->assertSame(CheckoutVariante::PAGAMENTO_PRIMEIRO, $order->checkout_variante);
        $this->assertTrue($order->conta_nova_pagamento_primeiro);
        // Preço da página sem CEP: produto − 5% do Pix, frete grátis.
        $this->assertEquals(0.0, (float) $order->shipping_cost);
        $this->assertEquals(round(105 - 5.25, 2), (float) $order->total);
        $this->assertEquals((float) $order->total, $cobrado);
        // Conta nasce com o nome provisório, que não vai ao Mercado Pago.
        $this->assertArrayNotHasKey('first_name', $pagador);
        $this->assertSame('12345678909', $pagador['identification']['number']);
        Queue::assertNotPushed(CotarFreteDoPedidoJob::class);
        Mail::assertNotSent(WelcomeEmail::class);

        $this->getJson("/finalizacao/{$order->id}/status")
            ->assertOk()
            ->assertJson(['status' => 'paid', 'redirect' => route('finalizacao.v2.dados', $order)]);

        $order->refresh();
        $this->assertSame(Order::STATUS_PAID, $order->status);
        $this->assertTrue($order->aguardandoDadosDeEntrega());
        Queue::assertNotPushed(GenerateInvoiceJob::class);
        Queue::assertNotPushed(SendOrderApprovedWhatsAppJob::class);

        // A "confirmação" manda para o formulário dos dados.
        $this->get("/finalizacao/{$order->id}/confirmacao")->assertRedirect(route('finalizacao.v2.dados', $order));
    }

    public function test_cartao_aprovado_cria_pedido_pago_aguardando_dados_com_cpf_e_nome_do_titular(): void
    {
        $this->noCarrinho();
        $enviado = null;
        $this->mock(MercadoPagoPaymentService::class, function ($mock) use (&$enviado) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createOrder')->once()->andReturnUsing(function (array $payload) use (&$enviado) {
                $enviado = $payload;

                return ['id' => 'ORD1', 'transactions' => ['payments' => [['id' => 'PAY1', 'status' => 'processed', 'status_detail' => 'accredited']]]];
            });
        });

        $this->withHeaders(self::INERTIA)->post('/finalizacao/v2/pagamento', [
            'payment_method' => 'card',
            'terms_accepted' => true,
            'cpf' => '123.456.789-09',
            'email' => 'comprador@gmail.com',
            'nome_cartao' => 'MARIA A SOUZA',
            'mp_card_token' => 'tok', 'mp_card_installments' => 3, 'mp_payment_method_id' => 'visa',
        ])->assertSessionHasNoErrors();

        $order = Order::query()->with('user')->firstOrFail();
        $this->assertTrue($order->aguardandoDadosDeEntrega());
        $this->assertSame('Maria A Souza', $order->user->name);
        $this->assertSame('Maria A Souza', $order->shipping_name);
        // Cartão: sem desconto do Pix; parcelas, e-mail, CPF e nome ao Mercado Pago.
        $this->assertEquals(105.0, (float) $order->total);
        $this->assertSame('105.00', $enviado['total_amount']);
        $this->assertSame(3, $enviado['transactions']['payments'][0]['payment_method']['installments']);
        $this->assertSame('comprador@gmail.com', $enviado['payer']['email']);
        $this->assertSame('12345678909', $enviado['payer']['identification']['number']);
        $this->assertSame('Maria', $enviado['payer']['first_name']);
        $this->assertArrayNotHasKey('shipment', $enviado);

        $this->getJson("/finalizacao/{$order->id}/status")->assertJson(['status' => 'paid']);
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);
        Queue::assertNotPushed(GenerateInvoiceJob::class);
        Queue::assertNotPushed(SendOrderApprovedWhatsAppJob::class);
    }

    public function test_completar_dados_e_endereco_libera_nota_frete_e_boas_vindas(): void
    {
        $this->noCarrinho();
        $this->pixAprovado();
        $this->pagarNoPix();
        $order = Order::query()->firstOrFail();
        $this->getJson("/finalizacao/{$order->id}/status");

        // Lembrete já abriu o alerta no painel: some quando os dados chegam.
        app(AlertasAdmin::class)->disparar(AlertasAdmin::PEDIDO_SEM_DADOS_ENTREGA, CompletarDadosDeEntrega::chaveDoAlerta($order), 'x', 'y');

        $this->post("/finalizacao/v2/{$order->id}/dados", $this->dadosDeEntrega())
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('finalizacao.confirmacao', $order));

        $order->refresh();
        $this->assertFalse($order->aguardandoDadosDeEntrega());
        $this->assertNotNull($order->dados_entrega_completos_em);
        $this->assertSame('Maria Aparecida Souza', $order->shipping_name);
        $this->assertSame('01001-000', $order->shipping_zip);
        $this->assertSame('120', $order->shipping_number);
        $this->assertSame('SP', $order->shipping_state);
        $this->assertSame('(11) 98888-7777', $order->shipping_phone);
        $this->assertNotNull($order->address_id);
        $this->assertSame('Maria Aparecida Souza', $order->user->fresh()->name);

        Queue::assertPushed(GenerateInvoiceJob::class, fn ($job) => $job->orderId === $order->id);
        Queue::assertPushed(SendOrderApprovedWhatsAppJob::class);
        Queue::assertPushed(CotarFreteDoPedidoJob::class);
        Mail::assertSent(WelcomeEmail::class);
        $this->assertSame(0, AlertaAdmin::query()->abertos()->where('tipo', AlertasAdmin::PEDIDO_SEM_DADOS_ENTREGA)->count());

        // Segundo envio (duplo clique) não libera de novo.
        $this->post("/finalizacao/v2/{$order->id}/dados", $this->dadosDeEntrega())->assertRedirect(route('finalizacao.confirmacao', $order));
        Queue::assertPushed(GenerateInvoiceJob::class, 1);
    }

    public function test_dados_incompletos_sao_recusados_e_o_pedido_continua_travado(): void
    {
        $this->noCarrinho();
        $this->pixAprovado();
        $this->pagarNoPix();
        $order = Order::query()->firstOrFail();
        $this->getJson("/finalizacao/{$order->id}/status");

        $this->post("/finalizacao/v2/{$order->id}/dados", $this->dadosDeEntrega(['numero' => '', 'telefone' => '']))
            ->assertSessionHasErrors(['numero', 'telefone']);

        $this->assertTrue($order->fresh()->aguardandoDadosDeEntrega());
        Queue::assertNotPushed(GenerateInvoiceJob::class);
    }

    public function test_nota_e_etiqueta_nao_saem_enquanto_faltam_os_dados(): void
    {
        $this->noCarrinho();
        $this->pixAprovado();
        $this->pagarNoPix();
        $order = Order::query()->firstOrFail();
        $this->getJson("/finalizacao/{$order->id}/status");
        $order->refresh();

        // Job da nota disparado por fora (botão do admin, nfe:retry-stuck): não emite.
        app()->call([new GenerateInvoiceJob($order->id), 'handle']);
        $this->assertSame(0, Invoice::query()->where('order_id', $order->id)->count());

        // Envio/etiqueta: o job não faz nada e o serviço recusa.
        app()->call([new ConfirmChannelShippingJob($order->id), 'handle']);
        $this->assertSame(0, ChannelShipment::query()->where('order_id', $order->id)->count());
        $this->expectException(\RuntimeException::class);
        app(ChannelShippingService::class)->confirm($order);
    }

    public function test_leve_junto_adulterado_e_recusado_sem_cobranca(): void
    {
        $powerBank = Product::factory()->create(['price' => 69.90, 'stock' => 10, 'is_active' => true, 'discount_percentage' => null, 'discount_amount' => null]);
        $bump = OrderBump::create(['product_id' => $powerBank->id, 'titulo' => 'Mini Power Bank', 'preco_1' => 49.90, 'preco_2' => 79.90, 'ativo' => true]);
        $this->noCarrinho();
        $this->mock(MercadoPagoPaymentService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldNotReceive('createPixPayment');
            $mock->shouldNotReceive('createOrder');
        });

        // A tela "mostrou" R$ 1,00 pelo power bank: o servidor recusa.
        $this->pagarNoPix(['leve_junto' => $bump->id, 'leve_junto_quantidade' => 1, 'leve_junto_total' => 1.00])
            ->assertRedirect(route('finalizacao.v2'))
            ->assertSessionHasErrors('payment');

        $this->assertSame(0, Order::query()->count());
    }

    public function test_total_vindo_da_tela_e_ignorado_preco_sempre_do_servidor(): void
    {
        $this->noCarrinho();
        $cobrado = null;
        $this->pixAprovado($cobrado);

        $this->pagarNoPix(['total' => 1, 'subtotal' => 1, 'shipping_cost' => 0, 'pix_discount_amount' => 100])->assertSessionHasNoErrors();

        $this->assertEquals(99.75, $cobrado);
        $this->assertEquals(99.75, (float) Order::query()->firstOrFail()->total);
    }

    public function test_leve_junto_e_cupom_somam_certo_no_pix(): void
    {
        $powerBank = Product::factory()->create(['price' => 69.90, 'stock' => 10, 'is_active' => true, 'discount_percentage' => null, 'discount_amount' => null]);
        $bump = OrderBump::create(['product_id' => $powerBank->id, 'titulo' => 'Mini Power Bank', 'preco_1' => 49.90, 'preco_2' => 79.90, 'ativo' => true]);
        Coupon::create(['code' => 'DEZOFF', 'discount_type' => Coupon::TYPE_PERCENTAGE, 'discount_value' => 10, 'is_active' => true]);
        $this->noCarrinho();
        $this->postJson('/finalizacao/cupom', ['code' => 'DEZOFF'])->assertOk();
        $cobrado = null;
        $this->pixAprovado($cobrado);

        $this->pagarNoPix(['leve_junto' => $bump->id, 'leve_junto_quantidade' => 1, 'leve_junto_total' => 49.90])->assertSessionHasNoErrors();

        $order = Order::query()->with('items')->firstOrFail();
        $this->assertSame('DEZOFF', $order->coupon_code);
        $this->assertNotNull($order->items->firstWhere('product_id', $powerBank->id));
        // 105 − 10% (10,50) − Pix 5% sobre 105 (5,25), + 49,90 do Leve junto, frete grátis.
        $this->assertEquals(round(105 - 10.50 - 5.25 + 49.90, 2), (float) $order->total);
        $this->assertEquals((float) $order->total, $cobrado);
        $this->assertTrue($order->aguardandoDadosDeEntrega());
    }

    public function test_variante_gravada_no_pedido_e_no_lead_e_ab_desligado_nao_redireciona(): void
    {
        $this->noCarrinho();
        // Teste A/B desligado (padrão): /finalizacao não manda ninguém para a V2.
        config(['loja.checkout_pagamento_primeiro.percentual' => 0]);
        $resposta = $this->withHeaders(self::INERTIA)->get('/finalizacao');
        $this->assertNotSame(302, $resposta->getStatusCode());

        $this->withHeaders(self::INERTIA)->get('/finalizacao/v2');
        $this->post('/finalizacao/lead-campo', ['email' => 'comprador@gmail.com', 'campo' => 'email'])->assertNoContent();
        $this->assertSame(CheckoutVariante::PAGAMENTO_PRIMEIRO, Lead::query()->latest('id')->value('checkout_variante'));

        $this->pixAprovado();
        $this->pagarNoPix();
        $this->assertSame(CheckoutVariante::PAGAMENTO_PRIMEIRO, Order::query()->value('checkout_variante'));
        $this->assertSame(CheckoutVariante::PAGAMENTO_PRIMEIRO, LeadCheckout::query()->latest('id')->value('checkout_variante'));
    }

    public function test_ab_ligado_sorteia_para_v2_e_quem_troca_fica_marcado(): void
    {
        $this->noCarrinho();
        config(['loja.checkout_pagamento_primeiro.percentual' => 100]);

        $this->get('/finalizacao')->assertRedirect('/finalizacao/v2')->assertCookie(CheckoutVariante::COOKIE, CheckoutVariante::PAGAMENTO_PRIMEIRO);

        // "Prefere preencher os dados primeiro?": fica no checkout atual, marcado como trocou.
        $resposta = $this->withHeaders(self::INERTIA)->withCookie(CheckoutVariante::COOKIE, CheckoutVariante::PAGAMENTO_PRIMEIRO)->get('/finalizacao?dados_primeiro=1');
        $this->assertNotSame(302, $resposta->getStatusCode());
        $this->assertSame(CheckoutVariante::TROCOU, session('checkout_variante'));

        config(['loja.checkout_pagamento_primeiro.percentual' => 0]);
    }

    public function test_cpf_e_email_obrigatorios_no_pix(): void
    {
        $this->noCarrinho();
        $this->mock(MercadoPagoPaymentService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldNotReceive('createPixPayment');
        });

        $this->withHeaders(self::INERTIA)->post('/finalizacao/v2/pagamento', ['payment_method' => 'pix', 'terms_accepted' => true, 'cpf' => '111.111.111-11', 'email' => ''])
            ->assertSessionHasErrors(['cpf', 'email']);
        $this->assertSame(0, Order::query()->count());
    }

    public function test_lembretes_15min_2h_24h_com_alerta_e_link_assinado(): void
    {
        $this->noCarrinho();
        $this->pixAprovado();
        $this->pagarNoPix();
        $order = Order::query()->firstOrFail();
        $this->getJson("/finalizacao/{$order->id}/status");

        $this->artisan('checkout:lembrar-dados-entrega')->assertSuccessful();
        Mail::assertNotSent(CompletarDadosDeEntregaMail::class);

        $this->travel(16)->minutes();
        $this->artisan('checkout:lembrar-dados-entrega')->assertSuccessful();
        Mail::assertSent(CompletarDadosDeEntregaMail::class, 1);
        $this->assertSame(1, $order->fresh()->lembretes_dados_entrega);
        $this->assertSame(1, AlertaAdmin::query()->abertos()->where('tipo', AlertasAdmin::PEDIDO_SEM_DADOS_ENTREGA)->count());

        // Rodar de novo antes das 2 h não repete.
        $this->artisan('checkout:lembrar-dados-entrega');
        Mail::assertSent(CompletarDadosDeEntregaMail::class, 1);

        $this->travel(2)->hours();
        $this->artisan('checkout:lembrar-dados-entrega');
        $this->travel(1)->days();
        $this->artisan('checkout:lembrar-dados-entrega');
        $this->travel(2)->days();
        $this->artisan('checkout:lembrar-dados-entrega');
        Mail::assertSent(CompletarDadosDeEntregaMail::class, 3);
        // Sem cancelamento automático: segue pago e aguardando.
        $this->assertSame(Order::STATUS_PAID, $order->fresh()->status);

        // O link assinado abre os dados em outro navegador (sem a sessão do pedido).
        $link = CompletarDadosDeEntrega::linkAssinado($order);
        $this->flushSession();
        // Sem a sessão do pedido nem o link assinado: barrado (o 403 do visitante vira o /entrar).
        $this->post("/finalizacao/v2/{$order->id}/dados", $this->dadosDeEntrega())->assertRedirect('/entrar');
        $this->assertTrue($order->fresh()->aguardandoDadosDeEntrega());
        $this->withHeaders(self::INERTIA)->get($link)->assertOk();
        $this->post("/finalizacao/v2/{$order->id}/dados", $this->dadosDeEntrega())->assertRedirect(route('finalizacao.confirmacao', $order));
        $this->assertFalse($order->fresh()->aguardandoDadosDeEntrega());
    }

    public function test_pedido_aguardando_dados_fica_fora_do_korasync_e_dos_vigias(): void
    {
        $this->noCarrinho();
        $this->pixAprovado();
        $this->pagarNoPix();
        $order = Order::query()->firstOrFail();
        $this->getJson("/finalizacao/{$order->id}/status");

        $this->assertSame(0, Order::query()->where('status', Order::STATUS_PAID)->comDadosDeEntrega()->count());
        $this->assertSame(1, Order::query()->where('status', Order::STATUS_PAID)->count());
        $this->assertSame(Payment::STATUS_CAPTURED, $order->payments()->value('status'));
    }

    public function test_checkout_atual_continua_igual(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER, 'cpf' => '123.456.789-09']);
        $metodo = \App\Modules\Operacional\Models\ShippingMethod::factory()->create(['price' => 10, 'is_active' => true]);
        $this->actingAs($user)->post('/carrinho', ['product_id' => $this->produto->id, 'quantity' => 1]);
        $this->actingAs($user)->post('/finalizacao/entrega', [
            'shipping_method_id' => $metodo->id,
            'new_address' => ['recipient_name' => 'Cliente Teste', 'phone' => '11999999999', 'zip' => '01000-000', 'street' => 'Rua A', 'number' => '1', 'neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP'],
        ]);
        $this->pixAprovado();
        $this->actingAs($user)->post('/finalizacao/pagamento', ['payment_method' => 'pix', 'terms_accepted' => true])->assertSessionHasNoErrors();

        $order = Order::query()->firstOrFail();
        $this->assertFalse($order->aguardandoDadosDeEntrega());
        $this->assertNull($order->checkout_variante);
        $this->assertSame('Rua A', $order->shipping_street);

        $this->actingAs($user)->getJson("/finalizacao/{$order->id}/status")->assertJson(['redirect' => route('finalizacao.confirmacao', $order)]);
        Queue::assertPushed(GenerateInvoiceJob::class);
    }
}
