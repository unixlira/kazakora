<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fornecedor do produto (departamento Pet, 28/11/2026): nome e link de onde o
 * produto é comprado (dropshipping ou compra), para quem atende o pedido saber
 * onde pedir. Dado interno: nunca vai para a página pública (Product::$hidden).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->string('fornecedor', 255)->nullable()->after('cost_price');
            $table->string('fornecedor_link', 1000)->nullable()->after('fornecedor');
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['fornecedor', 'fornecedor_link']));
    }
};
