<?php

namespace Tests\Feature\BeautyKora;

use App\Modules\BeautyKora\Models\BeautyKoraProduto;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Review;
use App\Modules\Catalog\Models\ReviewImage;
use App\Modules\FerraKora\Models\FerraKoraProduto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Avaliações do KazaKora nos produtos da Beauty Kora (pedido do Lira
 * 30/11/2026: "falta avaliações"), no mesmo formato da FerraKora.
 */
class AvaliacoesBeautyKoraTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['frete_embutido.ativo' => false]);
    }

    private function publicado(): array
    {
        $pai = Product::factory()->create(['sku' => 'MOD-FS-05-VER-PM', 'name' => 'Calça Legging Gianna Verde P/M', 'variation' => 'Verde · P/M', 'price' => 89.90, 'stock' => 20, 'is_active' => true]);
        $filho = Product::factory()->create(['sku' => 'MOD-FS-05-PRE-PM', 'name' => 'Calça Legging Gianna Preta P/M', 'variation' => 'Preta · P/M', 'parent_product_id' => $pai->id, 'price' => 89.90, 'stock' => 20, 'is_active' => true]);
        BeautyKoraProduto::create(['product_id' => $pai->id, 'ordem' => 1, 'ativo' => true, 'clonado' => false]);

        return [$pai, $filho];
    }

    public function test_lista_leva_nota_e_total_do_pai_com_variacoes(): void
    {
        [$pai, $filho] = $this->publicado();
        Review::create(['product_id' => $pai->id, 'rating' => 5, 'comment' => 'Ótima', 'reviewer_name' => 'Ana']);
        Review::create(['product_id' => $filho->id, 'rating' => 4, 'comment' => 'Boa', 'reviewer_name' => 'Rui']);

        $this->getJson('/api/beautykora/produtos')->assertOk()
            ->assertJsonPath('products.0.reviewsAnalytics.count', 2)
            ->assertJsonPath('products.0.reviewsAnalytics.average_rating', 4.5);
    }

    public function test_pagina_traz_com_midia_primeiro_sem_canal_nem_resposta(): void
    {
        [$pai, $filho] = $this->publicado();
        $comFoto = Review::create(['product_id' => $pai->id, 'rating' => 5, 'comment' => 'Veste muito bem, tecido grosso.', 'reviewer_name' => 'Ana', 'uf' => 'SP', 'channel' => 'shopee', 'seller_reply' => 'Obrigado!']);
        $comFoto->forceFill(['created_at' => now()->subDays(10)])->save();
        ReviewImage::create(['review_id' => $comFoto->id, 'image_url' => 'https://kazakora.com/storage/a.jpg', 'position' => 0]);
        ReviewImage::create(['review_id' => $comFoto->id, 'image_url' => 'https://kazakora.com/storage/a.mp4', 'position' => 1]);
        Review::create(['product_id' => $filho->id, 'rating' => 3, 'comment' => 'Sem foto', 'reviewer_name' => 'Rui', 'ocultar_nome' => true]);

        $resposta = $this->getJson('/api/beautykora/produtos/kz-'.$pai->id.'/avaliacoes')->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('average_rating', 4)
            ->assertJsonPath('por_nota.5', 1)
            ->assertJsonPath('por_nota.3', 1)
            ->assertJsonPath('ultima_pagina', 1)
            ->assertJsonPath('de_marketplace', false)
            ->assertJsonPath('avaliacoes.0.uf', 'SP')
            ->assertJsonPath('avaliacoes.0.midias.0.tipo', 'imagem')
            ->assertJsonPath('avaliacoes.0.midias.1.tipo', 'video')
            ->assertJsonPath('avaliacoes.1.nome', 'Cliente Beauty Kora');

        $this->assertStringNotContainsString('shopee', $resposta->getContent());
        $this->assertStringNotContainsString('Obrigado!', $resposta->getContent());
    }

    public function test_sem_avaliacao_responde_vazio(): void
    {
        [$pai] = $this->publicado();

        $this->getJson('/api/beautykora/produtos/kz-'.$pai->id.'/avaliacoes')->assertOk()
            ->assertJsonPath('count', 0)
            ->assertJsonPath('average_rating', null)
            ->assertJsonPath('avaliacoes', []);
    }

    public function test_produto_fora_da_beauty_kora_da_404(): void
    {
        // Publicado só na FerraKora: não abre pela rota da Beauty Kora.
        $fk = Product::factory()->create(['sku' => 'FER-TRE-5M', 'is_active' => true]);
        FerraKoraProduto::create(['product_id' => $fk->id, 'sku' => 'FER-TRE-5M', 'ordem' => 1, 'ativo' => true]);
        [$pai] = $this->publicado();
        BeautyKoraProduto::query()->where('product_id', $pai->id)->update(['ativo' => false]);

        $this->getJson('/api/beautykora/produtos/kz-'.$fk->id.'/avaliacoes')->assertNotFound();
        $this->getJson('/api/beautykora/produtos/kz-'.$pai->id.'/avaliacoes')->assertNotFound();
    }
}
