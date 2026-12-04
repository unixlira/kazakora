<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Checkout\Rastreio\RastreiosInternacionais;
use App\Modules\Checkout\Support\PrazoDoFornecedor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Origem do envio por produto (pedido do Lira 04/12/2026): estoque local ou
 * dropshipping. Só dropshipping promete o prazo do fornecedor, registra o
 * rastreio internacional sozinho e mostra "Comprar no fornecedor" no pedido.
 */
class OrigemEnvioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function pedidoCom(Product ...$produtos): Order
    {
        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $order = Order::create([
            'user_id' => $user->id, 'origin' => Order::ORIGIN_STORE, 'status' => Order::STATUS_PAID,
            'shipping_name' => 'Maria', 'shipping_phone' => '11999990000', 'shipping_zip' => '03187040',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Mooca',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 100, 'shipping_cost' => 0, 'total' => 100,
        ]);
        foreach ($produtos as $produto) {
            $order->items()->create(['product_id' => $produto->id, 'product_name' => $produto->name, 'product_price' => 50, 'quantity' => 1, 'subtotal' => 50, 'item_type' => OrderItem::TYPE_PRODUCT]);
        }

        return $order;
    }

    public function test_produto_novo_e_estoque_local(): void
    {
        $produto = Product::factory()->create()->fresh();

        $this->assertSame(Product::ORIGEM_ESTOQUE_LOCAL, $produto->origem_envio);
        $this->assertFalse(Product::ehDropshipping($produto));
    }

    public function test_prazo_do_fornecedor_so_vale_com_dropshipping(): void
    {
        $local = Product::factory()->create(['prazo_fornecedor_min' => 10, 'prazo_fornecedor_max' => 20]);
        $drop = Product::factory()->create(['prazo_fornecedor_min' => 10, 'prazo_fornecedor_max' => 20, 'origem_envio' => Product::ORIGEM_DROPSHIPPING]);

        // Estoque local: prazo guardado, mas a loja promete o prazo normal.
        $this->assertNull(PrazoDoFornecedor::doProduto($local->fresh()));
        $this->assertSame(['min' => 10, 'max' => 20], PrazoDoFornecedor::doProduto($drop->fresh()));
        $this->assertNull(PrazoDoFornecedor::doCarrinho([['product' => $local]]));
        $this->assertSame(['min' => 10, 'max' => 20], PrazoDoFornecedor::doCarrinho([['product' => $local], ['product' => $drop]]));

        // Select parcial sem a coluna nova: busca de novo, não vira estoque local.
        $parcial = Product::query()->select(['id', 'prazo_fornecedor_min', 'prazo_fornecedor_max', 'parent_product_id'])->find($drop->id);
        $this->assertSame(['min' => 10, 'max' => 20], PrazoDoFornecedor::doProduto($parcial));

        // Variação de pai dropshipping com o prazo só no pai.
        $variacao = Product::factory()->create(['parent_product_id' => $drop->id, 'origem_envio' => Product::ORIGEM_DROPSHIPPING]);
        $this->assertSame(['min' => 10, 'max' => 20], PrazoDoFornecedor::doProduto($variacao->fresh()));
    }

    public function test_rastreio_internacional_automatico_so_para_dropshipping(): void
    {
        $rastreios = app(RastreiosInternacionais::class);
        $local = $this->pedidoCom(Product::factory()->create(['fornecedor' => 'AliExpress loja X', 'fornecedor_link' => 'https://pt.aliexpress.com/item/1.html']));
        $drop = $this->pedidoCom(Product::factory()->create(['origem_envio' => Product::ORIGEM_DROPSHIPPING]));

        // Fornecedor AliExpress no texto, mas estoque local: não gasta cota.
        $this->assertFalse($rastreios->deveAcompanhar($local, 'LP00123456789012'));
        $this->assertTrue($rastreios->deveAcompanhar($drop, 'LP00123456789012'));
    }

    public function test_pedido_mostra_a_origem_de_cada_item_e_o_link_do_fornecedor(): void
    {
        $local = Product::factory()->create(['fornecedor_link' => 'https://loja-local.example/p']);
        $drop = Product::factory()->create(['origem_envio' => Product::ORIGEM_DROPSHIPPING, 'fornecedor_link' => 'https://pt.aliexpress.com/item/9.html']);
        $order = $this->pedidoCom($local, $drop);
        $admin = $this->admin();

        $this->actingAs($admin)->get("/admin/pedidos/{$order->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('detalhe.itens.0.origem_envio', 'estoque_local')
                ->where('detalhe.itens.0.fornecedor_link', null)
                ->where('detalhe.itens.1.origem_envio', 'dropshipping')
                ->where('detalhe.itens.1.fornecedor_link', 'https://pt.aliexpress.com/item/9.html'));

        $soLocal = $this->pedidoCom($local);
        $this->actingAs($admin)->get('/admin/pedidos')->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('orders.data.0.id', $soLocal->id)
                ->where('orders.data.0.origem_envio.tipo', 'estoque_local')
                ->where('orders.data.0.origem_envio.links', [])
                ->missing('orders.data.0.items')
                ->where('orders.data.1.id', $order->id)
                ->where('orders.data.1.origem_envio.tipo', 'dropshipping')
                ->where('orders.data.1.origem_envio.links', ['https://pt.aliexpress.com/item/9.html']));
    }

    public function test_fila_do_korasync_manda_a_origem_do_item(): void
    {
        $drop = Product::factory()->create(['origem_envio' => Product::ORIGEM_DROPSHIPPING]);
        $order = $this->pedidoCom($drop);

        $res = $this->withHeaders(['Authorization' => 'Bearer test-print-agent-token'])->getJson('/api/print-agent/dashboard/queue')->assertOk();

        $card = collect($res->json('queue'))->merge($res->json('out_of_stock'))->firstWhere('id', $order->id);
        $this->assertNotNull($card);
        $this->assertSame('dropshipping', $card['products'][0]['origem_envio']);
    }

    public function test_comando_marca_os_ids_e_variacoes_e_o_resto_fica_estoque_local(): void
    {
        $blocos = Product::factory()->create();
        $variacaoBlocos = Product::factory()->create(['parent_product_id' => $blocos->id]);
        $projetor = Product::factory()->create(['prazo_fornecedor_min' => 10, 'prazo_fornecedor_max' => 20, 'fornecedor_link' => 'https://pt.aliexpress.com/item/1.html']);
        $livro = Product::factory()->create(['origem_envio' => Product::ORIGEM_DROPSHIPPING, 'fornecedor' => 'AliExpress', 'prazo_fornecedor_min' => 15, 'prazo_fornecedor_max' => 30]);

        $this->artisan('loja:origem-envio', ['--dropshipping' => "{$blocos->id},{$projetor->id},999999", '--seco' => true])->assertSuccessful();
        $this->assertSame(Product::ORIGEM_ESTOQUE_LOCAL, $blocos->fresh()->origem_envio);

        $this->artisan('loja:origem-envio', ['--dropshipping' => "{$blocos->id},{$projetor->id},999999"])
            ->expectsOutputToContain('999999')
            ->assertSuccessful();
        // Rodar de novo não muda nada.
        $this->artisan('loja:origem-envio', ['--dropshipping' => "{$blocos->id},{$projetor->id}"])->assertSuccessful();

        $this->assertSame(Product::ORIGEM_DROPSHIPPING, $blocos->fresh()->origem_envio);
        $this->assertSame(Product::ORIGEM_DROPSHIPPING, $variacaoBlocos->fresh()->origem_envio);
        $this->assertSame(Product::ORIGEM_DROPSHIPPING, $projetor->fresh()->origem_envio);
        $this->assertSame(Product::ORIGEM_ESTOQUE_LOCAL, $livro->fresh()->origem_envio);

        // Projetor continua com o prazo do fornecedor; o livro guarda o dele, sem usar.
        $this->assertSame(['min' => 10, 'max' => 20], PrazoDoFornecedor::doProduto($projetor->fresh()));
        $this->assertNull(PrazoDoFornecedor::doProduto($livro->fresh()));
        $this->assertSame('AliExpress', $livro->fresh()->fornecedor);
        $this->assertSame(15, $livro->fresh()->prazo_fornecedor_min);

        $this->artisan('loja:origem-envio')->assertFailed();
    }

    public function test_form_valida_grava_e_propaga_para_as_variacoes(): void
    {
        $admin = $this->admin();
        $pai = Product::factory()->create();
        $variacao = Product::factory()->create(['parent_product_id' => $pai->id]);
        $dados = fn (array $extra) => [
            'name' => $pai->name, 'category_id' => $pai->category_id, 'price' => $pai->price, 'is_active' => true, ...$extra,
        ];

        $this->actingAs($admin)->from("/admin/produtos/{$pai->id}/editar")
            ->put("/admin/produtos/{$pai->id}", $dados(['origem_envio' => 'correios']))
            ->assertSessionHasErrors('origem_envio');
        $this->assertSame(Product::ORIGEM_ESTOQUE_LOCAL, $pai->fresh()->origem_envio);

        // Sem o campo (cliente antigo da tela): não muda nada.
        $this->actingAs($admin)->put("/admin/produtos/{$pai->id}", $dados([]))->assertSessionHasNoErrors();
        $this->assertSame(Product::ORIGEM_ESTOQUE_LOCAL, $pai->fresh()->origem_envio);

        // Pai vira dropshipping: a variação vai junto; link e prazo ficam como estão.
        $this->actingAs($admin)->put("/admin/produtos/{$pai->id}", $dados(['origem_envio' => 'dropshipping', 'fornecedor_link' => 'https://pt.aliexpress.com/item/2.html']))
            ->assertSessionHasNoErrors();
        $this->assertSame(Product::ORIGEM_DROPSHIPPING, $pai->fresh()->origem_envio);
        $this->assertSame(Product::ORIGEM_DROPSHIPPING, $variacao->fresh()->origem_envio);

        $this->actingAs($admin)->get("/admin/produtos/{$pai->id}/editar")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('product.origem_envio', 'dropshipping'));

        // Variação trocada sozinha não mexe no pai.
        $this->actingAs($admin)->put("/admin/produtos/{$variacao->id}", [
            'name' => $variacao->name, 'category_id' => $variacao->category_id, 'price' => $variacao->price, 'is_active' => true, 'origem_envio' => 'estoque_local',
        ])->assertSessionHasNoErrors();
        $this->assertSame(Product::ORIGEM_ESTOQUE_LOCAL, $variacao->fresh()->origem_envio);
        $this->assertSame(Product::ORIGEM_DROPSHIPPING, $pai->fresh()->origem_envio);

        // Pai volta para estoque local: o link fica guardado.
        $this->actingAs($admin)->put("/admin/produtos/{$pai->id}", $dados(['origem_envio' => 'estoque_local', 'fornecedor_link' => 'https://pt.aliexpress.com/item/2.html']));
        $this->assertSame(Product::ORIGEM_ESTOQUE_LOCAL, $pai->fresh()->origem_envio);
        $this->assertSame('https://pt.aliexpress.com/item/2.html', $pai->fresh()->fornecedor_link);
    }

    public function test_variacao_nova_herda_a_origem_do_pai(): void
    {
        $pai = Product::factory()->create(['origem_envio' => Product::ORIGEM_DROPSHIPPING]);

        $this->actingAs($this->admin())->post('/admin/produtos', [
            'name' => 'Variação Nova Teste', 'category_id' => $pai->category_id, 'price' => 50, 'stock' => 3, 'is_active' => true,
            'parent_product_id' => $pai->id,
        ])->assertSessionHasNoErrors();

        $this->assertSame(Product::ORIGEM_DROPSHIPPING, Product::query()->where('name', 'Variação Nova Teste')->value('origem_envio'));
    }
}
