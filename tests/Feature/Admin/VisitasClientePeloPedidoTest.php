<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Visitas › coluna Cliente (pedido 2026-12-30, caso do pedido 4637): quem
 * comprou sem login aparece como cliente pelo cookie que abriu a tela de
 * status do pedido (só o dono do pedido recebe 200 nela).
 */
class VisitasClientePeloPedidoTest extends TestCase
{
    use RefreshDatabase;

    private function visita(string $visitante, string $quando, string $ip, string $path = '/', ?int $usuario = null): void
    {
        DB::table('site_visits')->insert([
            'visitor_id' => $visitante, 'user_id' => $usuario, 'path' => $path,
            'ip' => $ip, 'consentiu' => true, 'created_at' => $quando, 'dispositivo' => 'celular',
        ]);
    }

    private function pedido(User $cliente): Order
    {
        $order = Order::create([
            'status' => Order::STATUS_COMPLETED, 'origin' => Order::ORIGIN_STORE, 'shipping_name' => 'X', 'shipping_phone' => '1', 'shipping_zip' => '1',
            'shipping_street' => 'R', 'shipping_number' => '1', 'shipping_neighborhood' => 'B', 'shipping_city' => 'C', 'shipping_state' => 'SP',
            'subtotal' => 10, 'shipping_cost' => 0, 'total' => 10,
        ]);
        DB::table('orders')->where('id', $order->id)->update(['user_id' => $cliente->id]);

        return $order;
    }

    public function test_comprador_sem_login_aparece_como_cliente_na_lista_e_no_olho(): void
    {
        $this->travelTo('2026-12-30 15:00:00');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $cliente = User::factory()->create(['role' => User::ROLE_CUSTOMER, 'name' => 'Joana Compradora']);
        $pedido = $this->pedido($cliente);

        // Comprou ontem sem login: a tela de status do pedido prova o cookie.
        $this->visita('cookie-joana', '2026-12-29 14:25:31', '2804::1', "/finalizacao/{$pedido->id}/status");
        // Hoje volta com o mesmo cookie, ainda sem login, por outro IP.
        $this->visita('cookie-joana', '2026-12-30 10:00:00', '2804::2', '/produtos/travesseiro');
        // Visitante que nunca comprou continua "Não".
        $this->visita('cookie-outro', '2026-12-30 11:00:00', '9.9.9.9', '/');

        $this->actingAs($admin)->get('/admin/visitas-site')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->has('visitas.data', 2)
                ->where('visitas.data.0.ip', '9.9.9.9')
                ->where('visitas.data.0.cliente', null)
                ->where('visitas.data.0.pedido', null)
                ->where('visitas.data.1.ip', '2804::2')
                ->where('visitas.data.1.cliente', 'Joana Compradora')
                ->where('visitas.data.1.pedido', $pedido->id)
                ->where('visitas.data.1.equipe', false));

        $this->actingAs($admin)->getJson('/admin/visitas-site/visitante?de=2026-12-30&ate=2026-12-30&ip=2804::2')
            ->assertOk()
            ->assertJsonPath('visitas.0.cliente', 'Joana Compradora')
            ->assertJsonPath('visitas.0.pedido', $pedido->id);
    }

    public function test_cliente_logado_continua_pelo_login(): void
    {
        $this->travelTo('2026-12-30 15:00:00');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $logado = User::factory()->create(['role' => User::ROLE_CUSTOMER, 'name' => 'Maria Logada']);
        $outro = User::factory()->create(['role' => User::ROLE_CUSTOMER, 'name' => 'Outro Comprador']);
        $pedido = $this->pedido($outro);

        $this->visita('cookie-x', '2026-12-30 09:00:00', '1.1.1.1', "/finalizacao/{$pedido->id}/status");
        $this->visita('cookie-x', '2026-12-30 10:00:00', '1.1.1.1', '/carrinho', $logado->id);

        $this->actingAs($admin)->get('/admin/visitas-site')
            ->assertInertia(fn ($page) => $page
                ->where('visitas.data.0.cliente', 'Maria Logada')
                ->where('visitas.data.0.pedido', null));
    }
}
