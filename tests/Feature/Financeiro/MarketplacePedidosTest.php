<?php

namespace Tests\Feature\Financeiro;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Marketplace\Models\ChannelAdSpend;
use App\Modules\Marketplace\Models\OrderChannelFee;
use App\Modules\Marketplace\Support\ContributionMargin;
use App\Modules\Marketplace\Support\PedidosDoMarketplace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pedidos de cada marketplace (pedido do Lira em 02/12/2026): a lista por
 * canal, as colunas e o modal do olho saem da MESMA conta do painel
 * (ContributionMargin), e a soma fecha com o lucro do canal.
 *
 * Cenário de novembro/2026:
 *  - Shopee A: nota R$ 150, custo 58, escrow fechado (comissão 18,33,
 *    serviço 29,32, cupom da loja 4,50, repasse 97,85);
 *  - Shopee B: sem nota (venda 80), custo 30, sem taxa ainda;
 *  - Mercado Livre C: nota 100, custo 40, conciliado no Mercado Pago
 *    (taxa 30; API: comissão 12, frete 15);
 *  - KazaKora D (site): 100, custo 40;
 *  - Shopee E cancelado e Shopee G estornado: fora da venda;
 *  - Insumos lançados R$ 10 (4 pedidos embalados: 2,50 por pedido);
 *  - ADS da Shopee R$ 20.
 */
class MarketplacePedidosTest extends TestCase
{
    use RefreshDatabase;

