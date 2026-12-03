<?php

namespace Tests\Feature\Financeiro;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Marketplace\Models\ChannelAdSpend;
use App\Modules\Marketplace\Models\OrderChannelFee;
use App\Modules\Marketplace\Support\ContributionMargin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Revisão do painel de Faturamento (pedido do Lira em 02/12/2026, depois da
 * conversa com a Paolla da Zaio). O preço já embute custo com insumos,
 * imposto, comissão, ADS/afiliados, taxas e frete; o painel tem de usar o
 * que de fato aconteceu, cada custo uma vez só:
 *  - sem o R$ 2,00 de insumos por pedido (o custo cadastrado já tem);
 *  - taxa/frete/afiliado que o canal tirou do repasse saem uma vez
 *    (receita − taxa = repasse), nada é descontado de novo;
 *  - ADS é o gasto real (consumo do canal + GMV Max do extrato), nunca os
 *    10% previstos na precificação;
 *  - imposto uma vez, sobre a nota (sem nota, a receita).
 */
class FaturamentoSemDuplicidadeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // A config do R$ por pedido ligada como em produção: o lucro ignora.
        config(['loja.simples.aliquota' => 4.5, 'loja.simples.desde' => '2026-09-01', 'loja.insumos_por_pedido' => 2.0]);
        Carbon::setTestNow(Carbon::parse('2026-11-20 15:00:00', 'America/Sao_Paulo'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pedido(string $origem, float $subtotal, float $custo, array $extra = []): Order
    {
        $produto = Product::factory()->create(['price' => $subtotal, 'cost_price' => $custo, 'stock' => 10]);
        $pedido = Order::create([
            'status' => Order::STATUS_SHIPPED, 'origin' => $origem,
            'shipping_name' => 'Maria', 'shipping_phone' => '11999990000', 'shipping_zip' => '03187040',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Mooca',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => $subtotal, 'discount_amount' => 0, 'shipping_cost' => 0, 'total' => $subtotal,
            ...$extra,
        ]);
        $pedido->items()->create(['product_id' => $produto->id, 'product_name' => 'Item', 'product_price' => $subtotal, 'quantity' => 1, 'subtotal' => $subtotal, 'item_type' => OrderItem::TYPE_PRODUCT]);

        return $pedido;
    }

    private function taxa(Order $pedido, float $repasse, string $fonte, array $extra = []): void
    {
        OrderChannelFee::create([
            'order_id' => $pedido->id, 'channel' => $pedido->origin, 'gross_amount' => $pedido->subtotal,
            'fee_amount' => round((float) $pedido->subtotal - $repasse, 2), 'payout_amount' => $repasse,
            'source' => $fonte, 'computed_at' => now(), ...$extra,
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function mes(): array
    {
        return [Carbon::parse('2026-11-01'), Carbon::parse('2026-12-01')];
    }

    public function test_marketplace_desconta_cada_custo_uma_vez_e_sem_os_r_2_por_pedido(): void
    {
        // Shopee: venda R$ 100 com promoção já aplicada, repasse (escrow) R$ 70.
        // Comissão, serviço, cupom do vendedor e frete estão dentro dos R$ 30.
        $shopee = $this->pedido('shopee', 100, 40, ['external_order_id' => 'SH-1', 'shipping_cost' => 15, 'total' => 115]);
        $this->taxa($shopee, 70, OrderChannelFee::SOURCE_API, ['commission_fee' => 14, 'service_fee' => 6, 'shipping_fee' => 10]);
        // Mercado Livre: R$ 200, caiu R$ 150 no Mercado Pago (comissão + frete do vendedor).
        $ml = $this->pedido('mercado_livre', 200, 90, ['external_order_id' => 'ML-1']);
        $this->taxa($ml, 150, OrderChannelFee::SOURCE_REPORT, ['commission_fee' => 30, 'shipping_fee' => 20]);
        // Cancelado: fora de tudo.
        $cancelado = $this->pedido('shopee', 500, 200, ['external_order_id' => 'SH-2', 'status' => Order::STATUS_CANCELLED]);
        $this->taxa($cancelado, 400, OrderChannelFee::SOURCE_API);

        [$de, $ate] = $this->mes();
        $cm = app(ContributionMargin::class);
        $conta = $cm->periodo($de, $ate);
        $canal = $cm->porCanal($de, $ate);

        $this->assertEqualsWithDelta(300.0, $conta['receita'], 0.001, 'frete do comprador fica fora; cancelado fora');
        $this->assertEqualsWithDelta(80.0, $conta['taxas'], 0.001, 'taxa = venda − repasse, uma vez');
        $this->assertEqualsWithDelta(0.0, $conta['frete'], 0.001, 'frete do marketplace já está no repasse');
        $this->assertEqualsWithDelta(0.0, $conta['insumos'], 0.001, 'sem R$ 2 por pedido');
        $this->assertEqualsWithDelta(0.0, $conta['ads'], 0.001, 'sem gasto real, sem ADS (nada de 10% previsto)');
        // O que sobra é exatamente repasse − custo do produto.
        $this->assertEqualsWithDelta((70 + 150) - (40 + 90), $conta['margem'], 0.001);
        $this->assertEqualsWithDelta(13.5, $conta['imposto'], 0.001, '4,5% de R$ 300, uma vez');
        $this->assertEqualsWithDelta(90.0 - 13.5, $conta['lucro'], 0.001);

        $this->assertEqualsWithDelta(70.0 - 40.0 - 4.5, $canal['shopee']['lucro'], 0.001);
        $this->assertEqualsWithDelta(150.0 - 90.0 - 9.0, $canal['mercado_livre']['lucro'], 0.001);
        $this->assertEqualsWithDelta($conta['lucro'], array_sum(array_column($canal, 'lucro')), 0.001);
    }

    public function test_tiktok_usa_o_demonstrativo_e_o_afiliado_nao_sai_de_novo(): void
    {
        // Preço cheio R$ 300 com R$ 150 de desconto do vendedor: vendas líquidas R$ 150.
        // O repasse (R$ 100) já tirou comissão, afiliado e frete.
        $tiktok = $this->pedido('tiktok_shop', 300, 60, ['external_order_id' => 'TT-1', 'total' => 150]);
        DB::table('marketplace_settlement_details')->insert([
            'channel' => 'tiktok_shop', 'statement_id' => 'st-1', 'status' => 'Pagos', 'transaction_type' => 'Pedido',
            'external_order_id' => 'TT-1', 'order_created_at' => '2026-11-20', 'settlement_date' => '2026-11-28',
            'product_net_sales' => 150, 'affiliate_commissions' => -15, 'platform_fees_taxes' => -25, 'net_shipping_cost' => -10,
            'payout_amount' => 100, 'source_file' => 'a.xlsx', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->taxa($tiktok, 100, OrderChannelFee::SOURCE_REPORT);
        $tiktok->channelFee()->update(['gross_amount' => 150, 'fee_amount' => 50]);
        // GMV Max cobrado no extrato: é o ADS real do TikTok.
        DB::table('marketplace_settlement_details')->insert([
            'channel' => 'tiktok_shop', 'statement_id' => 'st-2', 'status' => 'Pagos', 'transaction_type' => 'Pagamento de GMV para anúncios do TikTok',
            'external_order_id' => '7639742860367250197', 'settlement_date' => '2026-11-21', 'payout_amount' => -12, 'adjustment_amount' => -12,
            'source_file' => 'a.xlsx', 'created_at' => now(), 'updated_at' => now(),
        ]);

        [$de, $ate] = $this->mes();
        $canal = app(ContributionMargin::class)->porCanal($de, $ate)['tiktok_shop'];

        $this->assertEqualsWithDelta(150.0, $canal['receita'], 0.001, 'receita = vendas líquidas do demonstrativo');
        $this->assertEqualsWithDelta(50.0, $canal['taxas'], 0.001, 'afiliado, comissão e frete dentro da taxa, uma vez');
        $this->assertEqualsWithDelta(12.0, $canal['ads'], 0.001, 'só o GMV Max cobrado');
        $this->assertEqualsWithDelta(0.0, $canal['insumos'], 0.001);
        $this->assertEqualsWithDelta(100.0 - 60.0 - 12.0, $canal['margem'], 0.001);
    }

    public function test_ads_e_o_gasto_real_nao_uma_porcentagem_da_receita(): void
    {
        $this->pedido('loja', 1000, 400);
        $this->pedido('shopee', 1000, 400, ['external_order_id' => 'SH-9']);
        ChannelAdSpend::create(['date' => '2026-11-10', 'channel' => 'shopee', 'spend' => 37.5]);
        ChannelAdSpend::create(['date' => '2026-11-11', 'channel' => 'meta_ads', 'spend' => 20]);

        [$de, $ate] = $this->mes();
        $cm = app(ContributionMargin::class);
        $conta = $cm->periodo($de, $ate);
        $canal = $cm->porCanal($de, $ate);

        $this->assertEqualsWithDelta(57.5, $conta['ads'], 0.001);
        $this->assertEqualsWithDelta(37.5, $canal['shopee']['ads'], 0.001);
        $this->assertEqualsWithDelta(20.0, $canal['loja']['ads'], 0.001, 'Meta Ads é do site');
    }

    public function test_painel_de_faturamento_mostra_o_lucro_sem_os_r_2(): void
    {
        $pedido = $this->pedido('shopee', 100, 40, ['external_order_id' => 'SH-5']);
        $this->taxa($pedido, 70, OrderChannelFee::SOURCE_API);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get('/admin/dashboard-financeiro?grupo=todos')->assertOk()->assertInertia(fn ($page) => $page
            ->where('netProfit.netProfitMonth', 25.5) // 70 − 40 − 4,50 de imposto
            ->where('summary.platformCostsMonth', 30)); // JSON manda 30.0 como 30
    }
}
