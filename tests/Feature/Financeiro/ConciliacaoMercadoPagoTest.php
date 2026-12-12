<?php

namespace Tests\Feature\Financeiro;

use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Financeiro\Models\MercadoPagoPagamento;
use App\Modules\Financeiro\Support\ConciliacaoMercadoPago;
use App\Modules\Financeiro\Support\LiberacoesMercadoPago;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\OrderChannelFee;
use App\Modules\Marketplace\Support\ContributionMargin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Conciliação do Mercado Pago (2026-10-11): a conta recebe ML e site; o
 * site é reconhecido pelo número da transação guardado na loja.
 */
class ConciliacaoMercadoPagoTest extends TestCase
{
    use RefreshDatabase;

    private function pedido(array $dados = []): Order
    {
        $pedido = Order::create(array_merge([
            'status' => Order::STATUS_COMPLETED,
            'origin' => Order::ORIGIN_MERCADO_LIVRE,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 100, 'total' => 100,
        ], $dados));
        $pedido->forceFill(['created_at' => '2026-09-10 10:00:00'])->save();

        return $pedido;
    }

    private function pagamento(int $id, array $dados): array
    {
        return array_merge([
            'id' => $id, 'date_created' => '2026-09-10T10:00:00.000-04:00', 'date_approved' => '2026-09-10T10:00:00.000-04:00',
            'money_release_date' => '2026-09-20T10:00:00.000-04:00', 'status' => 'approved', 'status_detail' => 'accredited',
            'operation_type' => 'regular_payment', 'order' => [], 'external_reference' => null, 'description' => 'Produto',
            'payment_method_id' => 'pix', 'transaction_amount' => 100, 'transaction_amount_refunded' => 0,
            'transaction_details' => ['net_received_amount' => 70],
        ], $dados);
    }

