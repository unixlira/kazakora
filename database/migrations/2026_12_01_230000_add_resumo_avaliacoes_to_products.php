<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Resumo das avaliações" da página do produto (pedido do Lira 01/12/2026,
 * seção no estilo da página do fornecedor dos Blocos Magnéticos): um parágrafo
 * curto escrito a partir das avaliações reais do produto. Sem texto gravado a
 * caixa não aparece. Preenchido pelo comando avaliacoes:resumir.
 */
return new class extends Migration
{
    /** Blocos Magnéticos (pai 653): resumo das 47 avaliações importadas em 01/12/2026. */
    private const RESUMOS = [
        653 => 'Quem comprou conta que as crianças amam montar e criar cenários com a imaginação, longe das telas, e elogia o ímã forte e o bom acabamento das peças. Muitos compraram para presente e destacam a entrega rápida e a embalagem caprichada. Alguns acharam os blocos pequenos e um cliente recebeu o kit com 2 bloquinhos faltando.',
    ];

    public function up(): void
    {
        if (! Schema::hasColumn('products', 'resumo_avaliacoes')) {
            Schema::table('products', function (Blueprint $table) {
                $table->text('resumo_avaliacoes')->nullable()->after('avaliacoes_de');
            });
        }

        foreach (self::RESUMOS as $id => $texto) {
            DB::table('products')->where('id', $id)->whereNull('resumo_avaliacoes')->update(['resumo_avaliacoes' => $texto]);
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('products', 'resumo_avaliacoes')) {
            Schema::table('products', fn (Blueprint $table) => $table->dropColumn('resumo_avaliacoes'));
        }
    }
};
