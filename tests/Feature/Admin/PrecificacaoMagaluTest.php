<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Modules\Admin\Http\Controllers\PricingCalculatorController;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Fiscal\Models\ProductFiscalData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Calculadora de precificação com o card da Magalu (17/12/2026): a tela
 * recebe o DAS da loja, e cada produto vem com a categoria (tarifa de
 * R$ 5,00 ou R$ 5,50) e o peso para o frete (maior entre real e cubado).
 */
class PrecificacaoMagaluTest extends TestCase
{
    use RefreshDatabase;

    public function test_tela_entrega_aliquota_categoria_e_peso_do_frete(): void
    {
        config(['loja.simples.aliquota' => 4]);

        $categoria = Category::factory()->create(['name' => 'Brinquedos']);
        $produto = Product::factory()->create(['name' => 'Blocos', 'category_id' => $categoria->id, 'cost_price' => 30]);
        ProductFiscalData::create(['product_id' => $produto->id, 'peso_bruto' => 0.4, 'altura_cm' => 20, 'largura_cm' => 20, 'profundidade_cm' => 30]);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get('/admin/precificacao')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/PricingCalculator/Index', false)
                ->where('aliquotaImposto', 4)
                ->where('products.0.category', 'Brinquedos')
                // 20 x 20 x 30 / 6000 = 2 kg cubado, maior que os 0,4 kg reais.
                ->where('products.0.peso_kg', 2));
    }

    public function test_peso_do_frete_usa_o_maior_entre_real_e_cubado(): void
    {
        $this->assertNull(PricingCalculatorController::pesoParaFrete(null));
        $this->assertNull(PricingCalculatorController::pesoParaFrete(new ProductFiscalData));
        $this->assertSame(1.2, PricingCalculatorController::pesoParaFrete(new ProductFiscalData(['peso_bruto' => 1.2, 'altura_cm' => 10, 'largura_cm' => 10, 'profundidade_cm' => 10])));
        $this->assertSame(0.75, PricingCalculatorController::pesoParaFrete(new ProductFiscalData(['peso_bruto' => 0.1, 'altura_cm' => 15, 'largura_cm' => 10, 'profundidade_cm' => 30])));
    }
}
