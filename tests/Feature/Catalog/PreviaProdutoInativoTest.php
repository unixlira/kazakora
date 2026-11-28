<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Departamento Pet (28/11/2026): produto inativo abre em prévia só para a
 * equipe logada, e o fornecedor do produto nunca vai para a página pública.
 */
class PreviaProdutoInativoTest extends TestCase
{
    use RefreshDatabase;

    public function test_visitante_nao_ve_produto_inativo(): void
    {
        $produto = Product::factory()->create(['is_active' => false]);

        $this->get('/produtos/'.$produto->slug)->assertNotFound();
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CUSTOMER]))
            ->get('/produtos/'.$produto->slug)->assertNotFound();
    }

    public function test_equipe_ve_a_previa_com_as_opcoes_desligadas(): void
    {
        $produto = Product::factory()->create(['is_active' => false]);
        $opcao = Product::factory()->create(['is_active' => false, 'parent_product_id' => $produto->id]);

        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]))
            ->get('/produtos/'.$produto->slug)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('previa', true)
                ->where('variations.0.id', $opcao->id));
    }

    public function test_produto_ativo_nao_e_previa_e_nao_mostra_fornecedor(): void
    {
        $produto = Product::factory()->create([
            'is_active' => true,
            'fornecedor' => 'Atacado Pet',
            'fornecedor_link' => 'https://fornecedor.example/produto',
        ]);

        $this->get('/produtos/'.$produto->slug)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('previa', false)
                ->missing('product.fornecedor')
                ->missing('product.fornecedor_link'));
    }

    public function test_admin_grava_e_ve_o_fornecedor(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $produto = Product::factory()->create();

        $this->actingAs($admin)->put("/admin/produtos/{$produto->id}", [
            'name' => $produto->name,
            'category_id' => $produto->category_id,
            'price' => $produto->price,
            'stock' => $produto->stock,
            'is_active' => false,
            'fornecedor' => '  Atacado Pet  ',
            'fornecedor_link' => 'https://fornecedor.example/produto',
        ])->assertRedirect();

        $produto->refresh();
        $this->assertSame('Atacado Pet', $produto->fornecedor);
        $this->assertSame('https://fornecedor.example/produto', $produto->fornecedor_link);

        $this->actingAs($admin)->get("/admin/produtos/{$produto->id}/editar")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('product.fornecedor', 'Atacado Pet'));
    }
}
