<?php

namespace Tests\Feature\Checkout;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\FreteEmbutido;
use App\Modules\Checkout\Support\PrazoDoFornecedor;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Operacional\Models\ShippingMethod;
use App\Services\MercadoPago\MercadoPagoPaymentService;
use App\Support\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Prazo do fornecedor (pedido do Lira 28/11/2026): o projetor #656 vem do
 * AliExpress em 10 a 20 dias úteis, mas a loja prometia "Receba SEGUNDA" e
 * "entregue em até 7 dias úteis". Com prazo_fornecedor_min/max, toda promessa
 * de prazo do produto é "Chega entre DD/MM e DD/MM", em dias úteis a partir de
 * hoje (sem fim de semana e feriado); sem o campo, nada muda.
 */
class PrazoDoFornecedorTest extends TestCase
{
    use RefreshDatabase;

    private const CEP_SP = '01310-100';

    private const CEP_MANAUS = '69005-010';

    private ShippingMethod $frete;

    protected function setUp(): void
    {
        parent::setUp();
        // Sábado, 28/11/2026, 14h em Brasília (o dia do pedido do Lira, depois do corte das 13h).
        Carbon::setTestNow(Carbon::parse('2026-11-28 14:00', 'America/Sao_Paulo'));
        $this->withoutVite();
        config([
            'frete_embutido.ativo' => true,
            'frete_embutido.fixo_na_navegacao' => false,
            'frete_embutido.folga_dias' => 2,
            'frete_embutido.transportadoras_melhor_envio' => [],
            'entrega_expressa.horario_entrega' => '21h',
            'entrega_expressa.motoboy.ignorar_horario' => true,
            'entrega_expressa.motoboy.valor_sp' => 39.0,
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

    /** PAC R$ 20 em 8 dias úteis, SEDEX R$ 30 em 3 (R$ 9,94 em SP). */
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
            $sp = fn ($p) => str_starts_with($p['cepDestino'], '0');
            if (str_contains($request->url(), '/preco/')) {
                return Http::response(collect($request['parametrosProduto'])->map(fn ($p) => [
                    'coProduto' => $p['coProduto'], 'nuRequisicao' => $p['nuRequisicao'],
                    'pcFinal' => $p['coProduto'] === '03220' ? ($sp($p) ? '9,94' : '30,00') : ($sp($p) ? '15,45' : '20,00'),
                ])->all());
            }

            return Http::response(collect($request['parametrosPrazo'])->map(fn ($p) => [
                'coProduto' => $p['coProduto'], 'nuRequisicao' => $p['nuRequisicao'],
                'prazoEntrega' => $p['coProduto'] === '03220' ? 3 : 8,
            ])->all());
        });
    }

    private function produto(array $extra = []): Product
    {
        return Product::factory()->create(['price' => 100, 'stock' => 5, 'is_active' => true, ...$extra]);
    }

    private function doFornecedor(int $min = 10, int $max = 20): Product
    {
        return $this->produto(['prazo_fornecedor_min' => $min, 'prazo_fornecedor_max' => $max, 'origem_envio' => Product::ORIGEM_DROPSHIPPING]);
    }

    public function test_datas_contam_dias_uteis_a_partir_de_hoje_sem_fim_de_semana_e_feriado(): void
    {
        $prazo = app(PrazoDoFornecedor::class);

        // Sábado 28/11: conta a partir de segunda 30/11. 10 dias úteis = seg. 14/12;
        // 20 dias úteis = 29/12, porque 25/12 (Natal) não conta.
        $this->assertSame('Chega entre 14/12 e 29/12', $prazo->chega(['min' => 10, 'max' => 20]));
        $this->assertSame(['de' => '2026-12-14', 'ate' => '2026-12-29'], array_map(fn ($dia) => $dia->toDateString(), $prazo->datas(['min' => 10, 'max' => 20])));

        // Terça 24/11 às 10h: 10 dias úteis = 08/12; 20 = 22/12.
        $terca = Carbon::parse('2026-11-24 10:00', 'America/Sao_Paulo');
        $this->assertSame('Chega entre 08/12 e 22/12', $prazo->chega(['min' => 10, 'max' => 20], $terca));
        // Mínimo igual ao máximo: uma data só.
        $this->assertSame('Chega até 08/12', $prazo->chega(['min' => 10, 'max' => 10], $terca));
    }

    public function test_normaliza_um_campo_so_e_invertidos(): void
    {
        $this->assertNull(PrazoDoFornecedor::normalizar(null, null));
        $this->assertNull(PrazoDoFornecedor::normalizar(0, ''));
        $this->assertSame(['min' => 15, 'max' => 15], PrazoDoFornecedor::normalizar(null, 15));
        $this->assertSame(['min' => 10, 'max' => 20], PrazoDoFornecedor::normalizar(20, 10));
    }

