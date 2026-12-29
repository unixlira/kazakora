<?php

namespace Tests\Feature\BeautyKora;

use App\Models\MelhorEnvioToken;
use App\Models\User;
use App\Modules\BeautyKora\Models\BeautyKoraCliente;
use App\Modules\BeautyKora\Models\BeautyKoraPedido;
use App\Modules\BeautyKora\Models\BeautyKoraProduto;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Review;
use App\Modules\Checkout\Models\Coupon;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Services\CheckoutOutroSite;
use App\Modules\Checkout\Support\FreteEmbutido;
use App\Modules\Fiscal\Models\Company;
use App\Services\MercadoPago\MercadoPagoPaymentService;
use App\Support\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Checkout do Beauty Kora pelo Mercado Pago da KazaKora (pedido 2026-10-14):
 * pedido da loja com site_origem beautykora, entrega FULL na Grande SP ou
 * grátis com a opção TURBO fora dela, e "Meus pedidos" do cliente logado.
 */
class CheckoutBeautyKoraTest extends TestCase
{
    use RefreshDatabase;

    private const CEP_FULL = '01310-100';

    private const CEP_FORA = '30130-000';

    private Product $produto;

    protected function setUp(): void
    {
        parent::setUp();
        PaymentGateway::setActive(PaymentGateway::MERCADOPAGO);
        // O mecanismo de transportadora extra do Melhor Envio continua testado com a Loggi,
        // mesmo com ela desligada na loja desde 01/12/2026 (config vazia).
        config(['frete_embutido.transportadoras_melhor_envio' => ['Loggi']]);
        Mail::fake();
        Bus::fake();

        $this->produto = Product::factory()->create([
            'sku' => 'BEL-BLU-01', 'name' => 'Blush Líquido 10ml', 'price' => 100.00, 'stock' => 5, 'is_active' => true,
            'discount_percentage' => null, 'discount_amount' => null,
        ]);
        // Não clonado: aqui conta a entrega; o +5% do clonado está em PrecoRegiaoBeautyKoraTest.
        BeautyKoraProduto::create(['product_id' => $this->produto->id, 'ordem' => 1, 'ativo' => true, 'clonado' => false]);
    }

    private function itens(int $quantidade = 2): array
    {
        return [['variante' => 'kzv-'.$this->produto->id, 'quantidade' => $quantidade]];
    }

    private function pedido(array $extra = []): array
    {
        return array_replace_recursive([
            'itens' => $this->itens(),
            // Sem desconto no Pix na Beauty Kora (29/12/2026): Pix = preço cheio.
            'total_esperado' => 20000,
            'cliente' => ['name' => 'Maria da Silva Souza', 'email' => 'maria@exemplo.com', 'cpf' => '123.456.789-09', 'phone' => '11988887777'],
            'endereco' => ['zip' => self::CEP_FULL, 'street' => 'Av. Paulista', 'number' => '1000', 'neighborhood' => 'Bela Vista', 'city' => 'São Paulo', 'state' => 'sp'],
            'pagamento' => ['metodo' => 'pix'],
        ], $extra);
    }

