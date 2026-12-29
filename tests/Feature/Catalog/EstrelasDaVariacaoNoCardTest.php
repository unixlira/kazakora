<?php

namespace Tests\Feature\Catalog;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Review;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Estrelas do card contam as avaliações das variações (pedido 2026-10-20). */
class EstrelasDaVariacaoNoCardTest extends TestCase
{
    use RefreshDatabase;

    private function avaliar(Product $produto, int $nota): void
    {
        Review::create(['user_id' => User::factory()->create()->id, 'product_id' => $produto->id, 'rating' => $nota, 'comment' => "Nota {$nota}"]);
    }

    private function cards()
    {
        return collect($this->get('/?todos=1')->viewData('page')['props']['products']['data'])->keyBy('id');
    }

    public function test_card_do_pai_mostra_a_media_das_variacoes(): void
    {
        $pai = Product::factory()->create(['is_active' => true, 'stock' => 5]);
        $rosa = Product::factory()->create(['is_active' => true, 'parent_product_id' => $pai->id, 'stock' => 5]);
        $azul = Product::factory()->create(['is_active' => true, 'parent_product_id' => $pai->id, 'stock' => 5]);
        $outro = Product::factory()->create(['is_active' => true, 'stock' => 5]);
        $semNota = Product::factory()->create(['is_active' => true, 'stock' => 5]);

        $this->avaliar($pai, 5);
        $this->avaliar($rosa, 4);
        $this->avaliar($azul, 3);
        $this->avaliar($outro, 1);

        $cards = $this->cards();

        $this->assertEqualsWithDelta(4.0, (float) $cards[$pai->id]['reviews_avg_rating'], 0.001);
        $this->assertEqualsWithDelta(1.0, (float) $cards[$outro->id]['reviews_avg_rating'], 0.001);
        $this->assertNull($cards[$semNota->id]['reviews_avg_rating']);

        // Quantidade ao lado das estrelas (pedido 2026-10-22), variações incluídas.
        $this->assertSame(3, (int) $cards[$pai->id]['reviews_count']);
        $this->assertSame(1, (int) $cards[$outro->id]['reviews_count']);
        $this->assertSame(0, (int) $cards[$semNota->id]['reviews_count']);
    }

    public function test_variacao_apagada_nao_entra_na_media(): void
    {
        $pai = Product::factory()->create(['is_active' => true, 'stock' => 5]);
        $apagada = Product::factory()->create(['is_active' => true, 'parent_product_id' => $pai->id, 'stock' => 5]);

        $this->avaliar($pai, 5);
        $this->avaliar($apagada, 1);
        $apagada->delete();

        $card = $this->cards()[$pai->id];
        $this->assertEqualsWithDelta(5.0, (float) $card['reviews_avg_rating'], 0.001);
        $this->assertSame(1, (int) $card['reviews_count']);
    }

    /** Kit com avaliacoes_de (26/11/2026): o card conta as mesmas avaliações reais que a página do kit junta. */
    public function test_card_do_kit_conta_as_avaliacoes_dos_produtos_que_vem_nele(): void
    {
        $livro = Product::factory()->create(['is_active' => true, 'stock' => 5]);
        $livroAzul = Product::factory()->create(['is_active' => true, 'parent_product_id' => $livro->id, 'stock' => 5]);
        $quebra = Product::factory()->create(['is_active' => true, 'stock' => 5]);
        $kit = Product::factory()->create(['is_active' => true, 'stock' => 5,
            'avaliacoes_de' => [['id' => $livro->id, 'rotulo' => 'Livro'], ['id' => $quebra->id, 'rotulo' => 'Quebra-cabeça']]]);

        $this->avaliar($livro, 5);
        $this->avaliar($livroAzul, 4);
        $this->avaliar($quebra, 3);

        $cards = $this->cards();
        $this->assertSame(3, (int) $cards[$kit->id]['reviews_count']);
        $this->assertEqualsWithDelta(4.0, (float) $cards[$kit->id]['reviews_avg_rating'], 0.001);
        // O produto avulso continua só com as dele.
        $this->assertSame(2, (int) $cards[$livro->id]['reviews_count']);
        $this->assertArrayNotHasKey('avaliacoes_de', $cards[$kit->id]);
    }

    /** avaliacoes_de com nota_minima (Power Bank 220, 29/12/2026): só as 3+ do outro produto entram; o grupo próprio não é filtrado. */
    public function test_nota_minima_de_avaliacoes_de_vale_no_card_e_na_pagina(): void
    {
        $irmao = Product::factory()->create(['is_active' => true, 'stock' => 5]);
        $irmaoCor = Product::factory()->create(['is_active' => true, 'parent_product_id' => $irmao->id, 'stock' => 5]);
        $pagina = Product::factory()->create(['is_active' => true, 'stock' => 5,
            'avaliacoes_de' => [['id' => $irmao->id, 'rotulo' => '', 'nota_minima' => 3]]]);

        $this->avaliar($pagina, 2);
        $this->avaliar($irmao, 5);
        $this->avaliar($irmaoCor, 3);
        $this->avaliar($irmaoCor, 1);

        $cards = $this->cards();
        $this->assertSame(3, (int) $cards[$pagina->id]['reviews_count']);
        $this->assertEqualsWithDelta(10 / 3, (float) $cards[$pagina->id]['reviews_avg_rating'], 0.001);
        // O irmão continua com todas as dele, inclusive a de nota 1 (nada é escondido na página dele).
        $this->assertSame(3, (int) $cards[$irmao->id]['reviews_count']);

        $props = $this->get('/produtos/'.$pagina->slug)->viewData('page')['props'];
        $notas = collect($props['reviews'] ?? [])->pluck('rating')->map(fn ($n) => (int) $n)->sort()->values()->all();
        $this->assertSame([2, 3, 5], $notas);
    }
}
