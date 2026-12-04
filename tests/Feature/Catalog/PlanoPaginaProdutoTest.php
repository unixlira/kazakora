<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Review;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Plano da página de produto (pedido do Lira 04/12/2026): preço "de" do CDC e origem das avaliações. */
class PlanoPaginaProdutoTest extends TestCase
{
    use RefreshDatabase;

    public function test_com_a_regra_sem_preco_anterior_nao_ha_de_nem_desconto(): void
    {
        $produto = Product::factory()->create(['price' => 300, 'discount_amount' => 100, 'regra_preco_anterior' => true]);

        $this->assertFalse($produto->has_discount);
        $this->assertNull($produto->preco_de);
    }

    public function test_com_a_regra_o_de_e_o_preco_anterior_dos_ultimos_90_dias(): void
    {
        $produto = Product::factory()->create(['price' => 300, 'discount_amount' => 100, 'regra_preco_anterior' => true,
            'preco_anterior' => 499.9, 'preco_anterior_data' => now()->subDays(30)->toDateString()]);
        $this->assertTrue($produto->has_discount);
        $this->assertSame(499.9, $produto->preco_de);

        $produto->update(['preco_anterior_data' => now()->subDays(120)->toDateString()]);
        $this->assertNull($produto->fresh()->preco_de);
    }

    public function test_sem_a_regra_o_de_continua_como_antes(): void
    {
        $produto = Product::factory()->create(['price' => 300, 'discount_amount' => 100]);

        $this->assertTrue($produto->has_discount);
        $this->assertNotNull($produto->preco_de);
    }

    public function test_avaliacao_sem_origem_fica_fora_e_a_de_outra_loja_nao_e_verificada(): void
    {
        $produto = Product::factory()->create();
        $sem = Review::query()->create(['product_id' => $produto->id, 'rating' => 5, 'comment' => 'sem origem']);
        $nossa = Review::query()->create(['product_id' => $produto->id, 'rating' => 5, 'comment' => 'da loja', 'channel' => 'shopee', 'external_id' => '7037155']);
        $outra = Review::query()->create(['product_id' => $produto->id, 'rating' => 4, 'comment' => 'de outro', 'channel' => 'outra_loja', 'external_id' => 'mercadolivre:1']);

        $ids = Review::query()->comOrigem()->pluck('id')->all();
        $this->assertNotContains($sem->id, $ids);
        $this->assertContains($nossa->id, $ids);

        $this->assertTrue($nossa->fresh()->compra_verificada);
        $this->assertSame('Shopee', $nossa->fresh()->origem_publica);
        $this->assertFalse($outra->fresh()->compra_verificada);
        $this->assertTrue($outra->fresh()->de_outra_loja);
        $this->assertSame('Mercado Livre', $outra->fresh()->origem_publica);
    }
}