    private function mercadoPago(callable $configurar): void
    {
        $this->mock(MercadoPagoPaymentService::class, function ($mock) use ($configurar) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $configurar($mock);
        });
    }

    /** TURBO de R$ 25 (SEDEX chega 4 dias antes) fora da Grande SP. */
    private function comTurbo(): void
    {
        $this->partialMock(FreteEmbutido::class, fn ($mock) => $mock->shouldReceive('entregaDoCarrinho')->andReturn([
            'prazo' => 8, 'turbo' => ['preco' => 25.0, 'prazo' => 4, 'dias_a_menos' => 4], 'estimado' => false, 'desconto_plataforma' => 0.0,
        ]));
    }

    /**
     * Caixa de 600 g cujo preço já paga R$ 20 de PAC (8 dias), com TURBO de
     * R$ 25, e o Melhor Envio cotando Loggi Express a R$ $loggi (3 dias) e
     * Jadlog (fora da lista, não aparece).
     */
    private function comLoggi(float $loggi): void
    {
        $this->partialMock(FreteEmbutido::class, fn ($mock) => $mock->shouldReceive('entregaDoCarrinho')->andReturn([
            'prazo' => 8, 'turbo' => ['preco' => 25.0, 'prazo' => 4, 'dias_a_menos' => 4], 'estimado' => false, 'desconto_plataforma' => 0.0,
            'servico' => 'pac', 'custo' => 20.0, 'peso_g' => 600,
        ]));
        Company::create([
            'razao_social' => 'Kazakora Comércio Ltda', 'nome_fantasia' => 'KazaKora', 'cnpj' => '65604590000107',
            'regime_tributario' => Company::REGIME_SIMPLES_NACIONAL, 'phone' => '(11) 91234-5678', 'email' => 'contato@kazakora.com',
            'zip' => '03187-040', 'street' => 'Rua da Loja', 'number' => '100', 'neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP',
        ]);
        MelhorEnvioToken::create([
            'account_label' => 'KazaKora', 'access_token' => 'token-me', 'refresh_token' => 'refresh-me',
            'token_expires_at' => now()->addDays(10), 'scopes' => ['shipping-calculate'],
        ]);
        config(['services.melhorenvio.api_base_url' => 'https://melhorenvio.test/api/v2']);
        Http::fake(['melhorenvio.test/*' => Http::response([
            ['id' => 3, 'name' => '.Package', 'price' => '14.94', 'delivery_time' => 7, 'company' => ['name' => 'Jadlog']],
            ['id' => 31, 'name' => 'Express', 'price' => (string) $loggi, 'delivery_time' => 3, 'company' => ['name' => 'Loggi']],
            ['id' => 32, 'name' => 'Coleta', 'error' => 'Transportadora não atende este trecho.', 'company' => ['name' => 'Loggi']],
        ])]);
    }

    public function test_resumo_traz_avaliacoes_do_carrossel_com_avatar_e_sem_o_nome_da_kazakora(): void
    {
        $cliente = User::factory()->create(['name' => 'Carla Souza']);
        // Carrossel só com nota 5 e elogio claro (#1185): a mais recente vem primeiro.
        Review::create(['user_id' => User::factory()->create()->id, 'product_id' => $this->produto->id, 'rating' => 5, 'comment' => 'Gostei bastante, recomendo a todos.', 'ocultar_nome' => true]);
        $this->travel(1)->minutes();
        Review::create(['user_id' => $cliente->id, 'product_id' => $this->produto->id, 'rating' => 5, 'comment' => 'Chegou rápido e funciona muito bem, recomendo.']);

        $resposta = $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FORA])
            ->assertOk()
            ->assertJsonCount(2, 'avaliacoes')
            ->assertJsonPath('avaliacoes.0.nome', 'Carla Souza')
            ->assertJsonPath('avaliacoes.1.nome', 'Cliente');

        // Sem rosto de banco (2026-11-23): o avatar é o círculo com as iniciais.
        $this->assertStringStartsWith('data:image/svg+xml;base64,', $resposta->json('avaliacoes.0.avatar'));
        $this->assertSame('CS', $resposta->json('avaliacoes.0.iniciais'));
    }

    public function test_resumo_so_traz_avaliacoes_do_produto_do_carrinho(): void
    {
        // Outro produto do site e produto fora do site: nenhum completa o carrossel (2026-10-24).
        $batom = Product::factory()->create(['is_active' => true]);
        BeautyKoraProduto::create(['product_id' => $batom->id, 'ordem' => 2, 'ativo' => true, 'clonado' => false]);
        $parafusadeira = Product::factory()->create(['is_active' => true]);
        Review::create(['user_id' => User::factory()->create()->id, 'product_id' => $batom->id, 'rating' => 5, 'comment' => 'Cor linda e dura o dia todo.']);
        Review::create(['user_id' => User::factory()->create()->id, 'product_id' => $parafusadeira->id, 'rating' => 5, 'comment' => 'Torque forte, bateria boa.']);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FORA])
            ->assertOk()
            ->assertJsonCount(0, 'avaliacoes');

        Review::create(['reviewer_name' => 'Ana Lima', 'uf' => 'RJ', 'product_id' => $this->produto->id, 'rating' => 5, 'comment' => 'Pele macia já no primeiro uso, adorei.']);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FORA])
            ->assertJsonCount(1, 'avaliacoes')
            ->assertJsonPath('avaliacoes.0.nome', 'Ana Lima')
            ->assertJsonPath('avaliacoes.0.uf', 'RJ');
    }

    public function test_fora_da_grande_sp_mostra_correios_turbo_e_loggi_pela_diferenca(): void
    {
        $this->comLoggi(27.5);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FORA])
            ->assertOk()
            ->assertJsonPath('entrega.escolhida', 'correios')
            ->assertJsonCount(3, 'entrega.opcoes')
            ->assertJsonPath('entrega.opcoes.0.transportadora', 'Correios')
            ->assertJsonPath('entrega.opcoes.0.servico', 'PAC')
            ->assertJsonPath('entrega.opcoes.0.preco', 0)
            ->assertJsonPath('entrega.opcoes.0.prazo', 8)
            ->assertJsonPath('entrega.opcoes.1.id', 'turbo')
            ->assertJsonPath('entrega.opcoes.2.id', 'me:31')
            ->assertJsonPath('entrega.opcoes.2.transportadora', 'Loggi')
            ->assertJsonPath('entrega.opcoes.2.servico', 'Express')
            ->assertJsonPath('entrega.opcoes.2.preco', 750)
            ->assertJsonPath('entrega.opcoes.2.prazo', 3)
            ->assertJsonPath('total', 20000);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FORA, 'frete' => 'me:31'])
            ->assertOk()
            ->assertJsonPath('entrega.escolhida', 'me:31')
            ->assertJsonPath('entrega.turbo_escolhido', false)
            ->assertJsonPath('frete', 750)
            ->assertJsonPath('total', 20750)
            ->assertJsonPath('total_pix', 20750);
    }

    public function test_loggi_mais_barata_que_o_frete_embutido_sai_gratis_e_vai_no_pedido(): void
    {
        $this->comLoggi(12.0);
        $this->mercadoPago(fn ($mock) => $mock->shouldReceive('createPixPayment')->once()
            ->withArgs(fn ($valor) => $valor === 200.0)
            ->andReturn(['id' => 79, 'status' => 'pending']));

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FORA])
            ->assertJsonPath('entrega.opcoes.2.preco', 0);

        $resposta = $this->postJson('/api/beautykora/checkout/pedido', $this->pedido([
            'frete' => 'me:31',
            'endereco' => ['zip' => self::CEP_FORA, 'city' => 'Belo Horizonte', 'state' => 'MG'],
        ]))->assertCreated();

        $order = Order::findOrFail($resposta->json('pedido.id'));
        $this->assertSame('Loggi Express', $order->shipping_carrier_name);
        $this->assertNull($order->shipping_method_id);
        $this->assertSame('0.00', $order->shipping_cost);
    }

    public function test_grande_sp_tem_full_primeiro_e_tambem_correios_e_loggi(): void
    {
        $this->comLoggi(27.5);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FULL])
            ->assertOk()
            ->assertJsonPath('entrega.escolhida', 'full')
            ->assertJsonPath('entrega.opcoes.0.id', 'full')
            ->assertJsonPath('entrega.opcoes.1.id', 'correios')
            // TURBO também na área Full (pedido 2026-10-23).
            ->assertJsonPath('entrega.opcoes.2.id', 'turbo')
            ->assertJsonPath('entrega.opcoes.3.id', 'me:31')
            ->assertJsonCount(4, 'entrega.opcoes')
            ->assertJsonPath('frete', 0);
    }

    public function test_opcao_de_entrega_que_sumiu_nao_vira_outra_calada(): void
    {
        $this->comTurbo();
        $this->mercadoPago(fn ($mock) => $mock->shouldReceive('createPixPayment')->never());

        $this->postJson('/api/beautykora/checkout/pedido', $this->pedido([
            'frete' => 'me:31',
            'endereco' => ['zip' => self::CEP_FORA, 'city' => 'Belo Horizonte', 'state' => 'MG'],
        ]))->assertStatus(409)->assertJsonPath('resumo.entrega.escolhida', 'correios');

        $this->assertSame(0, Order::count());
    }

    /** Na área Full o TURBO também aparece (pedido 2026-10-23), sem o "dias antes". */
    public function test_cep_da_grande_sp_tem_entrega_full_e_turbo(): void
    {
        $this->comTurbo();

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FULL])
            ->assertOk()
            ->assertJsonPath('entrega.full.local', 'São Paulo')
            ->assertJsonPath('entrega.turbo', ['preco' => 2500, 'prazo_dias' => 4, 'dias_a_menos' => null])
            ->assertJsonPath('frete', 0)
            ->assertJsonPath('total', 20000)
            ->assertJsonPath('total_pix', 20000);
    }

    public function test_fora_da_grande_sp_turbo_soma_o_frete_e_o_pix_nao_desconta(): void
    {
        $this->comTurbo();

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FORA])
            ->assertOk()
            ->assertJsonPath('entrega.full', null)
            ->assertJsonPath('entrega.turbo.preco', 2500)
            ->assertJsonPath('entrega.turbo.dias_a_menos', 4)
            ->assertJsonPath('prazo_dias', 8)
            ->assertJsonPath('total', 20000);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FORA, 'turbo' => true])
            ->assertOk()
            ->assertJsonPath('entrega.turbo_escolhido', true)
            ->assertJsonPath('frete', 2500)
            ->assertJsonPath('total', 22500)
            ->assertJsonPath('desconto_pix', 0)
            ->assertJsonPath('desconto_pix_percentual', 0)
            ->assertJsonPath('total_pix', 22500);
    }

    public function test_pedido_com_turbo_grava_o_sedex_no_frete(): void
    {
        $this->comTurbo();
        $this->mercadoPago(fn ($mock) => $mock->shouldReceive('createPixPayment')->once()
            ->withArgs(fn ($valor) => $valor === 225.0)
            ->andReturn(['id' => 77, 'status' => 'pending']));

        $resposta = $this->postJson('/api/beautykora/checkout/pedido', $this->pedido([
            'turbo' => true,
            'total_esperado' => 22500,
            'endereco' => ['zip' => self::CEP_FORA, 'city' => 'Belo Horizonte', 'state' => 'MG'],
        ]))->assertCreated();

        $order = Order::findOrFail($resposta->json('pedido.id'));
        $this->assertSame(Order::SITE_BEAUTYKORA, $order->site_origem);
        $this->assertSame(Order::PROJETO_BEAUTYKORA, $order->fresh()->projeto_origem);
        $this->assertSame(FreteEmbutido::TURBO, $order->shipping_carrier_name);
        $this->assertNull($order->shipping_method_id);
        $this->assertSame('25.00', $order->shipping_cost);
        $this->assertSame('0.00', $order->pix_discount_amount);
        $this->assertSame('225.00', $order->total);
    }

    public function test_turbo_pedido_na_area_full_e_cobrado(): void
    {
        $this->comTurbo();
        $this->mercadoPago(fn ($mock) => $mock->shouldReceive('createPixPayment')->once()->andReturn(['id' => 78, 'status' => 'pending']));

        $resposta = $this->postJson('/api/beautykora/checkout/pedido', $this->pedido(['turbo' => true, 'total_esperado' => 22500]))->assertCreated();

        $order = Order::findOrFail($resposta->json('pedido.id'));
        $this->assertSame(FreteEmbutido::TURBO, $order->shipping_carrier_name);
        $this->assertSame('25.00', $order->shipping_cost);
    }

    public function test_cupom_so_da_kazakora_e_recusado(): void
    {
        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FORA, 'cupom' => 'BLACKFRIDAY'])
            ->assertOk()
            ->assertJsonPath('cupom', null)
            ->assertJsonPath('cupom_erro', 'Cupom não encontrado. Confira o código.');
    }

    public function test_produto_que_nao_esta_no_beauty_kora_e_recusado(): void
    {
        $outro = Product::factory()->create(['is_active' => true, 'stock' => 3]);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => [['variante' => 'kzv-'.$outro->id, 'quantidade' => 1]]])
            ->assertStatus(422)
            ->assertJsonPath('errors.itens.0', 'Este produto não está mais à venda no Beauty Kora.');
    }

    public function test_pix_pago_e_conferido_pelo_token_do_beauty_kora(): void
    {
        $this->mercadoPago(function ($mock) {
            $mock->shouldReceive('createPixPayment')->once()
                ->andReturn(['id' => 555, 'status' => 'pending', 'point_of_interaction' => ['transaction_data' => ['qr_code' => 'pix-copia', 'qr_code_base64' => 'abc']]]);
            $mock->shouldReceive('retrievePayment')->with('555')->andReturn(['status' => 'approved']);
        });

        $resposta = $this->postJson('/api/beautykora/checkout/pedido', $this->pedido())
            ->assertCreated()
            ->assertJsonPath('pix.copia_e_cola', 'pix-copia')
            ->assertJsonPath('pedido.total', 20000);

        $order = Order::findOrFail($resposta->json('pedido.id'));
        $this->assertSame($resposta->json('token'), CheckoutOutroSite::token($order));

        // O pedido do Beauty Kora não abre pela rota do FerraKora.
        $this->getJson("/api/ferrakora/checkout/pedido/{$order->id}?token=".$resposta->json('token'))->assertNotFound();
        $this->getJson("/api/beautykora/checkout/pedido/{$order->id}?token=".$resposta->json('token'))
            ->assertOk()
            ->assertJsonPath('pedido.pago', true);
    }

    public function test_cliente_logado_ve_o_pedido_em_meus_pedidos_com_a_situacao_da_kazakora(): void
    {
        $cliente = BeautyKoraCliente::query()->create(['name' => 'Maria', 'email' => 'maria@exemplo.com', 'password' => 'segredo123']);
        $token = $cliente->createToken('site')->plainTextToken;
        $this->mercadoPago(fn ($mock) => $mock->shouldReceive('createPixPayment')->once()->andReturn(['id' => 9, 'status' => 'pending']));

        $resposta = $this->withToken($token)->postJson('/api/beautykora/checkout/pedido', $this->pedido())->assertCreated();

        $pedido = BeautyKoraPedido::query()->sole();
        $this->assertSame($resposta->json('pedido.id'), $pedido->order_id);
        $this->assertSame('kzv-'.$this->produto->id, $pedido->variante_id);
        $this->assertSame(2, $pedido->quantidade);

        $this->withToken($token)->getJson('/api/beautykora/pedidos')->assertOk()->assertJsonPath('orders.0.status', 'pending');
        Order::findOrFail($pedido->order_id)->update(['status' => Order::STATUS_PAID]);
        $this->withToken($token)->getJson('/api/beautykora/pedidos')->assertOk()->assertJsonPath('orders.0.status', 'paid');
    }

    public function test_sem_login_nao_grava_meus_pedidos(): void
    {
        $this->mercadoPago(fn ($mock) => $mock->shouldReceive('createPixPayment')->once()->andReturn(['id' => 10, 'status' => 'pending']));

        $this->postJson('/api/beautykora/checkout/pedido', $this->pedido())->assertCreated();

        $this->assertSame(0, BeautyKoraPedido::count());
    }

    private function cupom(array $extra = []): Coupon
    {
        return Coupon::create([
            'code' => 'BELEZA10', 'name' => 'Beleza 10', 'discount_type' => Coupon::TYPE_PERCENTAGE, 'discount_value' => 10,
            'is_active' => true, ...$extra,
        ]);
    }

    public function test_cupom_sai_dos_produtos_e_o_pix_nao_desconta_sem_o_bemvindo(): void
    {
        $this->cupom();

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FULL, 'cupom' => ' beleza10 '])
            ->assertOk()
            ->assertJsonPath('cupom.codigo', 'BELEZA10')
            ->assertJsonPath('cupom.descricao', '10% de desconto')
            ->assertJsonPath('cupom.desconto', 2000)
            ->assertJsonPath('cupom_erro', null)
            ->assertJsonPath('subtotal', 20000)
            ->assertJsonPath('total', 18000)
            // Sem Pix na Beauty Kora (29/12/2026): só o BEMVINDO traz o desconto do Pix.
            ->assertJsonPath('desconto_pix', 0)
            ->assertJsonPath('total_pix', 18000);
    }

    public function test_cupom_que_nao_vale_volta_o_motivo_e_nao_desconta(): void
    {
        $this->cupom(['min_order_value' => 500]);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FULL, 'cupom' => 'BELEZA10'])
            ->assertOk()
            ->assertJsonPath('cupom', null)
            ->assertJsonPath('cupom_erro', 'Este cupom vale para compras a partir de R$ 500,00.')
            ->assertJsonPath('total', 20000);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cupom' => 'NAOEXISTE'])
            ->assertOk()
            ->assertJsonPath('cupom_erro', 'Cupom não encontrado. Confira o código.');
    }

    public function test_pedido_com_cupom_grava_o_codigo_e_o_desconto_total(): void
    {
        $this->cupom();
        $this->mercadoPago(fn ($mock) => $mock->shouldReceive('createPixPayment')->once()
            ->withArgs(fn ($valor) => $valor === 180.0)
            ->andReturn(['id' => 91, 'status' => 'pending']));

        $resposta = $this->postJson('/api/beautykora/checkout/pedido', $this->pedido(['cupom' => 'BELEZA10', 'total_esperado' => 18000]))
            ->assertCreated();

        $order = Order::findOrFail($resposta->json('pedido.id'));
        $this->assertSame('BELEZA10', $order->coupon_code);
        $this->assertSame('20.00', $order->discount_amount);
        $this->assertSame('0.00', $order->pix_discount_amount);
        $this->assertSame('180.00', $order->total);
    }

    public function test_cupom_que_expirou_antes_de_pagar_nao_cria_pedido(): void
    {
        $this->cupom(['expires_at' => now()->subDay()]);
        $this->mercadoPago(fn ($mock) => $mock->shouldNotReceive('createPixPayment'));

        $this->postJson('/api/beautykora/checkout/pedido', $this->pedido(['cupom' => 'BELEZA10', 'total_esperado' => 17100]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('cupom');

        $this->assertSame(0, Order::count());
    }

    public function test_cupom_de_um_por_cliente_ja_usado_pelo_email_nao_vale(): void
    {
        $this->cupom(['one_per_customer' => true]);
        $usuario = User::factory()->create(['email' => 'maria@exemplo.com']);
        Order::create([
            'user_id' => $usuario->id, 'status' => Order::STATUS_PAID, 'origin' => Order::ORIGIN_STORE, 'coupon_code' => 'BELEZA10',
            'shipping_name' => 'X', 'shipping_phone' => '11999990000', 'shipping_zip' => '01000000', 'shipping_street' => 'Rua',
            'shipping_number' => '1', 'shipping_neighborhood' => 'Centro', 'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 100, 'shipping_cost' => 0, 'total' => 90,
        ]);

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cupom' => 'BELEZA10', 'email' => 'maria@exemplo.com'])
            ->assertOk()
            ->assertJsonPath('cupom_erro', 'Você já usou este cupom em outra compra.');
    }

    /** BEMVINDO de 3% (config loja.cupom_automatico), o cupom do pop-up de boas-vindas. */
    private function bemVindo(): Coupon
    {
        config(['loja.cupom_automatico' => 'BEMVINDO']);

        // A migration de 2026-10-24 já cria o BEMVINDO; aqui fixa os 3%.
        return Coupon::updateOrCreate(['code' => 'BEMVINDO'], [
            'name' => 'Boas-vindas', 'discount_type' => Coupon::TYPE_PERCENTAGE, 'discount_value' => 3,
            'is_active' => true, 'min_order_value' => null, 'expires_at' => null, 'max_uses' => null, 'one_per_customer' => false,
        ]);
    }

    /** Pedido do Lira (29/12/2026): sem Pix na Beauty Kora, a não ser com o cupom de boas-vindas. */
    public function test_com_o_bemvindo_o_pix_volta_a_descontar(): void
    {
        $this->bemVindo();

        $this->postJson('/api/beautykora/checkout/resumo', ['itens' => $this->itens(), 'cep' => self::CEP_FULL, 'cupom' => 'bemvindo'])
            ->assertOk()
            ->assertJsonPath('cupom.codigo', 'BEMVINDO')
            ->assertJsonPath('desconto_cupom', 600)
            ->assertJsonPath('total', 19400)
            // 5% do "Desconto Checkout" sobre 200, como antes.
            ->assertJsonPath('desconto_pix', 1000)
            ->assertJsonPath('total_pix', 18400);
    }

    public function test_pedido_pix_com_o_bemvindo_cobra_com_desconto_e_sem_cupom_cobra_cheio(): void
    {
        $this->bemVindo();
        // Com o BEMVINDO o Mercado Pago cobra 184 (200 - 6 do cupom - 10 do Pix); sem cupom, 200 cheio.
        $this->mercadoPago(function ($mock) {
            $mock->shouldReceive('createPixPayment')->once()->ordered()
                ->withArgs(fn ($valor) => $valor === 184.0)->andReturn(['id' => 92, 'status' => 'pending']);
            $mock->shouldReceive('createPixPayment')->once()->ordered()
                ->withArgs(fn ($valor) => $valor === 200.0)->andReturn(['id' => 93, 'status' => 'pending']);
        });

        $comCupom = $this->postJson('/api/beautykora/checkout/pedido', $this->pedido(['cupom' => 'BEMVINDO', 'total_esperado' => 18400]))->assertCreated();
        $semCupom = $this->postJson('/api/beautykora/checkout/pedido', $this->pedido([
            'total_esperado' => 20000,
            'cliente' => ['email' => 'ana@exemplo.com', 'name' => 'Ana Paula Lima'],
        ]))->assertCreated();

        $this->assertSame('10.00', Order::findOrFail($comCupom->json('pedido.id'))->pix_discount_amount);
        $this->assertSame('0.00', Order::findOrFail($semCupom->json('pedido.id'))->pix_discount_amount);
        $this->assertSame('200.00', Order::findOrFail($semCupom->json('pedido.id'))->total);
    }

    public function test_pedido_pix_com_total_antigo_com_desconto_e_recusado(): void
    {
        $this->mercadoPago(fn ($mock) => $mock->shouldReceive('createPixPayment')->never());

        $this->postJson('/api/beautykora/checkout/pedido', $this->pedido(['total_esperado' => 19000]))->assertStatus(409);

        $this->assertSame(0, Order::count());
    }
}
