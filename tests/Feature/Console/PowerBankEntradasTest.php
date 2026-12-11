<?php

namespace Tests\Feature\Console;

use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductImage;
use App\Modules\FerraKora\Models\FerraKoraProduto;
use App\Modules\FerraKora\Services\CatalogoFerraKora;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Inventory\Models\StockMovement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** loja:power-bank-entradas (pedido do Lira 11/12/2026): iPhone e Tipo-C com as 4 cores. */
class PowerBankEntradasTest extends TestCase
{
    use RefreshDatabase;

    private Category $categoria;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
        $this->categoria = Category::factory()->create();
    }

    private function cor(int $id, string $cor, string $sigla, int $estoque, ?int $pai = 18, string $sufixo = '0001'): Product
    {
        $produto = Product::factory()->create([
            'id' => $id,
            'parent_product_id' => $pai,
            'category_id' => $this->categoria->id,
            'name' => 'Mini Power Bank 10000mAh '.$cor,
            'slug' => 'mini-power-bank-'.strtolower($sigla).'-'.$id,
            'sku' => "CAR-CAR-SEM-POW-{$sigla}-{$sufixo}",
            'variation' => $cor,
            'color' => $cor,
            'price' => 97.99,
            'discount_amount' => 28.09,
            'cost_price' => 21.50,
            'checkout_discount_percentage' => 0,
            'stock' => $estoque,
            'is_active' => true,
            'kit_itens' => [['nome' => 'Power Bank', 'quantidade' => 1]],
        ]);
        ProductFiscalData::query()->forceCreate([
            'product_id' => $id, 'ncm' => '85076000', 'cfop' => '5102', 'gtin' => '7890000000'.$id,
            'peso_bruto' => 0.150, 'altura_cm' => 3, 'largura_cm' => 7, 'profundidade_cm' => 10,
        ]);
        $produto->quantityDiscounts()->create(['min_quantity' => 2, 'discount_percentage' => 5]);
        $produto->images()->create(['path' => "products/pb-{$id}.jpg", 'thumb_path' => "products/pb-{$id}-t.webp", 'medium_path' => "products/pb-{$id}-m.webp", 'mini_path' => "products/pb-{$id}-p.webp", 'position' => 1, 'is_primary' => true, 'is_variant' => true]);

        return $produto;
    }

    private function montarGrupo(): void
    {
        $pai = $this->cor(18, 'Preto', 'PRE', 197, null);
        $pai->forceFill(['video_path' => 'videos/pb.mp4', 'seo_title' => 'Power Bank SEO'])->saveQuietly();
        $pai->images()->create(['path' => 'products/pb-18-galeria.jpg', 'thumb_path' => 'products/g-t.webp', 'medium_path' => 'products/g-m.webp', 'mini_path' => 'products/g-p.webp', 'position' => 2, 'is_primary' => false, 'is_variant' => false]);
        $this->cor(17, 'Rosa', 'ROS', 200);
        $this->cor(19, 'Branco', 'BRA', 199);
        $this->cor(136, 'Sortido', 'VER', 200);
        $this->cor(734, 'Verde', 'VER', 200, 18, '0002');
    }

    private function tipoC(): \Illuminate\Support\Collection
    {
        return Product::query()->where('parent_product_id', 18)->where('variation', 'Tipo-C')->orderBy('id')->get();
    }

    public function test_dry_run_nao_grava(): void
    {
        $this->montarGrupo();

        $this->artisan('loja:power-bank-entradas', ['--dry-run' => true])->assertSuccessful();

        $this->assertCount(0, $this->tipoC());
        $this->assertSame('Preto', Product::find(18)->variation);
        $this->assertTrue(Product::find(136)->is_active);
        $this->assertSame([], Storage::disk('local')->allFiles('backups'));
    }

    public function test_cria_as_4_tipo_c_com_os_dados_da_irma_e_renomeia_o_iphone(): void
    {
        $this->montarGrupo();
        $precoIphone = Product::find(17)->final_price;

        $this->artisan('loja:power-bank-entradas')->assertSuccessful();

        $this->assertCount(1, Storage::disk('local')->allFiles('backups'));
        foreach ([18 => 'Preto', 17 => 'Rosa', 19 => 'Branco', 734 => 'Verde'] as $id => $cor) {
            $this->assertSame('iPhone', Product::find($id)->variation);
            $this->assertSame($cor, Product::find($id)->color);
        }

        $novos = $this->tipoC();
        $this->assertSame(['Preto', 'Rosa', 'Branco', 'Verde'], $novos->pluck('color')->all());
        $this->assertSame(['CAR-CAR-SEM-POW-PRE-TC01', 'CAR-CAR-SEM-POW-ROS-TC01', 'CAR-CAR-SEM-POW-BRA-TC01', 'CAR-CAR-SEM-POW-VER-TC01'], $novos->pluck('sku')->all());

        $rosa = $novos->firstWhere('color', 'Rosa');
        $this->assertSame(200, $rosa->stock);
        $this->assertSame('97.99', (string) $rosa->price);
        $this->assertSame('28.09', (string) $rosa->discount_amount);
        $this->assertSame('21.50', (string) $rosa->cost_price);
        $this->assertSame($precoIphone, $rosa->final_price);
        $this->assertSame($this->categoria->id, $rosa->category_id);
        $this->assertSame([['nome' => 'Power Bank', 'quantidade' => 1]], $rosa->kit_itens);
        $this->assertTrue($rosa->is_active);
        $fiscal = $rosa->fiscalData;
        $this->assertSame('85076000', $fiscal->ncm);
        $this->assertSame('0.150', (string) $fiscal->peso_bruto);
        $this->assertNull($fiscal->gtin);
        $this->assertSame(5.0, (float) $rosa->quantityDiscounts->first()->discount_percentage);
        $this->assertSame(['products/pb-17.jpg'], $rosa->images->pluck('path')->all());
        $this->assertTrue(StockMovement::query()->where('product_id', $rosa->id)->where('quantity', 200)->exists());

        // A Tipo-C Preto copia do pai só a foto da cor, sem vídeo, SEO nem a galeria.
        $preto = $novos->firstWhere('color', 'Preto');
        $this->assertSame(197, $preto->stock);
        $this->assertSame(['products/pb-18.jpg'], $preto->images->pluck('path')->all());
        $this->assertTrue((bool) $preto->images->first()->is_variant);
        $this->assertNull($preto->video_path);
        $this->assertNull($preto->seo_title);

        // Verde vem da 734, não do Sortido.
        $this->assertSame(['products/pb-734.jpg'], $novos->firstWhere('color', 'Verde')->images->pluck('path')->all());
    }

    public function test_rodar_de_novo_nao_duplica(): void
    {
        $this->montarGrupo();

        $this->artisan('loja:power-bank-entradas')->assertSuccessful();
        $this->artisan('loja:power-bank-entradas')->assertSuccessful();

        $this->assertCount(4, $this->tipoC());
        $this->assertSame(0, Product::query()->where('sku', 'like', '%-TC02')->count());
        $this->assertSame(['iPhone'], Product::query()->whereIn('id', [17, 18, 19, 734])->distinct()->pluck('variation')->all());
    }

    public function test_sortido_sem_vinculo_e_desativado(): void
    {
        $this->montarGrupo();

        $this->artisan('loja:power-bank-entradas')->assertSuccessful();

        $sortido = Product::find(136);
        $this->assertFalse($sortido->is_active);
        $this->assertSame(18, $sortido->parent_product_id);
    }

    public function test_sortido_com_anuncio_de_marketplace_fica_ativo_e_sai_da_pagina(): void
    {
        $this->montarGrupo();
        DB::table('product_channel_listings')->insert(['product_id' => 136, 'channel' => 'mercado_livre', 'is_enabled' => true, 'status' => 'active', 'external_id' => 'MLB1', 'created_at' => now(), 'updated_at' => now()]);

        $this->artisan('loja:power-bank-entradas')->assertSuccessful();

        $sortido = Product::find(136);
        $this->assertTrue($sortido->is_active);
        $this->assertTrue($sortido->fora_da_vitrine_kz);
        $this->assertSame(18, (int) $sortido->vitrine_kz_redireciona_para);
        $this->assertFalse($sortido->naKazaKora());
        $this->assertSame(18, $sortido->paginaNaKazaKora()->id);
    }

    public function test_titulo_do_ferrakora_nao_muda_com_a_variacao_do_pai(): void
    {
        $this->montarGrupo();
        $registro = FerraKoraProduto::create(['product_id' => 18, 'ordem' => 1, 'ativo' => true]);
        $slugAntes = app(CatalogoFerraKora::class)->slugPublicado($registro);

        $this->artisan('loja:power-bank-entradas')->assertSuccessful();

        $this->assertSame($slugAntes, app(CatalogoFerraKora::class)->slugPublicado($registro->fresh()));
    }

    public function test_apagar_a_foto_da_tipo_c_nao_apaga_o_arquivo_da_irma(): void
    {
        $this->montarGrupo();
        Storage::disk('public')->put('products/pb-17-t.webp', 'x');
        $this->artisan('loja:power-bank-entradas')->assertSuccessful();

        $this->tipoC()->firstWhere('color', 'Rosa')->images()->first()->delete();

        Storage::disk('public')->assertExists('products/pb-17-t.webp');
        $this->assertTrue(ProductImage::query()->where('product_id', 17)->exists());
    }
}
