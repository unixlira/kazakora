<?php

namespace Tests\Feature\Api;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Upsell do PlayKora (29/12/2026): o PlayKora consulta quem pagou o
 * carregador vindo da oferta pós-assinatura (utm playkora ou PLAYKORA10).
 */
class PlayKoraUpsellTest extends TestCase
{
    use RefreshDatabase;

    private Product $carregador;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.playkora.upsell_token' => 'tk-playkora']);
        $this->carregador = Product::factory()->create();
        config(['services.playkora.upsell_produto_id' => $this->carregador->id]);
    }

    private function pedido(array $atributos = [], ?Product $produto = null, float $subtotal = 89.90): Order
    {
        $pedido = Order::create(array_merge([
            'status' => Order::STATUS_PAID,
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
            'subtotal' => $subtotal,
            'shipping_cost' => 0,
            'total' => $subtotal,
            'utm_source' => 'playkora',
            'utm_content' => 'upsell',
        ], $atributos));
        $produto ??= $this->carregador;
        $pedido->items()->create(['product_id' => $produto->id, 'product_name' => 'Carregador', 'product_price' => $subtotal, 'quantity' => 1, 'subtotal' => $subtotal]);

        return $pedido;
    }

    private function consultar(string $token = 'tk-playkora')
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])
            ->getJson('/api/interno/playkora-upsell?desde='.urlencode(now()->subHour()->toIso8601String()));
    }

    public function test_sem_token_certo_recusa(): void
    {
        $this->consultar('errado')->assertStatus(401);
    }

    public function test_lista_so_pedido_pago_do_carregador_com_origem_playkora(): void
    {
        $upsell = $this->pedido();
        $downsell = $this->pedido(['utm_source' => null, 'utm_content' => null, 'coupon_code' => 'playkora10', 'total' => 79.90], null, 89.90);
        $this->pedido(['status' => Order::STATUS_PENDING]);
        $this->pedido(['utm_source' => 'facebook']);
        $this->pedido([], Product::factory()->create());

        $pedidos = collect($this->consultar()->assertOk()->json('pedidos'));

        $this->assertSame([$upsell->id, $downsell->id], $pedidos->pluck('pedido')->all());
        $this->assertSame('assinante@exemplo.com', $pedidos[0]['email']);
        $this->assertSame(8990, $pedidos[0]['valor_centavos']);
        $this->assertSame('upsell', $pedidos[0]['origem']);
        $this->assertSame(7990, $pedidos[1]['valor_centavos']);
        $this->assertSame('downsell', $pedidos[1]['origem']);
    }
}
