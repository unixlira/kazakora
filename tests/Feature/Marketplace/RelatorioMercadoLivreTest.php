<?php

namespace Tests\Feature\Marketplace;

use App\Models\MercadoLivreToken;
use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Marketplace\Jobs\GerarRelatorioMercadoLivreJob;
use App\Modules\Marketplace\Support\Relatorio\RelatorioMercadoLivre;
use App\Modules\Marketplace\Support\Relatorio\TextoRelatorioMercadoLivre;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Relatório mensal do Mercado Livre (03/12/2026): vendas do banco, visitas,
 * ADS, anúncios e reputação da API, comparação com o período anterior,
 * próximos passos e o texto para WhatsApp.
 */
class RelatorioMercadoLivreTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        MercadoLivreToken::query()->create([
            'id' => (string) Str::uuid(), 'ml_user_id' => 3283064948, 'ml_nickname' => 'KAZAKORA',
            'access_token' => 'token', 'refresh_token' => 'refresh', 'token_expires_at' => now()->addHours(6),
            'scopes' => ['offline_access', 'read', 'write'],
        ]);
    }

    private function pedido(string $status, float $total, string $quando, array $itens): Order
    {
        $o = Order::create([
            'status' => $status, 'origin' => Order::ORIGIN_MERCADO_LIVRE, 'external_order_id' => (string) random_int(1000000, 9999999),
            'shipping_name' => 'Maria Compradora', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => $total, 'total' => $total,
        ]);
        $o->forceFill(['created_at' => Carbon::parse($quando)])->save();
        foreach ($itens as [$anuncio, $qtd, $valor]) {
            OrderItem::create(['order_id' => $o->id, 'external_item_id' => $anuncio, 'product_name' => "Produto {$anuncio}",
                'product_price' => $valor / $qtd, 'quantity' => $qtd, 'subtotal' => $valor]);
        }

        return $o;
    }

    private function fakeMercadoLivre(): void
    {
        $atual = fn (Request $r) => str_contains($r->url(), 'date_from=2026-11-01');
        Http::fake([
            'api.mercadolibre.com/users/3283064948/items_visits*' => fn (Request $r) => Http::response(['total_visits' => $atual($r) ? 1000 : 800]),
            'api.mercadolibre.com/users/3283064948*' => Http::response(['seller_reputation' => [
                'level_id' => '5_green', 'power_seller_status' => null,
                'transactions' => ['total' => 100, 'completed' => 90, 'canceled' => 10],
                'metrics' => [
                    'sales' => ['completed' => 80],
                    'claims' => ['rate' => 0.0091, 'value' => 4],
                    'delayed_handling_time' => ['rate' => 0.0027, 'value' => 1],
                    'cancellations' => ['rate' => 0.016, 'value' => 2],
                ],
            ]]),
            'api.mercadolibre.com/advertising/advertisers*' => Http::response(['advertisers' => [['advertiser_id' => 99]]]),
            'api.mercadolibre.com/marketplace/advertising/MLB/advertisers/99/product_ads/campaigns/search*' => fn (Request $r) => Http::response([
                'paging' => ['total' => 1],
                'results' => [[
                    'id' => 1, 'name' => 'Campanha', 'status' => 'active', 'budget' => 50, 'roas_target' => 10, 'strategy' => 'PROFITABILITY',
                    'metrics' => $atual($r)
                        ? ['cost' => 100, 'direct_amount' => 1000, 'indirect_amount' => 158, 'total_amount' => 1158, 'units_quantity' => 9, 'direct_units_quantity' => 8, 'organic_items_quantity' => 9, 'clicks' => 500, 'prints' => 100000, 'organic_units_amount' => 300]
                        : ['cost' => 200, 'direct_amount' => 1000, 'indirect_amount' => 0, 'total_amount' => 1000, 'units_quantity' => 5, 'clicks' => 300, 'prints' => 50000],
                ]],
            ]),
            'api.mercadolibre.com/marketplace/advertising/MLB/advertisers/99/product_ads/ads/search*' => Http::response([
                'paging' => ['total' => 2],
                'results' => [
                    ['item_id' => 'MLB1', 'status' => 'active', 'metrics' => ['cost' => 30, 'direct_amount' => 100, 'units_quantity' => 1]],
                    ['item_id' => 'MLB2', 'status' => 'active', 'metrics' => ['cost' => 25, 'direct_amount' => 0, 'units_quantity' => 0]],
                ],
            ]),
            'api.mercadolibre.com/items/visits*' => fn (Request $r) => Http::response([[
                'item_id' => str_contains($r->url(), 'MLB1') ? 'MLB1' : 'MLB2', 'total_visits' => 50,
            ]]),
            'api.mercadolibre.com/items/MLB1*' => Http::response(['id' => 'MLB1', 'title' => 'Aspirador Portátil', 'price' => 100, 'status' => 'active',
                'listing_type_id' => 'gold_special', 'shipping' => ['free_shipping' => true], 'video_id' => null, 'pictures' => [['secure_url' => 'https://x/1.jpg']]]),
            'api.mercadolibre.com/items/MLB2*' => Http::response(['id' => 'MLB2', 'title' => 'Cozinha de Brinquedo', 'price' => 25, 'status' => 'active',
                'listing_type_id' => 'gold_pro', 'shipping' => ['free_shipping' => false], 'video_id' => 'v1', 'pictures' => []]),
            'api.mercadolibre.com/item/*/performance' => Http::response(['score' => 79, 'level_wording' => 'Profissional', 'buckets' => [
                ['variables' => [['status' => 'PENDING', 'title' => 'Crie um vídeo para não perder vendas.']]],
            ]]),
            'api.mercadolibre.com/reputation/items/MLB2/*' => Http::response(['reputation' => ['color' => 'red', 'value' => 30],
                'recommendations' => ['subtitles' => [['text' => 'Explique que usa 2 pilhas.']]]]),
            'api.mercadolibre.com/reputation/items/*' => Http::response(['reputation' => ['color' => 'gray', 'value' => -1]]),
        ]);
    }

    private function cenario(): void
    {
        $this->pedido(Order::STATUS_COMPLETED, 100, '2026-11-02 10:00', [['MLB1', 1, 100]]);
        $this->pedido(Order::STATUS_SHIPPED, 50, '2026-11-05 10:00', [['MLB2', 2, 50]]);
        $this->pedido(Order::STATUS_CANCELLED, 30, '2026-11-06 10:00', [['MLB2', 1, 30]]);
        $this->pedido(Order::STATUS_COMPLETED, 400, '2026-10-25 10:00', [['MLB1', 4, 400]]);
        // Fora do período: não entra.
        $this->pedido(Order::STATUS_COMPLETED, 999, '2026-11-20 10:00', [['MLB1', 1, 999]]);
        $this->fakeMercadoLivre();
    }

    public function test_relatorio_junta_vendas_visitas_ads_anuncios_e_reputacao_com_comparacao(): void
    {
        $this->cenario();

        $d = app(RelatorioMercadoLivre::class)->gerar(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'));

        $this->assertSame(['de' => '2026-10-22', 'ate' => '2026-10-31'], $d['anterior']);
        $v = $d['vendas']['atual'];
        $this->assertEquals(180, $v['bruto']);
        $this->assertSame(3, $v['vendas']);
        $this->assertSame(4, $v['unidades']);
        $this->assertEquals(60, $v['ticket']);
        $this->assertSame(['n' => 1, 'valor' => 30.0], $v['canceladas']);
        $this->assertEquals(150, $v['liquido']);
        $this->assertEquals(0.3, $v['conversao']);
        $this->assertEquals(400, $d['vendas']['anterior']['bruto']);
        $this->assertSame(['atual' => 1000, 'anterior' => 800], $d['visitas']);

        $ads = $d['ads']['atual'];
        $this->assertEquals(100, $ads['investimento']);
        $this->assertEquals(1158, $ads['faturamento_total']);
        $this->assertEquals(11.58, $ads['roas']);
        $this->assertEquals(8.64, $ads['acos']);
        $this->assertEquals(55.56, $ads['tacos']);
        $this->assertEquals(1.8, $ads['roas_geral']);
        $this->assertEquals(50.0, $ads['participacao_ads']);
        $this->assertEquals(200, $d['ads']['anterior']['investimento']);
        $this->assertCount(1, $ads['campanhas']);

        $this->assertSame(['MLB1', 'MLB2'], array_column($d['produtos'], 'item_id'));
        [$p1, $p2] = $d['produtos'];
        $this->assertSame('Aspirador Portátil', $p1['nome']);
        $this->assertSame('Clássico', $p1['tipo']);
        $this->assertTrue($p1['frete_gratis']);
        $this->assertFalse($p1['video']);
        $this->assertSame(50, $p1['visitas']);
        $this->assertEquals(2.0, $p1['conversao']);
        $this->assertEquals(30, $p1['ads']['investimento']);
        $this->assertSame(79, $p1['qualidade']['nota']);
        $this->assertNull($p1['experiencia']['nota']);
        $this->assertSame('Premium', $p2['tipo']);
        $this->assertSame(30, $p2['experiencia']['nota']);
        $this->assertNotNull($d['lucro']['atual']);

        $rep = $d['reputacao'];
        $this->assertSame('Verde', $rep['cor']);
        $cancel = collect($rep['metricas'])->firstWhere('chave', 'cancellations');
        $this->assertEquals(1.6, $cancel['taxa']);
        $this->assertFalse($cancel['ok_cor']);

        $passos = collect($d['proximos_passos']);
        $this->assertSame('P0', $passos->first()['prioridade']);
        $this->assertTrue($passos->contains(fn ($p) => str_contains($p['texto'], 'experiência de compra') && str_contains($p['texto'], 'Cozinha de Brinquedo')));
        $this->assertTrue($passos->contains(fn ($p) => str_contains($p['texto'], 'Canceladas por você')));
        $this->assertTrue($passos->contains(fn ($p) => str_contains($p['texto'], 'Subir vídeo')));
        $this->assertSame([], $d['avisos']);
    }

    public function test_falha_da_api_vira_aviso_e_o_relatorio_sai_mesmo_assim(): void
    {
        $this->pedido(Order::STATUS_COMPLETED, 100, '2026-11-02 10:00', [['MLB1', 1, 100]]);
        Http::fake(['*' => Http::response(['message' => 'erro'], 500)]);

        $d = app(RelatorioMercadoLivre::class)->gerar(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'));

        $this->assertEquals(100, $d['vendas']['atual']['bruto']);
        $this->assertNull($d['visitas']['atual']);
        $this->assertNull($d['ads']['atual']);
        $this->assertNull($d['reputacao']);
        $this->assertNotEmpty($d['avisos']);
        $this->assertStringContainsString('RELATÓRIO MENSAL — MERCADO LIVRE', TextoRelatorioMercadoLivre::gerar($d));
    }

    public function test_texto_para_whatsapp_no_formato_do_relatorio_mensal(): void
    {
        $this->cenario();
        $d = app(RelatorioMercadoLivre::class)->gerar(Carbon::parse('2026-11-01'), Carbon::parse('2026-11-10'));

        $texto = TextoRelatorioMercadoLivre::gerar($d, 'Subimos o preço do aspirador.');

        $this->assertStringContainsString('🗓️ Período: 01/11 a 10/11/2026', $texto);
        $this->assertStringContainsString('Vendas: R$ 180,00 ▼ 55,0%', $texto);
        $this->assertStringContainsString('Visitas: 1.000 ▲ 25,0%', $texto);
        $this->assertStringContainsString('ACOS: 8,64% | ROAS: 11,58', $texto);
        $this->assertStringContainsString('TACOS geral da conta: 55,56%', $texto);
        $this->assertStringContainsString('🥇 Aspirador Portátil', $texto);
        $this->assertStringContainsString('Lucro real', $texto);
        $this->assertStringContainsString('Subimos o preço do aspirador.', $texto);
        $this->assertStringContainsString('📌 PRÓXIMOS PASSOS', $texto);
        $this->assertStringNotContainsString('Lucro real', TextoRelatorioMercadoLivre::gerar($d, null, false));
    }

    public function test_comando_grava_o_periodo_e_mantem_as_otimizacoes_ao_gerar_de_novo(): void
    {
        $this->cenario();

        $this->artisan('marketplace:relatorio-ml', ['--de' => '2026-11-01', '--ate' => '2026-11-10'])->assertSuccessful();
        DB::table('relatorios_canal')->update(['otimizacoes' => 'Ajustei o ROAS objetivo.']);
        $this->artisan('marketplace:relatorio-ml', ['--de' => '2026-11-01', '--ate' => '2026-11-10'])->assertSuccessful();

        $this->assertSame(1, DB::table('relatorios_canal')->count());
        $linha = DB::table('relatorios_canal')->first();
        $this->assertSame('mercado_livre', $linha->canal);
        $this->assertSame('Ajustei o ROAS objetivo.', $linha->otimizacoes);
        $this->assertEquals(180, json_decode($linha->dados, true)['vendas']['atual']['bruto']);
    }

    public function test_tela_mostra_o_relatorio_gera_pela_fila_e_salva_otimizacoes(): void
    {
        $this->cenario();
        $this->artisan('marketplace:relatorio-ml', ['--de' => '2026-11-01', '--ate' => '2026-11-10'])->assertSuccessful();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $id = (int) DB::table('relatorios_canal')->value('id');

        $this->actingAs($admin)->get('/admin/relatorios/mercado-livre')->assertOk()
            ->assertInertia(fn ($page) => $page->component('Admin/RelatorioMercadoLivre/Index')
                ->where('relatorio.id', $id)
                ->where('relatorio.dados.vendas.atual.vendas', 3)
                ->where('verLucro', true)
                ->has('historico', 1));

        Bus::fake();
        $this->actingAs($admin)->post('/admin/relatorios/mercado-livre/gerar', ['de' => '2026-10-01', 'ate' => '2026-10-31'])->assertRedirect();
        Bus::assertDispatched(GerarRelatorioMercadoLivreJob::class, fn ($j) => $j->de === '2026-10-01' && $j->ate === '2026-10-31');

        $this->actingAs($admin)->put("/admin/relatorios/mercado-livre/{$id}/otimizacoes", ['otimizacoes' => 'Troquei a foto do aspirador.'])->assertRedirect();
        $this->assertSame('Troquei a foto do aspirador.', DB::table('relatorios_canal')->value('otimizacoes'));

        $cliente = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $this->actingAs($cliente)->get('/admin/relatorios/mercado-livre')->assertForbidden();
    }
}