    public function test_separa_site_ml_e_bonus_grava_taxa_real_e_estorno(): void
    {
        config(['services.mercadopago.access_token' => 'token-teste']);

        $venda = $this->pedido(['external_order_id' => '2000001']);
        OrderChannelFee::create(['order_id' => $venda->id, 'channel' => 'mercado_livre', 'gross_amount' => 100, 'fee_amount' => 15, 'source' => 'api', 'computed_at' => now()]);
        $devolvida = $this->pedido(['external_order_id' => '2000002']);
        $site = $this->pedido(['origin' => Order::ORIGIN_STORE, 'subtotal' => 80, 'total' => 95]);
        Payment::create(['order_id' => $site->id, 'provider' => 'mercadopago', 'mercadopago_payment_id' => '900', 'method_type' => 'pix', 'amount' => 95, 'status' => 'succeeded']);
        $manual = $this->pedido(['external_order_id' => '2000003']);
        OrderChannelFee::create(['order_id' => $manual->id, 'channel' => 'mercado_livre', 'gross_amount' => 100, 'fee_amount' => 12, 'source' => 'manual', 'computed_at' => now()]);

        Http::fake(['api.mercadopago.com/*' => Http::sequence()
            ->push(['paging' => ['total' => 6], 'results' => [
                $this->pagamento(1, ['order' => ['type' => 'mercadolibre', 'id' => '2000001'], 'transaction_details' => ['net_received_amount' => 71.2]]),
                $this->pagamento(2, ['order' => ['type' => 'mercadolibre', 'id' => '2000002'], 'status' => 'refunded', 'transaction_amount_refunded' => 100]),
                $this->pagamento(900, ['transaction_amount' => 95, 'transaction_details' => ['net_received_amount' => 90.25]]),
                $this->pagamento(3, ['order' => ['type' => 'mercadolibre', 'id' => '2000003']]),
                $this->pagamento(4, ['operation_type' => 'money_transfer', 'description' => 'bonificaciones_flex', 'transaction_amount' => 9.99, 'transaction_details' => ['net_received_amount' => 9.99]]),
                $this->pagamento(5, ['operation_type' => 'money_transfer', 'description' => 'Transferência', 'transaction_amount' => 50]),
            ]])
            ->whenEmpty(Http::response(['paging' => ['total' => 0], 'results' => []])),
        ]);

        $this->artisan('mercadopago:conciliar', ['--desde' => '2026-09-08', '--ate' => '2026-09-12'])->assertSuccessful();

        $this->assertSame(['bonificacao' => 1, 'loja' => 1, 'mercado_livre' => 3, 'outro' => 1],
            MercadoPagoPagamento::query()->selectRaw('canal, COUNT(*) n')->groupBy('canal')->orderBy('canal')->pluck('n', 'canal')->map(fn ($n) => (int) $n)->all());

        // ML: tudo que separa a receita do que entrou (comissão + frete do vendedor).
        $taxa = $venda->fresh()->channelFee;
        $this->assertSame('report', $taxa->source);
        $this->assertEquals(28.80, (float) $taxa->fee_amount);
        $this->assertEquals(71.20, (float) $taxa->payout_amount);
        // Site: só a taxa do MP.
        $this->assertEquals(4.75, (float) $site->fresh()->channelFee->fee_amount);
        // Taxa digitada à mão fica.
        $this->assertEquals(12.0, (float) $manual->fresh()->channelFee->fee_amount);
        // Estornado por inteiro sai da receita.
        $this->assertNotNull($devolvida->fresh()->estornado_em);

        $conta = app(ContributionMargin::class)->periodo(Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01'));
        $this->assertEquals(280.0, $conta['receita']); // 100 + 80 + 100 (a devolvida não)
        $this->assertEquals(9.99, $conta['bonificacoes']);
        $this->assertEquals(round(280 - (28.80 + 4.75 + 12) + 9.99, 2), $conta['margem']);
    }

    private function cobranca(string $tipo, string $nome, float $valor, float $devolvido = 0, ?int $envio = null): array
    {
        return ['accounts' => ['from' => 'collector', 'to' => 'ml'], 'amounts' => ['original' => $valor, 'refunded' => $devolvido],
            'name' => $nome, 'type' => $tipo, 'metadata' => $envio ? ['shipment_id' => $envio] : []];
    }

    private function envio(Order $pedido, string $envio, string $modo): void
    {
        ChannelShipment::create(['order_id' => $pedido->id, 'channel' => 'mercado_livre', 'external_shipment_id' => $envio, 'shipping_method' => $modo]);
    }

    private function conciliar(array $pagamentos): void
    {
        config(['services.mercadopago.access_token' => 'token-teste']);
        Http::fake(['api.mercadopago.com/*' => Http::sequence()
            ->push(['paging' => ['total' => count($pagamentos)], 'results' => $pagamentos])
            ->whenEmpty(Http::response(['paging' => ['total' => 0], 'results' => []])),
        ]);
        $this->artisan('mercadopago:conciliar', ['--desde' => '2026-09-08', '--ate' => '2026-09-12'])->assertSuccessful();
    }

    public function test_ml_soma_o_frete_do_comprador_creditado_a_parte_uma_vez_so(): void
    {
        // Pedido #5019 (03/12/2026): o MP desconta a tarifa cheia de envio
        // (29,14) e credita à parte o frete que o comprador pagou (19,99, pagamento
        // "marketplace_shipment" do envio 48714114759). O MP mostra "Total a
        // receber R$ 40,34" = 20,35 + 19,99. Antes, o frete entrava no repasse
        // do pedido E de novo como crédito sem pedido do canal.
        $venda = $this->pedido(['external_order_id' => '2000019958251444', 'channel_pack_id' => '2000016422293667', 'subtotal' => 69.90, 'total' => 69.90]);
        $this->envio($venda, '48714114759', 'xd_drop_off');
        OrderChannelFee::create(['order_id' => $venda->id, 'channel' => 'mercado_livre', 'gross_amount' => 69.90, 'fee_amount' => 15.58,
            'commission_fee' => 6.43, 'shipping_fee' => 9.15, 'payout_amount' => 54.32, 'source' => 'api', 'computed_at' => now()]);

        $this->conciliar([
            $this->pagamento(193043441014, ['order' => ['type' => 'mercadolibre', 'id' => '2000019958251444'], 'transaction_amount' => 69.90,
                'money_release_date' => '2027-01-01T03:03:22.000-04:00', 'money_release_status' => 'pending',
                'transaction_details' => ['net_received_amount' => 20.35],
                'charges_details' => [
                    $this->cobranca('coupon', 'coupon_fee', 13.98),
                    $this->cobranca('shipping', 'shp_cross_docking', 29.14, 0, 48714114759),
                    $this->cobranca('fee', 'mp_processing_fee', 0.07),
                    $this->cobranca('fee', 'ml_sale_fee', 6.36),
                ]]),
            $this->pagamento(193043780202, ['order' => ['type' => 'mercadolibre', 'id' => '48714114759'], 'external_reference' => '48714114759',
                'description' => 'marketplace_shipment', 'transaction_amount' => 19.99, 'money_release_status' => 'pending',
                'transaction_details' => ['net_received_amount' => 19.99]]),
        ]);

        $taxa = $venda->fresh()->channelFee;
        $this->assertSame('report', $taxa->source);
        $this->assertEqualsWithDelta(40.34, (float) $taxa->payout_amount, 0.001);
        $this->assertEqualsWithDelta(29.56, (float) $taxa->fee_amount, 0.001);
        $this->assertEqualsWithDelta(13.98, (float) $taxa->seller_discount, 0.001);
        $this->assertEqualsWithDelta(9.15, (float) $taxa->shipping_fee, 0.001, 'frete da loja = 29,14 cobrados − 19,99 creditados');
        $this->assertFalse($taxa->breakdown['liquidado'], 'ainda não liberado: valor a receber');
        $this->assertSame($venda->id, MercadoPagoPagamento::query()->where('mp_payment_id', '193043780202')->value('order_id'));

        // O frete do comprador não volta como crédito sem pedido.
        $this->assertArrayNotHasKey('mercado_livre', ContributionMargin::cobrancasSemPedido(Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01')));
        $canal = app(ContributionMargin::class)->porCanal(Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01'))['mercado_livre'];
        $this->assertEqualsWithDelta(29.56, $canal['taxas'], 0.001);
    }

    public function test_frete_da_loja_desconta_o_frete_pago_pelo_comprador_no_pagamento(): void
    {
        // #2876: cobrança de envio 73,64 no pagamento, comprador pagou 51,99 de
        // frete dentro do pagamento. Frete da loja = 21,65 (igual ao ML).
        $venda = $this->pedido(['external_order_id' => '2000002876', 'subtotal' => 128.13, 'total' => 128.13]);
        $this->envio($venda, '48100002876', 'xd_drop_off');
        OrderChannelFee::create(['order_id' => $venda->id, 'channel' => 'mercado_livre', 'gross_amount' => 128.13, 'fee_amount' => 36.38,
            'commission_fee' => 14.73, 'shipping_fee' => 21.65, 'source' => 'api', 'computed_at' => now()]);

        $this->conciliar([$this->pagamento(183095206270, ['order' => ['type' => 'mercadolibre', 'id' => '2000002876'], 'transaction_amount' => 128.13,
            'shipping_amount' => 51.99, 'money_release_status' => 'pending', 'transaction_details' => ['net_received_amount' => 91.75],
            'charges_details' => [
                $this->cobranca('shipping', 'shp_cross_docking', 73.64, 0, 48100002876),
                $this->cobranca('fee', 'mp_processing_fee', 1.50),
                $this->cobranca('fee', 'ml_sale_fee', 13.23),
            ]])]);

        $taxa = $venda->fresh()->channelFee;
        $this->assertEqualsWithDelta(91.75, (float) $taxa->payout_amount, 0.001);
        $this->assertEqualsWithDelta(21.65, (float) $taxa->shipping_fee, 0.001);
        $this->assertEqualsWithDelta(91.75, 128.13 - 14.73 - 21.65, 0.001);
    }

    public function test_carrinho_com_um_pagamento_por_pedido_usa_o_pagamento_de_cada_pedido(): void
    {
        // Pacote 2000016422602059 (03/12/2026): ML mostra Total 33,34 no pacote.
        // Cada pedido tem o seu pagamento: alicate 36,00 (líquido 25,50, sem frete)
        // e limpador 40,90 (líquido 7,84, com os 20,80 de frete). Antes: rateio
        // pela receita (15,61 e 17,73).
        $limpador = $this->pedido(['external_order_id' => '2000019958601344', 'channel_pack_id' => '2000016422602059', 'subtotal' => 40.90, 'total' => 40.90]);
        $alicate = $this->pedido(['external_order_id' => '2000019958601346', 'channel_pack_id' => '2000016422602059', 'subtotal' => 36.00, 'total' => 36.00]);
        foreach ([$limpador, $alicate] as $o) {
            $this->envio($o, '48714682554', 'xd_drop_off');
        }
        OrderChannelFee::create(['order_id' => $limpador->id, 'channel' => 'mercado_livre', 'gross_amount' => 40.90, 'fee_amount' => 14.68,
            'commission_fee' => 4.28, 'shipping_fee' => 10.40, 'source' => 'api', 'computed_at' => now()]);
        OrderChannelFee::create(['order_id' => $alicate->id, 'channel' => 'mercado_livre', 'gross_amount' => 36.00, 'fee_amount' => 13.88,
            'commission_fee' => 3.48, 'shipping_fee' => 10.40, 'source' => 'api', 'computed_at' => now()]);

        $this->conciliar([
            $this->pagamento(193047397914, ['order' => ['type' => 'mercadolibre', 'id' => '2000016422602059'], 'transaction_amount' => 40.90,
                'money_release_date' => '2027-01-01T09:04:50.000-04:00', 'money_release_status' => 'pending',
                'transaction_details' => ['net_received_amount' => 7.84],
                'charges_details' => [
                    $this->cobranca('coupon', 'coupon_fee', 7.98),
                    $this->cobranca('fee', 'financing_fee', 4.02),
                    $this->cobranca('shipping', 'shp_cross_docking', 20.80, 0, 48714682554),
                    $this->cobranca('fee', 'mp_processing_fee', 1.12),
                    $this->cobranca('fee', 'ml_sale_fee', 3.16),
                ]]),
            $this->pagamento(193047567524, ['order' => ['type' => 'mercadolibre', 'id' => '2000016422602059'], 'transaction_amount' => 36.00,
                'money_release_date' => '2027-01-01T09:04:50.000-04:00', 'money_release_status' => 'pending',
                'transaction_details' => ['net_received_amount' => 25.50],
                'charges_details' => [
                    $this->cobranca('coupon', 'coupon_fee', 7.02),
                    $this->cobranca('fee', 'financing_fee', 3.54),
                    $this->cobranca('fee', 'mp_processing_fee', 0.99),
                    $this->cobranca('fee', 'ml_sale_fee', 2.49),
                ]]),
        ]);

        $this->assertSame($alicate->id, MercadoPagoPagamento::query()->where('mp_payment_id', '193047567524')->value('order_id'));
        $this->assertSame($limpador->id, MercadoPagoPagamento::query()->where('mp_payment_id', '193047397914')->value('order_id'));

        $a = $alicate->fresh()->channelFee;
        $l = $limpador->fresh()->channelFee;
        $this->assertEqualsWithDelta(25.50, (float) $a->payout_amount, 0.001);
        $this->assertEqualsWithDelta(0.00, (float) $a->shipping_fee, 0.001);
        $this->assertEqualsWithDelta(7.02, (float) $a->seller_discount, 0.001);
        $this->assertEqualsWithDelta(7.84, (float) $l->payout_amount, 0.001);
        $this->assertEqualsWithDelta(20.80, (float) $l->shipping_fee, 0.001);
        $this->assertEqualsWithDelta(7.98, (float) $l->seller_discount, 0.001);
        $this->assertEqualsWithDelta(33.34, (float) $a->payout_amount + (float) $l->payout_amount, 0.001);
        $this->assertSame('pagamento_do_pedido', $a->breakdown['rateio']);
        // linha a linha fecha: preço − comissão − frete − cupom = pago
        $this->assertEqualsWithDelta(25.50, 36.00 - 3.48 - 0 - 7.02, 0.001);
        $this->assertEqualsWithDelta(7.84, 40.90 - 4.28 - 20.80 - 7.98, 0.001);
    }

    public function test_ml_devolve_a_cobranca_de_frete_sem_reembolsar_o_comprador(): void
    {
        // Pedido #3459: o ML devolveu os 15,05 de frete (refund 15,05 no razão) e o
        // comprador não foi reembolsado. Liberado: 62,56 + 15,05 = 77,61.
        $venda = $this->pedido(['external_order_id' => '2000019153993932', 'subtotal' => 82.13, 'total' => 82.13]);
        $this->envio($venda, '48400000001', 'xd_drop_off');
        OrderChannelFee::create(['order_id' => $venda->id, 'channel' => 'mercado_livre', 'gross_amount' => 82.13, 'fee_amount' => 19.57,
            'commission_fee' => 4.52, 'shipping_fee' => 15.05, 'source' => 'api', 'computed_at' => now()]);

        $this->conciliar([$this->pagamento(184891299659, ['order' => ['type' => 'mercadolibre', 'id' => '2000019153993932'], 'transaction_amount' => 82.13,
            'money_release_status' => 'pending', 'transaction_details' => ['net_received_amount' => 62.56],
            'charges_details' => [
                $this->cobranca('shipping', 'shp_cross_docking', 15.05, 15.05, 48400000001),
                $this->cobranca('fee', 'mp_processing_fee', 1.07),
                $this->cobranca('fee', 'ml_sale_fee', 3.35),
            ]])]);

        $this->assertEqualsWithDelta(77.61, (float) $venda->fresh()->channelFee->payout_amount, 0.001);
        $this->assertEqualsWithDelta(0.0, (float) $venda->fresh()->channelFee->shipping_fee, 0.001);
    }

    public function test_flex_nao_desconta_o_frete_da_api_do_ml(): void
    {
        // Pedido #2853 (Flex): a API do ML informa 9,99 de frete, mas o MP liberou
        // 37,66, o líquido inteiro do pagamento. A entrega do Flex é custo à parte.
        $venda = $this->pedido(['external_order_id' => '2000018861355398', 'subtotal' => 51.31, 'total' => 51.31]);
        $this->envio($venda, '48100000001', 'self_service');
        OrderChannelFee::create(['order_id' => $venda->id, 'channel' => 'mercado_livre', 'gross_amount' => 51.31, 'fee_amount' => 23.64,
            'commission_fee' => 13.65, 'shipping_fee' => 9.99, 'source' => 'api', 'computed_at' => now()]);

        $this->conciliar([$this->pagamento(181985357261, ['order' => ['type' => 'mercadolibre', 'id' => '2000018861355398'], 'transaction_amount' => 51.31,
            'money_release_status' => 'pending', 'transaction_details' => ['net_received_amount' => 37.66],
            'charges_details' => [$this->cobranca('fee', 'ml_sale_fee', 13.65)]])]);

        $this->assertEqualsWithDelta(37.66, (float) $venda->fresh()->channelFee->payout_amount, 0.001);
        $this->assertEqualsWithDelta(13.65, (float) $venda->fresh()->channelFee->fee_amount, 0.001);
    }

    public function test_sem_cobranca_de_envio_o_ml_desconta_o_frete_na_liberacao_e_o_razao_vale(): void
    {
        // Pedido #4003: pagamento sem cobrança de envio (líquido 23,32); na
        // liberação o ML descontou o frete (6,95) e liberou 16,37. O frete do
        // comprador pago à parte (38,99) nunca foi creditado à loja.
        $venda = $this->pedido(['external_order_id' => '2000019442123580', 'subtotal' => 26.35, 'total' => 26.35]);
        $this->envio($venda, '48476336742', 'xd_drop_off');
        OrderChannelFee::create(['order_id' => $venda->id, 'channel' => 'mercado_livre', 'gross_amount' => 26.35, 'fee_amount' => 9.98,
            'commission_fee' => 3.03, 'shipping_fee' => 6.95, 'source' => 'api', 'computed_at' => now()]);
        $this->conciliar([
            $this->pagamento(188743326132, ['order' => ['type' => 'mercadolibre', 'id' => '2000019442123580'], 'transaction_amount' => 26.35,
                'money_release_status' => 'pending', 'transaction_details' => ['net_received_amount' => 23.32],
                'charges_details' => [$this->cobranca('fee', 'mp_processing_fee', 0.03), $this->cobranca('fee', 'ml_sale_fee', 3.00)]]),
            $this->pagamento(187677013041, ['order' => ['type' => 'mercadolibre', 'id' => '48476336742'], 'description' => 'marketplace_shipment',
                'transaction_amount' => 38.99, 'money_release_status' => 'pending', 'transaction_details' => ['net_received_amount' => 38.99]]),
        ]);
        $this->assertEqualsWithDelta(16.37, (float) $venda->fresh()->channelFee->payout_amount, 0.001);
        $this->assertFalse($venda->fresh()->channelFee->breakdown['liquidado']);

        // Liberado: vale o razão do Mercado Pago (só a linha do pagamento, 16,37).
        app(LiberacoesMercadoPago::class)->gravar([
            ['DATE' => '2026-11-23T10:31:13.000-03:00', 'SOURCE_ID' => '188743326132', 'DESCRIPTION' => 'payment', 'NET_CREDIT_AMOUNT' => '16.37',
                'NET_DEBIT_AMOUNT' => '0.00', 'GROSS_AMOUNT' => '26.35', 'MP_FEE_AMOUNT' => '-3.03', 'BALANCE_AMOUNT' => '1000.00'],
        ]);
        MercadoPagoPagamento::query()->update(['status_liberacao' => 'released']);
        app(ConciliacaoMercadoPago::class)->aplicar(Carbon::parse('2026-09-08'), Carbon::parse('2026-09-13'));

        $taxa = $venda->fresh()->channelFee;
        $this->assertEqualsWithDelta(16.37, (float) $taxa->payout_amount, 0.001);
        $this->assertTrue($taxa->breakdown['liquidado']);
        $this->assertArrayNotHasKey('mercado_livre', ContributionMargin::cobrancasSemPedido(Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01')));
    }

    public function test_venda_devolvida_entra_com_o_que_o_razao_cobrou_e_linha_repetida_nao_duplica(): void
    {
        // Pedido #3673: devolvido; o MP devolveu o pagamento, mas ficou com o
        // frete de ida (15,05) e de volta (30,10): −45,15 no razão.
        $venda = $this->pedido(['external_order_id' => '2000019246263016', 'subtotal' => 82.13, 'total' => 82.13]);
        $this->conciliar([$this->pagamento(186826744188, ['order' => ['type' => 'mercadolibre', 'id' => '2000019246263016'], 'status' => 'refunded',
            'transaction_amount' => 82.13, 'transaction_amount_refunded' => 82.13, 'money_release_status' => 'released',
            'transaction_details' => ['net_received_amount' => 62.56]])]);
        $this->assertNotNull($venda->fresh()->estornado_em);

        $linha = fn ($data, $desc, $cred, $deb, $saldo) => ['DATE' => $data, 'SOURCE_ID' => '186826744188', 'DESCRIPTION' => $desc,
            'NET_CREDIT_AMOUNT' => $cred, 'NET_DEBIT_AMOUNT' => $deb, 'GROSS_AMOUNT' => '0', 'MP_FEE_AMOUNT' => '0', 'BALANCE_AMOUNT' => $saldo];
        $linhas = [
            $linha('2026-09-13T17:48:31.000-03:00', 'payment', '62.56', '0.00', '100.00'),
            $linha('2026-09-24T09:41:03.000-03:00', 'mediation', '0.00', '82.13', '17.87'),
            $linha('2026-09-24T09:41:06.000-03:00', 'refund', '4.52', '0.00', '22.39'),
            $linha('2026-09-25T02:20:16.000-03:00', 'mediation', '0.00', '30.10', '-7.71'),
        ];
        $liberacoes = app(LiberacoesMercadoPago::class);
        $this->assertSame(4, $liberacoes->gravar($linhas));
        $this->assertSame(0, $liberacoes->gravar($linhas), 'o mesmo movimento em dois relatórios entra uma vez');

        $this->assertEqualsWithDelta(45.15, ContributionMargin::cobrancasSemPedido(Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01'))['mercado_livre'], 0.001);
    }

    public function test_ml_com_frete_do_comprador_dentro_do_pagamento_nao_soma_duas_vezes(): void
    {
        // Pedido #3843: o comprador pagou 13,99 de frete DENTRO do pagamento;
        // o ML mostra 116,30 − 9,31 − 17,65 = 89,34, igual ao líquido do MP.
        config(['services.mercadopago.access_token' => 'token-teste']);
        $venda = $this->pedido(['external_order_id' => '2000003843', 'subtotal' => 116.30, 'total' => 116.30]);
        OrderChannelFee::create(['order_id' => $venda->id, 'channel' => 'mercado_livre', 'gross_amount' => 116.30, 'fee_amount' => 26.96,
            'commission_fee' => 9.31, 'shipping_fee' => 17.65, 'payout_amount' => 89.34, 'source' => 'api', 'computed_at' => now()]);
        $cobranca = fn ($tipo, $nome, $valor) => ['accounts' => ['from' => 'collector', 'to' => 'ml'], 'amounts' => ['original' => $valor, 'refunded' => 0], 'name' => $nome, 'type' => $tipo];

        Http::fake(['api.mercadopago.com/*' => Http::sequence()
            ->push(['paging' => ['total' => 1], 'results' => [
                $this->pagamento(3843, ['order' => ['type' => 'mercadolibre', 'id' => '2000003843'], 'transaction_amount' => 116.30, 'shipping_amount' => 13.99,
                    'transaction_details' => ['net_received_amount' => 89.34],
                    'charges_details' => [
                        $cobranca('shipping', 'shp_cross_docking', 31.64),
                        $cobranca('fee', 'mp_processing_fee', 0.09),
                        $cobranca('fee', 'ml_sale_fee', 9.22),
                    ]]),
            ]])
            ->whenEmpty(Http::response(['paging' => ['total' => 0], 'results' => []])),
        ]);

        $this->artisan('mercadopago:conciliar', ['--desde' => '2026-09-08', '--ate' => '2026-09-12'])->assertSuccessful();

        $this->assertEqualsWithDelta(89.34, (float) $venda->fresh()->channelFee->payout_amount, 0.001);
    }

    public function test_nota_avulsa_nao_conta_como_venda(): void
    {
        $venda = $this->pedido(['external_order_id' => '2000009']);
        OrderChannelFee::create(['order_id' => $venda->id, 'channel' => 'mercado_livre', 'gross_amount' => 100, 'fee_amount' => 30, 'source' => 'report', 'computed_at' => now()]);

        $this->assertSame(1, Order::query()->vendaEfetiva()->count());
        $venda->forceFill(['origin' => Order::ORIGIN_MANUAL_INVOICE])->save();
        $this->assertSame(0, Order::query()->vendaEfetiva()->count(), 'nota avulsa é reemissão, não venda nova');
    }

    public function test_receita_do_site_desconta_cupom_pix_e_desconto_da_plataforma(): void
    {
        // Site: R$ 360 de produtos com R$ 40 de desconto da plataforma, R$ 16 de Pix e R$ 10 de cupom.
        $this->pedido(['origin' => Order::ORIGIN_STORE, 'subtotal' => 360, 'total' => 294, 'discount_amount' => 66, 'pix_discount_amount' => 16, 'desconto_plataforma_amount' => 40]);
        // Marketplace: o desconto não é da loja, a receita segue o subtotal.
        $this->pedido(['origin' => Order::ORIGIN_SHOPEE, 'subtotal' => 100, 'total' => 100, 'discount_amount' => 15]);

        $canais = app(ContributionMargin::class)->porCanal(Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01'));

        $this->assertEquals(294.0, $canais['loja']['receita']);
        $this->assertEquals(100.0, $canais['shopee']['receita']);
    }

    public function test_bonus_do_flex_guarda_o_envio_e_nao_entra_no_repasse_da_venda(): void
    {
        // Venda 2000019953175062 (04/12/2026): o bônus do Flex (R$ 1,09) chega
        // num pagamento à parte, sem order.id, com o envio em point_of_interaction.
        $venda = $this->pedido(['external_order_id' => '2000019953175062', 'subtotal' => 114.90, 'total' => 114.90]);
        $this->envio($venda, '48712194364', 'self_service');

        $this->conciliar([
            $this->pagamento(191892325207, ['order' => ['type' => 'mercadolibre', 'id' => '2000019953175062'], 'transaction_amount' => 114.90,
                'transaction_details' => ['net_received_amount' => 102.26]]),
            $this->pagamento(193012646408, ['operation_type' => 'money_transfer', 'description' => 'bonificaciones_flex',
                'payment_method_id' => 'account_money', 'transaction_amount' => 1.09, 'transaction_details' => ['net_received_amount' => 1.09],
                'external_reference' => 'cashback_3743692173',
                'point_of_interaction' => ['type' => 'CASHBACKS', 'transaction_data' => ['reference_type' => 'shipment', 'reference_id' => '48712194364', 'tags' => ['shipping_flex']]]]),
            $this->pagamento(193012646409, ['operation_type' => 'money_transfer', 'description' => 'bonificaciones_flex', 'transaction_amount' => 2.00,
                'transaction_details' => ['net_received_amount' => 2.00]]),
        ]);

        $bonus = MercadoPagoPagamento::query()->where('mp_payment_id', '193012646408')->firstOrFail();
        $this->assertSame('bonificacao', $bonus->canal);
        $this->assertSame('48712194364', $bonus->envio_id);
        $this->assertNull($bonus->order_id, 'o bônus não vira pagamento do pedido');
        $this->assertNull(MercadoPagoPagamento::query()->where('mp_payment_id', '193012646409')->value('envio_id'));

        // O repasse da venda é só o pagamento da venda; o bônus segue no lucro do canal.
        $this->assertEqualsWithDelta(102.26, (float) $venda->fresh()->channelFee->payout_amount, 0.001);
        $this->assertEqualsWithDelta(3.09, ContributionMargin::bonificacoes(Carbon::parse('2026-09-01'), Carbon::parse('2026-10-01')), 0.001);
    }

    public function test_mesmo_movimento_em_relatorios_com_saldo_diferente_grava_uma_vez(): void
    {
        // 11/12/2026: relatórios de hora em hora com janelas diferentes trazem
        // o mesmo movimento com BALANCE_AMOUNT diferente; com o saldo na chave
        // o pagamento 194306863974 entrou 6 vezes e a taxa do ML ficou negativa.
        $linha = fn ($saldo) => ['DATE' => '2026-12-11T11:46:53.000-03:00', 'SOURCE_ID' => '194306863974', 'DESCRIPTION' => 'payment',
            'NET_CREDIT_AMOUNT' => '517.18', 'NET_DEBIT_AMOUNT' => '0.00', 'GROSS_AMOUNT' => '772.49', 'MP_FEE_AMOUNT' => '-68.06', 'BALANCE_AMOUNT' => $saldo];
        $liberacoes = app(LiberacoesMercadoPago::class);

        $this->assertSame(1, $liberacoes->gravar([$linha('8746.76')]));
        $this->assertSame(0, $liberacoes->gravar([$linha('8760.69')]));
        $this->assertSame(0, $liberacoes->gravar([$linha('10075.96')]));
        $this->assertSame(['194306863974' => 517.18], LiberacoesMercadoPago::liquidoPorPagamento(['194306863974']));

        // Dois movimentos iguais no MESMO relatório são dois movimentos.
        $this->assertSame(1, $liberacoes->gravar([$linha('1.00'), $linha('2.00')]));
        $this->assertSame(0, $liberacoes->gravar([$linha('3.00'), $linha('4.00')]));
        $this->assertSame(['194306863974' => 1034.36], LiberacoesMercadoPago::liquidoPorPagamento(['194306863974']));
    }
}
