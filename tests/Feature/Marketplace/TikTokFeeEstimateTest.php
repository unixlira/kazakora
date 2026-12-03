<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\OrderChannelFee;
use App\Modules\Marketplace\Support\TikTokFeeEstimator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pedido do usuário 2026-10-06: taxa estimada do TikTok (o Bling não traz
 * a comissão) calibrada no extrato real, trocada pelo real quando ele
 * chega, sem nunca tocar taxa real.
 */
class TikTokFeeEstimateTest extends TestCase
{
    use RefreshDatabase;

    private function pedido(array $itens, string $externo = 'TT1'): Order
    {
        $subtotal = array_sum(array_map(fn ($i) => $i[0] * $i[1], $itens));
        $order = Order::create([
            'status' => Order::STATUS_PAID, 'origin' => Order::ORIGIN_TIKTOK_SHOP, 'external_order_id' => $externo,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => $subtotal, 'total' => $subtotal,
        ]);

        foreach ($itens as [$quantidade, $preco]) {
            $order->items()->create(['product_name' => 'Item', 'product_price' => $preco, 'quantity' => $quantidade, 'subtotal' => $quantidade * $preco]);
        }

        return $order;
    }

    /** 25 pedidos de R$ 100 no extrato: afiliado 5%, comissão 0, frete R$ 8. */
    private function extrato(int $pedidos = 25): void
    {
        for ($i = 0; $i < $pedidos; $i++) {
            DB::table('marketplace_settlement_details')->insert([
                'channel' => 'tiktok_shop', 'transaction_type' => 'Pedido', 'external_order_id' => "EXT{$i}",
                'quantity' => 1, 'product_net_sales' => 100, 'payout_amount' => 87, 'affiliate_commissions' => -5, 'platform_commission_fee' => 0,
                'net_shipping_cost' => -8, 'order_created_at' => now()->subDays(10)->toDateString(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function test_service_fee_follows_the_real_rule_and_averages_come_from_the_statement(): void
    {
        $this->extrato();
        // 2 x R$ 30 (fixo 4 cada) + 1 x R$ 60 (fixo 6): 4*2 + 6 + 6% de 120 = 21,20
        $estimativa = app(TikTokFeeEstimator::class)->estimate($this->pedido([[2, 30], [1, 60]]));

        $this->assertSame(21.2, $estimativa['service_fee']);
        $this->assertSame(8.0, $estimativa['shipping_fee']);
        $this->assertSame(6.0, $estimativa['breakdown']['afiliado_esperado']);
        $this->assertSame(35.2, $estimativa['fee_amount']);
        $this->assertSame(84.8, $estimativa['payout_amount']);
    }

    public function test_estimativa_usa_a_venda_liquida_e_nao_o_preco_cheio(): void
    {
        // #4875 (auditoria de 03/12/2026): preço cheio 1.660,90, cliente pagou
        // 391,58 (desconto da loja). A taxa era estimada sobre os 1.660,90.
        $this->extrato();
        $pedido = $this->pedido([[1, 1660.90]], 'TT4875');
        $pedido->forceFill(['total' => 391.58])->save();

        $estimativa = app(TikTokFeeEstimator::class)->estimate($pedido->fresh());

        // fixo 6 + 6% de 391,58 = 29,49; afiliado 5% = 19,58; frete 8.
        $this->assertSame(29.49, $estimativa['service_fee']);
        $this->assertSame(19.58, $estimativa['breakdown']['afiliado_esperado']);
        $this->assertSame(57.07, $estimativa['fee_amount']);
        $this->assertSame(334.51, $estimativa['payout_amount']);
        $this->assertSame(391.58, $estimativa['breakdown']['venda_base']);
    }

    public function test_without_enough_statement_it_uses_the_calibrated_defaults(): void
    {
        $this->extrato(3);
        $medias = app(TikTokFeeEstimator::class)->medias();

        $this->assertSame(7.17, $medias['frete_por_pedido']);
        $this->assertSame(0, $medias['pedidos']);
    }

    public function test_command_estimates_never_touches_real_fees_and_drops_estimate_once_settled(): void
    {
        $this->extrato();
        $semTaxa = $this->pedido([[1, 50]], 'NOVO');
        $comTaxaReal = $this->pedido([[1, 50]], 'REAL');
        OrderChannelFee::create(['order_id' => $comTaxaReal->id, 'channel' => 'tiktok_shop', 'gross_amount' => 50, 'fee_amount' => 9.99, 'source' => OrderChannelFee::SOURCE_REPORT, 'computed_at' => now()]);
        $liquidado = $this->pedido([[1, 50]], 'EXT0');
        OrderChannelFee::create(['order_id' => $liquidado->id, 'channel' => 'tiktok_shop', 'gross_amount' => 50, 'fee_amount' => 20, 'source' => OrderChannelFee::SOURCE_ESTIMATE, 'computed_at' => now()]);

        $this->artisan('orders:estimar-taxas-tiktok')->assertSuccessful();

        $this->assertSame(OrderChannelFee::SOURCE_ESTIMATE, $semTaxa->channelFee()->first()->source);
        $this->assertSame('9.99', $comTaxaReal->channelFee()->first()->fee_amount);
        $real = $liquidado->channelFee()->first();
        $this->assertSame(OrderChannelFee::SOURCE_REPORT, $real->source, 'No extrato, vale o extrato.');
        $this->assertSame('87.00', $real->payout_amount);
        $this->assertSame('13.00', $real->fee_amount);
        $this->assertSame(['fonte' => 'demonstrativo_tiktok'], $real->breakdown, 'Nada da quebra estimada fica para trás.');
    }

    /**
     * Auditoria de 03/12/2026: pedido que chega do Bling depois de o extrato
     * já ter sido importado ficava SEM taxa (o importador só grava pedido que
     * existe; o comando só apagava estimativa), e a conta usava a venda
     * inteira como repasse. Caso real do extrato de nov/2026: vendas
     * líquidas R$ 99,90, liquidado R$ 71,42 (comissão, SFP, afiliado e frete).
     */
    public function test_order_that_arrives_after_the_statement_gets_the_real_fee(): void
    {
        $this->extrato();
        DB::table('marketplace_settlement_details')->insert([
            ['channel' => 'tiktok_shop', 'statement_id' => 'S1', 'transaction_type' => 'Pedido', 'external_order_id' => '587200000000000001', 'external_sku_id' => 'A',
                'quantity' => 1, 'product_net_sales' => 59.90, 'payout_amount' => 44.10, 'platform_commission_fee' => -3.59, 'service_fees' => -7.59,
                'affiliate_commissions' => -2.99, 'net_shipping_cost' => -1.63, 'created_at' => now(), 'updated_at' => now()],
            ['channel' => 'tiktok_shop', 'statement_id' => 'S1', 'transaction_type' => 'Pedido', 'external_order_id' => '587200000000000001', 'external_sku_id' => 'B',
                'quantity' => 1, 'product_net_sales' => 40.00, 'payout_amount' => 27.32, 'platform_commission_fee' => -2.40, 'service_fees' => -6.40,
                'affiliate_commissions' => -2.00, 'net_shipping_cost' => -1.88, 'created_at' => now(), 'updated_at' => now()],
        ]);
        $tardio = $this->pedido([[1, 69.90], [1, 49.90]], '587200000000000001');

        $this->artisan('orders:estimar-taxas-tiktok')->assertSuccessful();

        $taxa = $tardio->channelFee()->first();
        $this->assertNotNull($taxa, 'Pedido liquidado nunca fica sem taxa.');
        $this->assertSame(OrderChannelFee::SOURCE_REPORT, $taxa->source);
        $this->assertSame('99.90', $taxa->gross_amount);
        $this->assertSame('71.42', $taxa->payout_amount);
        $this->assertSame('28.48', $taxa->fee_amount);
        $this->assertSame('3.51', $taxa->shipping_fee);
    }

    public function test_taxas_reais_dry_run_counts_without_writing(): void
    {
        $this->extrato();
        $pedido = $this->pedido([[1, 100]], 'EXT1');

        $this->artisan('tiktok:taxas-reais --seco')->expectsOutputToContain('1 pedido(s) com taxa diferente do extrato')->assertSuccessful();
        $this->assertNull($pedido->channelFee()->first());

        $this->artisan('tiktok:taxas-reais')->assertSuccessful();
        $this->assertSame('87.00', $pedido->channelFee()->first()->payout_amount);
        $this->artisan('tiktok:taxas-reais --seco')->expectsOutputToContain('0 pedido(s) com taxa diferente do extrato')->assertSuccessful();
    }
}
