<?php

namespace Tests\Feature\Loja;

use App\Models\User;
use App\Modules\Cart\Models\CartSnapshot;
use App\Modules\Cart\Models\CarrinhoAbandonadoSequencia as Registro;
use App\Modules\Cart\Support\CartManager;
use App\Modules\Cart\Support\Sequencia\ImportadorSequencia;
use App\Modules\Checkout\Models\LeadCheckout;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Operacional\Models\ShippingMethod;
use App\Services\Stripe\StripePaymentService;
use App\Support\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Stripe\PaymentIntent;
use Tests\TestCase;

/**
 * Carrinho salvo no aparelho (pedido 2026-12-04): visitante sem conta põe no
 * carrinho e, quando volta (sessão nova), o carrinho está lá pelo cookie
 * kazakora_carrinho.
 */
class CarrinhoSalvoNoAparelhoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function produto(array $extra = []): Product
    {
        return Product::factory()->create(['price' => 100, 'stock' => 10, 'is_active' => true, ...$extra]);
    }

    private function tokenDo(TestResponse $resposta): string
    {
        $cookie = $resposta->getCookie(CartManager::COOKIE);
        $this->assertNotNull($cookie, 'cookie do carrinho não veio');
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('lax', $cookie->getSameSite());
        $this->assertGreaterThan(now()->addDays(59)->timestamp, $cookie->getExpiresTime());

        return $cookie->getValue();
    }

    /** Sessão expirada / navegador fechado: some tudo da sessão, fica o cookie. */
    private function novaSessao(string $token): void
    {
        $this->flushSession();
        $this->withCookie(CartManager::COOKIE, $token);
    }

    public function test_visitante_volta_numa_sessao_nova_e_o_carrinho_esta_la(): void
    {
        $produto = $this->produto();

        $token = $this->tokenDo($this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 2]));

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $token);
        $salvo = CartSnapshot::sole();
        $this->assertSame($token, $salvo->token);
        $this->assertNotSame((string) $salvo->id, $token);

        $this->novaSessao($token);
        $this->assertNull(session('cart'));

        $this->get('/carrinho')->assertOk()->assertInertia(fn ($page) => $page
            ->where('items.0.product.id', $produto->id)
            ->where('items.0.quantity', 2)
            ->where('total', 200));

        $this->assertSame([$produto->id => 2], session('cart'));
        // Continua um registro só, agora na sessão nova.
        $this->assertSame(1, CartSnapshot::count());
        $this->assertSame(session()->getId(), CartSnapshot::sole()->session_id);
    }

    public function test_cookie_desconhecido_ou_invalido_nao_faz_nada(): void
    {
        $this->withCookie(CartManager::COOKIE, str_repeat('a', 40))->get('/carrinho')->assertOk();
        $this->assertNull(session('cart'));

        $this->flushSession();
        $this->withCookie(CartManager::COOKIE, '1')->get('/carrinho')->assertOk();
        $this->assertNull(session('cart'));
    }

    public function test_produto_inativo_ou_sem_estoque_some_e_quantidade_vai_ate_o_estoque(): void
    {
        $fica = $this->produto(['stock' => 10]);
        $desativado = $this->produto();
        $semEstoque = $this->produto();

        $this->post('/carrinho', ['product_id' => $fica->id, 'quantity' => 5]);
        $this->post('/carrinho', ['product_id' => $desativado->id, 'quantity' => 1]);
        $token = $this->tokenDo($this->post('/carrinho', ['product_id' => $semEstoque->id, 'quantity' => 1]));

        $desativado->update(['is_active' => false]);
        $semEstoque->update(['stock' => 0]);
        $fica->update(['stock' => 3, 'price' => 80]);

        $this->novaSessao($token);
        $this->get('/carrinho')->assertOk()->assertInertia(fn ($page) => $page
            ->has('items', 1)
            ->where('items.0.product.id', $fica->id)
            ->where('items.0.quantity', 3)
            // preço de agora, não o da hora em que pôs no carrinho
            ->where('total', 240));

        $this->assertSame([$fica->id => 3], session('cart'));
    }

    public function test_produto_apagado_ou_todos_indisponiveis_esquece_o_carrinho(): void
    {
        $produto = $this->produto();
        $token = $this->tokenDo($this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]));
        $produto->update(['is_active' => false]);

        $this->novaSessao($token);
        $resposta = $this->get('/carrinho')->assertOk();

        $this->assertNull(session('cart'));
        $this->assertSame(0, CartSnapshot::count());
        $this->assertTrue($resposta->getCookie(CartManager::COOKIE, false)->isCleared());
    }

    public function test_carrinho_esvaziado_apaga_o_registro_e_o_cookie(): void
    {
        $produto = $this->produto();
        $token = $this->tokenDo($this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]));

        $resposta = $this->delete("/carrinho/{$produto->id}");

        $this->assertSame(0, CartSnapshot::count());
        $this->assertTrue($resposta->getCookie(CartManager::COOKIE, false)->isCleared());

        $this->novaSessao($token);
        $this->get('/carrinho')->assertOk();
        $this->assertEmpty(session('cart'));
    }

    public function test_comprar_sem_login_guarda_o_produto_no_carrinho_salvo(): void
    {
        $produto = $this->produto();

        $resposta = $this->post('/comprar-agora', ['product_id' => $produto->id, 'quantity' => 2])
            ->assertRedirect(route('finalizacao.entrega'));
        $token = $this->tokenDo($resposta);

        // A finalização continua só com ele; o carrinho também já o tem.
        $this->assertSame([$produto->id => 2], session('compra_direta'));
        $this->assertSame([$produto->id => 2], session('cart'));
        $this->assertSame([$produto->id => 2], CartSnapshot::sole()->itens);

        // Desistiu e voltou outro dia: o produto está no carrinho.
        $this->novaSessao($token);
        $this->get('/carrinho')->assertOk()->assertInertia(fn ($page) => $page
            ->where('items.0.product.id', $produto->id)
            ->where('items.0.quantity', 2));
    }

    public function test_comprar_produto_que_ja_estava_no_carrinho_fica_com_a_maior_quantidade(): void
    {
        $produto = $this->produto();
        $outro = $this->produto();

        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 3]);
        $this->post('/carrinho', ['product_id' => $outro->id, 'quantity' => 1]);
        $this->post('/comprar-agora', ['product_id' => $produto->id, 'quantity' => 1]);

        $this->assertSame([$produto->id => 1], session('compra_direta'));
        $this->assertEquals([$produto->id => 3, $outro->id => 1], session('cart'));
    }

    public function test_compra_direta_concluida_tira_so_aquele_item_e_o_resto_continua(): void
    {
        Mail::fake();
        Queue::fake();
        $this->mockStripe();

        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $comprado = $this->produto();
        $fica = $this->produto();
        $metodo = ShippingMethod::factory()->create(['price' => 0, 'is_active' => true]);

        $this->actingAs($user)->post('/carrinho', ['product_id' => $fica->id, 'quantity' => 1]);
        $token = $this->tokenDo($this->actingAs($user)->post('/comprar-agora', ['product_id' => $comprado->id, 'quantity' => 1]));

        $pedido = $this->pagar($user, $metodo);

        // Cobrou só o item da compra direta.
        $this->assertSame([$comprado->id], $pedido->items()->pluck('product_id')->all());

        $this->assertSame([$fica->id => 1], session('cart'));
        $this->assertSame([$fica->id => 1], CartSnapshot::sole()->itens);

        $this->novaSessao($token);
        $this->get('/')->assertOk();
        $this->assertSame([$fica->id => 1], session('cart'));
    }

    public function test_compra_direta_concluida_sem_outro_item_apaga_o_carrinho_salvo(): void
    {
        Mail::fake();
        Queue::fake();
        $this->mockStripe();

        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $produto = $this->produto();
        $metodo = ShippingMethod::factory()->create(['price' => 0, 'is_active' => true]);

        $this->actingAs($user)->post('/comprar-agora', ['product_id' => $produto->id, 'quantity' => 1]);
        $this->pagar($user, $metodo);

        $this->assertEmpty(session('cart'));
        $this->assertSame(0, CartSnapshot::count());
    }

    public function test_sequencia_nao_pega_o_carrinho_salvo_de_quem_ja_e_lead_do_mesmo_produto(): void
    {
        $produto = $this->produto();
        $outro = $this->produto();
        LeadCheckout::create([
            'site' => 'kazakora', 'nome' => 'MARIA', 'email' => 'maria@exemplo.com', 'telefone' => '11999990000',
            'itens' => [['product_id' => $produto->id, 'nome' => $produto->name, 'quantidade' => 1, 'preco_unitario' => 100, 'subtotal' => 100]],
            'subtotal' => 100, 'status' => LeadCheckout::STATUS_ABERTO, 'etapa' => LeadCheckout::ETAPA_ENTREGA,
        ])->forceFill(['updated_at' => now()->subHours(3)])->saveQuietly();
        $mesmoProduto = CartSnapshot::create([
            'session_id' => 's1', 'email' => 'maria@exemplo.com', 'items_count' => 1, 'total' => 100,
            'itens' => [$produto->id => 1], 'ultima_atividade_em' => now()->subHours(2),
        ]);
        CartSnapshot::create([
            'session_id' => 's2', 'email' => 'joana@exemplo.com', 'items_count' => 1, 'total' => 100,
            'itens' => [$outro->id => 1], 'ultima_atividade_em' => now()->subHours(2),
        ]);

        app(ImportadorSequencia::class)->importar();

        $this->assertFalse(Registro::where('origem', Registro::ORIGEM_SNAPSHOT)->where('origem_id', $mesmoProduto->id)->exists());
        $this->assertSame(1, Registro::where('email', 'maria@exemplo.com')->count());
        $this->assertSame(Registro::ORIGEM_LEAD, Registro::where('email', 'maria@exemplo.com')->sole()->origem);
        $this->assertSame(1, Registro::where('email', 'joana@exemplo.com')->count());
    }

    private function pagar(User $user, ShippingMethod $metodo): Order
    {
        $this->actingAs($user)->post('/finalizacao/entrega', [
            'shipping_method_id' => $metodo->id,
            'new_address' => [
                'recipient_name' => 'Cliente Teste', 'phone' => '11999999999', 'zip' => '01000-000',
                'street' => 'Rua Teste', 'number' => '100', 'neighborhood' => 'Centro',
                'city' => 'São Paulo', 'state' => 'SP',
            ],
        ])->assertRedirect(route('finalizacao.pagamento'));
        $this->actingAs($user)->post('/finalizacao/pagamento', ['payment_method' => 'card', 'terms_accepted' => true]);
        $pedido = Order::latest('id')->first();
        $this->actingAs($user)->get("/finalizacao/{$pedido->id}/status")->assertJson(['status' => 'paid']);

        return $pedido;
    }

    public function test_compra_concluida_limpa_o_carrinho_salvo(): void
    {
        Mail::fake();
        Queue::fake();
        $this->mockStripe();

        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $produto = $this->produto();
        $metodo = ShippingMethod::factory()->create(['price' => 0, 'is_active' => true]);

        $token = $this->tokenDo($this->actingAs($user)->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]));
        $this->assertSame(1, CartSnapshot::count());

        $this->actingAs($user)->post('/finalizacao/entrega', [
            'shipping_method_id' => $metodo->id,
            'new_address' => [
                'recipient_name' => 'Cliente Teste', 'phone' => '11999999999', 'zip' => '01000-000',
                'street' => 'Rua Teste', 'number' => '100', 'neighborhood' => 'Centro',
                'city' => 'São Paulo', 'state' => 'SP',
            ],
        ])->assertRedirect(route('finalizacao.pagamento'));
        $this->actingAs($user)->post('/finalizacao/pagamento', ['payment_method' => 'card', 'terms_accepted' => true]);
        $pedido = Order::latest('id')->first();

        $resposta = $this->actingAs($user)->get("/finalizacao/{$pedido->id}/status")->assertJson(['status' => 'paid']);

        $this->assertSame(0, CartSnapshot::count());
        $this->assertTrue($resposta->getCookie(CartManager::COOKIE, false)->isCleared());

        // Voltando com o cookie antigo, o que foi comprado não volta.
        $this->novaSessao($token);
        $this->get('/')->assertOk();
        $this->assertEmpty(session('cart'));
    }

    public function test_pedido_pago_fora_do_site_nao_ressuscita_o_item_comprado(): void
    {
        $comprado = $this->produto();
        $outro = $this->produto();
        $token = str_repeat('Z', 40);
        CartSnapshot::create([
            'session_id' => 'sessao-velha', 'token' => $token, 'email' => 'maria@exemplo.com',
            'items_count' => 2, 'total' => 200, 'itens' => [$comprado->id => 1, $outro->id => 1],
            'ultima_atividade_em' => now()->subHours(3),
        ]);
        $pedido = Order::create([
            'status' => Order::STATUS_PAID, 'shipping_email' => 'maria@exemplo.com',
            'shipping_name' => 'Maria', 'shipping_phone' => '11999990000', 'shipping_zip' => '03187040',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Mooca',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 100, 'shipping_cost' => 0, 'total' => 100,
        ]);
        $pedido->items()->create([
            'product_id' => $comprado->id, 'product_name' => $comprado->name, 'product_price' => 100,
            'quantity' => 1, 'subtotal' => 100,
        ]);

        $this->withCookie(CartManager::COOKIE, $token)->get('/')->assertOk();

        $this->assertSame([$outro->id => 1], session('cart'));
    }

    public function test_login_junta_o_carrinho_do_visitante_com_o_da_conta_sem_duplicar(): void
    {
        $user = User::factory()->create(['password' => bcrypt('segredo-123')]);
        $nosDois = $this->produto();
        $soNaConta = $this->produto();
        $soNoAparelho = $this->produto();

        // Carrinho que a cliente deixou na conta, em outro aparelho.
        CartSnapshot::create([
            'session_id' => 'outro-aparelho', 'token' => str_repeat('B', 40), 'user_id' => $user->id,
            'email' => $user->email, 'items_count' => 3, 'total' => 300,
            'itens' => [$nosDois->id => 2, $soNaConta->id => 1], 'ultima_atividade_em' => now()->subDay(),
        ]);

        $this->post('/carrinho', ['product_id' => $nosDois->id, 'quantity' => 1]);
        $this->post('/carrinho', ['product_id' => $soNoAparelho->id, 'quantity' => 1]);

        $this->post('/entrar', ['email' => $user->email, 'password' => 'segredo-123'])->assertRedirect();

        // Mesmo produto nos dois: fica a maior quantidade (2), não 3.
        $this->assertEquals([$nosDois->id => 2, $soNoAparelho->id => 1, $soNaConta->id => 1], session('cart'));

        $salvo = CartSnapshot::sole();
        $this->assertSame($user->id, $salvo->user_id);
        $this->assertSame(4, $salvo->items_count);
    }

    public function test_sair_da_conta_nao_apaga_o_carrinho_do_aparelho(): void
    {
        $user = User::factory()->create(['password' => bcrypt('segredo-123')]);
        $produto = $this->produto();

        $this->post('/entrar', ['email' => $user->email, 'password' => 'segredo-123']);
        $token = $this->tokenDo($this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]));

        $this->post('/sair')->assertRedirect();
        $this->assertGuest();

        $this->withCookie(CartManager::COOKIE, $token)->get('/')->assertOk();
        $this->assertSame([$produto->id => 1], session('cart'));
    }

    private function mockStripe(): void
    {
        PaymentGateway::setActive(PaymentGateway::STRIPE);
        $this->mock(StripePaymentService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createIntent')->andReturn(PaymentIntent::constructFrom(['id' => 'pi_test_'.uniqid(), 'client_secret' => 'secret_test_'.uniqid()]));
            $mock->shouldReceive('retrieve')->andReturn(PaymentIntent::constructFrom(['id' => 'pi_test', 'status' => 'requires_capture']));
            $mock->shouldReceive('capture')->andReturn(PaymentIntent::constructFrom(['id' => 'pi_test', 'status' => 'succeeded']));
            $mock->shouldReceive('cancel')->andReturn(PaymentIntent::constructFrom(['id' => 'pi_test', 'status' => 'canceled']));
        });
    }
}
