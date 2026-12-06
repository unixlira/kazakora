<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sanfona "Especificações", a última da página do produto (pedido do Lira
 * 06/12/2026, Mini Power Bank 10000mAh). products.especificacoes guarda o que
 * a página mostra no lugar do cadastro, rótulo => valor (ex. Marca e Modelo):
 * o brand/model do cadastro continuam iguais porque vão para o Mercado Livre,
 * o Bling e a Shopee. A variação sem valor próprio usa o do produto pai. Cor,
 * medidas e peso continuam vindo do cadastro de cada variação (FichaTecnica).
 * Produto com a coluna vazia não mostra a sanfona.
 */
return new class extends Migration
{
    /** Mini Power Bank 10000mAh (pai 18; variações 17 rosa, 19 branco, 734 verde, 136 sortido). */
    private const ESPECIFICACOES = [
        18 => ['Marca' => 'KazaKora', 'Modelo' => 'Mini Power Bank 10000mAh'],
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('products', 'especificacoes')) {
            Schema::table('products', function (Blueprint $table) {
                $table->json('especificacoes')->nullable()->after('color');
            });
        }

        foreach (self::ESPECIFICACOES as $id => $especificacoes) {
            // Só no Power Bank de verdade: em outro banco o id 18 pode ser outro produto.
            DB::table('products')
                ->where('id', $id)
                ->whereNull('especificacoes')
                ->where('name', 'like', '%Power Bank%')
                ->update(['especificacoes' => json_encode($especificacoes, JSON_UNESCAPED_UNICODE)]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'especificacoes')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('especificacoes'));
        }
    }
};
