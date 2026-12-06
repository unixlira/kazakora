<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Texto alternativo de cada foto (06/12/2026, SEO do Google Imagens).
 */
class ProductImageAltTest extends TestCase
{
    use RefreshDatabase;

    private function foto(Product $product)
    {
        return $product->images()->create([
            'path' => "products/{$product->id}/foto.jpg",
            'thumb_path' => "products/{$product->id}/foto-thumb.jpg",
            'position' => 0,
            'is_primary' => true,
        ]);
    }

    public function test_salva_e_limpa_o_texto_da_foto(): void
    {
        $product = Product::factory()->create();
        $foto = $this->foto($product);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->put("/admin/produtos/{$product->id}/imagens/{$foto->id}/alt", ['alt' => '  Power bank 10000mAh encaixado no iPhone  '])
            ->assertRedirect();
        $this->assertSame('Power bank 10000mAh encaixado no iPhone', $foto->fresh()->alt);
        $this->assertSame('Power bank 10000mAh encaixado no iPhone', $foto->fresh()->toArray()['alt']);

        $this->actingAs($admin)
            ->put("/admin/produtos/{$product->id}/imagens/{$foto->id}/alt", ['alt' => ''])
            ->assertRedirect();
        $this->assertNull($foto->fresh()->alt);
    }

    public function test_recusa_foto_de_outro_produto_e_texto_longo(): void
    {
        $this->withoutVite();
        $product = Product::factory()->create();
        $outro = Product::factory()->create();
        $foto = $this->foto($outro);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)
            ->put("/admin/produtos/{$product->id}/imagens/{$foto->id}/alt", ['alt' => 'x'])
            ->assertNotFound();

        $this->actingAs($admin)
            ->put("/admin/produtos/{$outro->id}/imagens/{$foto->id}/alt", ['alt' => str_repeat('a', 161)])
            ->assertSessionHasErrors('alt');
        $this->assertNull($foto->fresh()->alt);
    }

    public function test_cliente_nao_edita_texto_da_foto(): void
    {
        $product = Product::factory()->create();
        $foto = $this->foto($product);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_CUSTOMER]))
            ->put("/admin/produtos/{$product->id}/imagens/{$foto->id}/alt", ['alt' => 'x']);
        $this->assertNull($foto->fresh()->alt);
    }
}
