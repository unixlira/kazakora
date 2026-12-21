<?php

namespace Tests\Feature\Financeiro;

use App\Console\Commands\AtualizarContaFornecedor;
use App\Console\Commands\AvisarContaFornecedorSegunda;
use App\Models\Setting;
use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Mail\ContaDoFornecedorDaSegunda;
use App\Modules\Financeiro\Models\ContaFornecedor;
use App\Modules\Financeiro\Support\ContaDoFornecedor;
use App\Modules\Financeiro\Support\Zion;
use App\Modules\Marketplace\Models\MarketplaceReturn;
use App\Services\Shopee\ShopeeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/**
 * Conta do fornecedor por dia de retirada (pedido do Lira em 21/12/2026):
 * registro automático do pedido embalado, cores (pagar/espera/esperando),
 * valor para depositar (Kicool, DAS, Zion, Cora), prejuízo, tela, ações,
 * planilha antiga e aviso de segunda.
 */
class ContaDoFornecedorTelaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-21 09:00:00');
        config(['loja.simples.aliquota' => 4, 'loja.zion.fixo_mensal' => 3100, 'loja.zion.percentual' => 2, 'loja.zion.base' => 'vendas_brutas',
            'loja.fornecedor.registrar_desde' => '2026-12-19', 'services.whatsapp.alerta_coleta.ativo' => false]);
        $shopee = Mockery::mock(ShopeeClient::class);
        $shopee->shouldReceive('get')->andReturn(['response' => ['more' => false, 'transaction_list' => []]]);
        $this->app->instance(ShopeeClient::class, $shopee);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function produto(float $custo, ?string $fornecedor = null): Product
    {
        return Product::factory()->create(['cost_price' => $custo, 'fornecedor' => $fornecedor]);
    }

    private function pedido(string $canal, string $externo, array $itens, float $total = 100, ?string $embalado = null, string $status = Order::STATUS_PAID): Order
    {
        $pedido = Order::create([
            'status' => $status, 'origin' => $canal, 'external_order_id' => $externo,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => $total, 'total' => $total,
        ]);
        $pedido->forceFill(['created_at' => '2026-12-18 10:00:00', 'packed_at' => $embalado])->save();
        foreach ($itens as [$produto, $qtd]) {
            $pedido->items()->create(['product_id' => $produto->id, 'product_name' => $produto->name, 'quantity' => $qtd, 'product_price' => 10, 'subtotal' => 10 * $qtd]);
        }

        return $pedido;
    }

    private function conta(?Order $order, array $extra = []): ContaFornecedor
    {
        return ContaFornecedor::create([
            'order_id' => $order?->id, 'canal' => $order?->origin ?? 'planilha', 'external_order_id' => $order?->external_order_id,
            'retirado_em' => '2026-12-14', 'custo' => 40, 'itens' => [['nome' => 'Bomba', 'qtd' => 2, 'custo' => 20]], ...$extra,
        ]);
    }

    public function test_pedido_embalado_entra_sozinho_so_com_itens_da_kicool(): void
    {
        $kicool = $this->produto(20);
        $kicoolNomeado = $this->produto(15, 'Kicool');
        $outro = $this->produto(50, "Fashion Style's");

        $misto = $this->pedido(Order::ORIGIN_SHOPEE, 'S1', [[$kicool, 2], [$outro, 1], [$kicoolNomeado, 1]], embalado: '2026-12-20 15:00:00');
        $soOutro = $this->pedido(Order::ORIGIN_SHOPEE, 'S2', [[$outro, 1]], embalado: '2026-12-20 15:00:00');
        $antigo = $this->pedido(Order::ORIGIN_SHOPEE, 'S3', [[$kicool, 1]], embalado: '2026-12-18 15:00:00');
        $semEmbalar = $this->pedido(Order::ORIGIN_SHOPEE, 'S4', [[$kicool, 1]]);

        $this->artisan('fornecedor:registrar', ['--embalados' => true])->assertSuccessful();
        $this->artisan('fornecedor:registrar', ['--embalados' => true])->assertSuccessful();

        $this->assertSame(1, ContaFornecedor::count());
        $conta = ContaFornecedor::firstOrFail();
        $this->assertSame($misto->id, $conta->order_id);
        $this->assertSame('2026-12-20', $conta->retirado_em->toDateString());
        $this->assertSame('55.00', $conta->custo);
        $this->assertCount(2, $conta->itens);
        $this->assertNull(ContaFornecedor::where('order_id', $soOutro->id)->first());
        $this->assertNull(ContaFornecedor::where('order_id', $antigo->id)->first());
        $this->assertNull(ContaFornecedor::where('order_id', $semEmbalar->id)->first());
    }

    public function test_cores_deposito_zion_e_prejuizo(): void
    {
        $p = $this->produto(20);
        $pago = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'T1', [[$p, 2]], 100);
        $perda = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'T2', [[$p, 2]], 50);
        $devolucao = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, 'M1', [[$p, 2]], 100);
        $cancelado = $this->pedido(Order::ORIGIN_SHOPEE, 'S1', [[$p, 2]], 100, status: Order::STATUS_CANCELLED);
        $esperando = $this->pedido(Order::ORIGIN_SHOPEE, 'S2', [[$p, 2]], 100);

        $this->conta($pago, ['repasse_em' => '2026-12-19', 'repasse_valor' => 80]);
        $this->conta($perda, ['repasse_em' => '2026-12-19', 'repasse_valor' => 30]);
        $this->conta($devolucao, ['repasse_em' => '2026-12-19', 'repasse_valor' => 80]);
        $this->conta($cancelado);
        $this->conta($esperando);
        $this->conta(null, ['descricao' => 'cesto', 'custo' => 1272, 'retirado_em' => '2026-11-03', 'vence_em' => '2026-12-03']);
        MarketplaceReturn::create(['channel' => 'mercado_livre', 'order_id' => $devolucao->id, 'kind' => 'devolucao', 'situacao' => MarketplaceReturn::EM_TRANSITO, 'reason_label' => 'Não gostou']);

        $painel = app(ContaDoFornecedor::class)->painel(Carbon::parse('2026-12-14'), Carbon::parse('2026-12-14'));
        $linhas = collect($painel['dias'][0]['linhas'])->keyBy('pedido');

        $this->assertSame(ContaDoFornecedor::PAGAR, $linhas[$pago->id]['situacao']);
        $this->assertSame(ContaDoFornecedor::PAGAR, $linhas[$perda->id]['situacao']);
        $this->assertSame(ContaDoFornecedor::ESPERA, $linhas[$devolucao->id]['situacao']);
        $this->assertStringContainsString('Produto a caminho', $linhas[$devolucao->id]['motivo']);
        $this->assertSame(ContaDoFornecedor::ESPERA, $linhas[$cancelado->id]['situacao']);
        $this->assertSame(ContaDoFornecedor::ESPERANDO, $linhas[$esperando->id]['situacao']);
        $this->assertNotNull($linhas[$esperando->id]['previsao']);

        // Prejuízo: caiu 30 − Kicool 40 − DAS 2 = −12.
        $this->assertSame(-12.0, $linhas[$perda->id]['prejuizo']);
        $this->assertSame(-12.0, $painel['prejuizo']['mes']);

        // Valor do dia: caiu 110, Kicool 80, DAS 6, Zion = 100 fixo do dia (3100 ÷ 31) + 2% de 150 = 103, Cora = 110 − 80 − 6 − 103.
        $dep = $painel['dias'][0]['deposito'];
        $this->assertSame([110.0, 80.0, 6.0, 100.0, 3.0, 103.0, -79.0], [$dep['caiu'], $dep['kicool'], $dep['imposto'], $dep['zion_fixo'], $dep['zion_percentual'], $dep['zion'], $dep['cora']]);

        // Aberto (segunda): verdes de qualquer dia, incluindo o cesto com prazo vencido.
        $this->assertSame(80.0 + 1272.0, $painel['aberto']['pagar']);
        $this->assertSame(80.0, $painel['aberto']['espera']);
        $this->assertSame(40.0, $painel['aberto']['esperando']);
    }

    public function test_tela_filtra_por_dia_e_acoes_pagar_desfazer_devolver(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $p = $this->produto(20);
        $verde = $this->conta($this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'T1', [[$p, 2]]), ['repasse_em' => '2026-12-19', 'repasse_valor' => 80]);
        $outroDia = $this->conta($this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'T2', [[$p, 2]]), ['retirado_em' => '2026-12-15', 'repasse_em' => '2026-12-19', 'repasse_valor' => 80]);
        $neutro = $this->conta($this->pedido(Order::ORIGIN_SHOPEE, 'S1', [[$p, 2]]));

        $this->actingAs($admin)->get('/admin/conta-fornecedor?dia=2026-12-14')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Financeiro/ContaFornecedor', false)
                ->where('filtro.dia', '2026-12-14')
                ->has('painel.dias', 1)
                ->where('painel.dias.0.dia', '2026-12-14')
                ->has('painel.dias.0.linhas', 2)
                ->where('painel.aberto.pagar', 40 + 40));

        $this->actingAs($admin)->get('/admin/conta-fornecedor')->assertOk()
            ->assertInertia(fn ($page) => $page->where('filtro.dia', '2026-12-21')->has('painel.dias', 0));
        $this->actingAs($admin)->get('/admin/conta-fornecedor?dia=2026-12-16&ver=semana')->assertOk()
            ->assertInertia(fn ($page) => $page->where('filtro.de', '2026-12-14')->has('painel.dias', 2));

        // "Paguei tudo" só marca as verdes.
        $this->actingAs($admin)->post('/admin/conta-fornecedor/pagar', ['ids' => [$verde->id, $neutro->id]])->assertRedirect();
        $this->assertNotNull($verde->fresh()->pago_fornecedor_em);
        $this->assertNull($neutro->fresh()->pago_fornecedor_em);

        $this->actingAs($admin)->post("/admin/conta-fornecedor/{$verde->id}/acao", ['acao' => 'desfazer_pago'])->assertRedirect();
        $this->assertNull($verde->fresh()->pago_fornecedor_em);

        $this->actingAs($admin)->post("/admin/conta-fornecedor/{$neutro->id}/acao", ['acao' => 'espera', 'motivo' => 'Cliente vai devolver'])->assertRedirect();
        $this->assertSame(ContaDoFornecedor::ESPERA, app(ContaDoFornecedor::class)->situacao($neutro->fresh()->load('order'))['situacao']);
        $this->actingAs($admin)->post("/admin/conta-fornecedor/{$neutro->id}/acao", ['acao' => 'devolvido'])->assertRedirect();
        $this->assertSame(ContaDoFornecedor::DEVOLVIDO, app(ContaDoFornecedor::class)->situacao($neutro->fresh()->load('order'))['situacao']);

        $this->actingAs($admin)->post("/admin/conta-fornecedor/{$outroDia->id}/acao", ['acao' => 'perda', 'valor' => 15, 'motivo' => 'Frete de volta'])->assertRedirect();
        $this->assertSame('15.00', $outroDia->fresh()->perda_extra);

        $this->actingAs($admin)->post('/admin/conta-fornecedor/zion', ['fixo_mensal' => 2500, 'percentual' => 3, 'base' => 'repasse'])->assertRedirect();
        $this->assertSame(['fixo_mensal' => 2500.0, 'percentual' => 3.0, 'base' => 'repasse'], Zion::config());
    }

    public function test_planilha_liga_itens_aos_pedidos_e_fecha_o_total(): void
    {
        $bomba = $this->produto(20);
        $lifting = $this->produto(6.4);
        $a = $this->pedido(Order::ORIGIN_SHOPEE, 'S1', [[$bomba, 2], [$lifting, 1]], embalado: '2026-12-07 15:00:00');
        $b = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'T1', [[$bomba, 1]], embalado: '2026-12-08 10:00:00');
        $sobra = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'T2', [[$this->produto(99), 1]], embalado: '2026-12-07 10:00:00');
        $antigo = $this->conta(null, ['retirado_em' => '2026-11-30', 'custo' => 500, 'origem' => 'automatico']);

        $csv = tempnam(sys_get_temp_dir(), 'kicool');
        file_put_contents($csv, "data,item,qtd,valor,total,produtos,vence_em\n"
            ."2026-11-03,cesto bambu,2,26.5,53,,2026-12-03\n"
            ."2026-12-07,bomba bivolt,4,21,84,{$bomba->id},\n"
            ."2026-12-07,lifting,2,3.2,6.4,{$lifting->id}x2,\n");

        $this->artisan('fornecedor:planilha', ['arquivo' => $csv, '--quitar-antes' => '2026-12-07'])->assertSuccessful();

        $this->assertSame('48.40', ContaFornecedor::where('order_id', $a->id)->value('custo'));      // 2 × 21 + 1 kit × 6,40
        $this->assertSame('21.00', ContaFornecedor::where('order_id', $b->id)->value('custo'));      // embalou no dia seguinte
        $this->assertSame('2026-12-07', ContaFornecedor::where('order_id', $b->id)->first()->retirado_em->toDateString());
        $this->assertNull(ContaFornecedor::where('order_id', $sobra->id)->first());
        $semPedido = ContaFornecedor::whereNull('order_id')->where('origem', 'planilha')->get();
        $this->assertCount(2, $semPedido);                                                          // cesto + 1 bomba que sobrou
        $this->assertEqualsWithDelta(53 + 84 + 6.4, (float) ContaFornecedor::where('origem', 'planilha')->sum('custo'), 0.001);
        $this->assertNotNull($antigo->fresh()->pago_fornecedor_em);

        // Rodar de novo não duplica.
        $this->artisan('fornecedor:planilha', ['arquivo' => $csv])->assertFailed();
    }

    public function test_linha_ja_paga_liga_os_pedidos_e_fica_fora_da_divida(): void
    {
        $maleta = $this->produto(330);
        $bomba = $this->produto(20);
        $pago = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'T9', [[$maleta, 2]], embalado: '2026-12-07 11:00:00');
        $aberto = $this->pedido(Order::ORIGIN_SHOPEE, 'S9', [[$bomba, 1]], embalado: '2026-12-07 12:00:00');

        $csv = tempnam(sys_get_temp_dir(), 'kicool');
        file_put_contents($csv, "data,item,qtd,valor,total,produtos,vence_em,pago\n"
            ."2026-12-07,bomba,1,21,21,{$bomba->id},,\n"
            ."2026-12-07,maleta 85 (já paga),2,330,660,{$maleta->id},,1\n");

        $this->artisan('fornecedor:planilha', ['arquivo' => $csv])->assertSuccessful();

        $contaPaga = ContaFornecedor::where('order_id', $pago->id)->first();
        $this->assertSame('660.00', $contaPaga->custo);
        $this->assertNotNull($contaPaga->pago_fornecedor_em);
        $this->assertNull(ContaFornecedor::where('order_id', $aberto->id)->first()->pago_fornecedor_em);
        $this->assertEqualsWithDelta(21, (float) ContaFornecedor::whereNull('pago_fornecedor_em')->sum('custo'), 0.001);
    }

    public function test_aviso_de_segunda(): void
    {
        Mail::fake();
        config(['loja.email_relatorios' => 'dono@example.com']);
        $p = $this->produto(20);
        $this->conta($this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'T1', [[$p, 2]]), ['repasse_em' => '2026-12-19', 'repasse_valor' => 80]);
        $this->conta($this->pedido(Order::ORIGIN_SHOPEE, 'S1', [[$p, 2]]), ['espera_motivo' => 'Devolução combinada']);

        $this->artisan('fornecedor:segunda')->assertSuccessful();

        Mail::assertSent(ContaDoFornecedorDaSegunda::class, fn ($mail) => $mail->aberto['pagar'] === 40.0 && $mail->aberto['espera'] === 40.0);
        $texto = AvisarContaFornecedorSegunda::texto(app(ContaDoFornecedor::class)->aberto(today()->subDays(7), today()->subDay()));
        $this->assertStringContainsString('Pague R$ 40,00 à Kicool', $texto);
        $this->assertStringContainsString('Em espera: R$ 40,00', $texto);
        $this->assertStringContainsString('para a Cora', $texto);
        $html = (new ContaDoFornecedorDaSegunda(app(ContaDoFornecedor::class)->aberto()))->render();
        $this->assertStringContainsString('Transfira do C6 para a Cora', $html);
    }

    public function test_soma_da_segunda_acumula_por_dia_e_zera_quando_paga(): void
    {
        Carbon::setTestNow('2026-12-23 23:40:00'); // quarta
        $p = $this->produto(20);
        $atrasado = $this->conta($this->pedido(Order::ORIGIN_MERCADO_LIVRE, 'M1', [[$p, 1]]), ['custo' => 50, 'repasse_em' => '2026-12-15', 'repasse_valor' => 90]);
        $terca = $this->conta($this->pedido(Order::ORIGIN_MERCADO_LIVRE, 'M2', [[$p, 1]]), ['custo' => 30, 'repasse_em' => '2026-12-22', 'repasse_valor' => 80]);
        $quarta = $this->conta($this->pedido(Order::ORIGIN_SHOPEE, 'S3', [[$p, 1]]), ['custo' => 20, 'repasse_em' => '2026-12-23', 'repasse_valor' => 70]);
        $this->conta($this->pedido(Order::ORIGIN_SHOPEE, 'S4', [[$p, 1]]), ['custo' => 11]);                                   // aguardando
        $this->conta($this->pedido(Order::ORIGIN_SHOPEE, 'S5', [[$p, 1]]), ['custo' => 7, 'espera_motivo' => 'Devolução']); // em espera
        Setting::set(ContaDoFornecedor::CHAVE_ATUALIZADO, '2026-12-23 23:30:00');

        $s = app(ContaDoFornecedor::class)->segunda();
        $this->assertSame('2026-12-28', $s['segunda']);
        $this->assertSame('2026-12-21', $s['desde']);
        $this->assertSame(100.0, $s['pagar']);
        $this->assertSame(50.0, $s['atrasado']['valor']);
        $this->assertSame(['2026-12-21', '2026-12-22', '2026-12-23'], array_column($s['dias'], 'dia'));
        $this->assertSame([0.0, 30.0, 20.0], array_column($s['dias'], 'valor'));
        $this->assertSame('Shopee', $s['dias'][2]['canais'][0]['canal']);
        $this->assertSame(11.0, $s['esperando']);
        $this->assertSame(7.0, $s['espera']);
        $this->assertNotNull($s['atualizado_em']);

        // O aviso de segunda usa o mesmo número e mostra a soma de cada dia.
        $texto = AvisarContaFornecedorSegunda::texto(['segunda' => $s] + app(ContaDoFornecedor::class)->aberto() + ['pagar' => $s['pagar']]);
        $this->assertStringContainsString('Pague R$ 100,00', $texto);
        $this->assertStringContainsString('Ter 22/12: +R$ 30,00', $texto);

        // Pagou na segunda: a soma zera e a semana nova começa.
        Carbon::setTestNow('2026-12-28 10:00:00');
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->get('/admin/conta-fornecedor')->assertOk()
            ->assertInertia(fn ($page) => $page->where('segunda.pagar', 100)->where('segunda.segunda', '2026-12-28'));
        $this->actingAs($admin)->post('/admin/conta-fornecedor/pagar', ['ids' => [$atrasado->id, $terca->id, $quarta->id]])->assertRedirect();
        $this->assertSame(0.0, app(ContaDoFornecedor::class)->segunda()['pagar']);
        $this->assertSame('2027-01-04', app(ContaDoFornecedor::class)->segunda(Carbon::parse('2026-12-29'))['segunda']);
    }

    public function test_rodada_da_noite_chama_os_passos_e_grava_a_hora(): void
    {
        $this->assertSame(['mercadopago:liberacoes', 'mercadopago:conciliar', 'shopee:conciliar', 'fornecedor:registrar', 'fornecedor:repasses'],
            array_column(AtualizarContaFornecedor::PASSOS, 0));
        $this->artisan('fornecedor:repasses')->assertSuccessful();
        $this->assertSame('2026-12-21 09:00:00', Setting::get(ContaDoFornecedor::CHAVE_ATUALIZADO));
    }
}
