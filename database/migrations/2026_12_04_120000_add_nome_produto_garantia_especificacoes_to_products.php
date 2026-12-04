<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auditoria da página de produto (pedido do Lira 04/12/2026):
 * - nome_produto: o nome do produto para o H1 e o <title> (o "name" segue sendo a headline dos cards);
 * - garantia_meses: garantia oferecida além da legal de 90 dias;
 * - especificacoes: ficha técnica do cadastro, pares [rótulo, valor], mostrada em tabela própria.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('nome_produto')->nullable()->after('name');
            $table->unsignedTinyInteger('garantia_meses')->nullable()->after('nome_produto');
            $table->json('especificacoes')->nullable()->after('garantia_meses');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['nome_produto', 'garantia_meses', 'especificacoes']);
        });
    }
};
