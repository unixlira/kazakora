<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Review;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Ordem das avaliações (pedido 2026-10-20): com foto/vídeo primeiro e, dentro
 * de cada grupo, da mais recente para a mais antiga. Desde 06/12/2026 a nota
 * vem antes (boas primeiro) e, na mesma nota, reclamação no texto vai para o fim.
 * Inclui as avaliações gravadas nas variações do produto.
 */
class AvaliacoesComMidiaPrimeiroTest extends TestCase
{
    use RefreshDatabase;

    private function avaliacao(Product $produto, int $nota, bool $foto = false, string $data = '2026-10-01 12:00:00', ?string $texto = null): Review
    {
        $review = Review::create(['user_id' => User::factory()->create()->id, 'product_id' => $produto->id, 'rating' => $nota, 'comment' => $texto ?? "Nota {$nota}"]);
        $review->forceFill(['created_at' => $data])->save();
        if ($foto) {
            $review->images()->create(['image_url' => 'https://exemplo.com/foto.jpg', 'position' => 0]);
        }

        return $review;
    }

    public function test_nota_maior_primeiro_e_com_foto_antes_na_mesma_nota(): void
    {
        $produto = Product::factory()->create(['is_active' => true]);
        $fotoAntiga = $this->avaliacao($produto, 5, foto: true, data: '2026-08-01 10:00:00');
        $semFotoRecente = $this->avaliacao($produto, 5, data: '2026-10-19 10:00:00');
        $fotoRecenteUmaEstrela = $this->avaliacao($produto, 1, foto: true, data: '2026-10-18 10:00:00');
        $semFotoAntiga = $this->avaliacao($produto, 4, data: '2026-09-01 10:00:00');

        $this->get('/produtos/'.$produto->slug)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reviews.0.id', $fotoAntiga->id)
            ->where('reviews.1.id', $semFotoRecente->id)
            ->where('reviews.2.id', $semFotoAntiga->id)
            ->where('reviews.3.id', $fotoRecenteUmaEstrela->id));
    }

    public function test_nota_5_com_reclamacao_fica_depois_das_boas_e_fora_do_destaque(): void
    {
        $produto = Product::factory()->create(['is_active' => true]);
        $reclamacao = $this->avaliacao($produto, 5, foto: true, data: '2026-10-19 10:00:00', texto: 'Pra quem usa o celular o dia todo, não carrega nada! descarrega muito rápido.');
        $boa = $this->avaliacao($produto, 5, data: '2026-09-01 10:00:00', texto: 'Chegou no prazo e carregou bem rápido.');
        $tres = $this->avaliacao($produto, 3, foto: true, data: '2026-10-20 10:00:00', texto: 'Muito fraco. Não recomendo.');
        $quatro = $this->avaliacao($produto, 4, data: '2026-08-01 10:00:00', texto: 'Bom e pequeno.');

        $this->get('/produtos/'.$produto->slug)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reviews.0.id', $boa->id)
            ->where('reviews.0.reclamacao', false)
            ->where('reviews.1.id', $reclamacao->id)
            ->where('reviews.1.reclamacao', true)
            ->where('reviews.2.id', $quatro->id)
            ->where('reviews.3.id', $tres->id));

        // "Carregar mais" segue a mesma ordem.
        $this->getJson('/produtos/'.$produto->slug.'/avaliacoes?pular=1')
            ->assertJsonPath('avaliacoes.0.id', $reclamacao->id)
            ->assertJsonPath('avaliacoes.2.id', $tres->id);
    }

    public function test_ressalva_pena_que_fica_fora_do_destaque(): void
    {
        $produto = Product::factory()->create(['is_active' => true]);
        $ressalva = $this->avaliacao($produto, 5, foto: true, data: '2026-12-08 10:00:00', texto: 'Pena que não mostra o quanto ainda tem de bateria.');
        $boa = $this->avaliacao($produto, 5, data: '2026-12-01 10:00:00', texto: 'Conectou tranquilamente no iphone e carregou rápido.');

        $this->get('/produtos/'.$produto->slug)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reviews.0.id', $boa->id)
            ->where('reviews.1.id', $ressalva->id)
            ->where('reviews.1.reclamacao', true));
    }

    public function test_inclui_avaliacoes_das_variacoes(): void
    {
        $pai = Product::factory()->create(['is_active' => true]);
        $variacao = Product::factory()->create(['is_active' => true, 'parent_product_id' => $pai->id]);
        $this->avaliacao($pai, 5);
        $this->avaliacao($variacao, 4);

        $this->get('/produtos/'.$pai->slug)->assertInertia(fn (AssertableInertia $page) => $page
            ->has('reviews', 2)
            ->where('product.reviews_count', 2));
    }

    public function test_foto_com_comentario_vem_antes_da_so_foto(): void
    {
        $produto = Product::factory()->create(['is_active' => true]);
        $soFotoRecente = $this->avaliacao($produto, 5, foto: true, data: '2026-10-19 10:00:00', texto: '');
        $fotoComTextoAntiga = $this->avaliacao($produto, 5, foto: true, data: '2026-08-01 10:00:00', texto: 'Muito bom, funciona todas as funções.');
        $textoSemFoto = $this->avaliacao($produto, 5, data: '2026-10-20 10:00:00', texto: 'Calibrei o pneu do carro em minutos.');

        $this->get('/produtos/'.$produto->slug)->assertInertia(fn (AssertableInertia $page) => $page
            ->where('reviews.0.id', $fotoComTextoAntiga->id)
            ->where('reviews.1.id', $soFotoRecente->id)
            ->where('reviews.2.id', $textoSemFoto->id));
    }
}
