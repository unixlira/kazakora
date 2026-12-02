<?php

namespace Tests\Feature\Financeiro;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Financeiro\Models\MercadoPagoPagamento;
use App\Modules\Marketplace\Models\ChannelAdSpend;
use App\Modules\Marketplace\Models\MelhorEnvioEnvio;
use App\Modules\Marketplace\Models\OrderChannelFee;
use App\Modules\Marketplace\Support\ContributionMargin;
use App\Modules\Marketplace\Support\LucroPorPedido;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Auditoria dos painéis Marketplaces x E-commerces (02/12/2026), conferida
 * contra o banco de produção. Cada teste é uma correção:
 *  1. cartão do site: o pagamento é achado pela referência "order-N-" e
 *     ganha a taxa real do Mercado Pago (antes ficava em "outro", sem taxa);
 *  2. pedido do site ainda sem taxa conciliada entra com a taxa estimada
 *     do meio de pagamento em todas as telas (antes: zero no painel e
 *     estimada no card de pedidos);
 *  3. frete cobrado do cliente do site abate a etiqueta (antes só o TURBO);
 *  4. Resultado e margem: cartões de "Gasto com Anúncio" somam o total
 *     (com o GMV Max do extrato) e o gráfico de 14 dias tem os valores
 *     (antes vinha sempre zero).
 */
class PainelGruposCorretoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['loja.simples.aliquota' => 4.5, 'loja.simples.desde' => '2026-09-01',
            'ofertas.taxa_pix' => 0.99, 'ofertas.taxa_cartao' => 4.98, 'ofertas.taxa_boleto' => 3.49]);
        Carbon::setTestNow(Carbon::parse('2026-12-02 15:00:00', 'America/Sao_Paulo'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pedido(array $dados = [], float $custo = 40): Order
    {
        $produto = Product::factory()->create(['price' => 100, 'cost_price' => $custo, 'stock' => 10]);
        $pedido = Order::create(array_merge([
            'status' => Order::STATUS_PAID, 'origin' => Order::ORIGIN_STORE,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999990000', 'shipping_zip' => '03187040',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Mooca',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 100, 'discount_amount' => 0, 'shipping_cost' => 0, 'total' => 100,
        ], $dados));
        $pedido->items()->create(['product_id' => $produto->id, 'product_name' => 'Item', 'product_price' => $pedido->subtotal,
            'quantity' => 1, 'subtotal' => $pedido->subtotal, 'item_type' => OrderItem::TYPE_PRODUCT]);

        return $pedido;
    }

    private function pagamento(Order $pedido, string $meio, string $status = Payment::STATUS_CAPTURED): void
    {
        Payment::create(['order_id' => $pedido->id, 'provider' => Payment::PROVIDER_MERCADOPAGO, 'method_type' => $meio,
            'amount' => $pedido->total, 'status' => $status]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function hoje(): array
    {
        return [Carbon::today(), Carbon::tomorrow()];
    }

    public function test_cartao_do_site_e_achado_pela_referencia_e_ganha_a_taxa_real(): void
    {
        config(['services.mercadopago.access_token' => 'token-teste']);
        // Cartão: o checkout guarda o número da ORDEM do MP (PAY01...), não o do pagamento.
        $cartao = $this->pedido(['total' => 295.33, 'subtotal' => 310.87, 'discount_amount' => 15.54]);
        $cartao->forceFill(['created_at' => '2026-11-15 17:01:08'])->save();
        Payment::create(['order_id' => $cartao->id, 'provider' => 'mercadopago', 'mercadopago_payment_id' => 'PAY01M7GCS7GPK7XV3SZV2FKFK5GS',
            'method_type' => 'card', 'amount' => 295.33, 'status' => Payment::STATUS_CAPTURED]);
        // Referência de um pedido que não é do site: continua "outro".
        $shopee = $this->pedido(['origin' => Order::ORIGIN_SHOPEE, 'external_order_id' => 'S1']);

        $mp = fn (int $id, string $ref, float $valor, float $liquido) => [
            'id' => $id, 'date_created' => '2026-11-15T16:01:09.000-04:00', 'date_approved' => '2026-11-15T16:01:09.000-04:00',
            'money_release_date' => '2026-11-29T16:01:09.000-04:00', 'status' => 'approved', 'status_detail' => 'accredited',
            'operation_type' => 'regular_payment', 'order' => [], 'external_reference' => $ref, 'description' => null,
            'payment_method_id' => 'master', 'transaction_amount' => $valor, 'transaction_amount_refunded' => 0,
            'transaction_details' => ['net_received_amount' => $liquido],
        ];
        Http::fake(['api.mercadopago.com/*' => Http::sequence()
            ->push(['paging' => ['total' => 2], 'results' => [
                $mp(189833415114, "order-{$cartao->id}-payment-1", 295.33, 280.63),
                $mp(189833415115, "order-{$shopee->id}-payment-1", 50, 45),
            ]])
            ->whenEmpty(Http::response(['paging' => ['total' => 0], 'results' => []])),
        ]);

        $this->artisan('mercadopago:conciliar', ['--desde' => '2026-11-14', '--ate' => '2026-11-16'])->assertSuccessful();

        $doSite = MercadoPagoPagamento::query()->where('mp_payment_id', '189833415114')->first();
        $this->assertSame('loja', $doSite->canal);
        $this->assertSame($cartao->id, (int) $doSite->order_id);
        $this->assertSame('outro', MercadoPagoPagamento::query()->where('mp_payment_id', '189833415115')->value('canal'));

        // Taxa real do cartão = cobrado − líquido (R$ 14,70), não a estimativa.
        $taxa = $cartao->fresh()->channelFee;
        $this->assertSame(OrderChannelFee::SOURCE_REPORT, $taxa->source);
        $this->assertEqualsWithDelta(14.70, (float) $taxa->fee_amount, 0.001);
        $this->assertEqualsWithDelta(14.70, app(ContributionMargin::class)->porCanal(Carbon::parse('2026-11-01'), Carbon::parse('2026-12-01'))['loja']['taxas'], 0.001);
    }

    public function test_pedido_do_site_sem_taxa_conciliada_entra_com_a_taxa_estimada_igual_em_todas_as_telas(): void
    {
        // Pix de hoje, sem taxa real ainda: 0,99% de R$ 100.
        $pix = $this->pedido();
        $this->pagamento($pix, Payment::METHOD_PIX);
        // Cartão da FerraKora: 4,98% de R$ 200.
        $cartao = $this->pedido(['site_origem' => Order::SITE_FERRAKORA, 'subtotal' => 200, 'total' => 200]);
        $this->pagamento($cartao, Payment::METHOD_CARD);
        // Já conciliado: só a taxa real, sem estimativa por cima.
        $conciliado = $this->pedido();
        $this->pagamento($conciliado, Payment::METHOD_CARD);
        OrderChannelFee::create(['order_id' => $conciliado->id, 'channel' => 'loja', 'gross_amount' => 100, 'fee_amount' => 4.80, 'source' => OrderChannelFee::SOURCE_REPORT, 'computed_at' => now()]);
        // Sem pagamento aprovado no gateway (lançado à mão): sem taxa.
        $this->pedido();
        // Pagamento recusado não conta.
        $recusado = $this->pedido();
        $this->pagamento($recusado, Payment::METHOD_CARD, Payment::STATUS_FAILED);
        // Marketplace sem taxa não ganha estimativa de gateway.
        $this->pedido(['origin' => Order::ORIGIN_SHOPEE, 'external_order_id' => 'S9']);

        [$de, $ate] = $this->hoje();
        $cm = app(ContributionMargin::class);
        $porCanal = $cm->porCanal($de, $ate);
        $periodo = $cm->periodo($de, $ate);

        $this->assertEqualsWithDelta(0.99 + 4.80, $porCanal['loja']['taxas'], 0.001);
        $this->assertEqualsWithDelta(9.96, $porCanal['ferrakora']['taxas'], 0.001);
        $this->assertEqualsWithDelta(0.0, $porCanal['shopee']['taxas'], 0.001);
        $this->assertEqualsWithDelta(0.99 + 4.80 + 9.96, $periodo['taxas'], 0.001);
        foreach (['receita', 'taxas', 'margem', 'lucro'] as $campo) {
            $this->assertEqualsWithDelta($periodo[$campo], array_sum(array_column($porCanal, $campo)), 0.011, $campo);
        }

        // Grupo E-commerces (Resultado) e aba Vendas (porItem) com a mesma taxa.
        $grupo = $cm->conta($de, $ate, ['loja', 'ferrakora', 'beautykora']);
        $this->assertEqualsWithDelta(0.99 + 4.80 + 9.96, $grupo['taxas'], 0.001);
        $itens = $cm->porItem($de, $ate, ['loja', 'ferrakora', 'beautykora']);
        $this->assertEqualsWithDelta(0.99 + 4.80 + 9.96, array_sum(array_column($itens['linhas'], 'taxas')), 0.001);
        $linhaPix = collect($itens['linhas'])->firstWhere('order_id', $pix->id);
        $this->assertTrue($linhaPix['tem_taxa']);
        $this->assertTrue($linhaPix['taxa_estimada']);

        // Confiabilidade: estimada separada da real.
        $qualidade = ContributionMargin::qualidadeTaxas($de, $ate);
        $this->assertEqualsWithDelta(4.80, $qualidade['loja']['real'], 0.001);
        $this->assertEqualsWithDelta(0.99, $qualidade['loja']['estimada'], 0.001);
        $this->assertSame(1, $qualidade['loja']['pedidos_estimada']);
        $this->assertEqualsWithDelta(9.96, $qualidade['ferrakora']['estimada'], 0.001);

        // Card "Últimos pedidos dos sites": mesma taxa de cada pedido.
        $linhas = collect(app(LucroPorPedido::class)->pedidos([$pix->id, $cartao->id, $conciliado->id], $de, $ate))->keyBy('id');
        $this->assertEqualsWithDelta(0.99, $linhas[$pix->id]['conta']['taxa'], 0.001);
        $this->assertEqualsWithDelta(9.96, $linhas[$cartao->id]['conta']['taxa'], 0.001);
        $this->assertEqualsWithDelta(4.80, $linhas[$conciliado->id]['conta']['taxa'], 0.001);
        $this->assertFalse($linhas[$conciliado->id]['conta']['taxa_estimada']);
    }

    public function test_frete_cobrado_do_cliente_do_site_abate_a_etiqueta_mas_o_do_marketplace_nao(): void
    {
        // Caso real #4562: "Frete Grátis" com R$ 4,05 pagos pelo cliente; etiqueta R$ 12,69.
        $site = $this->pedido(['subtotal' => 47.99, 'discount_amount' => 3.36, 'shipping_cost' => 4.05, 'total' => 48.68, 'shipping_carrier_name' => 'Frete Grátis']);
        MelhorEnvioEnvio::create(['order_id' => $site->id, 'status' => MelhorEnvioEnvio::STATUS_GERADA, 'preco' => 12.69]);
        // Frete do site sem etiqueta ainda: nada a abater (o frete não fica negativo).
        $this->pedido(['shipping_cost' => 9, 'total' => 109]);
        // Shopee: o frete do comprador é do canal, a loja não recebe.
        $shopee = $this->pedido(['origin' => Order::ORIGIN_SHOPEE, 'external_order_id' => 'S2', 'shipping_cost' => 8.39, 'total' => 108.39]);
        MelhorEnvioEnvio::create(['order_id' => $shopee->id, 'status' => MelhorEnvioEnvio::STATUS_GERADA, 'preco' => 5]);

        [$de, $ate] = $this->hoje();
        $cm = app(ContributionMargin::class);
        $porCanal = $cm->porCanal($de, $ate);

        $this->assertEqualsWithDelta(44.63, $porCanal['loja']['receita'] - 100, 0.001, 'receita do site é produto − desconto, sem o frete');
        $this->assertEqualsWithDelta(8.64, $porCanal['loja']['frete'], 0.001, 'etiqueta 12,69 − 4,05 pagos pelo cliente');
        $this->assertEqualsWithDelta(5.0, $porCanal['shopee']['frete'], 0.001);
        $this->assertEqualsWithDelta(13.64, $cm->periodo($de, $ate)['frete'], 0.001);
        $this->assertEqualsWithDelta(8.64, array_sum(array_column($cm->porItem($de, $ate, 'loja')['linhas'], 'frete')), 0.001);
        $linha = collect(app(LucroPorPedido::class)->pedidos([$site->id], $de, $ate))->first();
        $this->assertEqualsWithDelta(8.64, $linha['conta']['frete'], 0.001);
    }

    public function test_resultado_e_margem_cartoes_de_anuncio_somam_o_total_e_o_grafico_tem_os_valores(): void
    {
        $this->pedido(['origin' => Order::ORIGIN_TIKTOK_SHOP, 'external_order_id' => 'T1']);
        ChannelAdSpend::create(['date' => '2026-12-01', 'channel' => 'shopee', 'spend' => 359.56]);
        ChannelAdSpend::create(['date' => '2026-12-02', 'channel' => 'mercado_livre', 'spend' => 2.93]);
        ChannelAdSpend::create(['date' => '2026-12-01', 'channel' => 'meta_ads', 'spend' => 120.25]);
        ChannelAdSpend::create(['date' => '2026-12-01', 'channel' => 'ferrakora', 'spend' => 10.5]);
        // GMV Max do TikTok cobrado no extrato (o mesmo lançamento chega duas vezes).
        foreach (['', '/'] as $sku) {
            DB::table('marketplace_settlement_details')->insert([
                'channel' => 'tiktok_shop', 'statement_id' => 'st-9', 'status' => 'Pagos', 'transaction_type' => 'Pagamento de GMV para anúncios do TikTok',
                'external_order_id' => 'G1', 'external_sku_id' => $sku, 'settlement_date' => '2026-12-01', 'payout_amount' => -45.75, 'adjustment_amount' => -45.75,
                'source_file' => 'a.xlsx', 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get('/admin/dashboard-financeiro?grupo=marketplaces')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.adSpendMonth', 408.24)
                ->where('adSpendByChannel', function ($cartoes) {
                    $cartoes = collect($cartoes);

                    return $cartoes->pluck('channel')->sort()->values()->all() === ['mercado_livre', 'shopee', 'tiktok_shop']
                        && abs($cartoes->sum('spend') - 408.24) < 0.001
                        && $cartoes->firstWhere('channel', 'tiktok_shop')['spend'] == 45.75;
                })
                ->where('adSpendSeries', function ($serie) {
                    $dia = collect($serie)->keyBy('date');

                    return $dia['2026-12-01']['shopee'] == 359.56
                        && $dia['2026-12-01']['tiktok_shop'] == 45.75
                        && $dia['2026-12-02']['mercado_livre'] == 2.93;
                }));

        // E-commerces: só a Meta de cada site; nada de Shopee/ML/TikTok.
        $this->actingAs($admin)->get('/admin/dashboard-financeiro?grupo=ecommerces')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('summary.adSpendMonth', 130.75)
                ->where('adSpendByChannel', fn ($cartoes) => collect($cartoes)->pluck('channel')->sort()->values()->all() === ['ferrakora', 'meta_ads']));
    }
}
