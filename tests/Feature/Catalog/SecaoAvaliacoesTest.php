<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Review;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Seção de avaliações no estilo da página do fornecedor dos Blocos Magnéticos
 * (pedido do Lira 01/12/2026): carrossel com as fotos dos clientes, seletor de
 * ordem ("Mais recentes", "Com fotos") e resumo em texto gravado por produto.
 */
class SecaoAvaliacoesTest extends TestCase
{
    use RefreshDatabase;

    private function avaliacao(Product $produto, int $nota, string $data, int $fotos = 0, string $texto = 'Muito bom, recomendo a todos'): Review
    {
        $review = Review::create(['user_id' => User::factory()->create()->id, 'product_id' => $produto->id, 'rating' => $nota, 'comment' => $texto]);
        $review->forceFill(['created_at' => Carbon::parse($data)])->save();
        for ($i = 0; $i < $fotos; $i++) {
            $review->images()->create(['image_url' => "https://exemplo.com/{$review->id}-{$i}.jpg", 'position' => $i]);
        }

        return $review;
    }

    public function test_pagina_traz_as_fotos_dos_clientes_com_a_avaliacao_de_cada_uma(): void
    {
        $pai = Product::factory()->create(['is_active' => true]);
        $variacao = Product::factory()->create(['is_active' => true, 'parent_product_id' => $pai->id]);
        $comFoto = $this->avaliacao($variacao, 5, '2026-11-01', 2, 'Meu filho amou');
        $this->avaliacao($pai, 4, '2026-11-20');

        $this->get('/produtos/'.$pai->slug)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('fotosAvaliacoes', 2)
            ->where('fotosAvaliacoes.0.avaliacao.id', $comFoto->id)
            ->where('fotosAvaliacoes.0.avaliacao.rating', 5)
            ->where('fotosAvaliacoes.0.avaliacao.comment', 'Meu filho amou')
            ->where('fotosAvaliacoes.0.image_url', "https://exemplo.com/{$comFoto->id}-0.jpg")
            ->where('reviewsResumo.comFotos', 1)
            ->where('reviewsResumo.texto', null));
    }

    public function test_sem_avaliacao_nao_ha_fotos_nem_resumo(): void
    {
        $produto = Product::factory()->create(['is_active' => true, 'resumo_avaliacoes' => 'Texto antigo']);

        $this->get('/produtos/'.$produto->slug)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('fotosAvaliacoes', 0)
            ->where('reviewsResumo.total', 0)
            ->where('reviewsResumo.texto', null));
    }

    public function test_resumo_gravado_no_pai_aparece_na_pagina(): void
    {
        $pai = Product::factory()->create(['is_active' => true, 'resumo_avaliacoes' => 'Quem comprou elogia o acabamento.']);
        $this->avaliacao($pai, 5, '2026-11-01');

        $this->get('/produtos/'.$pai->slug)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reviewsResumo.texto', 'Quem comprou elogia o acabamento.'));
    }

    public function test_ordem_mais_recentes_e_com_fotos(): void
    {
        $produto = Product::factory()->create(['is_active' => true]);
        $antiga = $this->avaliacao($produto, 5, '2026-09-01', 1);
        $media = $this->avaliacao($produto, 3, '2026-10-01');
        $nova = $this->avaliacao($produto, 4, '2026-11-01');

        $this->getJson('/produtos/'.$produto->slug.'/avaliacoes?ordem=recentes&pular=0&quantidade=20')
            ->assertOk()
            ->assertJsonPath('total', 3)
            ->assertJsonPath('avaliacoes.0.id', $nova->id)
            ->assertJsonPath('avaliacoes.1.id', $media->id)
            ->assertJsonPath('avaliacoes.2.id', $antiga->id);

        $this->getJson('/produtos/'.$produto->slug.'/avaliacoes?ordem=com_fotos')
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonCount(1, 'avaliacoes')
            ->assertJsonPath('avaliacoes.0.id', $antiga->id)
            // Canal e texto original seguem fora do JSON público.
            ->assertJsonMissingPath('avaliacoes.0.channel')
            ->assertJsonMissingPath('avaliacoes.0.comentario_original');

        // Ordem desconhecida cai na de sempre (sem "total").
        $this->getJson('/produtos/'.$produto->slug.'/avaliacoes?ordem=qualquer')
            ->assertOk()
            ->assertJsonCount(3, 'avaliacoes')
            ->assertJsonMissingPath('total');
    }

    public function test_comando_grava_e_apaga_o_resumo_a_mao(): void
    {
        $pai = Product::factory()->create(['is_active' => true]);
        $variacao = Product::factory()->create(['is_active' => true, 'parent_product_id' => $pai->id]);

        $this->artisan('avaliacoes:resumir', ['produtos' => [$variacao->id], '--texto' => 'Resumo revisado.'])->assertSuccessful();
        $this->assertSame('Resumo revisado.', $pai->fresh()->resumo_avaliacoes);

        $this->artisan('avaliacoes:resumir', ['produtos' => [$pai->id], '--limpar' => true])->assertSuccessful();
        $this->assertNull($pai->fresh()->resumo_avaliacoes);
    }

    public function test_comando_com_a_ia_fora_nao_grava_nada(): void
    {
        Http::fake(['*' => Http::response(['error' => 'sem cota'], 429)]);
        $produto = Product::factory()->create(['is_active' => true]);
        foreach (range(1, 6) as $dia) {
            $this->avaliacao($produto, 5, "2026-11-0{$dia}");
        }

        $this->artisan('avaliacoes:resumir', ['produtos' => [$produto->id]])->assertSuccessful();
        $this->assertNull($produto->fresh()->resumo_avaliacoes);
    }
}
