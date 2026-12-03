<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\ChannelAdSpend;
use App\Modules\Marketplace\Models\OrderChannelFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Pedido explícito 2026-08-09/10/14: lucro líquido de vendas = receita −
 * custo de produto − taxa de marketplace − gasto com anúncio − custo Flex.
 * A taxa de marketplace ficou de fora da conta entre 2026-08-10 e
 * 2026-08-14 (pedido explícito da época: "o lucro liquido é realmente só o
 * que sobra do desconto do material, do ads") — reconsiderado em
 * 2026-08-14 (achado real auditando o dashboard: 57 pedidos Shopee sem
 * taxa nenhuma registrada inflavam o número) e voltou a entrar, porque é
 * um custo real (~12-20% da receita).
 *
 * Valores de teste usam centavos fracionários de propósito (nunca um total
 * "redondo" tipo 100.0) — Inertia serializa um PHP float sem casas
 * decimais como inteiro no JSON (json_encode(100.0) === "100"), e a
 * comparação ->where() do teste é estrita (===): comparar contra o literal
 * 100.0 quebraria com "100 is identical to 100.0" mesmo com a conta certa.
 */
class FinancialDashboardNetProfitTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Cada teste daqui olha uma parte da conta; o imposto do Simples tem
        // teste próprio (test_net_profit_subtracts_product_cost_and_ad_spend_from_revenue
        // e ContributionMarginImpostoTest).
        config(['loja.simples.aliquota' => 0]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function makeOrder(array $attributes = []): Order
    {
        return Order::create(array_merge([
            'status' => Order::STATUS_PAID,
            // Mercado Livre: a tela abre no grupo Marketplaces (17/11/2026).
            'origin' => Order::ORIGIN_MERCADO_LIVRE,
            'shipping_name' => 'Cliente',
            'shipping_phone' => '11999999999',
            'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X',
            'shipping_number' => '1',
            'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo',
            'shipping_state' => 'SP',
            'subtotal' => 100,
            'total' => 100,
        ], $attributes));
    }

    public function test_financial_summary_keeps_frontend_nan_guard_contract_without_sales(): void
    {
        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('summary.productCostMonth', 0)
            ->where('summary.marketplaceFeesMonth', 0)
            ->where('summary.flexCostMonth', 0)
            ->where('summary.adSpendMonth', 0)
            ->where('summary.grossProfitMonth', 0)
            ->where('summary.platformCostsMonth', 0)
            ->where('summary.netProfitMarginMonth', 0));
    }

    public function test_net_profit_subtracts_product_cost_and_ad_spend_from_revenue(): void
    {
        config(['loja.simples.aliquota' => 4.5, 'loja.simples.desde' => '2026-01-01']);
        $product = Product::factory()->create(['price' => 60.375, 'cost_price' => 40.25]);

        $order = $this->makeOrder(['subtotal' => 120.75, 'total' => 120.75]);
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => 60.375,
            'quantity' => 2, // custo total = 2 * 40.25 = 80.50
            'subtotal' => 120.75,
        ]);

        OrderChannelFee::create([
            'order_id' => $order->id,
            'channel' => 'mercado_livre',
            'gross_amount' => 120.75,
            'fee_amount' => 15.30,
            'computed_at' => now(),
        ]);

        ChannelAdSpend::create(['date' => now()->toDateString(), 'channel' => 'shopee', 'spend' => 10.20]);
        ChannelAdSpend::create(['date' => now()->toDateString(), 'channel' => 'mercado_livre', 'spend' => 5.10]);

        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('netProfit.salesRevenueMonth', 120.75)
            ->where('netProfit.productCostMonth', 80.5)
            // Pedido explícito 2026-08-14: taxa de marketplace agora entra
            // na conta do lucro líquido.
            ->where('netProfit.marketplaceFeeMonth', 15.3)
            ->where('netProfit.adSpendMonth', 15.3)
            // 120.75 - 80.50 - 15.30 (taxa) - 15.30 (ads) = 9.65 de margem;
            // - 5.43 de Simples (4,5% de 120.75) = 4.22 de lucro líquido.
            ->where('netProfit.marginBeforeTaxMonth', 9.65)
            ->where('netProfit.taxMonth', 5.43)
            ->where('netProfit.netProfitMonth', 4.22)
            // Pedido explícito 2026-08-09: "lucro no mês sendo só o
            // líquido" — o card de resumo usa o mesmo valor calculado
            // aqui, não mais o saldo de fluxo de caixa manual.
            ->where('summary.profitMonth', 4.22)
            ->where('summary.taxMonth', 5.43)
            // Cards invertidos (pedido explícito 2026-08-09): bruto/líquido
            // desde o primeiro dia — só há esse 1 pedido no teste, então
            // "desde o início" bate com "no mês".
            ->where('summary.grossRevenueAllTime', 120.75)
            ->where('summary.netProfitAllTime', 4.22)
            ->where('summary.grossRevenueMonth', 120.75)
            // Contrato com o Dashboard.vue atual: esses campos também ficam
            // em summary porque os cards do topo não podem receber undefined
            // e renderizar R$ NaN/NaN% quando backend e asset saem
            // desalinhados.
            ->where('summary.productCostMonth', 80.5)
            ->where('summary.marketplaceFeesMonth', 15.3)
            ->where('summary.flexCostMonth', 0)
            ->where('summary.adSpendMonth', 15.3)
            ->where('summary.grossProfitMonth', 40.25)
            ->where('summary.platformCostsMonth', 15.3)
            ->where('summary.netProfitMarginMonth', 3.49)
            // Pedido explícito 2026-08-10: faturamento líquido = bruto -
            // ads (sem abater custo do material) — vai no card "Entradas
            // no Mês".
            ->where('summary.netRevenueMonth', 105.45) // 120.75 - 15.30
            // Mercado Livre sempre indisponível hoje (API pede escopo de
            // pagamentos que o app não tem); Shopee null porque não há
            // MarketplaceAccount conectada neste teste.
            ->where('walletBalances.mercado_livre', null)
            ->where('walletBalances.shopee', null));
    }

    /**
     * BUG REAL 2026-08-14: marketplaceFeeMonth filtrava por computed_at
     * (quando a taxa foi gravada no nosso banco) em vez da data do
     * PEDIDO — um backfill retroativo (ver BackfillShopeeOrderFeesCommand)
     * grava computed_at=agora pra pedido de semanas atrás, e com o filtro
     * antigo essa taxa "pulava" pro mês do backfill em vez de ficar no mês
     * real da venda. Aqui simula exatamente isso: pedido de MÊS PASSADO
     * com taxa gravada (computed_at) HOJE.
     */
    public function test_marketplace_fee_is_attributed_to_the_orders_month_not_when_it_was_backfilled(): void
    {
        // Valores fracionários de propósito (ver docblock da classe) —
        // 100.75 - 18.30 = 82.45, nunca um total redondo tipo 100.0/82.0.
        $lastMonthOrder = $this->makeOrder(['subtotal' => 100.75, 'total' => 100.75]);
        $lastMonthOrder->forceFill(['created_at' => now()->subMonthNoOverflow()])->save();

        OrderChannelFee::create([
            'order_id' => $lastMonthOrder->id,
            'channel' => 'shopee',
            'gross_amount' => 100.75,
            // Backfill rodando HOJE pra um pedido do mês passado.
            'fee_amount' => 18.30,
            'computed_at' => now(),
        ]);

        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('netProfit.marketplaceFeeMonth', 0)
            ->where('netProfit.netProfitMonth', 0)
            // Mas continua contando "desde o início" (sem filtro de data):
            // 100.75 de receita - 18.30 de taxa, sem custo de
            // produto/ads/flex nesse pedido.
            ->where('summary.netProfitAllTime', 82.45));
    }

    /**
     * Pedido explícito 2026-08-15 (achado investigando reclamação real do
     * usuário — pedido #305 Shopee: R$44,99 no Seller Center vs R$58,24 no
     * dashboard): frete é informativo (visível, atrelado ao pedido) mas
     * nunca entra em salesRevenueMonth/netProfitMonth — quem cobra/paga o
     * frete é o canal (Shopee Xpress etc.), nunca o vendedor.
     */
    public function test_shipping_cost_is_informational_and_never_affects_revenue_or_profit(): void
    {
        $this->makeOrder(['subtotal' => 44.99, 'shipping_cost' => 13.25, 'total' => 58.24]);

        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('netProfit.shippingCostMonth', 13.25)
            ->where('netProfit.salesRevenueMonth', 44.99)
            ->where('netProfit.netProfitMonth', 44.99)
            ->where('summary.grossRevenueMonth', 44.99));
    }

    public function test_stock_value_sums_cost_price_times_stock_across_all_products(): void
    {
        Product::factory()->create(['cost_price' => 10.50, 'stock' => 4]); // 42.00
        Product::factory()->create(['cost_price' => 5.25, 'stock' => 2]); // 10.50
        Product::factory()->create(['cost_price' => null, 'stock' => 100]); // conta como 0, não quebra

        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('summary.stockValue', 52.5));
    }

    public function test_net_profit_flags_when_no_active_product_has_a_cost_price_yet(): void
    {
        Product::factory()->create(['is_active' => true, 'cost_price' => null]);
        Product::factory()->create(['is_active' => true, 'cost_price' => null]);

        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page
            ->where('netProfit.productsWithCost', 0)
            ->where('netProfit.productsActive', 2)
            ->where('netProfit.productCostMonth', 0));
    }

    public function test_order_items_without_a_linked_product_do_not_break_the_cost_calculation(): void
    {
        // Item de emissão manual de nota (serviço avulso, sem product_id) —
        // não pode quebrar a query de custo nem contar como custo zero
        // indevido pra um produto real.
        $order = $this->makeOrder(['subtotal' => 50, 'total' => 50]);
        $order->items()->create([
            'product_id' => null,
            'product_name' => 'Serviço avulso',
            'product_price' => 50,
            'quantity' => 1,
            'subtotal' => 50,
        ]);

        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertOk();
        $response->assertInertia(fn ($page) => $page->where('netProfit.productCostMonth', 0));
    }

    /**
     * Pedido explícito 2026-09-25: a margem de contribuição da Amazon com
     * dado real — taxa que veio do Bling, frete dos Correios da nossa
     * pré-postagem, e o frete que o comprador pagou entrando nas vendas
     * (envio é da loja). Antes o card da Amazon era forçado a zero.
     */
    public function test_amazon_contribution_margin_uses_bling_fee_and_correios_postage(): void
    {
        $product = Product::factory()->create(['cost_price' => 30.25]);
        $order = $this->makeOrder(['origin' => Order::ORIGIN_AMAZON, 'subtotal' => 100.5, 'shipping_cost' => 20.25, 'total' => 120.75]);
        $order->items()->create(['product_id' => $product->id, 'product_name' => $product->name, 'product_price' => 50.25, 'quantity' => 2, 'subtotal' => 100.5]);
        OrderChannelFee::create(['order_id' => $order->id, 'channel' => 'amazon', 'gross_amount' => 100.5, 'fee_amount' => 15.25, 'source' => OrderChannelFee::SOURCE_API, 'computed_at' => now()]);
        \App\Modules\Marketplace\Models\CorreiosPrePostagem::create([
            'order_id' => $order->id, 'origin' => 'amazon', 'customer_name' => 'Maria', 'zip' => '13010000', 'street' => 'Rua',
            'number' => '1', 'neighborhood' => 'Centro', 'city' => 'Campinas', 'state' => 'SP', 'service_code' => '03298',
            'service_label' => 'PAC (contrato)', 'postage_price' => 22.75, 'weight_grams' => 400, 'dimension_format' => '2',
            'content_items' => [], 'status' => \App\Modules\Marketplace\Models\CorreiosPrePostagem::STATUS_GERADA,
        ]);

        // receita 100,50 + 20,25 = 120,75 · custo 60,50 · taxa 15,25 · Correios 22,75
        // lucro líquido = 120,75 − 60,50 − 15,25 − 22,75 = 22,25 (pedido
        // explícito 2026-09-29: "precisa descontar frete, se for lucro líquido").
        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertInertia(fn ($page) => $page
            ->where('netProfit.correiosCostMonth', 22.75)
            ->where('netProfit.netProfitMonth', 22.25)
            ->where('marketplaceMetrics.month', fn ($canais) => collect($canais)->firstWhere('channel', 'amazon')['netProfit'] === 22.25
                && collect($canais)->firstWhere('channel', 'amazon')['isEmpty'] === false));

        // Painel inicial e KoraSync fazem a MESMA conta.
        $this->assertSame(22.25, app(\App\Modules\Marketplace\Support\ContributionMargin::class)->periodo(now()->startOfDay(), now()->startOfDay()->addDay())['margem']);
    }

    /**
     * Custo digitado à mão em item sem produto é o TOTAL da linha — a
     * soma não pode multiplicar pela quantidade de novo.
     */
    public function test_manual_line_cost_is_not_multiplied_by_quantity(): void
    {
        $order = $this->makeOrder(['subtotal' => 100.5, 'total' => 100.5]);
        $order->items()->create(['product_id' => null, 'product_name' => 'Avulso', 'product_price' => 33.5, 'quantity' => 3, 'subtotal' => 100.5, 'manual_cost_price' => 45.25]);

        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertInertia(fn ($page) => $page->where('summary.productCostMonth', 45.25));
    }

    /**
     * Pedido do usuário 2026-10-06: o card do canal mostra a quebra da taxa
     * real e avisa quando há pedido sem taxa do canal (margem estimada).
     */
    public function test_marketplace_card_shows_fee_breakdown_and_flags_orders_without_real_fee(): void
    {
        $comTaxa = $this->makeOrder(['origin' => Order::ORIGIN_SHOPEE, 'external_order_id' => 'SN1']);
        OrderChannelFee::create([
            'order_id' => $comTaxa->id, 'channel' => 'shopee', 'gross_amount' => 100, 'fee_amount' => 30,
            'commission_fee' => 12, 'service_fee' => 10, 'shipping_fee' => 8, 'seller_discount' => 0, 'platform_discount' => 4.49,
            'payout_amount' => 70, 'source' => OrderChannelFee::SOURCE_API, 'computed_at' => now(),
        ]);
        $this->makeOrder(['origin' => Order::ORIGIN_SHOPEE, 'external_order_id' => 'SN2']);

        $response = $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=todos');

        $response->assertInertia(fn ($page) => $page->where('marketplaceMetrics.month', function ($canais) {
            $shopee = collect($canais)->firstWhere('channel', 'shopee');

            return $shopee['feeBreakdown']['comissao'] == 22
                && $shopee['feeBreakdown']['freteLoja'] == 8
                && $shopee['feeBreakdown']['descontoPlataforma'] == 4.49
                && $shopee['ordersWithoutRealFee'] === 1;
        }));
    }

    public function test_marketplaces_e_ecommerces_nunca_somam(): void
    {
        // Marketplaces x E-commerces (Lira, 17/11/2026): venda do site só no
        // grupo E-commerces, venda do ML só no grupo Marketplaces.
        $this->makeOrder(['subtotal' => 100, 'total' => 100]);
        $this->makeOrder(['origin' => Order::ORIGIN_STORE, 'subtotal' => 40, 'total' => 40]);
        ChannelAdSpend::create(['date' => now()->toDateString(), 'channel' => 'mercado_livre', 'spend' => 7]);
        ChannelAdSpend::create(['date' => now()->toDateString(), 'channel' => 'meta_ads', 'spend' => 3]);

        $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=marketplaces')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('grupo', 'marketplaces')
                ->where('summary.grossRevenueMonth', 100)
                ->where('summary.grossRevenueAllTime', 100)
                ->where('summary.adSpendMonth', 7)
                ->where('marketplaceMetrics.month', fn ($c) => ! collect($c)->contains('channel', 'loja'))
                ->where('adSpendByChannel', fn ($a) => collect($a)->pluck('channel')->all() === ['mercado_livre']));

        $this->actingAs($this->admin())->get('/admin/dashboard-financeiro?grupo=ecommerces')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('grupo', 'ecommerces')
                ->where('summary.grossRevenueMonth', 40)
                ->where('summary.adSpendMonth', 3)
                ->where('summary.flexCostMonth', 0)
                ->where('marketplaceMetrics.month', fn ($c) => collect($c)->pluck('channel')->contains('loja')
                    && ! collect($c)->contains('channel', 'mercado_livre'))
                ->where('adSpendSeries', [])
                ->where('walletBalances', []));
    }
}
