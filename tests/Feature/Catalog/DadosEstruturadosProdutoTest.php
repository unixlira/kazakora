<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Search Console, "Listagens do comerciante" (08/12/2026): o JSON-LD do produto
 * não tinha frete (shippingDetails), política de devolução (hasMerchantReturnPolicy)
 * nem marca. Agora vai frete grátis para o Brasil, devolução em 7 dias sem custo e
 * a marca do produto ou KazaKora, como no feed do Merchant Center.
 */
class DadosEstruturadosProdutoTest extends TestCase
{
    use RefreshDatabase;

    private function produtoJsonLd(Product $produto): array
    {
        $this->withoutVite();
        $html = $this->get('/produtos/'.$produto->slug)->assertOk()->getContent();
        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $m);
        foreach ($m[1] as $bloco) {
            $dados = json_decode($bloco, true);
            if (($dados['@type'] ?? null) === 'Product') {
                return $dados;
            }
        }
        $this->fail('Sem JSON-LD de Product na página');
    }

    public function test_oferta_tem_frete_e_devolucao(): void
    {
        $produto = Product::factory()->create(['is_active' => true]);

        $oferta = $this->produtoJsonLd($produto)['offers'];

        $this->assertSame('0.00', $oferta['shippingDetails']['shippingRate']['value']);
        $this->assertSame('BR', $oferta['shippingDetails']['shippingDestination']['addressCountry']);
        $this->assertSame(7, $oferta['shippingDetails']['deliveryTime']['transitTime']['maxValue']);
        $this->assertSame(7, $oferta['hasMerchantReturnPolicy']['merchantReturnDays']);
        $this->assertSame('https://schema.org/FreeReturn', $oferta['hasMerchantReturnPolicy']['returnFees']);
    }

    public function test_sem_marca_cadastrada_vai_kazakora(): void
    {
        $produto = Product::factory()->create(['is_active' => true, 'brand' => null]);

        $this->assertSame('KazaKora', $this->produtoJsonLd($produto)['brand']['name']);
    }
}
