<?php

namespace Tests\Feature\Checkout;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Checkout\Models\RastreioInternacional;
use App\Modules\Checkout\Rastreio\TraducaoDoRastreio;
use App\Modules\Marketplace\Models\ChannelShipment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Rastreio internacional dos pedidos de dropshipping pelo 17TRACK (28/11/2026):
 * registro em fila, webhook assinado, tradução para o cliente, sem chave
 * desligado e API fora sem quebrar a tela nem o admin.
 */
class RastreioInternacionalTest extends TestCase
{
    use RefreshDatabase;

    private const CHAVE = 'chave-de-teste-17track';

    private const CODIGO = 'LP00123456789012';

    private function ligar(): void
    {
        config(['services.seventeen_track.key' => self::CHAVE, 'services.seventeen_track.url' => 'https://api.17track.net/track/v2.2']);
    }

    private function pedido(bool $dropshipping = true): Order
    {
        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $order = Order::create([
            'user_id' => $user->id,
            'origin' => Order::ORIGIN_STORE,
            'status' => Order::STATUS_PAID,
            'shipping_name' => 'Maria', 'shipping_phone' => '11999990000', 'shipping_zip' => '03187040',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Mooca',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 100, 'shipping_cost' => 0, 'total' => 100,
        ]);
        $produto = Product::factory()->create($dropshipping
            ? ['fornecedor' => 'AliExpress loja X', 'fornecedor_link' => 'https://pt.aliexpress.com/item/1.html', 'origem_envio' => Product::ORIGEM_DROPSHIPPING]
            : ['fornecedor' => null, 'fornecedor_link' => null]);
        $order->items()->create(['product_id' => $produto->id, 'product_name' => 'Comedouro', 'product_price' => 100, 'quantity' => 1, 'subtotal' => 100, 'item_type' => OrderItem::TYPE_PRODUCT]);

        return $order;
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    /** Viagem completa: China → trânsito → Brasil → alfândega → entrega. */
    private function trackInfo(string $status = 'OutForDelivery', string $sub = 'OutForDelivery_Other'): array
    {
        return [
            'number' => self::CODIGO,
            'carrier' => 190271,
            'track_info' => [
                'latest_status' => ['status' => $status, 'sub_status' => $sub],
                'tracking' => ['providers' => [[
                    'provider' => ['key' => 190271, 'name' => 'Cainiao'],
                    'events' => [
                        ['time_iso' => '2026-11-27T09:00:00-03:00', 'description' => 'Out for delivery', 'location' => 'SAO PAULO - SP', 'stage' => 'OutForDelivery', 'sub_status' => 'OutForDelivery_Other', 'address' => ['country' => 'BR']],
                        ['time_iso' => '2026-11-24T10:00:00-03:00', 'description' => 'Customs clearance started', 'location' => 'CURITIBA - PR', 'stage' => null, 'sub_status' => 'InTransit_CustomsProcessing', 'address' => ['country' => 'BR']],
                        ['time_iso' => '2026-11-23T08:00:00-03:00', 'description' => 'Arrived at destination country', 'location' => 'CURITIBA - PR', 'stage' => 'Arrival', 'sub_status' => 'InTransit_Arrival', 'address' => ['country' => 'BR']],
                        ['time_iso' => '2026-11-18T02:00:00+08:00', 'description' => 'Departed from AliExpress sorting center', 'location' => 'Shenzhen', 'stage' => 'Departure', 'sub_status' => 'InTransit_Departure', 'address' => ['country' => 'CN']],
                        ['time_iso' => '2026-11-17T20:00:00+08:00', 'description' => 'Leaving warehouse', 'location' => 'Shenzhen', 'stage' => 'Departure', 'sub_status' => 'InTransit_Other', 'address' => ['country' => 'CN']],
                        ['time_iso' => '2026-11-16T10:00:00+08:00', 'description' => 'Seller shipped via Cainiao (AliExpress Standard)', 'location' => 'Shenzhen', 'stage' => 'InfoReceived', 'sub_status' => 'InfoReceived', 'address' => ['country' => 'CN']],
                    ],
                ]]],
            ],
        ];
    }

    private function fakeApi(?array $register = null, int $statusHttp = 200): void
    {
        Http::fake([
            'api.17track.net/track/v2.2/register' => Http::response($register ?? ['code' => 0, 'data' => ['accepted' => [['origin' => 1, 'number' => self::CODIGO, 'carrier' => 190271]], 'rejected' => []]], $statusHttp),
            'api.17track.net/track/v2.2/gettrackinfo' => Http::response(['code' => 0, 'data' => ['accepted' => [$this->trackInfo()], 'rejected' => []]], $statusHttp),
        ]);
    }

    public function test_sem_chave_salva_o_codigo_e_nao_chama_a_api(): void
    {
        config(['services.seventeen_track.key' => null]);
        Http::fake();
        $order = $this->pedido();

        $this->actingAs($this->admin())->from("/admin/pedidos/{$order->id}")
            ->post("/admin/pedidos/{$order->id}/rastreio-internacional", ['codigo' => ' lp00123456789012 '])
            ->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('rastreios_internacionais', ['order_id' => $order->id, 'codigo' => self::CODIGO, 'registrado_em' => null]);
        $this->artisan('rastreio:internacional')->assertSuccessful();
        Http::assertNothingSent();

        // A tela do cliente segue como antes.
        $this->actingAs($order->user)->get('/rastreio/'.$order->trackingRef())->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('pedido.rastreio_internacional', null));
    }

