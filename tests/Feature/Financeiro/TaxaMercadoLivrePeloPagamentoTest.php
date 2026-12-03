<?php

namespace Tests\Feature\Financeiro;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Financeiro\Support\ConciliacaoMercadoPago;
use App\Modules\Marketplace\Jobs\BuscarPagamentoMercadoPagoJob;
use App\Modules\Marketplace\Models\OrderChannelFee;
use App\Modules\Marketplace\Support\PedidosDoMarketplace;
use App\Services\MercadoLivre\MercadoLivreClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * Taxa do Mercado Livre pelo pagamento do Mercado Pago (03/12/2026): a fonte
 * da verdade do "Pago pela plataforma" e de cada cobrança é
 * GET /v1/payments/{id}, buscado quando o pedido entra. Os pagamentos abaixo
 * são os reais (charges_details copiados da API) do pacote 2000016422602059 e
 * do pedido 2000019962892104 (#5031).
 */
class TaxaMercadoLivrePeloPagamentoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['loja.simples.aliquota' => 4.5, 'loja.simples.desde' => '2026-09-01', 'services.mercadopago.access_token' => 'token-teste',
            'loja.zaio.percentual' => 2, 'loja.zaio.canais' => ['shopee', 'mercado_livre', 'tiktok_shop'], 'loja.zaio.no_painel' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-03 15:00:00', 'America/Sao_Paulo'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pedido(string $ml, float $valor, float $custo, string $nome, ?string $pacote = null): Order
    {
        $produto = Product::factory()->create(['price' => $valor, 'cost_price' => $custo, 'stock' => 10]);
        $pedido = Order::create([
            'status' => Order::STATUS_PAID, 'origin' => Order::ORIGIN_MERCADO_LIVRE, 'external_order_id' => $ml, 'channel_pack_id' => $pacote,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999990000', 'shipping_zip' => '03187040',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Mooca',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => $valor, 'discount_amount' => 0, 'shipping_cost' => 0, 'total' => $valor,
        ]);
        $pedido->items()->create(['product_id' => $produto->id, 'product_name' => $nome, 'product_price' => $valor,
            'quantity' => 1, 'subtotal' => $valor, 'item_type' => OrderItem::TYPE_PRODUCT]);
        $pedido->forceFill(['created_at' => '2026-12-03 06:04:00'])->save();

        return $pedido;
    }

    private function cobranca(string $nome, string $tipo, float $valor, string $de = 'collector', string $para = 'ml'): array
    {
        return ['name' => $nome, 'type' => $tipo, 'accounts' => ['from' => $de, 'to' => $para], 'amounts' => ['original' => $valor, 'refunded' => 0], 'metadata' => []];
    }

    private function pagamento(string $id, string $ml, float $valor, float $liquido, array $cobrancas, string $liberacao): array
    {
        return [
            'id' => (int) $id, 'date_created' => '2026-12-03T05:04:00.000-04:00', 'date_approved' => '2026-12-03T05:04:00.000-04:00',
            'money_release_date' => $liberacao, 'money_release_status' => 'pending', 'status' => 'approved', 'status_detail' => 'accredited',
            'operation_type' => 'regular_payment', 'order' => ['id' => $ml, 'type' => 'mercadolibre'], 'description' => 'Produto',
            'payment_method_id' => 'master', 'transaction_amount' => $valor, 'transaction_amount_refunded' => 0, 'shipping_amount' => 0,
            'transaction_details' => ['net_received_amount' => $liquido, 'total_paid_amount' => $valor + 4.02],
            'charges_details' => $cobrancas,
        ];
    }

    /** @param array<string, list<string>> $pagamentosDoPedido */
    private function apis(array $pagamentosDoPedido, array $pagamentos): void
    {
        $ml = Mockery::mock(MercadoLivreClient::class);
        foreach ($pagamentosDoPedido as $pedido => $ids) {
            $ml->shouldReceive('get')->with('/orders/'.$pedido)->andReturn(['id' => $pedido, 'payments' => array_map(fn ($id) => ['id' => (int) $id], $ids)]);
        }
        $this->app->instance(MercadoLivreClient::class, $ml);

        $fake = [];
        foreach ($pagamentos as $p) {
            $fake['api.mercadopago.com/v1/payments/'.$p['id']] = Http::response($p);
        }
        Http::fake($fake);
    }

    private function pacote(): array
    {
        $limpador = $this->pedido('2000019958601344', 40.90, 16, 'Limpador De Vidro Magnético', '2000016422602059');
        $alicate = $this->pedido('2000019958601346', 36.00, 14, 'Alicate Universal 8 Polegadas', '2000016422602059');
        DB::table('invoices')->insert(['order_id' => $limpador->id, 'numero' => 1, 'status' => 'authorized', 'operation_type' => 'saida',
            'valor_total' => 76.90, 'created_at' => now(), 'updated_at' => now()]);

        $this->apis(
            ['2000019958601344' => ['193047397914'], '2000019958601346' => ['193047567524']],
            [
                $this->pagamento('193047567524', '2000019958601346', 36.00, 25.50, [
                    $this->cobranca('coupon_fee', 'coupon', 7.02),
                    $this->cobranca('financing_transfer', 'fee', 3.54, 'payer', 'collector'),
                    $this->cobranca('financing_fee', 'fee', 3.54, 'collector', 'mp'),
                    $this->cobranca('mp_processing_fee', 'fee', 0.99, 'collector', 'mp'),
                    $this->cobranca('ml_sale_fee', 'fee', 2.49),
                ], '2027-01-01T05:04:49.000-04:00'),
                $this->pagamento('193047397914', '2000019958601344', 40.90, 7.84, [
                    $this->cobranca('coupon_fee', 'coupon', 7.98),
                    $this->cobranca('financing_transfer', 'fee', 4.02, 'payer', 'collector'),
                    $this->cobranca('financing_fee', 'fee', 4.02, 'collector', 'mp'),
                    $this->cobranca('shp_cross_docking', 'shipping', 20.80, 'collector', '1745333938'),
                    $this->cobranca('mp_processing_fee', 'fee', 1.12, 'collector', 'mp'),
                    $this->cobranca('ml_sale_fee', 'fee', 3.16),
                ], '2027-01-01T05:04:50.000-04:00'),
            ],
        );

        return [$limpador, $alicate];
    }

    public function test_pacote_cada_pedido_com_as_cobrancas_do_proprio_pagamento(): void
    {
        [$limpador, $alicate] = $this->pacote();

        $this->assertSame(2, app(ConciliacaoMercadoPago::class)->atualizarPedidoMl($alicate));

        // Pedido 2000019958601346 (Alicate)
        $a = $alicate->fresh()->channelFee;
        $c = $a->breakdown['cobrancas'];
        $this->assertEquals([36.0, 2.49, 0.99, 7.02, 0.0, 10.5, 25.5], [$c['bruto'], $c['tarifa_ml'], $c['custo_mp'], $c['cupom'], $c['frete'], $c['comissao'], $c['liquido']]);
        $this->assertEqualsWithDelta(25.50, (float) $a->payout_amount, 0.001);
        $this->assertEqualsWithDelta(3.48, (float) $a->commission_fee, 0.001);
        $this->assertEqualsWithDelta(7.02, (float) $a->seller_discount, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $a->shipping_fee, 0.001);
        $this->assertNull($c['divergencia']);
        $this->assertSame(['2027-01-01', 'pending'], [$a->breakdown['liberacao'], $a->breakdown['status_liberacao']]);

        // Pedido 2000019958601344 (Limpador): o frete inteiro está no pagamento dele.
        $l = $limpador->fresh()->channelFee;
        $c = $l->breakdown['cobrancas'];
        $this->assertEquals([40.9, 3.16, 1.12, 7.98, 20.8, 12.26, 7.84], [$c['bruto'], $c['tarifa_ml'], $c['custo_mp'], $c['cupom'], $c['frete'], $c['comissao'], $c['liquido']]);
        $this->assertEqualsWithDelta(7.84, (float) $l->payout_amount, 0.001);
        $this->assertEqualsWithDelta(20.80, (float) $l->shipping_fee, 0.001);
        $this->assertNull($c['divergencia']);
        $this->assertSame(['2027-01-01', 'pending'], [$l->breakdown['liberacao'], $l->breakdown['status_liberacao']]);

        // Pacote: bruto 76,90, líquido 33,34; a tela mostra cada cobrança.
        $d = app(PedidosDoMarketplace::class)->detalhe($alicate->fresh());
        $this->assertSame([
            ['Preço de venda (nota fiscal)', 76.9],
            ['Tarifa de venda ML', -5.65],
            ['Custo de cobrança MP', -2.11],
            ['Cupom/desconto pago pela loja', -15.0],
            ['Frete pago pela loja', -20.8],
            ['Pago pela plataforma', 33.34],
            ['Custo dos produtos', -30.0],
            ['Imposto (4,5% da nota)', -3.46],
            ['Zaio (2% do preço de venda)', -1.54],
            ['Insumo (rateio da tela Insumos)', 0.0],
            ['Lucro líquido (margem de contribuição)', -1.66],
        ], collect($d['cascata'])->map(fn ($x) => [$x['rotulo'], $x['valor']])->all());
        $this->assertSame('a_liberar', $d['origem']['origem']);
        $this->assertSame('2027-01-01', substr((string) $d['pedido']['liquidado_em'], 0, 10));
    }

    public function test_pedido_5031_cupom_da_loja_entra_e_estimativa_da_api_nao_aparece(): void
    {
        $pedido = $this->pedido('2000019962892104', 65.90, 32, 'Produto 5031');
        // A importação gravou a taxa da API do ML (sem o cupom): 51,12 "estimado".
        OrderChannelFee::create(['order_id' => $pedido->id, 'channel' => 'mercado_livre', 'gross_amount' => 65.90, 'fee_amount' => 14.78,
            'commission_fee' => 6.33, 'shipping_fee' => 8.45, 'payout_amount' => 51.12, 'source' => 'api', 'computed_at' => now()]);

        $antes = app(PedidosDoMarketplace::class)->detalhe($pedido->fresh());
        $this->assertSame('aguardando', $antes['origem']['origem']);
        $this->assertNull(collect($antes['cascata'])->firstWhere('rotulo', 'Pago pela plataforma')['valor']);
        $linha = collect(app(PedidosDoMarketplace::class)->listar(Carbon::parse('2026-12-01'), Carbon::parse('2027-01-01'), 'mercado_livre')['linhas'])->firstWhere('id', $pedido->id);
        $this->assertTrue($linha['repasse_aguardando']);

        $this->apis(['2000019962892104' => ['191965809357']], [
            $this->pagamento('191965809357', '2000019962892104', 65.90, 37.94, [
                $this->cobranca('coupon_code', 'coupon', 13.18, 'ml', 'payer'),
                $this->cobranca('coupon_fee', 'coupon', 13.18),
                $this->cobranca('shp_cross_docking', 'shipping', 8.45, 'collector', '1745333938'),
                $this->cobranca('mp_processing_fee', 'fee', 0.05, 'collector', 'mp'),
                $this->cobranca('ml_sale_fee', 'fee', 6.28),
            ], '2027-01-01T10:22:33.000-04:00'),
        ]);
        app(ConciliacaoMercadoPago::class)->atualizarPedidoMl($pedido);

        $d = app(PedidosDoMarketplace::class)->detalhe($pedido->fresh());
        $this->assertSame([
            ['Preço de venda (sem nota: valor da venda)', 65.9],
            ['Tarifa de venda ML', -6.28],
            ['Custo de cobrança MP', -0.05],
            ['Cupom/desconto pago pela loja', -13.18],
            ['Frete pago pela loja', -8.45],
            ['Pago pela plataforma', 37.94],
        ], collect($d['cascata'])->take(6)->map(fn ($x) => [$x['rotulo'], $x['valor']])->all());
        $this->assertSame('a_liberar', $d['origem']['origem']);
        $f = $pedido->fresh()->channelFee;
        $this->assertEquals(19.51, $f->breakdown['cobrancas']['comissao']);
        $this->assertEqualsWithDelta(27.96, (float) $f->fee_amount, 0.001);
    }

    public function test_cobranca_sem_nome_conhecido_vira_outras_tarifas_e_conta_que_nao_fecha_vira_divergencia(): void
    {
        $pedido = $this->pedido('2000000000000001', 100, 40, 'Produto');
        $this->apis(['2000000000000001' => ['1']], [
            $this->pagamento('1', '2000000000000001', 100, 70, [
                $this->cobranca('ml_sale_fee', 'fee', 12),
                $this->cobranca('mp_processing_fee', 'fee', 1, 'collector', 'mp'),
                $this->cobranca('tarifa_nova', 'fee', 2),
                $this->cobranca('shp_fulfillment', 'shipping', 10, 'collector', '1'),
            ], '2027-01-01T10:00:00.000-04:00'),
        ]);
        app(ConciliacaoMercadoPago::class)->atualizarPedidoMl($pedido);

        $c = $pedido->fresh()->channelFee->breakdown['cobrancas'];
        $this->assertEquals(2.0, $c['outras']);
        $this->assertSame('tarifa_nova', $c['outras_nomes']);
        // 100 − 12 − 1 − 2 − 10 = 75, o MP diz 70: divergência de 5.
        $this->assertEquals(5.0, $c['divergencia']);
    }

    public function test_pedido_do_ml_importado_dispara_a_busca_do_pagamento(): void
    {
        Queue::fake();
        $pedido = $this->pedido('2000000000000002', 50, 20, 'Produto');

        BuscarPagamentoMercadoPagoJob::paraOPedido($pedido);
        Queue::assertPushed(BuscarPagamentoMercadoPagoJob::class, fn ($job) => $job->orderId === $pedido->id);

        $site = Order::create(['status' => Order::STATUS_PAID, 'origin' => Order::ORIGIN_STORE, 'shipping_name' => 'C', 'shipping_phone' => '1',
            'shipping_zip' => '1', 'shipping_street' => 'R', 'shipping_number' => '1', 'shipping_neighborhood' => 'B', 'shipping_city' => 'C',
            'shipping_state' => 'SP', 'subtotal' => 10, 'total' => 10]);
        BuscarPagamentoMercadoPagoJob::paraOPedido($site);
        Queue::assertPushed(BuscarPagamentoMercadoPagoJob::class, 1);
    }
}
