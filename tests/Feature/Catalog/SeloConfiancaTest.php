<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Product;
use App\Support\PaymentGateway;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Selo de confiança e "Tirar dúvida no WhatsApp" na página de produto e no checkout (pedido do Lira
 * 05/12/2026): só dado real. CNPJ e WhatsApp vêm de company.js (os mesmos do rodapé e de
 * config/loja.php), e o Mercado Pago só aparece quando é o gateway ativo.
 */
class SeloConfiancaTest extends TestCase
{
    use RefreshDatabase;

    public function test_pagina_diz_se_o_pagamento_e_pelo_mercado_pago(): void
    {
        $product = Product::factory()->create(['is_active' => true]);

        PaymentGateway::setActive(PaymentGateway::MERCADOPAGO);
        $this->get("/produtos/{$product->slug}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('mercadoPago', true));

        PaymentGateway::setActive(PaymentGateway::STRIPE);
        $this->get("/produtos/{$product->slug}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('mercadoPago', false));
    }

    public function test_selo_usa_o_cnpj_e_o_whatsapp_da_empresa(): void
    {
        $company = file_get_contents(resource_path('js/Shared/company.js'));
        $this->assertStringContainsString("cnpj: '".config('loja.empresa.cnpj')."'", $company);
        $this->assertStringContainsString("whatsappLink: '".config('loja.empresa.whatsapp_link')."'", $company);

        $selo = file_get_contents(resource_path('js/Shared/Components/SeloConfianca.vue'));
        $this->assertStringContainsString('{{ COMPANY.cnpj }}', $selo);
        $this->assertStringContainsString('COMPANY.whatsappLink', $selo);
        $this->assertStringContainsString('v-if="mercadoPago"', $selo);
        $this->assertStringContainsString('Tirar dúvida no WhatsApp', $selo);

        // Na página do produto e no card de confiança do checkout.
        $this->assertStringContainsString('<SeloConfianca', file_get_contents(resource_path('js/Modules/Catalog/ProductDetailV2.vue')));
        $this->assertStringContainsString('<SeloConfianca', file_get_contents(resource_path('js/Modules/Checkout/Partes/CardConfianca.vue')));
    }

    public function test_fotos_de_clientes_nao_trazem_o_selo_de_outro_marketplace(): void
    {
        $vue = file_get_contents(resource_path('js/Modules/Catalog/ProductDetailV2.vue'));
        $this->assertStringContainsString('data-fotos-clientes', $vue);
        $this->assertStringNotContainsString('Comprador do mesmo modelo em outro marketplace</span>', $vue);
    }
}
