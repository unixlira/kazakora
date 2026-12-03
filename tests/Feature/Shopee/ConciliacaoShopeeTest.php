<?php

namespace Tests\Feature\Shopee;

use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\OrderChannelFee;
use App\Modules\Marketplace\Support\ContributionMargin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Repasse real da Shopee pela carteira (auditoria de 03/12/2026), com os
 * pedidos reais que divergiam da plataforma.
 */
class ConciliacaoShopeeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-03 10:00:00');
        MarketplaceAccount::create([
            'channel' => MarketplaceAccount::CHANNEL_SHOPEE, 'status' => MarketplaceAccount::STATUS_CONNECTED, 'seller_id' => '123456',
            'access_token' => 'fake', 'refresh_token' => 'fake', 'token_expires_at' => now()->addHours(4), 'connected_at' => now(),
        ]);
    }

    private function pedido(string $sn, float $subtotal, string $status = Order::STATUS_SHIPPED, ?float $taxa = null): Order
    {
        $pedido = Order::create([
            'status' => $status, 'origin' => Order::ORIGIN_SHOPEE, 'external_order_id' => $sn,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => $subtotal, 'total' => $subtotal,
        ]);
        $pedido->forceFill(['created_at' => '2026-11-20 10:00:00'])->save();
        if ($taxa !== null) {
            OrderChannelFee::create(['order_id' => $pedido->id, 'channel' => 'shopee', 'gross_amount' => $subtotal, 'fee_amount' => $taxa,
                'commission_fee' => 1, 'service_fee' => 1, 'payout_amount' => round($subtotal - $taxa, 2), 'source' => 'api', 'computed_at' => now()]);
        }

        return $pedido;
    }

    private function lancamento(int $id, string $sn, string $tipo, float $valor): array
    {
        return ['transaction_id' => $id, 'order_sn' => $sn, 'transaction_type' => $tipo, 'amount' => $valor,
            'create_time' => Carbon::parse('2026-11-30 10:00:00')->timestamp, 'description' => "Renda do pedido #{$sn}", 'reason' => ''];
    }

    public function test_carteira_e_o_repasse_e_escrow_relido_para_o_que_nao_liquidou(): void
    {
        // #4642: gravado 523,91 na importação; a Shopee pagou 500,69 (afiliado entrou depois).
        $liquidado = $this->pedido('261128ERRBUE58', 699.89, Order::STATUS_SHIPPED, 175.98);
        // #3333: escrow 35,42 creditado e ajuste de devolução de −82,79 depois.
        $ajustado = $this->pedido('2610217AK4TNQ3', 49.90, Order::STATUS_SHIPPED, 14.48);
        // A liquidar: escrow depois de ajustes (60,00) vale, não o escrow_amount (65,00).
        $aberto = $this->pedido('261202ABERTO01', 90.00, Order::STATUS_PAID, 20.0);

        Http::fake([
            '*/api/v2/payment/get_wallet_transaction_list*' => Http::sequence()
                ->push(['response' => ['more' => false, 'transaction_list' => [
                    $this->lancamento(1, '261128ERRBUE58', 'ESCROW_VERIFIED_ADD', 500.69),
                    $this->lancamento(2, '2610217AK4TNQ3', 'ESCROW_VERIFIED_ADD', 35.42),
                    $this->lancamento(3, '2610217AK4TNQ3', 'ADJUSTMENT_FOR_RR_AFTER_ESCROW_VERIFIED', -82.79),
                    $this->lancamento(4, '', 'SPM_DEDUCT', -100),
                ]]])
                ->whenEmpty(Http::response(['response' => ['more' => false, 'transaction_list' => []]])),
            '*/api/v2/payment/get_escrow_detail*' => Http::response(['response' => ['order_income' => [
                'commission_fee' => 12, 'service_fee' => 8, 'escrow_amount' => 65, 'escrow_amount_after_adjustment' => 60,
            ]]]),
        ]);

        $this->artisan('shopee:conciliar', ['--desde' => '2026-11-01'])->assertSuccessful();

        $taxa = $liquidado->fresh()->channelFee;
        $this->assertSame('report', $taxa->source);
        $this->assertEqualsWithDelta(500.69, (float) $taxa->payout_amount, 0.001);
        $this->assertEqualsWithDelta(199.20, (float) $taxa->fee_amount, 0.001);
        $this->assertTrue($taxa->breakdown['liquidado']);

        $this->assertEqualsWithDelta(-47.37, (float) $ajustado->fresh()->channelFee->payout_amount, 0.001);
        $this->assertEqualsWithDelta(97.27, (float) $ajustado->fresh()->channelFee->fee_amount, 0.001);

        $taxa = $aberto->fresh()->channelFee;
        $this->assertSame('api', $taxa->source);
        $this->assertEqualsWithDelta(60.0, (float) $taxa->payout_amount, 0.001);
        $this->assertFalse($taxa->breakdown['liquidado']);
    }

    public function test_dinheiro_de_pedido_fora_da_venda_entra_nas_cobrancas_com_o_custo_quando_a_shopee_pagou(): void
    {
        // #4391: cancelado no sistema (TO_RETURN), mas a Shopee creditou 523,91;
        // #3435: devolvido, a Shopee cobrou 29,48 de frete de devolução.
        $pago = $this->pedido('2611221F8GR9F4', 699.89, Order::STATUS_CANCELLED);
        $pago->items()->create(['product_name' => 'Kit', 'product_price' => 699.89, 'quantity' => 1, 'subtotal' => 699.89, 'manual_cost_price' => 300]);
        $this->pedido('261024FSD6XPPM', 62.30, Order::STATUS_CANCELLED);

        Http::fake([
            '*/api/v2/payment/get_wallet_transaction_list*' => Http::sequence()
                ->push(['response' => ['more' => false, 'transaction_list' => [
                    $this->lancamento(10, '2611221F8GR9F4', 'ESCROW_VERIFIED_ADD', 523.91),
                    $this->lancamento(11, '261024FSD6XPPM', 'ESCROW_VERIFIED_MINUS', -29.48),
                ]]])
                ->whenEmpty(Http::response(['response' => ['more' => false, 'transaction_list' => []]])),
            '*/api/v2/payment/get_escrow_detail*' => Http::response(['response' => ['order_income' => []]]),
        ]);

        $this->artisan('shopee:conciliar', ['--desde' => '2026-11-01', '--sem-escrow' => true])->assertSuccessful();

        // −523,91 + 29,48 + custo 300 = −194,43 (crédito líquido na linha de taxas).
        $cobrancas = ContributionMargin::cobrancasSemPedido(Carbon::parse('2026-11-01'), Carbon::parse('2026-12-01'));
        $this->assertEqualsWithDelta(-194.43, $cobrancas['shopee'], 0.001);
    }
}