    public function test_variacao_herda_o_prazo_do_pai_e_carrinho_usa_o_maior(): void
    {
        $pai = $this->doFornecedor(10, 20);
        $variacao = $this->produto(['parent_product_id' => $pai->id, 'origem_envio' => Product::ORIGEM_DROPSHIPPING]);
        $outro = $this->doFornecedor(7, 25);

        $this->assertSame(['min' => 10, 'max' => 20], PrazoDoFornecedor::doProduto($variacao->fresh()));
        $this->assertNull(PrazoDoFornecedor::doProduto($this->produto()));
        $this->assertSame(['min' => 10, 'max' => 25], PrazoDoFornecedor::doCarrinho([
            ['product' => $variacao->fresh()], ['product' => $outro], ['product' => $this->produto()],
        ]));
    }

    public function test_calculadora_da_pagina_mostra_a_data_do_fornecedor_em_sp_e_em_manaus(): void
    {
        $produto = $this->doFornecedor();

        foreach ([self::CEP_SP, self::CEP_MANAUS] as $cep) {
            $resposta = $this->getJson('/frete/prazo?cep='.preg_replace('/\D/', '', $cep).'&produto='.$produto->id)->assertOk();

            $resposta
                ->assertJsonPath('entrega_expressa', null)
                ->assertJsonPath('motoboy', null)
                ->assertJsonPath('turbo', null)
                ->assertJsonPath('prazo_fornecedor.chega', 'Chega entre 14/12 e 29/12')
                ->assertJsonPath('flex_mensagem', 'Chega entre 14/12 e 29/12')
                ->assertJsonPath('entregas.0.nome', 'Entrega Normal')
                ->assertJsonPath('entregas.0.chega', 'Chega entre 14/12 e 29/12')
                ->assertJsonPath('entregas.0.preco', 0)
                ->assertJsonPath('opcoes.0.mensagem', 'Chega entre 14/12 e 29/12');
            $this->assertCount(1, $resposta->json('entregas'), $cep);
            $this->assertCount(1, $resposta->json('opcoes'), $cep);
            $this->assertStringNotContainsString('Receba', json_encode($resposta->json(), JSON_UNESCAPED_UNICODE), $cep);
        }
    }

