<?php

namespace Tests\Feature\Catalog;

use App\Modules\Admin\Support\Publicidade\CpaDoProduto;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSlugAntigo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * loja:trocar-slug (Power Bank, 06/12/2026): endereço novo sem "5000mah" e "pdf-gratis",
 * o antigo responde 301 com UTMs e fbclid, e o que já era antigo pula direto para o novo.
 */
class TrocarSlugProdutoTest extends TestCase
{
    use RefreshDatabase;

    public function test_sem_aplicar_nao_grava(): void
    {
        $produto = Product::factory()->create(['is_active' => true, 'slug' => 'power-bank-5000mah-pdf-gratis']);

        $this->artisan('loja:trocar-slug', ['trocas' => [$produto->id.'=mini-power-bank-10000mah']])->assertSuccessful();

        $this->assertSame('power-bank-5000mah-pdf-gratis', $produto->fresh()->slug);
    }

    public function test_troca_e_redireciona_o_antigo_com_utm(): void
    {
        $pai = Product::factory()->create(['is_active' => true, 'slug' => 'power-bank-5000mah-pdf-gratis']);
        $rosa = Product::factory()->create(['is_active' => true, 'parent_product_id' => $pai->id, 'slug' => 'power-bank-5000mah-rosa-pdf-gratis']);
        ProductSlugAntigo::query()->create(['product_id' => $pai->id, 'slug' => 'carregador-portatil-antigo']);

        $this->artisan('loja:trocar-slug', ['trocas' => [
            $pai->id.'=mini-power-bank-10000mah-de-bolso',
            $rosa->id.'=mini-power-bank-10000mah-de-bolso-rosa',
        ], '--aplicar' => true])->assertSuccessful();

        $this->assertSame('mini-power-bank-10000mah-de-bolso', $pai->fresh()->slug);
        $this->get('/produtos/mini-power-bank-10000mah-de-bolso')->assertOk();
        $this->get('/produtos/power-bank-5000mah-pdf-gratis?utm_source=meta&fbclid=abc')
            ->assertStatus(301)
            ->assertRedirect(route('produtos.ver', 'mini-power-bank-10000mah-de-bolso').'?fbclid=abc&utm_source=meta');
        // Slug que já era antigo vai direto para o novo (sem cadeia de 301).
        $this->get('/produtos/carregador-portatil-antigo')->assertStatus(301)
            ->assertRedirect(route('produtos.ver', 'mini-power-bank-10000mah-de-bolso'));
        $this->get('/produtos/power-bank-5000mah-rosa-pdf-gratis')->assertStatus(301);

        // Anúncio com o link antigo continua ligado ao produto.
        $this->assertSame($pai->id, CpaDoProduto::produtoDoLink('https://kazakora.com/produtos/power-bank-5000mah-pdf-gratis?utm_source=x'));
    }

    public function test_recusa_slug_de_outro_produto(): void
    {
        $outro = Product::factory()->create(['slug' => 'ja-existe']);
        $produto = Product::factory()->create(['slug' => 'antigo']);

        $this->artisan('loja:trocar-slug', ['trocas' => [$produto->id.'=ja-existe'], '--aplicar' => true])->assertFailed();
        $this->artisan('loja:trocar-slug', ['trocas' => [$produto->id.'=Com Espaco'], '--aplicar' => true])->assertFailed();

        $this->assertSame('antigo', $produto->fresh()->slug);
        $this->assertSame('ja-existe', $outro->fresh()->slug);
    }
}
