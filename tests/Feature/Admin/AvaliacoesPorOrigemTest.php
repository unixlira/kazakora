<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Review;
use App\Modules\Checkout\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Admin > Avaliações abre nas avaliações do site e dos pedidos (pedido do Lira 07/12/2026),
 * com abas para marketplaces, importadas e todas.
 */
class AvaliacoesPorOrigemTest extends TestCase
{
    use RefreshDatabase;

    private function avaliacao(Product $produto, array $campos): Review
    {
        $r = new Review;
        $r->forceFill(['product_id' => $produto->id, 'rating' => 5, 'comment' => 'ok', 'reviewer_name' => 'Ana', ...$campos])->save();

        return $r;
    }

    public function test_abre_no_site_e_separa_as_abas(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $produto = Product::factory()->create();
        $cliente = User::factory()->create();

        $pedido = $this->avaliacao($produto, ['order_id' => 4246]);
        $conta = $this->avaliacao($produto, ['user_id' => $cliente->id]);
        $shopee = $this->avaliacao($produto, ['channel' => 'shopee', 'external_id' => 'shopee:1']);
        $outra = $this->avaliacao($produto, ['channel' => 'outra_loja', 'outra_loja' => true]);
        $semOrigem = $this->avaliacao($produto, []);

        $ids = fn (Assert $page) => collect($page->toArray()['props']['reviews'])->pluck('id')->sort()->values()->all();

        $this->actingAs($admin)->get('/admin/avaliacoes')->assertOk()->assertInertia(function (Assert $page) use ($ids, $pedido, $conta) {
            $page->component('Admin/Reviews/Index')->where('origem', 'site')
                ->where('contagemOrigem.site', 2)->where('contagemOrigem.marketplaces', 1)
                ->where('contagemOrigem.importadas', 2)->where('contagemOrigem.todas', 5);
            $this->assertSame(collect([$pedido->id, $conta->id])->sort()->values()->all(), $ids($page));
            $this->assertSame(4246, collect($page->toArray()['props']['reviews'])->firstWhere('id', $pedido->id)['order_id']);
        });

        $this->actingAs($admin)->get('/admin/avaliacoes?origem=marketplaces')->assertInertia(fn (Assert $page) => $this->assertSame([$shopee->id], $ids($page)));
        $this->actingAs($admin)->get('/admin/avaliacoes?origem=importadas')->assertInertia(fn (Assert $page) => $this->assertSame(collect([$outra->id, $semOrigem->id])->sort()->values()->all(), $ids($page)));
        $this->actingAs($admin)->get('/admin/avaliacoes?origem=xyz')->assertInertia(fn (Assert $page) => $page->where('origem', 'site'));
    }

    public function test_pedido_mostra_a_avaliacao_e_o_link(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $produto = Product::factory()->create();
        $order = Order::create([
            'status' => Order::STATUS_COMPLETED, 'origin' => Order::ORIGIN_STORE,
            'shipping_name' => 'Maria', 'shipping_phone' => '11999999999', 'shipping_zip' => '13010-000', 'shipping_street' => 'Rua A', 'shipping_number' => '1',
            'shipping_neighborhood' => 'Centro', 'shipping_city' => 'Campinas', 'shipping_state' => 'SP',
            'subtotal' => 100, 'shipping_cost' => 0, 'total' => 100,
        ]);

        $this->actingAs($admin)->get("/admin/pedidos/{$order->id}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->has('avaliacaoDoPedido.produtos', 0)
                ->where('avaliacaoDoPedido.loja', null)
                ->where('avaliacaoDoPedido.link', fn ($link) => str_contains($link, "/avaliar-pedido/{$order->id}") && str_contains($link, 'signature=')));

        $review = $this->avaliacao($produto, ['order_id' => $order->id, 'rating' => 4, 'comment' => 'Chegou rápido']);

        $this->actingAs($admin)->get("/admin/pedidos/{$order->id}")
            ->assertInertia(fn (Assert $page) => $page->has('avaliacaoDoPedido.produtos', 1)
                ->where('avaliacaoDoPedido.produtos.0.id', $review->id)
                ->where('avaliacaoDoPedido.produtos.0.nota', 4)
                ->where('avaliacaoDoPedido.produtos.0.comentario', 'Chegou rápido'));
    }
}
