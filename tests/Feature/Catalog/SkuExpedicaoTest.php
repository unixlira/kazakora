<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CanonicoDeExpedicao;
use App\Modules\Catalog\Support\ComposicaoKit;
use App\Modules\Catalog\Support\SkuDeExpedicao;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Support\ItemDeExpedicao;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * SKU de expedição (pedido do Lira 21/12/2026: "tem sku diferente no
 * korasync... mesmo que diferentes marketplaces deve seguir corretamente
 * para a expedição"; pedido #6111, ring light embalado como máquina de
 * algodão doce por causa de dois SKUs "ML-MLB…" quase iguais).
 */
class SkuExpedicaoTest extends TestCase
{
    use RefreshDatabase;

    private function pedido(string $origem, Product $produto, string $titulo, int $quantidade = 1): Order
    {
        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $order = Order::create([
            'user_id' => $user->id, 'status' => Order::STATUS_PAID, 'origin' => $origem,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => 100, 'total' => 100,
        ]);
        $order->items()->create(['product_id' => $produto->id, 'product_name' => $titulo, 'product_price' => 100, 'quantity' => $quantidade, 'subtotal' => 100]);

        return $order;
    }

    private function cardDaFila(Order $order): array
    {
        $res = $this->withHeaders(['Authorization' => 'Bearer test-print-agent-token'])->getJson('/api/print-agent/dashboard/queue')->assertOk();
        $card = collect($res->json('queue'))->merge($res->json('out_of_stock'))->firstWhere('id', $order->id);
        $this->assertNotNull($card);

        return $card['products'][0];
    }

    private function algodaoDoce(): array
    {
        $canonico = Product::factory()->create([
            'sku' => 'COZ-MAQ-LCK-SOR-0001',
            'name' => 'Algodão Doce de Festa em Casa: Máquina de Algodão Doce Elétrica Portátil',
            'nome_interno' => 'Máquina de Algodão Doce Elétrica Portátil para Festa Infantil',
            'color' => 'sortido',
            'stock' => 10,
        ]);
        $duplicado = Product::factory()->create([
            'sku' => 'ML-MLB5458652675',
            'name' => 'Máquina De Algodão Doce Elétrica Portátil Para Festa Infanti Rosa 110v',
            'nome_interno' => null,
            'color' => 'Rosa',
            'stock' => 4,
            'expedicao_produto_id' => $canonico->id,
        ]);

        return [$canonico, $duplicado];
    }

    public function test_mesmo_item_de_canais_diferentes_sai_com_o_mesmo_sku_nome_e_produto_na_fila(): void
    {
        [$canonico, $duplicado] = $this->algodaoDoce();
        $doMl = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, $duplicado, 'Máquina De Algodão Doce Elétrica Portátil Para Festa Infanti Rosa 110v');
        $daShopee = $this->pedido(Order::ORIGIN_SHOPEE, $canonico, 'Máquina de Algodão Doce Elétrica Portátil para Festa Infantil - 220V');

        $ml = $this->cardDaFila($doMl);
        $shopee = $this->cardDaFila($daShopee);

