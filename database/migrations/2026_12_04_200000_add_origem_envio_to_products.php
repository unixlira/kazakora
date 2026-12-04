<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Origem do envio por produto (pedido do Lira 04/12/2026): 'estoque_local'
 * (sai do galpão, prazo normal da loja) ou 'dropshipping' (comprado no
 * fornecedor a cada venda: prazo do fornecedor, botão "Comprar no
 * fornecedor" e rastreio internacional no pedido). Antes era deduzido do
 * texto do fornecedor e do prazo; agora é uma escolha no cadastro.
 *
 * Todos entram como estoque local. Quem é dropshipping em produção é
 * marcado depois do deploy por `php artisan loja:origem-envio
 * --dropshipping=...` (ids de produção não existem no banco do CI).
 * Fornecedor, link e prazo ficam como estão.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('origem_envio', 20)->default('estoque_local')->after('prazo_fornecedor_max');
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('origem_envio'));
    }
};
