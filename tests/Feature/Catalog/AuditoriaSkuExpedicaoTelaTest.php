<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\SkuExpedicaoDecisao;
use App\Modules\Catalog\Support\AuditoriaSkuExpedicao;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Marketplace\Models\ProductChannelListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Tela Produtos › SKU de expedição com a auditoria ao vivo (Lira 21/12/2026:
 * "não quero planilha, quero na tela do admin"). Uma seção por tipo de
 * problema, ação na linha, decisão gravada e log de auditoria.
 */
class AuditoriaSkuExpedicaoTelaTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function pedido(string $origem, ?Product $produto, string $titulo, array $item = [], array $pedido = []): Order
    {
        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $order = Order::create([
            'user_id' => $user->id, 'status' => Order::STATUS_PAID, 'origin' => $origem,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => 100, 'total' => 100, ...$pedido,
        ]);
        $order->items()->create(['product_id' => $produto?->id, 'product_name' => $titulo, 'product_price' => 100, 'quantity' => 1, 'subtotal' => 100, ...$item]);

        return $order;
    }

    private function secoes(): array
    {
        return app(AuditoriaSkuExpedicao::class)->secoes();
    }

    public function test_tela_traz_as_secoes_com_contagem_e_o_menu_mostra_o_total(): void
    {
        $auto = Product::factory()->create(['sku' => 'ML-MLB111', 'name' => 'Lanterna Tática Recarregável Zoom', 'is_active' => true]);
        $this->pedido(Order::ORIGIN_MERCADO_LIVRE, $auto, $auto->name);

        $this->actingAs($this->admin)->get('/admin/sku-expedicao')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Products/SkuExpedicao', false)
            ->has('secoes.duvidosos')->has('secoes.variacao')->has('secoes.kits')->has('secoes.anuncio_errado')
            ->has('secoes.variacao_solta')->has('secoes.sem_produto')->has('secoes.produto_excluido')->has('secoes.ligados')
            ->where('secoes.contagem.sku_automatico', 1)
            ->where('secoes.total', fn ($t) => $t >= 1)
            ->where('sidebarBadges.skuExpedicao', fn ($t) => $t >= 1));
    }

    public function test_duvidoso_sim_liga_e_nao_grava_decisao_e_some(): void
    {
        $a = Product::factory()->create(['sku' => 'ELE-LAN-CAB-0001', 'name' => 'Lanterna de Cabeça T6 Recarregável', 'cost_price' => 20, 'is_active' => true]);
        $b = Product::factory()->create(['sku' => 'ML-MLB222', 'name' => 'Lanterna de Cabeça T6 Recarregável Zoom', 'cost_price' => 20, 'is_active' => true]);
        $this->pedido(Order::ORIGIN_MERCADO_LIVRE, $b, $b->name);

        $par = collect($this->secoes()['duvidosos'])->firstWhere('outro.id', $b->id);
        $this->assertNotNull($par, 'par parecido aparece ao vivo');
        $this->assertSame($a->id, $par['canonico']['id']);

        $this->actingAs($this->admin)->post('/admin/sku-expedicao/nao-sao-o-mesmo', ['chave' => $par['chave']])->assertRedirect();
        $this->assertDatabaseHas('sku_expedicao_decisoes', ['chave' => $par['chave'], 'decisao' => 'nao_sao_o_mesmo', 'user_id' => $this->admin->id]);
        $this->assertNull(collect($this->secoes()['duvidosos'])->firstWhere('chave', $par['chave']));
        $this->assertTrue(AuditLog::query()->where('entity', 'SkuExpedicaoDecisao')->exists());

        SkuExpedicaoDecisao::query()->delete();
        $this->actingAs($this->admin)->post("/admin/sku-expedicao/{$b->id}/ligar", ['canonico_id' => $a->id])->assertRedirect();
        $this->assertSame($a->id, $b->fresh()->expedicao_produto_id);
        $this->assertNull(collect($this->secoes()['duvidosos'])->firstWhere('outro.id', $b->id));
    }

    public function test_sku_automatico_salva_o_sku_editado(): void
    {
        $auto = Product::factory()->create(['sku' => 'SHOPEE-999', 'name' => 'Garrafa Térmica Inox 1 Litro', 'is_active' => true]);
        $sugestao = collect($this->secoes()['sku_automatico'])->firstWhere('id', $auto->id)['sugestao'];
        $this->assertDoesNotMatchRegularExpression('/^SHOPEE-/', $sugestao);

        $this->actingAs($this->admin)->post("/admin/sku-expedicao/{$auto->id}/sku", ['sku' => 'CAS-GAR-TER-INO-0001'])->assertRedirect();
        $this->assertSame('CAS-GAR-TER-INO-0001', $auto->fresh()->sku_expedicao);
        $this->assertNull(collect($this->secoes()['sku_automatico'])->firstWhere('id', $auto->id));
        $this->assertTrue(AuditLog::query()->where('entity', 'Product')->where('entity_id', $auto->id)->exists());
    }

    public function test_variacao_divergente_mostra_pedido_aberto_e_anuncio_certo_religa_a_variacao_irma(): void
    {
        $pai = Product::factory()->create(['sku' => 'CAS-PUF-0001', 'name' => 'Puff Organizador', 'color' => null]);
        $transp = Product::factory()->create(['sku' => 'CAS-PUF-TRA-0001', 'name' => 'Puff Organizador Transparente', 'color' => 'Transparente', 'parent_product_id' => $pai->id]);
        $branco = Product::factory()->create(['sku' => 'CAS-PUF-BRA-0001', 'name' => 'Puff Organizador Branco', 'color' => 'Branco', 'parent_product_id' => $pai->id]);
        ProductChannelListing::create(['product_id' => $transp->id, 'channel' => Order::ORIGIN_SHOPEE, 'external_id' => '555', 'external_model_id' => '777', 'is_enabled' => true, 'status' => ProductChannelListing::STATUS_PUBLISHED]);
        $order = $this->pedido(Order::ORIGIN_SHOPEE, $transp, 'Puff Organizador', ['external_item_id' => '555', 'external_model_id' => '777', 'variacao_canal' => 'Cor: Branco']);

        $v = collect($this->secoes()['variacao'])->firstWhere('produto.id', $transp->id);
        $this->assertNotNull($v);
        $this->assertSame($order->id, $v['abertos'][0]['id']);
        $this->assertSame($branco->id, $v['irma']['id']);

        $this->actingAs($this->admin)->post("/admin/sku-expedicao/{$transp->id}/variacao", [
            'chave' => $v['chave'], 'certo' => 'anuncio', 'cor' => $v['cor_anuncio'], 'anuncios' => $v['anuncios'],
        ])->assertRedirect()->assertSessionHas('success');

        $this->assertSame($branco->id, $order->items()->first()->product_id);
        $this->assertSame($branco->id, ProductChannelListing::query()->where('external_id', '555')->value('product_id'));
        $this->assertTrue(AuditLog::query()->where('entity', 'OrderItem')->exists());
        $this->assertNull(collect($this->secoes()['variacao'])->firstWhere('chave', $v['chave']));
    }

    public function test_variacao_cadastro_certo_so_grava_a_decisao(): void
    {
        $p = Product::factory()->create(['sku' => 'CAS-COP-0001', 'name' => 'Copo Térmico', 'color' => 'Preto']);
        $this->pedido(Order::ORIGIN_MERCADO_LIVRE, $p, 'Copo Térmico', ['variacao_canal' => 'Cor: Azul']);
        $v = collect($this->secoes()['variacao'])->firstWhere('produto.id', $p->id);

        $this->actingAs($this->admin)->post("/admin/sku-expedicao/{$p->id}/variacao", ['chave' => $v['chave'], 'certo' => 'cadastro'])->assertRedirect();
        $this->assertSame('Preto', $p->fresh()->color);
        $this->assertSame([], $this->secoes()['variacao']);
    }

    public function test_kit_sem_composicao_salva_kit_itens_e_some(): void
    {
        $peca = Product::factory()->create(['sku' => 'BRI-CAR-0001', 'name' => 'Carrinho Fricção', 'is_active' => true]);
        $kit = Product::factory()->create(['sku' => 'BRI-CAR-KIT-0001', 'name' => 'Kit 2 Carrinhos Fricção', 'kit_itens' => null, 'is_active' => true]);
        $this->assertNotNull(collect($this->secoes()['kits'])->firstWhere('id', $kit->id));

        $this->actingAs($this->admin)->post("/admin/sku-expedicao/{$kit->id}/kit", ['itens' => [['product_id' => $peca->id, 'quantidade' => 2]]])->assertRedirect();
        $this->assertSame(2, $kit->fresh()->kit_itens[0]['quantidade']);
        $this->assertSame($peca->id, $kit->fresh()->kit_itens[0]['product_id']);
        $this->assertNull(collect($this->secoes()['kits'])->firstWhere('id', $kit->id));

        $outro = Product::factory()->create(['sku' => 'BRI-KIT-0002', 'name' => 'Kit Pintura Infantil', 'is_active' => true]);
        $this->actingAs($this->admin)->post("/admin/sku-expedicao/{$outro->id}/kit", ['nao_e_kit' => true])->assertRedirect();
        $this->assertNull(collect($this->secoes()['kits'])->firstWhere('id', $outro->id));
    }

    public function test_anuncio_no_produto_errado_troca_o_vinculo_e_os_pedidos_abertos(): void
    {
        $saboneteira = Product::factory()->create(['sku' => 'CAS-SAB-0001', 'name' => 'Saboneteira Dispenser Banheiro', 'is_active' => true]);
        $organizador = Product::factory()->create(['sku' => 'CAS-ORG-PIA-0001', 'name' => 'Organizador De Pia Cozinha Escorredor Esponja', 'is_active' => true]);
        ProductChannelListing::create(['product_id' => $saboneteira->id, 'channel' => Order::ORIGIN_TIKTOK_SHOP, 'external_id' => 'TT1', 'is_enabled' => true, 'status' => ProductChannelListing::STATUS_PUBLISHED]);
        $aberto = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, $saboneteira, 'Organizador De Pia Cozinha Escorredor Esponja Detergente', ['external_item_id' => 'TT1']);
        $embalado = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, $saboneteira, 'Organizador De Pia Cozinha Escorredor Esponja Detergente', ['external_item_id' => 'TT1'], ['packed_at' => now()]);

        $a = collect($this->secoes()['anuncio_errado'])->firstWhere('anuncio', 'TT1');
        $this->assertNotNull($a);
        $this->assertSame($organizador->id, $a['sugerido']['id']);

        $this->actingAs($this->admin)->post('/admin/sku-expedicao/anuncio', [
            'chave' => $a['chave'], 'canal' => $a['canal'], 'anuncio' => 'TT1', 'de' => $saboneteira->id, 'para' => $organizador->id,
        ])->assertRedirect();

        $this->assertSame($organizador->id, ProductChannelListing::query()->where('external_id', 'TT1')->value('product_id'));
        $this->assertSame($organizador->id, $aberto->items()->first()->product_id);
        $this->assertSame($saboneteira->id, $embalado->items()->first()->product_id, 'pedido embalado é histórico');
        $this->assertSame([], $this->secoes()['anuncio_errado']);
    }

    public function test_produto_solto_do_mesmo_anuncio_vira_variacao(): void
    {
        $pai = Product::factory()->create(['sku' => 'ELE-POW-0001', 'name' => 'Power Bank 10000mAh', 'is_active' => true]);
        $preto = Product::factory()->create(['sku' => 'ELE-POW-PRE-0001', 'name' => 'Power Bank 10000mAh Preto', 'color' => 'Preto', 'parent_product_id' => $pai->id]);
        $rosa = Product::factory()->create(['sku' => 'SHOPEE-58265381152', 'name' => 'Power Bank 10000mAh Rosa', 'color' => 'Rosa', 'is_active' => true]);
        ProductChannelListing::create(['product_id' => $preto->id, 'channel' => 'shopee', 'external_id' => '582', 'external_model_id' => '1', 'is_enabled' => true, 'status' => ProductChannelListing::STATUS_PUBLISHED]);
        ProductChannelListing::create(['product_id' => $rosa->id, 'channel' => 'shopee', 'external_id' => '582', 'external_model_id' => '2', 'is_enabled' => true, 'status' => ProductChannelListing::STATUS_PUBLISHED]);

        $v = collect($this->secoes()['variacao_solta'])->firstWhere('produto.id', $rosa->id);
        $this->assertNotNull($v);
        $this->assertSame($pai->id, $v['pai']['id']);

        $this->actingAs($this->admin)->post("/admin/sku-expedicao/{$rosa->id}/variacao-de", ['pai_id' => $pai->id, 'chave' => $v['chave']])->assertRedirect();
        $this->assertSame($pai->id, $rosa->fresh()->parent_product_id);
        $this->assertSame([], $this->secoes()['variacao_solta']);
    }

    public function test_item_sem_produto_e_produto_excluido_ligam_ao_produto_escolhido(): void
    {
        $certo = Product::factory()->create(['sku' => 'CAS-BAL-0001', 'name' => 'Balança Digital Cozinha', 'is_active' => true]);
        $semProduto = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, null, 'Balança Digital 10kg');
        $velho = Product::factory()->create(['sku' => 'CAS-BAL-OLD', 'name' => 'Balança velha']);
        $comExcluido = $this->pedido(Order::ORIGIN_SHOPEE, $velho, 'Balança Digital');
        $velho->delete();

        $secoes = $this->secoes();
        $this->assertSame($semProduto->items()->first()->id, $secoes['sem_produto'][0]['item_id']);
        $this->assertSame($comExcluido->items()->first()->id, $secoes['produto_excluido'][0]['item_id']);

        foreach ([$semProduto, $comExcluido] as $order) {
            $item = $order->items()->first();
            $this->actingAs($this->admin)->post("/admin/sku-expedicao/item/{$item->id}/produto", ['product_id' => $certo->id])->assertRedirect();
            $this->assertSame($certo->id, $item->fresh()->product_id);
        }
        $secoes = $this->secoes();
        $this->assertSame([], $secoes['sem_produto']);
        $this->assertSame([], $secoes['produto_excluido']);
    }

    public function test_quem_so_ve_nao_grava(): void
    {
        $p = Product::factory()->create(['sku' => 'ML-MLB333', 'is_active' => true]);
        $cliente = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $this->actingAs($cliente)->post("/admin/sku-expedicao/{$p->id}/sku", ['sku' => 'ABC-0001'])->assertStatus(403);
        $this->assertNull($p->fresh()->sku_expedicao);
    }
}