    public function test_produto_sem_prazo_do_fornecedor_continua_igual(): void
    {
        $produto = $this->produto();

        // Grande SP no sábado: Entrega Rápida na segunda e Entrega Expressa (motoboy).
        $sp = $this->getJson('/frete/prazo?cep=01310100&produto='.$produto->id)->assertOk()
            ->assertJsonPath('prazo_fornecedor', null)
            ->assertJsonPath('entrega_expressa.mensagem', 'Receba SEGUNDA')
            ->assertJsonPath('entregas.0.nome', 'Entrega Rápida')
            ->assertJsonPath('entregas.0.chega', 'Chega até seg., 30/11')
            ->assertJsonPath('entregas.1.nome', 'Entrega Expressa');
        $this->assertCount(2, $sp->json('entregas'));
        $this->assertArrayNotHasKey('fornecedor', $sp->json());

        // Manaus: PAC 8 dias úteis + 2 de postagem e SEDEX pela diferença.
        $this->getJson('/frete/prazo?cep=69005010&produto='.$produto->id)->assertOk()
            ->assertJsonPath('prazo_fornecedor', null)
            ->assertJsonPath('entregas.0.nome', 'Entrega Normal')
            ->assertJsonPath('entregas.0.chega', 'Chega de 8 a 10 dias úteis')
            ->assertJsonPath('entregas.1.nome', 'Entrega Expressa')
            ->assertJsonPath('entregas.1.tipo', 'sedex');

        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]);
        $checkout = $this->getJson('/finalizacao/entrega-gratis?cep=01310100')->assertOk()
            ->assertJsonPath('prazo_fornecedor', null)
            ->assertJsonPath('entregas.0.nome', 'Entrega Rápida')
            ->assertJsonPath('entregas.0.chega', 'Chega até seg., 30/11')
            ->assertJsonPath('entregas.1.tipo', 'motoboy');
        $this->assertNotNull($checkout->json('entrega_expressa'));
    }

    public function test_checkout_com_item_misto_promete_o_prazo_do_fornecedor_e_sem_expressa(): void
    {
        Mail::fake();
        $comum = $this->produto();
        $doFornecedor = $this->doFornecedor();
        $this->post('/carrinho', ['product_id' => $comum->id, 'quantity' => 1]);
        $this->post('/carrinho', ['product_id' => $doFornecedor->id, 'quantity' => 1]);

        foreach (['01310100', '69005010'] as $cep) {
            $resposta = $this->getJson('/finalizacao/entrega-gratis?cep='.$cep)->assertOk()
                ->assertJsonPath('entrega_expressa', null)
                ->assertJsonPath('turbo', null)
                ->assertJsonPath('motoboy', null)
                ->assertJsonPath('prazo', 20)
                ->assertJsonPath('prazo_fornecedor.chega', 'Chega entre 14/12 e 29/12')
                ->assertJsonPath('entregas.0.id', 'gratis')
                ->assertJsonPath('entregas.0.nome', 'Entrega Normal')
                ->assertJsonPath('entregas.0.chega', 'Chega entre 14/12 e 29/12');
            $this->assertCount(1, $resposta->json('entregas'), $cep);
        }

        // SEDEX vindo do navegador não vale: o pedido sai no frete grátis.
        $this->mock(MercadoPagoPaymentService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createPixPayment')->once()->andReturn([
                'id' => 77, 'status' => 'pending',
                'point_of_interaction' => ['transaction_data' => ['qr_code' => 'pix', 'qr_code_base64' => 'abc']],
            ]);
        });
        $this->postJson('/finalizacao/entrega', [
            'shipping_method_id' => $this->frete->id,
            'turbo' => true,
            'guest' => ['name' => 'Maria Cliente', 'email' => 'maria@exemplo.com', 'cpf' => '123.456.789-09', 'phone' => '(92) 99999-0000'],
            'new_address' => [
                'recipient_name' => 'Maria Cliente', 'phone' => '(92) 99999-0000', 'zip' => self::CEP_MANAUS,
                'street' => 'Rua A', 'number' => '20', 'neighborhood' => 'Centro', 'city' => 'Manaus', 'state' => 'AM',
            ],
        ])->assertOk();
        $this->post('/finalizacao/pagamento', ['payment_method' => 'pix', 'split' => false, 'terms_accepted' => true])->assertOk();

        $order = Order::firstOrFail();
        $this->assertNotSame(FreteEmbutido::TURBO, $order->shipping_carrier_name);
    }

    public function test_pagina_do_produto_recebe_o_prazo_do_fornecedor(): void
    {
        $produto = $this->doFornecedor();
        $comum = $this->produto();

        $this->get('/produtos/'.$produto->slug)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('prazosFornecedor.'.$produto->id.'.chega', 'Chega entre 14/12 e 29/12')
                ->where('prazosFornecedor.'.$produto->id.'.min', 10)
                ->where('prazosFornecedor.'.$produto->id.'.max', 20));

        $this->get('/produtos/'.$comum->slug)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('prazosFornecedor', null));

        // Estoque local (04/12/2026): o prazo fica guardado, a página usa o prazo normal.
        $produto->update(['origem_envio' => Product::ORIGEM_ESTOQUE_LOCAL]);
        $this->get('/produtos/'.$produto->slug)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('prazosFornecedor', null));
        $this->getJson('/frete/prazo?cep=01310100&produto='.$produto->id)->assertOk()
            ->assertJsonPath('prazo_fornecedor', null)
            ->assertJsonPath('entregas.0.nome', 'Entrega Rápida');
    }

    public function test_admin_grava_o_prazo_do_fornecedor(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $produto = $this->produto();
        $dados = fn (array $extra) => [
            'name' => $produto->name,
            'category_id' => $produto->category_id,
            'price' => $produto->price,
            'stock' => $produto->stock,
            'is_active' => true,
            ...$extra,
        ];

        $this->actingAs($admin)->put("/admin/produtos/{$produto->id}", $dados(['prazo_fornecedor_min' => 20, 'prazo_fornecedor_max' => 10]))->assertRedirect();
        $produto->refresh();
        $this->assertSame([10, 20], [$produto->prazo_fornecedor_min, $produto->prazo_fornecedor_max]);

        $this->actingAs($admin)->get("/admin/produtos/{$produto->id}/editar")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('product.prazo_fornecedor_max', 20));

        $this->actingAs($admin)->put("/admin/produtos/{$produto->id}", $dados(['prazo_fornecedor_min' => null, 'prazo_fornecedor_max' => null]))->assertRedirect();
        $produto->refresh();
        $this->assertNull($produto->prazo_fornecedor_min);
        $this->assertNull(PrazoDoFornecedor::doProduto($produto));
    }
}
