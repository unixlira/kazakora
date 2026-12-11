<?php

namespace Tests\Feature\Marketplace;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Marketplace\Drivers\LojaShippingDriver;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\MelhorEnvioEnvio;
use App\Modules\Marketplace\Models\PrintJob;
use App\Modules\Marketplace\Support\ChannelShippingService;
use App\Modules\Marketplace\Support\CorreiosAutoShipping;
use App\Modules\Marketplace\Support\CustoDoFrete;
use App\Modules\Marketplace\Support\J3FlexLabel;
use App\Modules\Marketplace\Support\LabelFetchService;
use App\Modules\Marketplace\Support\MelhorEnvioAutoShipping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Decisão do Lira em 11/12/2026: todo pedido do site da KazaKora (FerraKora
 * e Beauty Kora não) com entrega na cidade de São Paulo/SP e CEP atendido
 * pela J3 sai pela J3 com a etiqueta dela, frete pago ou grátis; o custo da
 * J3 (J3_CUSTO_FRETE) entra no frete do pedido. Fora disso, fluxo normal.
 */
class J3SiteShippingTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.j3tms.com.br';

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
        Storage::fake('local');
        config([
            'services.print_agent.auto_print_since' => now()->subYear()->toDateTimeString(),
            'services.j3.site' => true,
            'services.j3.api_key' => 'chave-teste',
            'services.j3.base_url' => self::API,
            'services.j3.custo_frete' => 12.99,
        ]);
    }

    public function test_kazakora_order_in_sao_paulo_ships_with_the_j3_label_and_goes_to_the_print_queue(): void
    {
        $order = $this->pedidoDoSite();
        $this->semCorreios();
        $pdf = self::pdf('J3');

        Http::fake([
            self::API.'/api/auth/changeKey*' => Http::response(['accessToken' => 'jwt']),
            self::API.'/api/regions/coverage/04567000' => Http::response(['inCoverage' => true]),
            self::API.'/api/orders/shipping-integration/*' => Http::response([], 404),
            self::API.'/api/orders' => Http::response(['success' => true, 'trackingNumber' => 'J3SITE1', 'orderCode' => 'ORD-9', 'stampUrl' => 'https://arquivos.j3/e.pdf'], 201),
            self::API.'/api/orders/stamps/J3SITE1' => Http::response(['stampUrl' => 'https://arquivos.j3/e.pdf']),
            'https://arquivos.j3/e.pdf' => Http::response($pdf),
        ]);

        $shipment = app(ChannelShippingService::class)->confirm($order);

        $this->assertSame(LojaShippingDriver::METODO_J3, $shipment->shipping_method);
        $this->assertSame('J3SITE1', $shipment->tracking_code);
        $this->assertSame('J3SITE1', $shipment->fresh()->j3_tracking_number);
        $this->assertSame('ORD-9', $shipment->fresh()->j3_order_code);
        $this->assertEqualsWithDelta(12.99, (float) $shipment->fresh()->j3_custo_frete, 0.001);

        Http::assertSent(function (Request $request) use ($order) {
            if ($request->url() !== self::API.'/api/orders') {
                return false;
            }

            $corpo = $request->data();

            return ! array_key_exists('ecommerce', $corpo)
                && $corpo['order']['shippingIntegrationId'] === $order->external_order_id
                && $corpo['order']['nf'] === '3118'
                && $corpo['order']['notes'] === "Pedido KazaKora #{$order->id}";
        });

        // Mesmo caminho das outras etiquetas: label_path no envio (tela do
        // pedido) e PrintJob na fila do KoraSync.
        $this->assertTrue(app(LabelFetchService::class)->attempt($shipment->fresh()));

        $job = PrintJob::query()->where('order_id', $order->id)->sole();
        $this->assertSame($pdf, Storage::disk('local')->get($shipment->fresh()->raw_label_path));
        $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($job->label_path));
        $this->assertNotNull($shipment->fresh()->label_path);
        $this->assertStringStartsWith('%PDF-', Storage::disk('local')->get($shipment->fresh()->label_path));
        $this->assertDatabaseHas('order_fulfillment_events', [
            'order_id' => $order->id,
            'message' => 'Etiqueta da J3 emitida (rastreio J3SITE1)',
        ]);
    }

    /** Frete pago também vai pela J3 (antes só o frete grátis ia). */
    public function test_kazakora_order_with_paid_shipping_in_sao_paulo_also_goes_to_j3(): void
    {
        $order = $this->pedidoDoSite();
        $order->forceFill(['shipping_cost' => 19.90, 'shipping_city' => 'SAO PAULO', 'shipping_state' => 'sp'])->save();
        $this->semCorreios();
        $this->j3Atende();

        $this->assertSame(LojaShippingDriver::METODO_J3, app(LojaShippingDriver::class)->confirmShipping($order)['shipping_method']);
    }

    public function test_ferrakora_order_in_sao_paulo_does_not_go_to_j3(): void
    {
        $order = $this->pedidoDoSite(site: Order::SITE_FERRAKORA);
        $this->correiosUsado($order);
        Http::fake();

        $this->assertSame('Correios PAC', app(LojaShippingDriver::class)->confirmShipping($order)['shipping_method']);
        Http::assertNothingSent();
    }

    public function test_beautykora_order_in_sao_paulo_does_not_go_to_j3(): void
    {
        $order = $this->pedidoDoSite(site: Order::SITE_BEAUTYKORA);
        $this->correiosUsado($order);
        Http::fake();

        app(LojaShippingDriver::class)->confirmShipping($order);
        Http::assertNothingSent();
    }

    public function test_kazakora_order_in_campinas_does_not_go_to_j3(): void
    {
        $order = $this->pedidoDoSite(cep: '13010-000', cidade: 'Campinas');
        $this->correiosUsado($order);
        Http::fake();

        $this->assertSame('Correios PAC', app(LojaShippingDriver::class)->confirmShipping($order)['shipping_method']);
        Http::assertNothingSent();
    }

    /** Cidade digitada "São Paulo" com CEP da Grande SP (Osasco) não é a capital. */
    public function test_sao_paulo_city_with_a_cep_outside_the_capital_does_not_go_to_j3(): void
    {
        $order = $this->pedidoDoSite(cep: '06010-000');
        $this->correiosUsado($order);
        Http::fake();

        app(LojaShippingDriver::class)->confirmShipping($order);
        Http::assertNothingSent();
    }

    public function test_capital_check_normalizes_accent_and_case_and_uses_the_cep_ranges(): void
    {
        $pedido = fn (string $cidade, string $uf, string $cep) => new Order(['shipping_city' => $cidade, 'shipping_state' => $uf, 'shipping_zip' => $cep]);

        $this->assertTrue(J3FlexLabel::capitalPaulista($pedido('São Paulo', 'SP', '04567-000')));
        $this->assertTrue(J3FlexLabel::capitalPaulista($pedido(' sao  paulo ', 'sp', '01000000')));
        $this->assertTrue(J3FlexLabel::capitalPaulista($pedido('SÃO PAULO', 'SP', '08499-999')));
        $this->assertTrue(J3FlexLabel::capitalPaulista($pedido('São Paulo', 'SP', '05999-999')));
        $this->assertFalse(J3FlexLabel::capitalPaulista($pedido('São Paulo', 'SP', '08500-000')), 'Grande SP');
        $this->assertFalse(J3FlexLabel::capitalPaulista($pedido('São Paulo', 'SP', '07000-000')), 'Guarulhos');
        $this->assertFalse(J3FlexLabel::capitalPaulista($pedido('Campinas', 'SP', '13010-000')));
        $this->assertFalse(J3FlexLabel::capitalPaulista($pedido('São Paulo', 'RJ', '04567-000')));
    }

    /** Entrega em mãos: nenhuma etiqueta, nem J3. */
    public function test_hand_delivery_never_calls_the_j3(): void
    {
        $order = $this->pedidoDoSite();
        $order->forceFill(['entrega_em_maos' => true])->save();
        $this->semCorreios();
        Http::fake();

        $shipment = app(ChannelShippingService::class)->confirm($order);

        $this->assertSame(Order::ENTREGA_EM_MAOS, $shipment->shipping_method);
        $this->assertNull($shipment->fresh()->j3_tracking_number);
        $this->assertFalse(app(J3FlexLabel::class)->atendeSite($order->fresh()));
        Http::assertNothingSent();
        $this->assertSame(0, PrintJob::query()->where('order_id', $order->id)->count());
    }

    /**
     * Pedido feito à mão no painel da J3 com o rastreio colado no envio: usa
     * esse rastreio e nunca cria outro pedido lá (cada um é cobrado).
     */
    public function test_manual_j3_tracking_is_reused_and_no_second_order_is_created(): void
    {
        $order = $this->pedidoDoSite();
        ChannelShipment::query()->create([
            'order_id' => $order->id,
            'channel' => Order::ORIGIN_STORE,
            'status' => ChannelShipment::STATUS_PENDING,
            'j3_tracking_number' => 'J3MANUAL1',
        ]);
        $this->semCorreios();
        $melhorEnvio = Mockery::mock(MelhorEnvioAutoShipping::class);
        $melhorEnvio->shouldNotReceive('confirm');
        $this->app->instance(MelhorEnvioAutoShipping::class, $melhorEnvio);
        Http::fake();

        $shipment = app(ChannelShippingService::class)->confirm($order);

        $this->assertSame(LojaShippingDriver::METODO_J3, $shipment->shipping_method);
        $this->assertSame('J3MANUAL1', $shipment->tracking_code);
        $this->assertSame('J3MANUAL1', $shipment->fresh()->j3_tracking_number);
        $this->assertEqualsWithDelta(12.99, (float) $shipment->fresh()->j3_custo_frete, 0.001);
        Http::assertNothingSent();

        // Mesmo chamando direto, não cria nada na J3.
        $this->assertSame('J3MANUAL1', app(J3FlexLabel::class)->criarPedidoDoSite($order)['tracking']);
        Http::assertNothingSent();
    }

    /** O custo da J3 aparece na tela do pedido como custo do frete da loja, sem mexer no que o cliente pagou. */
    public function test_j3_cost_shows_on_the_order_screen(): void
    {
        $order = $this->pedidoDoSite();
        ChannelShipment::query()->create([
            'order_id' => $order->id,
            'channel' => Order::ORIGIN_STORE,
            'status' => ChannelShipment::STATUS_CONFIRMED,
            'shipping_method' => LojaShippingDriver::METODO_J3,
            'j3_tracking_number' => 'J3SITE1',
            'j3_custo_frete' => 12.99,
        ]);
        MelhorEnvioEnvio::create([
            'order_id' => $order->id, 'status' => MelhorEnvioEnvio::STATUS_COTADA,
            'servico_id' => 33, 'servico' => 'JeT Standard', 'preco' => 22.60, 'prazo_dias' => 4, 'peso_g' => 450,
        ]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get("/admin/pedidos/{$order->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('detalhe.valores.frete', 0)
                ->where('detalhe.valores.frete_custo.valor', 12.99)
                ->where('detalhe.valores.frete_custo.servico', LojaShippingDriver::METODO_J3)
                ->where('detalhe.valores.frete_custo.situacao', 'pago')
                ->etc());

        // Rastreio colado à mão, sem custo gravado: usa o J3_CUSTO_FRETE atual.
        ChannelShipment::query()->where('order_id', $order->id)->update(['j3_custo_frete' => null]);
        config(['services.j3.custo_frete' => 13.50]);
        $this->assertEqualsWithDelta(13.50, CustoDoFrete::daJ3($order->fresh()), 0.001);
        $this->assertSame(0.0, (float) $order->fresh()->shipping_cost);
    }

    /** Retry depois de o POST ter passado: reaproveita o pedido, nunca cria outro. */
    public function test_retry_reuses_the_order_already_created_at_j3(): void
    {
        $order = $this->pedidoDoSite();
        $this->semCorreios();

        Http::fake([
            self::API.'/api/auth/changeKey*' => Http::response(['accessToken' => 'jwt']),
            self::API.'/api/regions/coverage/*' => Http::response(['inCoverage' => true]),
            self::API.'/api/orders/shipping-integration/*' => Http::response(['trackingNumber' => 'J3SITE1', 'orderCode' => 'ORD-9']),
        ]);

        $shipment = app(ChannelShippingService::class)->confirm($order);

        $this->assertSame('J3SITE1', $shipment->tracking_code);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::API.'/api/orders');
    }

    public function test_cep_outside_the_j3_area_stays_with_correios(): void
    {
        $order = $this->pedidoDoSite();
        $this->correiosUsado($order);

        Http::fake([
            self::API.'/api/auth/changeKey*' => Http::response(['accessToken' => 'jwt']),
            self::API.'/api/regions/coverage/*' => Http::response(['inCoverage' => false]),
        ]);

        $this->assertSame('Correios PAC', app(LojaShippingDriver::class)->confirmShipping($order)['shipping_method']);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::API.'/api/orders');
    }

    /** Consulta de cobertura fora do ar: segue o fluxo normal. */
    public function test_coverage_lookup_failure_follows_the_normal_flow(): void
    {
        $order = $this->pedidoDoSite();
        $this->correiosUsado($order);

        Http::fake([
            self::API.'/api/auth/changeKey*' => Http::response(['accessToken' => 'jwt']),
            self::API.'/api/regions/coverage/*' => Http::response(['message' => 'down'], 503),
        ]);

        $this->assertSame('Correios PAC', app(LojaShippingDriver::class)->confirmShipping($order)['shipping_method']);
        Http::assertNotSent(fn (Request $request) => $request->url() === self::API.'/api/orders');
    }

    public function test_switched_off_never_calls_the_j3(): void
    {
        config(['services.j3.site' => false]);
        $order = $this->pedidoDoSite();
        $this->correiosUsado($order);
        Http::fake();

        app(LojaShippingDriver::class)->confirmShipping($order);
        Http::assertNothingSent();
    }

    /** POST falhou: tenta de novo depois, sem abrir Correios por cima. */
    public function test_j3_error_while_creating_retries_instead_of_using_correios(): void
    {
        $order = $this->pedidoDoSite();
        $this->semCorreios();

        Http::fake([
            self::API.'/api/auth/changeKey*' => Http::response(['accessToken' => 'jwt']),
            self::API.'/api/regions/coverage/*' => Http::response(['inCoverage' => true]),
            self::API.'/api/orders/shipping-integration/*' => Http::response([], 404),
            self::API.'/api/orders' => Http::response(['message' => 'Bad Gateway'], 502),
        ]);

        $this->expectException(RuntimeException::class);

        app(LojaShippingDriver::class)->confirmShipping($order);
    }

    private function pedidoDoSite(string $cep = '04567-000', ?string $site = null, string $cidade = 'São Paulo'): Order
    {
        $cliente = User::factory()->create(['cpf' => '123.456.789-09', 'email' => 'cliente@example.com']);
        $produto = Product::factory()->create(['sku' => 'KZ-1']);
        ProductFiscalData::create(['product_id' => $produto->id, 'peso_bruto' => 0.45, 'altura_cm' => 10, 'largura_cm' => 12, 'profundidade_cm' => 9]);

        $order = Order::create([
            'user_id' => $cliente->id,
            'status' => Order::STATUS_PAID,
            'origin' => Order::ORIGIN_STORE,
            'site_origem' => $site,
            'external_order_id' => '261021ABC123',
            'shipping_name' => 'Cliente',
            'shipping_phone' => '11999999999',
            'shipping_zip' => $cep,
            'shipping_street' => 'Rua X',
            'shipping_number' => '10',
            'shipping_neighborhood' => 'Brooklin',
            'shipping_city' => $cidade,
            'shipping_state' => 'SP',
            'shipping_cost' => 0,
            'subtotal' => 129.90,
            'total' => 129.90,
        ]);

        $order->items()->create([
            'product_id' => $produto->id,
            'product_name' => 'Produto teste',
            'product_price' => 129.90,
            'quantity' => 1,
            'subtotal' => 129.90,
        ]);

        Invoice::create([
            'order_id' => $order->id,
            'origem' => Invoice::ORIGEM_PEDIDO,
            'status' => Invoice::STATUS_AUTHORIZED,
            'ambiente' => Invoice::AMBIENTE_PRODUCAO,
            'serie' => 2,
            'numero' => 3118,
            'valor_total' => 129.90,
            'chave_acesso' => '35261065604590000107550020000031181569237956',
        ]);

        return $order;
    }

    private function j3Atende(): void
    {
        Http::fake([
            self::API.'/api/auth/changeKey*' => Http::response(['accessToken' => 'jwt']),
            self::API.'/api/regions/coverage/*' => Http::response(['inCoverage' => true]),
            self::API.'/api/orders/shipping-integration/*' => Http::response(['trackingNumber' => 'J3SITE2', 'orderCode' => 'ORD-10']),
        ]);
    }

    private function semCorreios(): void
    {
        $correios = Mockery::mock(CorreiosAutoShipping::class);
        $correios->shouldReceive('geradaPara')->andReturnNull();
        $correios->shouldNotReceive('confirm');
        $this->app->instance(CorreiosAutoShipping::class, $correios);
    }

    private function correiosUsado(Order $order): void
    {
        $correios = Mockery::mock(CorreiosAutoShipping::class);
        $correios->shouldReceive('geradaPara')->andReturnNull();
        $correios->shouldReceive('confirm')->once()->andReturn(new \App\Modules\Marketplace\Models\CorreiosPrePostagem([
            'order_id' => $order->id, 'correios_id' => 'PP1', 'codigo_objeto' => 'AE1BR', 'service_label' => 'PAC',
        ]));
        $this->app->instance(CorreiosAutoShipping::class, $correios);
    }

    private static function pdf(string $marca): string
    {
        return "%PDF-1.4\n% {$marca}\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }
}
