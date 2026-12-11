<?php

namespace Tests\Feature\Checkout;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\DiaDeEntrega;
use App\Modules\Checkout\Support\EntregaPrometida;
use App\Modules\Checkout\Support\FreteEmbutido;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Notifications\Push\TokensDoApp;
use App\Modules\Operacional\Models\ShippingMethod;
use App\Services\MercadoPago\MercadoPagoPaymentService;
use App\Support\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Data de entrega prometida no pedido (pedido do Lira 11/12/2026: "tem que
 * colocar isso na tela do pedido também, quero saber quando é a data"). Caso
 * real #5543: TURBO numa sexta, o checkout mostrou terça, 15/12.
 */
class EntregaPrometidaTest extends TestCase
{
    use RefreshDatabase;

    private const CEP_CE = '60025-000';

    private ShippingMethod $frete;

    protected function setUp(): void
    {
        parent::setUp();
        // Sexta, 11/12/2026, 10h em Brasília.
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00', 'America/Sao_Paulo'));
        config([
            'frete_embutido.ativo' => true,
            'frete_embutido.fixo_na_navegacao' => false,
            'frete_embutido.folga_dias' => 2,
            'frete_embutido.transportadoras_melhor_envio' => [],
        ]);
        PaymentGateway::setActive(PaymentGateway::MERCADOPAGO);
        $this->frete = ShippingMethod::factory()->create(['price' => 0, 'is_active' => true]);
        $this->comCorreios();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Ceará: PAC R$ 20 em 8 dias úteis, SEDEX R$ 30 em 2. */
    private function comCorreios(): void
    {
        Company::create([
            'razao_social' => 'Kazakora Comércio Ltda', 'nome_fantasia' => 'KazaKora', 'cnpj' => '65604590000107',
            'regime_tributario' => Company::REGIME_SIMPLES_NACIONAL, 'phone' => '(11) 91234-5678', 'email' => 'contato@kazakora.com',
            'zip' => '03187-040', 'street' => 'Rua da Loja', 'number' => '100', 'neighborhood' => 'Mooca', 'city' => 'São Paulo', 'state' => 'SP',
        ]);
        config([
            'services.correios.numero_usuario' => '123',
            'services.correios.codigo_acesso_contrato' => 'token-contrato',
            'services.correios.preco_base_url' => 'https://correios.test/preco',
            'services.correios.prazo_base_url' => 'https://correios.test/prazo',
        ]);

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'viacep.com.br')) {
                return Http::response([]);
            }
            if (! str_contains($request->url(), 'correios.test')) {
                return null;
            }
            if (str_contains($request->url(), '/preco/')) {
                return Http::response(collect($request['parametrosProduto'])->map(fn ($p) => [
                    'coProduto' => $p['coProduto'], 'nuRequisicao' => $p['nuRequisicao'],
                    'pcFinal' => $p['coProduto'] === '03220' ? '30,00' : '20,00',
                ])->all());
            }

            return Http::response(collect($request['parametrosPrazo'])->map(fn ($p) => [
                'coProduto' => $p['coProduto'], 'nuRequisicao' => $p['nuRequisicao'],
                'prazoEntrega' => $p['coProduto'] === '03220' ? 2 : 8,
            ])->all());
        });
    }

    private function entrega(string $cep, array $extra = []): array
    {
        return array_merge([
            'shipping_method_id' => $this->frete->id,
            'guest' => ['name' => 'Maria Cliente', 'email' => 'maria@exemplo.com', 'cpf' => '123.456.789-09', 'phone' => '(85) 99999-0000'],
            'new_address' => [
                'recipient_name' => 'Maria Cliente', 'phone' => '(85) 99999-0000', 'zip' => $cep,
                'street' => 'Rua A', 'number' => '20', 'neighborhood' => 'Centro', 'city' => 'Fortaleza', 'state' => 'CE',
            ],
        ], $extra);
    }

    private function comprar(array $extra, int $pagamentoId): Order
    {
        Mail::fake();
        $produto = Product::factory()->create(['price' => 100, 'stock' => 5, 'is_active' => true]);
        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]);
        $this->mock(MercadoPagoPaymentService::class, function ($mock) use ($pagamentoId) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createPixPayment')->once()->andReturn([
                'id' => $pagamentoId, 'status' => 'pending',
                'point_of_interaction' => ['transaction_data' => ['qr_code' => 'pix', 'qr_code_base64' => 'abc']],
            ]);
        });

        // Só para o navegador mandar algo: a data gravada não vem dele.
        $this->postJson('/finalizacao/entrega', $this->entrega(self::CEP_CE, [...$extra, 'entrega_prometida_em' => '2030-01-01']))->assertOk();
        $this->post('/finalizacao/pagamento', ['payment_method' => 'pix', 'split' => false, 'terms_accepted' => true])->assertOk();

        return Order::firstOrFail();
    }

    private function pedido(array $extra = []): Order
    {
        return Order::create([
            'origin' => Order::ORIGIN_STORE, 'status' => Order::STATUS_PAID, 'external_order_id' => 'PED-'.uniqid(),
            'shipping_name' => 'Maria Cliente', 'shipping_phone' => '85999990000', 'shipping_zip' => '60025000',
            'shipping_street' => 'Rua A', 'shipping_number' => '20', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'Fortaleza', 'shipping_state' => 'CE',
            'shipping_carrier_name' => FreteEmbutido::TURBO, 'subtotal' => 100, 'total' => 110,
            ...$extra,
        ]);
    }

    public function test_checkout_turbo_na_sexta_grava_terca_15_12(): void
    {
        $order = $this->comprar(['turbo' => true], 501);

        $this->assertSame(FreteEmbutido::TURBO, $order->shipping_carrier_name);
        $this->assertSame('2026-12-15', $order->entrega_prometida_em->toDateString());
        $this->assertSame(2, $order->entrega_prometida_prazo_dias);
        $this->assertSame('Entrega Expressa · Chega até ter., 15/12', $order->entrega_prometida_texto);
    }

    public function test_checkout_frete_gratis_grava_o_fim_da_faixa(): void
    {
        $order = $this->comprar([], 502);

        // PAC em 8 dias úteis + 2 de folga = "Chega de 8 a 10 dias úteis".
        $esperado = app(DiaDeEntrega::class)->correios(10)->toDateString();
        $this->assertNotSame(FreteEmbutido::TURBO, $order->shipping_carrier_name);
        $this->assertSame($esperado, $order->entrega_prometida_em->toDateString());
        $this->assertSame(10, $order->entrega_prometida_prazo_dias);
        $this->assertSame('Entrega Normal · Chega de 8 a 10 dias úteis', $order->entrega_prometida_texto);
    }

    public function test_situacao_vermelha_quando_atrasa_e_amarela_quando_vence(): void
    {
        $order = $this->pedido(['entrega_prometida_em' => '2026-12-15', 'entrega_prometida_prazo_dias' => 2]);

        $this->assertSame('no_prazo', EntregaPrometida::paraTela($order, Carbon::parse('2026-12-11 10:00', 'America/Sao_Paulo'))['situacao']);
        $this->assertSame('Vence amanhã', EntregaPrometida::paraTela($order, Carbon::parse('2026-12-14 10:00', 'America/Sao_Paulo'))['aviso']);
        $this->assertSame('Vence hoje', EntregaPrometida::paraTela($order, Carbon::parse('2026-12-15 20:00', 'America/Sao_Paulo'))['aviso']);
        $atrasada = EntregaPrometida::paraTela($order, Carbon::parse('2026-12-17 09:00', 'America/Sao_Paulo'));
        $this->assertSame('atrasada', $atrasada['situacao']);
        $this->assertSame('Atrasada 2 dias', $atrasada['aviso']);

        $order->forceFill(['status' => Order::STATUS_COMPLETED])->save();
        $this->assertSame('entregue', EntregaPrometida::paraTela($order->fresh(), Carbon::parse('2026-12-17 09:00', 'America/Sao_Paulo'))['situacao']);
    }

    public function test_admin_mostra_a_data_no_detalhe_e_na_lista(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $order = $this->pedido([
            'entrega_prometida_em' => '2026-12-15', 'entrega_prometida_prazo_dias' => 2,
            'entrega_prometida_texto' => 'Entrega Expressa · Chega até ter., 15/12',
        ]);

        $this->actingAs($admin)->get("/admin/pedidos/{$order->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Orders/Show', false)
                ->where('detalhe.entrega_prometida.data', '2026-12-15')
                ->where('detalhe.entrega_prometida.rotulo', 'ter., 15/12 (SEDEX TURBO · 2 dias úteis)')
                ->where('detalhe.entrega_prometida.texto', 'Entrega Expressa · Chega até ter., 15/12')
                ->where('detalhe.entrega_prometida.situacao', 'no_prazo'));

        $this->actingAs($admin)->get('/admin/pedidos')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Orders/Index', false)
                ->where('orders.data.0.entrega_prometida.dia', 'ter., 15/12'));
    }

    public function test_api_do_app_de_vendas_devolve_a_entrega_prometida(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $order = $this->pedido(['entrega_prometida_em' => '2026-12-15', 'entrega_prometida_prazo_dias' => 2, 'entrega_prometida_texto' => 'Entrega Expressa · Chega até ter., 15/12']);
        $sem = $this->pedido();

        $this->withToken(TokensDoApp::emitir($admin, 'kazakora')['token'])
            ->getJson('/api-apps-vendas/kazakora/pedidos/'.$order->id)
            ->assertOk()
            ->assertJsonPath('entrega_prometida.data', '2026-12-15')
            ->assertJsonPath('entrega_prometida.texto', 'ter., 15/12 (SEDEX TURBO · 2 dias úteis)')
            ->assertJsonPath('entrega_prometida.checkout', 'Entrega Expressa · Chega até ter., 15/12')
            ->assertJsonPath('entrega_prometida.situacao', 'no_prazo');

        $this->withToken(TokensDoApp::emitir($admin, 'kazakora')['token'])
            ->getJson('/api-apps-vendas/kazakora/pedidos/'.$sem->id)
            ->assertOk()
            ->assertJsonPath('entrega_prometida', null);
    }

    public function test_comando_estima_pedidos_antigos_e_respeita_o_dry_run(): void
    {
        $produto = tap(Product::factory()->create(['price' => 100, 'stock' => 5, 'is_active' => true]), fn (Product $p) => $p->forceFill(['categoria_frete' => 'pequena'])->save());
        $agora = now();
        DB::table('frete_localidades')->insert([
            'numero_correios' => 1, 'uf' => 'CE', 'nome' => 'Fortaleza', 'nome_normalizado' => 'fortaleza', 'tipo' => 'M',
            'municipio_id' => 2304400, 'municipio_nome' => 'Fortaleza', 'cep' => '60025000', 'cep_cotacao' => '60025000', 'cep_herdado' => false,
            'created_at' => $agora, 'updated_at' => $agora,
        ]);
        DB::table('frete_tabela')->insert([
            'cep_destino' => '60025000', 'categoria' => 'pequena', 'cep_origem' => '03187040', 'provedor' => 'correios',
            'pac_preco' => 20, 'pac_prazo' => 8, 'sedex_preco' => 30, 'sedex_prazo' => 2, 'cotado_em' => $agora, 'created_at' => $agora, 'updated_at' => $agora,
        ]);

        // Como o #5543: TURBO feito na sexta às 10h.
        $turbo = $this->pedido();
        $turbo->items()->create(['product_id' => $produto->id, 'product_name' => $produto->name, 'product_price' => 100, 'quantity' => 1, 'subtotal' => 100]);
        $jaTem = $this->pedido(['entrega_prometida_em' => '2026-12-20', 'entrega_prometida_texto' => 'Entrega Expressa · Chega até dom., 20/12']);
        $antigo = $this->pedido();
        $antigo->forceFill(['created_at' => now()->subDays(40)])->saveQuietly();

        $this->artisan('loja:preencher-entrega-prometida', ['--dry-run' => true])
            ->expectsOutputToContain('ter., 15/12')
            ->expectsOutputToContain('nada gravado')
            ->assertSuccessful();
        $this->assertNull($turbo->fresh()->entrega_prometida_em);

        $this->artisan('loja:preencher-entrega-prometida')->assertSuccessful();

        $turbo->refresh();
        $this->assertSame('2026-12-15', $turbo->entrega_prometida_em->toDateString());
        $this->assertSame(2, $turbo->entrega_prometida_prazo_dias);
        $this->assertSame('Entrega Expressa · Chega até ter., 15/12 (estimada)', $turbo->entrega_prometida_texto);
        $this->assertTrue(EntregaPrometida::paraTela($turbo)['estimada']);
        $this->assertSame('2026-12-20', $jaTem->fresh()->entrega_prometida_em->toDateString());
        $this->assertNull($antigo->fresh()->entrega_prometida_em);
    }
}