        foreach ([$ml, $shopee] as $item) {
            $this->assertSame('COZ-MAQ-LCK-SOR-0001', $item['sku']);
            $this->assertSame('Máquina de Algodão Doce Elétrica Portátil para Festa Infantil', $item['name']);
            $this->assertSame($canonico->id, $item['product_id']);
            $this->assertFalse($item['sku_provisorio']);
        }
        // O cadastro do anúncio e o título do canal continuam à mão.
        $this->assertSame($duplicado->id, $ml['produto_do_anuncio_id']);
        $this->assertSame('ML-MLB5458652675', $ml['sku_do_anuncio']);
        $this->assertStringContainsString('Rosa 110v', $ml['titulo_canal']);
    }

    public function test_sku_automatico_de_anuncio_chega_como_provisorio_e_a_etiqueta_nao_estampa_ml_mlb(): void
    {
        $ringLight = Product::factory()->create(['sku' => 'ML-MLB7217644920-asdI', 'name' => 'Ring Light Completo Iluminador Portátil Tripé 2.10 Metros 127v Preto Rgb', 'nome_interno' => null, 'stock' => 5]);
        $order = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, $ringLight, $ringLight->name);

        $item = $this->cardDaFila($order);
        $this->assertTrue($item['sku_provisorio']);
        $this->assertSame(ItemDeExpedicao::AVISO_PROVISORIO, $item['sku']);
        $this->assertSame('Ring Light Completo Iluminador Portátil Tripé 2.10 Metros 127v Preto Rgb', $item['name']);

        $rotulo = ItemDeExpedicao::rotuloEtiqueta($order->items()->with('product')->first());
        $this->assertStringStartsWith('CONFERIR RING LIGHT', $rotulo);
        $this->assertStringNotContainsString('MLB', $rotulo);

        // Com SKU legível de expedição, sai ele.
        $ringLight->forceFill(['sku_expedicao' => 'ELE-RIN-LIG-PRE-RGB-0001'])->save();
        $this->assertSame('ELE-RIN-LIG-PRE-RGB-0001', ItemDeExpedicao::rotuloEtiqueta($order->items()->with('product')->first()));
        $this->assertSame('ELE-RIN-LIG-PRE-RGB-0001', $this->cardDaFila($order)['sku']);
    }

    public function test_kit_e_nome_vem_do_canonico_e_variacao_continua_do_item(): void
    {
        $canonico = Product::factory()->create(['sku' => 'KIT-PF48V-CHAVEHIDR8EM1', 'nome_interno' => 'Parafusadeira 48V + Chave de Pia',
            'kit_itens' => [['nome' => 'Parafusadeira 48V', 'quantidade' => 1], ['nome' => 'Chave de Pia 8 em 1', 'quantidade' => 1]]]);
        $copia = Product::factory()->create(['sku' => 'KIT-PF48V-CHAVEHIDR8EM1-KZ', 'kit_itens' => null, 'expedicao_produto_id' => $canonico->id]);

        $this->assertSame([['nome' => 'Parafusadeira 48V', 'quantidade' => 2], ['nome' => 'Chave de Pia 8 em 1', 'quantidade' => 2]], ComposicaoKit::itens($copia, 2));
        $this->assertSame('KIT-PF48V-CHAVEHIDR8EM1', $copia->skuDeExpedicao());
        $this->assertSame('Parafusadeira 48V + Chave de Pia', $copia->nomeDeExpedicao());
    }

    public function test_canonico_excluido_ou_ciclo_nunca_deixa_a_fila_sem_produto(): void
    {
        $a = Product::factory()->create(['sku' => 'AAA-0001']);
        $b = Product::factory()->create(['sku' => 'BBB-0001', 'expedicao_produto_id' => $a->id]);
        $a->forceFill(['expedicao_produto_id' => $b->id])->save();

        $this->assertContains(Product::find($b->id)->paraExpedicao()->id, [$a->id, $b->id]);

        $c = Product::factory()->create(['sku' => 'CCC-0001']);
        $d = Product::factory()->create(['sku' => 'DDD-0001', 'expedicao_produto_id' => $c->id]);
        $c->delete();
        $this->assertSame($d->id, Product::find($d->id)->paraExpedicao()->id);
    }

    public function test_auto_import_liga_ao_canonico_quando_o_titulo_ja_vendeu_em_outro_cadastro(): void
    {
        $canonico = Product::factory()->create(['sku' => 'COZ-MAQ-LCK-SOR-0001', 'nome_interno' => 'Máquina de Algodão Doce', 'color' => 'sortido']);
        $this->pedido(Order::ORIGIN_MERCADO_LIVRE, $canonico, 'Máquina De Algodão Doce Elétrica Portátil Para Festa Infanti Rosa 110v');
        $novo = Product::factory()->create(['sku' => 'ML-MLB5458652675', 'name' => 'Máquina De Algodão Doce Elétrica Portátil Para Festa Infanti Rosa 110v', 'nome_interno' => null, 'color' => 'Rosa']);
        $outro = Product::factory()->create(['sku' => 'ML-MLB999', 'name' => 'Produto Que Ninguém Vendeu', 'nome_interno' => null]);

        $this->assertSame($canonico->id, app(CanonicoDeExpedicao::class)->ligarSeCerto($novo, 'teste')?->id);
        $this->assertSame($canonico->id, $novo->fresh()->expedicao_produto_id);
        $this->assertNull(app(CanonicoDeExpedicao::class)->ligarSeCerto($outro, 'teste'));
        $this->assertNull($outro->fresh()->expedicao_produto_id);
    }

    public function test_sku_legivel_proposto_no_padrao_dos_produtos_antigos(): void
    {
        $this->assertTrue(SkuDeExpedicao::automatico('ML-MLB7217644920-asdI'));
        $this->assertTrue(SkuDeExpedicao::automatico('SHOPEE-58221385186'));
        $this->assertFalse(SkuDeExpedicao::automatico('COZ-MAQ-LCK-SOR-0001'));

        $p = Product::factory()->create(['sku' => 'ML-MLB7217644920', 'name' => 'Ring Light Completo Iluminador Portátil', 'nome_interno' => null, 'color' => 'Preto', 'variation' => null]);
        $sku = app(SkuDeExpedicao::class)->propor($p);
        $this->assertMatchesRegularExpression('/^([A-Z0-9]+-)*RIN-LIG-PRE-0001$/', $sku);
        $this->assertNotSame($sku, app(SkuDeExpedicao::class)->propor($p, [$sku]));
    }

    public function test_comando_seco_nao_grava_e_o_normal_liga_os_grupos_da_auditoria(): void
    {
        Product::factory()->create(['id' => 185, 'sku' => 'COZ-MAQ-LCK-SOR-0001']);
        Product::factory()->create(['id' => 804, 'sku' => 'ML-MLB5458652675']);
        Product::factory()->create(['id' => 805, 'sku' => 'ML-MLB7217644920', 'name' => 'Ring Light Completo Iluminador Portátil Tripé', 'nome_interno' => null, 'is_active' => true]);
        Product::factory()->create(['id' => 807, 'sku' => 'OUTRO-SKU-0001']);

        $this->artisan('produtos:unificar-expedicao', ['--seco' => true])->assertSuccessful();
        $this->assertNull(Product::find(804)->expedicao_produto_id);
        $this->assertNull(Product::find(805)->sku_expedicao);

        $this->artisan('produtos:unificar-expedicao')->assertSuccessful();
        $this->assertSame(185, Product::find(804)->expedicao_produto_id);
        // SKU mudou desde a auditoria: não liga.
        $this->assertNull(Product::find(807)->expedicao_produto_id);
        // Canônico com SKU automático ganha SKU legível; o sku original fica.
        $this->assertSame('ML-MLB7217644920', Product::find(805)->sku);
        $this->assertFalse(SkuDeExpedicao::automatico(Product::find(805)->sku_expedicao));

        // Idempotente.
        $this->artisan('produtos:unificar-expedicao')->assertSuccessful();
        $this->assertSame(185, Product::find(804)->expedicao_produto_id);
    }

    public function test_tela_mostra_pendencia_e_liga_ao_canonico(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $canonico = Product::factory()->create(['sku' => 'ELE-RIN-LIG-0001', 'nome_interno' => 'Ring Light Completo Iluminador Portátil Tripé', 'is_active' => true]);
        $auto = Product::factory()->create(['sku' => 'ML-MLB7217644920-asdI', 'name' => 'Ring Light Completo Iluminador Portátil Tripé 127v', 'nome_interno' => null, 'is_active' => false]);
        $this->pedido(Order::ORIGIN_MERCADO_LIVRE, $auto, $auto->name);

        $this->actingAs($admin)->get('/admin/sku-expedicao')->assertOk()->assertInertia(fn ($page) => $page
            ->component('Admin/Products/SkuExpedicao', false)
            ->where('secoes.sku_automatico.0.id', $auto->id)
            ->where('secoes.sku_automatico.0.provisorio', true)
            ->where('secoes.sku_automatico.0.em_aberto', 1)
            ->where('secoes.sku_automatico.0.parecidos.0.id', $canonico->id));

        $this->actingAs($admin)->post("/admin/sku-expedicao/{$auto->id}/ligar", ['canonico_id' => $canonico->id])->assertRedirect();
        $this->assertSame($canonico->id, $auto->fresh()->expedicao_produto_id);

        $this->actingAs($admin)->get('/admin/sku-expedicao')->assertOk()->assertInertia(fn ($page) => $page
            ->where('secoes.sku_automatico', [])
            ->where('secoes.ligados.0.canonico.id', $canonico->id)
            ->where('secoes.ligados.0.duplicados.0.id', $auto->id));

        $this->actingAs($admin)->post("/admin/sku-expedicao/{$auto->id}/desligar")->assertRedirect();
        $this->assertNull($auto->fresh()->expedicao_produto_id);
    }
}
