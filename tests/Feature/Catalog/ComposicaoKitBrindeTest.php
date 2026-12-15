<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ComposicaoKit;
use Tests\TestCase;

/** Regra do Lira 15/12/2026: brinde físico só aparece na separação de venda do site. */
class ComposicaoKitBrindeTest extends TestCase
{
    private function produto(array $attrs): Product
    {
        return (new Product)->forceFill(array_merge(['name' => 'Videogame', 'nome_interno' => null], $attrs));
    }

    public function test_marketplace_nunca_recebe_o_brinde(): void
    {
        $p = $this->produto(['brinde_fisico' => ['nome' => 'Power Bank', 'quantidade' => 1]]);
        $this->assertSame([], ComposicaoKit::itens($p, 1, false));
        $this->assertSame([], ComposicaoKit::itens($p, 1));
    }

    public function test_site_recebe_o_brinde_junto_do_produto(): void
    {
        $p = $this->produto(['brinde_fisico' => ['nome' => 'Power Bank', 'quantidade' => 1]]);
        $this->assertSame([
            ['nome' => 'Videogame', 'quantidade' => 2],
            ['nome' => 'BRINDE Power Bank', 'quantidade' => 2],
        ], ComposicaoKit::itens($p, 2, true));
    }

    public function test_kit_sem_brinde_fica_igual(): void
    {
        $p = $this->produto(['kit_itens' => [['nome' => 'Livro', 'quantidade' => 1], ['nome' => 'Lousa', 'quantidade' => 1]]]);
        $this->assertSame([['nome' => 'Livro', 'quantidade' => 1], ['nome' => 'Lousa', 'quantidade' => 1]], ComposicaoKit::itens($p, 1, false));
        $this->assertSame(ComposicaoKit::itens($p, 1, false), ComposicaoKit::itens($p, 1, true));
    }
}