    private array $p = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['loja.simples.aliquota' => 4.5, 'loja.simples.desde' => '2026-09-01',
            'loja.zaio.percentual' => 2, 'loja.zaio.canais' => ['shopee', 'mercado_livre', 'tiktok_shop'], 'loja.zaio.no_painel' => false]);
        Carbon::setTestNow(Carbon::parse('2026-12-02 15:00:00', 'America/Sao_Paulo'));
        $this->cenario();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pedido(string $origem, float $subtotal, float $custo, string $quando, array $extra = [], string $nome = 'Produto'): Order
    {
        $produto = Product::factory()->create(['price' => $subtotal, 'cost_price' => $custo, 'stock' => 10]);
        $pedido = Order::create(array_merge([
            'status' => Order::STATUS_PAID, 'origin' => $origem,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999990000', 'shipping_zip' => '03187040',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Mooca',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => $subtotal, 'discount_amount' => 0, 'shipping_cost' => 0, 'total' => $subtotal,
        ], $extra));
        $pedido->items()->create(['product_id' => $produto->id, 'product_name' => $nome, 'product_price' => $subtotal,
            'quantity' => 1, 'subtotal' => $subtotal, 'item_type' => OrderItem::TYPE_PRODUCT]);
        $pedido->forceFill(['created_at' => $quando])->save();

        return $pedido;
    }

    private function nota(Order $pedido, float $valor): void
    {
        DB::table('invoices')->insert(['order_id' => $pedido->id, 'numero' => random_int(1, 999999), 'status' => 'authorized',
            'operation_type' => 'saida', 'valor_total' => $valor, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function cenario(): void
    {
        $a = $this->pedido(Order::ORIGIN_SHOPEE, 150, 58, '2026-11-10 10:00:00', ['external_order_id' => 'SHP-A'], 'Aspirador Portátil');
        $this->nota($a, 150);
        OrderChannelFee::create(['order_id' => $a->id, 'channel' => 'shopee', 'gross_amount' => 150, 'fee_amount' => 52.15,
            'commission_fee' => 18.33, 'service_fee' => 29.32, 'shipping_fee' => 0, 'seller_discount' => 4.50, 'platform_discount' => 7.27,
            'payout_amount' => 97.85, 'breakdown' => ['escrow_amount' => 97.85, 'commission_fee' => 18.33, 'liquidado' => true], 'source' => OrderChannelFee::SOURCE_REPORT, 'computed_at' => now()]);

        $b = $this->pedido(Order::ORIGIN_SHOPEE, 80, 30, '2026-11-12 10:00:00', ['external_order_id' => 'SHP-B'], 'Pente Alisador');

        $c = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, 100, 40, '2026-11-11 10:00:00', ['external_order_id' => 'ML-C'], 'Kit Canetas');
        $this->nota($c, 100);
        OrderChannelFee::create(['order_id' => $c->id, 'channel' => 'mercado_livre', 'gross_amount' => 100, 'fee_amount' => 30,
            'commission_fee' => 12, 'shipping_fee' => 15, 'payout_amount' => 70, 'breakdown' => ['fonte' => 'mercado_pago'],
            'source' => OrderChannelFee::SOURCE_REPORT, 'computed_at' => now()]);
        DB::table('mercado_pago_pagamentos')->insert(['mp_payment_id' => '555', 'data_criacao' => '2026-11-11 10:00:00', 'data_liberacao' => '2026-11-25 10:00:00',
            'status' => 'approved', 'canal' => 'mercado_livre', 'valor' => 100, 'liquido' => 70, 'reembolsado' => 0, 'order_id' => $c->id,
            'created_at' => now(), 'updated_at' => now()]);

        $d = $this->pedido(Order::ORIGIN_STORE, 100, 40, '2026-11-13 10:00:00', [], 'Produto do site');

        $e = $this->pedido(Order::ORIGIN_SHOPEE, 70, 20, '2026-11-14 10:00:00', ['external_order_id' => 'SHP-E', 'status' => Order::STATUS_CANCELLED], 'Cancelado');
        $g = $this->pedido(Order::ORIGIN_SHOPEE, 60, 20, '2026-11-15 10:00:00', ['external_order_id' => 'SHP-G'], 'Estornado');
        $g->forceFill(['estornado_em' => '2026-11-20 10:00:00'])->save();

        DB::table('insumos_lancamentos')->insert(['data' => '2026-11-05', 'descricao' => 'Fita', 'categoria' => 'embalagem', 'valor' => 10,
            'created_at' => now(), 'updated_at' => now()]);
        ChannelAdSpend::create(['date' => '2026-11-10', 'channel' => 'shopee', 'spend' => 20]);

        $this->p = compact('a', 'b', 'c', 'd', 'e', 'g');
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function novembro(): array
    {
        return [Carbon::parse('2026-11-01'), Carbon::parse('2026-12-01')];
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    public function test_lista_traz_so_o_canal_certo_e_as_colunas_batem_com_a_conta_do_painel(): void
    {
        [$de, $ate] = $this->novembro();
        $lista = app(PedidosDoMarketplace::class)->listar($de, $ate, Order::ORIGIN_SHOPEE);
        $linhas = collect($lista['linhas'])->keyBy('id');

        // Só Shopee, só venda efetiva: nada de ML, site, cancelado ou estornado.
        $this->assertEqualsCanonicalizing([$this->p['a']->id, $this->p['b']->id], $linhas->keys()->all());

        $a = $linhas[$this->p['a']->id];
        $this->assertSame('SHP-A', $a['numero']);
        $this->assertSame('Aspirador Portátil', $a['produto']);
        $this->assertSame(150.0, $a['preco_venda']);
        $this->assertFalse($a['preco_sem_nota']);
        $this->assertSame(58.0, $a['custo']);
        $this->assertSame(97.85, $a['repasse']);
        $this->assertSame('real', $a['repasse_origem']);
        $this->assertSame(52.15, $a['descontos']);
        $this->assertSame(6.75, $a['imposto']);
        $this->assertSame(3.0, $a['zaio']);
        $this->assertSame(2.5, $a['insumo']);
        // 97,85 − 58 − 6,75 − 3,00 − 2,50
        $this->assertEqualsWithDelta(27.60, $a['margem'], 0.001);

        $b = $linhas[$this->p['b']->id];
        $this->assertTrue($b['preco_sem_nota']);
        $this->assertSame(80.0, $b['preco_venda']);
        $this->assertSame(80.0, $b['repasse']);
        $this->assertTrue($b['repasse_estimado']);
        $this->assertSame('sem_dado', $b['repasse_origem']);
        $this->assertEqualsWithDelta(80 - 30 - 3.60 - 1.60 - 2.50, $b['margem'], 0.001);

        // Totais = peças do card do canal no painel (porCanal).
        $card = app(ContributionMargin::class)->porCanal($de, $ate)['shopee'];
        $t = $lista['totais'];
        $this->assertSame(2, $t['pedidos']);
        $this->assertSame($card['pedidos'], $t['pedidos']);
        $this->assertEqualsWithDelta($card['receita'], $t['receita'], 0.001);
        $this->assertEqualsWithDelta($card['custo_produtos'], $t['custo'], 0.001);
        $this->assertEqualsWithDelta($card['taxas'], $t['taxas'], 0.001);
        $this->assertEqualsWithDelta($card['imposto'], $t['imposto'], 0.001);
        $this->assertEqualsWithDelta($card['insumos'], $t['insumo'], 0.001);
        $this->assertEqualsWithDelta(230.0, $t['preco_venda'], 0.001);
        $this->assertEqualsWithDelta(177.85, $t['repasse'], 0.001);

        // Ponte: soma das margens sem Zaio − ADS = lucro do canal no painel.
        $c = $lista['conciliacao'];
        $this->assertEqualsWithDelta(54.50, $card['lucro'], 0.001);
        $this->assertEqualsWithDelta($card['lucro'], $c['lucro_painel'], 0.001);
        $this->assertEqualsWithDelta(20.0, $c['ads'], 0.001);
        $this->assertEqualsWithDelta(4.60, $c['zaio'], 0.001);
        $this->assertEqualsWithDelta(0.0, $c['arredondamento'], 0.001);
        $this->assertEqualsWithDelta($card['lucro'], $t['margem'] + $c['zaio'] - $c['ads'], 0.001);
    }

    public function test_cancelados_e_estornados_aparecem_so_com_o_filtro_e_nunca_nos_totais(): void
    {
        [$de, $ate] = $this->novembro();
        $sem = app(PedidosDoMarketplace::class)->listar($de, $ate, Order::ORIGIN_SHOPEE);
        $com = app(PedidosDoMarketplace::class)->listar($de, $ate, Order::ORIGIN_SHOPEE, true);

        $fora = collect($com['linhas'])->where('efetiva', false)->keyBy('id');
        $this->assertEqualsCanonicalizing([$this->p['e']->id, $this->p['g']->id], $fora->keys()->all());
        $this->assertSame('cancelado', $fora[$this->p['e']->id]['situacao']);
        $this->assertSame('estornado', $fora[$this->p['g']->id]['situacao']);
        $this->assertNull($fora[$this->p['e']->id]['margem']);
        $this->assertSame($sem['totais'], $com['totais']);
    }

    public function test_modal_detalha_a_cascata_do_pagamento_com_imposto_zaio_e_insumo(): void
    {
        [$de, $ate] = $this->novembro();
        $detalhe = app(PedidosDoMarketplace::class)->detalhe($this->p['a']->fresh(), $de, $ate);

        $cascata = collect($detalhe['cascata'])->map(fn ($l) => [$l['rotulo'], $l['valor']])->all();
        $this->assertSame([
            ['Preço de venda (nota fiscal)', 150.0],
            ['Comissão da plataforma', -18.33],
            ['Taxa de serviço', -29.32],
            ['Cupom e desconto bancados pela loja', -4.5],
            ['Pago pela plataforma', 97.85],
            ['Custo dos produtos', -58.0],
            ['Imposto (4,5% da nota)', -6.75],
            ['Zaio (2% do preço de venda)', -3.0],
            ['Insumo (rateio da tela Insumos)', -2.5],
            ['Lucro líquido (margem de contribuição)', 27.6],
        ], $cascata);
        $this->assertSame('real', $detalhe['origem']['origem']);
        $this->assertSame([['rotulo' => 'Desconto bancado pela Shopee (cupom, moedas, Pix)', 'valor' => 7.27]], $detalhe['informativo']);
        $this->assertSame('Aspirador Portátil', $detalhe['itens'][0]['nome']);
        $this->assertSame(58.0, $detalhe['itens'][0]['custo_unitario']);

        // Mercado Livre: a sobra entre o detalhe da API e o líquido do Mercado Pago fecha em "Outros ajustes".
        $ml = app(PedidosDoMarketplace::class)->detalhe($this->p['c']->fresh(), $de, $ate);
        $rotulos = collect($ml['cascata'])->pluck('valor', 'rotulo');
        $this->assertSame(-12.0, $rotulos['Comissão da plataforma']);
        $this->assertSame(-15.0, $rotulos['Frete cobrado da loja']);
        $this->assertSame(-3.0, $rotulos['Outros ajustes da plataforma']);
        $this->assertSame(70.0, $rotulos['Pago pela plataforma']);
        $this->assertEqualsWithDelta(100 - 30 - 40 - 4.5 - 2 - 2.5, $rotulos['Lucro líquido (margem de contribuição)'], 0.001);
        $this->assertSame('2026-11-25', $ml['pedido']['liquidado_em']);

        // Cada cascata fecha: base + descontos + custos = resultado.
        foreach ([$detalhe, $ml] as $d) {
            $soma = collect($d['cascata'])->whereIn('tipo', ['base', 'desconto', 'custo'])->sum('valor');
            $this->assertEqualsWithDelta(collect($d['cascata'])->firstWhere('tipo', 'resultado')['valor'], $soma, 0.001);
        }
    }

    public function test_flag_da_zaio_no_painel_desconta_a_mesma_linha_no_lucro(): void
    {
        [$de, $ate] = $this->novembro();
        config(['loja.zaio.no_painel' => true]);

        $card = app(ContributionMargin::class)->porCanal($de, $ate)['shopee'];
        $this->assertEqualsWithDelta(4.60, $card['zaio'], 0.001);
        $this->assertEqualsWithDelta(54.50 - 4.60, $card['lucro'], 0.001);
        // O site nunca paga Zaio.
        $this->assertEqualsWithDelta(0.0, app(ContributionMargin::class)->porCanal($de, $ate)['loja']['zaio'], 0.001);

        $lista = app(PedidosDoMarketplace::class)->listar($de, $ate, Order::ORIGIN_SHOPEE);
        $this->assertEqualsWithDelta($card['lucro'], $lista['totais']['margem'] - $lista['conciliacao']['ads'], 0.001);
        $this->assertEqualsWithDelta(0.0, $lista['conciliacao']['arredondamento'], 0.001);
    }

    public function test_lista_do_dashboard_financeiro_vem_em_json_com_o_id_da_venda(): void
    {
        $this->actingAs($this->admin())->getJson('/admin/painel/marketplaces/shopee?periodo=personalizado&de=2026-11-01&ate=2026-11-30')
            ->assertOk()
            ->assertJsonPath('canal.slug', 'shopee')
            ->assertJsonPath('totais.pedidos', 2)
            ->assertJsonCount(2, 'pedidos.data')
            ->assertJsonPath('pedidos.data.1.numero', 'SHP-A');
    }

    public function test_busca_pelo_numero_acha_pedido_fora_do_periodo(): void
    {
        \Illuminate\Support\Carbon::setTestNow('2026-12-03 10:00:00');

        $this->actingAs($this->admin())->getJson('/admin/painel/marketplaces/shopee?periodo=mes&busca=SHP-A')
            ->assertOk()
            ->assertJsonPath('busca_ampliada', true)
            ->assertJsonCount(1, 'pedidos.data')
            ->assertJsonPath('pedidos.data.0.numero', 'SHP-A');

        $this->actingAs($this->admin())->getJson('/admin/painel/marketplaces/shopee?periodo=mes')
            ->assertOk()
            ->assertJsonPath('busca_ampliada', false)
            ->assertJsonCount(0, 'pedidos.data');

        \Illuminate\Support\Carbon::setTestNow();
    }

    public function test_pacote_do_ml_vira_uma_venda_com_os_itens_e_valores_somados(): void
    {
        $de = \Illuminate\Support\Carbon::parse('2026-11-01');
        $ate = \Illuminate\Support\Carbon::parse('2026-12-01');
        $a = $this->pedido(\App\Modules\Checkout\Models\Order::ORIGIN_MERCADO_LIVRE, 40.90, 16, '2026-11-12 10:00:00', ['external_order_id' => 'MLA', 'channel_pack_id' => 'PACK1'], 'Limpador');
        $b = $this->pedido(\App\Modules\Checkout\Models\Order::ORIGIN_MERCADO_LIVRE, 36.00, 14, '2026-11-12 10:00:00', ['external_order_id' => 'MLB', 'channel_pack_id' => 'PACK1'], 'Alicate');
        \App\Modules\Marketplace\Models\OrderChannelFee::create(['order_id' => $a->id, 'channel' => 'mercado_livre', 'gross_amount' => 40.90, 'fee_amount' => 33.06, 'payout_amount' => 7.84, 'source' => 'report', 'computed_at' => now()]);
        \App\Modules\Marketplace\Models\OrderChannelFee::create(['order_id' => $b->id, 'channel' => 'mercado_livre', 'gross_amount' => 36.00, 'fee_amount' => 10.50, 'payout_amount' => 25.50, 'source' => 'report', 'computed_at' => now()]);

        $lista = app(\App\Modules\Marketplace\Support\PedidosDoMarketplace::class)->listar($de, $ate, 'mercado_livre');
        $pacote = collect($lista['linhas'])->firstWhere('numero', 'PACK1');
        $this->assertNotNull($pacote);
        $this->assertSame([$a->id, $b->id], $pacote['pedidos']);
        $this->assertEqualsWithDelta(76.90, $pacote['preco_venda'], 0.001);
        $this->assertEqualsWithDelta(33.34, $pacote['repasse'], 0.001);
        $this->assertEqualsWithDelta(30.00, $pacote['custo'], 0.001);
        $this->assertSame(1, $pacote['mais_itens']);
        $this->assertNull(collect($lista['linhas'])->firstWhere('numero', 'MLA'));

        $d = app(\App\Modules\Marketplace\Support\PedidosDoMarketplace::class)->detalhe($b, $de, $ate);
        $this->assertSame('PACK1', $d['pedido']['numero']);
        $this->assertCount(2, $d['itens']);
        $pago = collect($d['cascata'])->firstWhere('rotulo', 'Pago pela plataforma');
        $this->assertEqualsWithDelta(33.34, $pago['valor'], 0.001);
        $resultado = collect($d['cascata'])->firstWhere('tipo', 'resultado');
        $this->assertEqualsWithDelta($pacote['margem'], $resultado['valor'], 0.01);
    }

    public function test_nota_unica_do_pacote_nao_cobra_imposto_duas_vezes(): void
    {
        $de = \Illuminate\Support\Carbon::parse('2026-11-01');
        $ate = \Illuminate\Support\Carbon::parse('2026-12-01');
        $a = $this->pedido(\App\Modules\Checkout\Models\Order::ORIGIN_MERCADO_LIVRE, 40.90, 16, '2026-11-13 10:00:00', ['external_order_id' => 'MLN1', 'channel_pack_id' => 'PACKNF'], 'Limpador');
        $b = $this->pedido(\App\Modules\Checkout\Models\Order::ORIGIN_MERCADO_LIVRE, 36.00, 14, '2026-11-13 10:00:00', ['external_order_id' => 'MLN2', 'channel_pack_id' => 'PACKNF'], 'Alicate');
        $this->nota($a, 76.90);   // uma nota para o pacote inteiro

        $baseAntes = \App\Modules\Marketplace\Support\ContributionMargin::baseImposto($de, $ate)['mercado_livre'] ?? 0;
        $lista = app(\App\Modules\Marketplace\Support\PedidosDoMarketplace::class)->listar($de, $ate, 'mercado_livre');
        $pacote = collect($lista['linhas'])->firstWhere('numero', 'PACKNF');
        $this->assertEqualsWithDelta(76.90, $pacote['preco_venda'], 0.001);
        $this->assertFalse($pacote['preco_sem_nota']);
        $this->assertEqualsWithDelta(round(76.90 * \App\Modules\Marketplace\Support\ContributionMargin::aliquotaSimples() / 100, 2), $pacote['imposto'], 0.011);

        // painel: a base do imposto conta 76,90 uma vez (o #b não entra de novo com 36,00)
        $outros = DB::table('orders')->where('origin', 'mercado_livre')->whereNull('channel_pack_id')->where('created_at', '>=', $de)->where('created_at', '<', $ate)->exists();
        if (! $outros) {
            $this->assertEqualsWithDelta(76.90, $baseAntes, 0.001);
        }
    }

    public function test_valor_informado_pela_plataforma_aparece_como_a_liberar_e_nao_estimado(): void
    {
        $o = fn (array $a) => (object) ($a + ['payout_amount' => 10.0, 'breakdown' => null]);
        // Shopee: escrow do pedido (get_escrow_detail) = valor declarado pela Shopee.
        $this->assertSame('a_liberar', \App\Modules\Marketplace\Support\PedidosDoMarketplace::origemDoRepasse('shopee', $o(['source' => 'api']))['origem']);
        // ML: valor a receber do Mercado Pago.
        $this->assertSame('a_liberar', \App\Modules\Marketplace\Support\PedidosDoMarketplace::origemDoRepasse('mercado_livre', $o(['source' => 'report', 'breakdown' => ['liquidado' => false]]))['origem']);
        // Estimado só quando é conta nossa (média), não valor da plataforma.
        $this->assertSame('estimado', \App\Modules\Marketplace\Support\PedidosDoMarketplace::origemDoRepasse('tiktok_shop', $o(['source' => 'estimate']))['origem']);
    }

    public function test_tela_e_endpoint_do_olho_com_permissao_e_so_marketplaces(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin/painel/marketplaces/shopee?periodo=personalizado&de=2026-11-01&ate=2026-11-30')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/MarketplacePedidos/Index', false)
                ->where('canal.chave', 'shopee')
                ->where('totais.pedidos', 2)
                ->has('pedidos.data', 2)
                ->where('pedidos.data.0.id', $this->p['b']->id));

        // Busca pelo número do pedido ou pelo produto.
        $this->actingAs($admin)->get('/admin/painel/marketplaces/shopee?periodo=personalizado&de=2026-11-01&ate=2026-11-30&busca=aspirador')
            ->assertOk()->assertInertia(fn ($page) => $page->has('pedidos.data', 1)->where('pedidos.data.0.numero', 'SHP-A'));
        $this->actingAs($admin)->get('/admin/painel/marketplaces/shopee?periodo=personalizado&de=2026-11-01&ate=2026-11-30&cancelados=1')
            ->assertOk()->assertInertia(fn ($page) => $page->has('pedidos.data', 4)->where('totais.pedidos', 2));

        $this->actingAs($admin)->getJson("/admin/painel/marketplaces/shopee/pedidos/{$this->p['a']->id}?periodo=personalizado&de=2026-11-01&ate=2026-11-30")
            ->assertOk()
            ->assertJsonPath('pedido.numero', 'SHP-A')
            ->assertJsonPath('linha.margem', 27.6);

        // Pedido de outro canal pelo endereço da Shopee, ou site próprio: não existe.
        $this->actingAs($admin)->getJson("/admin/painel/marketplaces/shopee/pedidos/{$this->p['c']->id}")->assertNotFound();
        $this->actingAs($admin)->getJson("/admin/painel/marketplaces/shopee/pedidos/{$this->p['d']->id}")->assertNotFound();
        $this->actingAs($admin)->get('/admin/painel/marketplaces/loja')->assertNotFound();
        $this->actingAs($admin)->get('/admin/painel/marketplaces/mercado-livre?periodo=mes_passado')->assertOk()
            ->assertInertia(fn ($page) => $page->has('pedidos.data', 1)->where('pedidos.data.0.numero', 'ML-C'));

        // Lucro é financeiro: sem financeiro.view a tela e o olho não abrem.
        $assinante = User::factory()->create(['role' => User::ROLE_SUBSCRIBER]);
        DB::table('role_permissions')->where('role', User::ROLE_SUBSCRIBER)->where('permission', 'financeiro.view')->update(['granted' => false]);
        $this->actingAs($assinante)->get('/admin/painel/marketplaces/shopee')->assertForbidden();
        $this->actingAs($assinante)->getJson("/admin/painel/marketplaces/shopee/pedidos/{$this->p['a']->id}")->assertForbidden();
    }

    public function test_bonus_do_flex_aparece_no_detalhe_e_na_margem_do_pedido_do_ml(): void
    {
        // Venda 2000019953175062 (04/12/2026): o ML credita o bônus do Flex
        // (R$ 1,09) num pagamento à parte, "bonificaciones_flex", ligado ao
        // envio. Só entrava no lucro do canal; o olho do pedido não mostrava.
        $c = $this->p['c'];
        DB::table('channel_shipments')->insert(['order_id' => $c->id, 'channel' => 'mercado_livre', 'external_shipment_id' => '48712194364',
            'shipping_method' => 'self_service', 'created_at' => now(), 'updated_at' => now()]);
        $bonus = fn (string $id, string $status, float $valor) => DB::table('mercado_pago_pagamentos')->insert([
            'mp_payment_id' => $id, 'data_criacao' => '2026-11-11 10:02:00', 'data_liberacao' => '2026-11-25 10:00:00', 'status_liberacao' => 'released',
            'status' => $status, 'canal' => 'bonificacao', 'tipo_operacao' => 'money_transfer', 'descricao' => 'bonificaciones_flex',
            'envio_id' => '48712194364', 'valor' => $valor, 'liquido' => $valor, 'reembolsado' => $status === 'refunded' ? $valor : 0,
            'order_id' => null, 'created_at' => now(), 'updated_at' => now()]);
        $bonus('193012646408', 'approved', 1.09);
        $bonus('185973606259', 'refunded', 5.00);   // bônus devolvido não conta

        [$de, $ate] = $this->novembro();
        $lista = app(PedidosDoMarketplace::class)->listar($de, $ate, Order::ORIGIN_MERCADO_LIVRE);
        $linha = collect($lista['linhas'])->firstWhere('id', $c->id);
        $this->assertSame(1.09, $linha['bonus_flex']);
        $this->assertSame(70.0, $linha['repasse'], 'o pago pela venda continua o do pagamento da venda');
        $this->assertEqualsWithDelta(100 - 30 - 40 - 4.5 - 2 - 2.5 + 1.09, $linha['margem'], 0.001);

        // Ponte com o painel: o bônus está na linha e sai da ponte, o lucro do canal não muda.
        $concilia = $lista['conciliacao'];
        $this->assertEqualsWithDelta(1.09, $concilia['bonificacoes_nos_pedidos'], 0.001);
        $this->assertEqualsWithDelta(0.0, $concilia['bonificacoes'], 0.001);
        $this->assertEqualsWithDelta(0.0, $concilia['arredondamento'], 0.001);
        $card = app(ContributionMargin::class)->porCanal($de, $ate)['mercado_livre'];
        $this->assertEqualsWithDelta($card['lucro'], $concilia['lucro_painel'], 0.001);

        $detalhe = app(PedidosDoMarketplace::class)->detalhe($c->fresh(), $de, $ate);
        $credito = collect($detalhe['cascata'])->firstWhere('tipo', 'credito');
        $this->assertSame('Bônus do Flex (estorno de frete do ML)', $credito['rotulo']);
        $this->assertSame(1.09, $credito['valor']);
        $this->assertStringContainsString('193012646408', $credito['nota']);
        $resultado = collect($detalhe['cascata'])->firstWhere('tipo', 'resultado')['valor'];
        $this->assertEqualsWithDelta($linha['margem'], $resultado, 0.001);
        $this->assertEqualsWithDelta($resultado, collect($detalhe['cascata'])->whereIn('tipo', ['base', 'desconto', 'credito', 'custo'])->sum('valor'), 0.001);
    }
}
