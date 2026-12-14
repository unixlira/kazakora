<?php

use App\Modules\Catalog\Models\Product;
use Illuminate\Database\Migrations\Migration;

/**
 * Aviso de entrega do Natal no Livro Falante (pedido do Lira 14/12/2026), logo abaixo do Comprar.
 * Grava só a chave "avisos" do pagina_brinquedo do produto 620, sem tocar no resto do conteúdo
 * (o conteúdo de produção não é igual ao arquivo database/paginas-brinquedo).
 *
 * Datas conferidas no /frete/prazo do livro em 14/12: a Entrega Normal leva até 18 dias úteis
 * (Manaus), então não promete Natal; a Entrega Expressa chegou em até 4 dias úteis nas 8 capitais
 * consultadas (pedido de 17/12 chega até 23/12). Cada aviso some sozinho depois do dia "ate".
 * Sem as palavras proibidas da página de brinquedo (frete, grátis).
 */
return new class extends Migration
{
    private const ID = 620;

    private const SLUG = 'livro-falante-bilingue-kits';

    private const AVISOS = [
        [
            'titulo' => 'Para o Natal:',
            'texto' => 'com a Entrega Expressa, pedidos até 17/12 chegam antes do Natal nas capitais. Digite seu CEP e veja a data exata.',
            'icone' => 'truck',
            'ate' => '2026-12-17',
        ],
        [
            'titulo' => 'Ainda dá tempo?',
            'texto' => 'Digite seu CEP e veja a data: com a Entrega Expressa, em muitas regiões ainda chega antes do Natal.',
            'icone' => 'truck',
            'ate' => '2026-12-21',
        ],
    ];

    public function up(): void
    {
        $produto = Product::query()->whereKey(self::ID)->where('slug', self::SLUG)->first();
        if (! $produto || ! is_array($produto->pagina_brinquedo) || $produto->pagina_brinquedo === []) {
            return;
        }

        $pagina = $produto->pagina_brinquedo;
        $pagina['avisos'] = self::AVISOS;
        $produto->pagina_brinquedo = $pagina;
        $produto->saveQuietly();
    }

    public function down(): void
    {
        $produto = Product::query()->whereKey(self::ID)->where('slug', self::SLUG)->first();
        if (! $produto || ! is_array($produto->pagina_brinquedo)) {
            return;
        }

        $pagina = $produto->pagina_brinquedo;
        unset($pagina['avisos']);
        $produto->pagina_brinquedo = $pagina;
        $produto->saveQuietly();
    }
};