    public function test_codigo_colado_no_admin_registra_e_busca_os_eventos(): void
    {
        $this->ligar();
        $this->fakeApi();
        $order = $this->pedido();

        $this->actingAs($this->admin())->from("/admin/pedidos/{$order->id}")
            ->post("/admin/pedidos/{$order->id}/rastreio-internacional", ['codigo' => self::CODIGO])
            ->assertSessionHas('success', 'Código salvo e registrado no rastreio.');

        $rastreio = RastreioInternacional::query()->firstOrFail();
        $this->assertNotNull($rastreio->registrado_em);
        $this->assertSame('OutForDelivery', $rastreio->status);
        $this->assertSame('Cainiao', $rastreio->transportadora);
        $this->assertCount(6, $rastreio->eventos);

        Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/register')
            && $r->hasHeader('17token', self::CHAVE) && $r->data() === [['number' => self::CODIGO]]);
    }

    public function test_codigo_ja_registrado_no_17track_conta_como_registrado(): void
    {
        $this->ligar();
        $this->fakeApi(['code' => 0, 'data' => ['accepted' => [], 'rejected' => [['number' => self::CODIGO, 'error' => ['code' => -18019901, 'message' => 'already registered']]]]]);
        $order = $this->pedido();

        $this->actingAs($this->admin())->post("/admin/pedidos/{$order->id}/rastreio-internacional", ['codigo' => self::CODIGO]);

        $this->assertNotNull(RastreioInternacional::query()->firstOrFail()->registrado_em);
    }

    public function test_envio_gravado_registra_so_pedido_de_dropshipping(): void
    {
        $this->ligar();
        $this->fakeApi();

        $nacional = $this->pedido(dropshipping: false);
        ChannelShipment::create(['order_id' => $nacional->id, 'channel' => 'loja', 'status' => ChannelShipment::STATUS_CONFIRMED, 'tracking_code' => 'AB123456789BR']);
        $this->assertDatabaseCount('rastreios_internacionais', 0);
        Http::assertNothingSent();

        $importado = $this->pedido();
        ChannelShipment::create(['order_id' => $importado->id, 'channel' => 'loja', 'status' => ChannelShipment::STATUS_CONFIRMED, 'tracking_code' => self::CODIGO]);
        $this->assertDatabaseHas('rastreios_internacionais', ['order_id' => $importado->id, 'codigo' => self::CODIGO]);
        $this->assertNotNull(RastreioInternacional::query()->firstOrFail()->registrado_em);
    }

    public function test_cota_do_mes_esgotada_nao_registra(): void
    {
        $this->ligar();
        config(['services.seventeen_track.cota_mes' => 1]);
        $this->fakeApi();
        $outro = $this->pedido();
        RastreioInternacional::create(['order_id' => $outro->id, 'codigo' => 'LP99999999999999', 'registrado_em' => now()]);
        $order = $this->pedido();

        $this->actingAs($this->admin())->post("/admin/pedidos/{$order->id}/rastreio-internacional", ['codigo' => self::CODIGO]);

        Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/register'));
        $this->assertStringContainsString('Cota', (string) RastreioInternacional::query()->where('codigo', self::CODIGO)->value('erro'));
    }

    public function test_api_fora_nao_quebra_o_admin_nem_a_tela_do_cliente(): void
    {
        $this->ligar();
        Http::fake(['api.17track.net/*' => Http::response('erro', 500)]);
        $order = $this->pedido();

        $this->actingAs($this->admin())->from("/admin/pedidos/{$order->id}")
            ->post("/admin/pedidos/{$order->id}/rastreio-internacional", ['codigo' => self::CODIGO])
            ->assertRedirect("/admin/pedidos/{$order->id}")->assertSessionHas('success');

        $rastreio = RastreioInternacional::query()->firstOrFail();
        $this->assertNull($rastreio->registrado_em);
        $this->assertNotNull($rastreio->erro);

        $this->actingAs($order->user)->get('/rastreio/'.$order->trackingRef())->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('pedido.rastreio_internacional', null));
        $this->actingAs($this->admin())->get("/admin/pedidos/{$order->id}")->assertOk()
            ->assertInertia(fn (AssertableInertia $p) => $p->where('rastreioInternacional.codigo', self::CODIGO));

        // Já registrado e a consulta falha: o comando não lança.
        $rastreio->update(['registrado_em' => now()]);
        $this->artisan('rastreio:internacional')->assertSuccessful();
    }

    public function test_webhook_com_assinatura_atualiza_os_eventos(): void
    {
        $this->ligar();
        $order = $this->pedido();
        RastreioInternacional::create(['order_id' => $order->id, 'codigo' => self::CODIGO, 'registrado_em' => now()]);

        $corpo = json_encode(['event' => 'TRACKING_UPDATED', 'data' => $this->trackInfo('Delivered', 'Delivered_Other')]);
        $this->call('POST', '/api/webhooks/17track', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SIGN' => hash('sha256', $corpo.'/'.self::CHAVE),
        ], $corpo)->assertOk();

        $this->assertSame('Delivered', RastreioInternacional::query()->firstOrFail()->status);
    }

    public function test_webhook_sem_assinatura_ou_sem_chave_e_recusado(): void
    {
        $order = $this->pedido();
        RastreioInternacional::create(['order_id' => $order->id, 'codigo' => self::CODIGO, 'registrado_em' => now()]);
        $corpo = json_encode(['event' => 'TRACKING_UPDATED', 'data' => $this->trackInfo('Delivered', 'Delivered_Other')]);

        config(['services.seventeen_track.key' => null]);
        $this->call('POST', '/api/webhooks/17track', [], [], [], ['CONTENT_TYPE' => 'application/json', 'HTTP_SIGN' => 'x'], $corpo)->assertNotFound();

        $this->ligar();
        $this->call('POST', '/api/webhooks/17track', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_SIGN' => hash('sha256', $corpo.'/outra-chave'),
        ], $corpo)->assertUnauthorized();

        $this->assertNull(RastreioInternacional::query()->firstOrFail()->status);
    }

    public function test_cliente_ve_a_viagem_em_portugues_sem_o_nome_do_fornecedor(): void
    {
        $this->ligar();
        $this->fakeApi();
        $order = $this->pedido();
        $this->actingAs($this->admin())->post("/admin/pedidos/{$order->id}/rastreio-internacional", ['codigo' => self::CODIGO]);

        $resposta = $this->actingAs($order->user)->get('/rastreio/'.$order->trackingRef())->assertOk();
        $resposta->assertInertia(fn (AssertableInertia $p) => $p
            ->where('pedido.rastreio_internacional.titulo', 'Saiu para entrega')
            ->where('pedido.rastreio_internacional.eventos.0.local', 'Sao Paulo - SP')
            ->where('pedido.etapas.4.feito', true));

        $titulos = array_column($resposta->viewData('page')['props']['pedido']['rastreio_internacional']['eventos'], 'titulo');
        $this->assertSame(['Saiu para entrega', 'Na alfândega', 'Chegou no Brasil', 'Em trânsito internacional', 'Postado na China'], $titulos);

        $json = json_encode($resposta->viewData('page')['props']['pedido']);
        foreach (['AliExpress', 'Cainiao', 'Seller', 'warehouse', 'sorting', self::CODIGO] as $proibido) {
            $this->assertStringNotContainsStringIgnoringCase($proibido, $json);
        }
    }

    public function test_traducao_dos_status_principais(): void
    {
        $this->assertSame('Postado na China', TraducaoDoRastreio::status('InfoReceived'));
        $this->assertSame('Em trânsito internacional', TraducaoDoRastreio::status('InTransit', 'InTransit_Other'));
        $this->assertSame('Na alfândega', TraducaoDoRastreio::status('InTransit', 'InTransit_CustomsProcessing'));
        $this->assertSame('Liberado pela alfândega', TraducaoDoRastreio::status('InTransit', 'InTransit_CustomsReleased'));
        $this->assertSame('Saiu para entrega', TraducaoDoRastreio::status('OutForDelivery'));
        $this->assertSame('Entregue', TraducaoDoRastreio::status('Delivered', 'Delivered_Other'));
        $this->assertSame('Em devolução', TraducaoDoRastreio::status('Exception', 'Exception_Returning'));
        $this->assertSame('Aguardando a primeira atualização', TraducaoDoRastreio::status('NotFound'));

        // Evento no Brasil sem país do provedor: reconhece pela cidade/UF.
        $this->assertSame(['Em trânsito no Brasil', 'Chegou no Brasil'], TraducaoDoRastreio::titulos([
            ['quando' => '2026-11-25T10:00:00Z', 'descricao' => 'Objeto em trânsito', 'local' => 'CAJAMAR - SP', 'pais' => null, 'status' => null, 'sub_status' => 'InTransit_Other'],
            ['quando' => '2026-11-24T10:00:00Z', 'descricao' => 'Objeto recebido', 'local' => 'CURITIBA - PR', 'pais' => null, 'status' => null, 'sub_status' => 'InTransit_Arrival'],
        ]));
    }
}
