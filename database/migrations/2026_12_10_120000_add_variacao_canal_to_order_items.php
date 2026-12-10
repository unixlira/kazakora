<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Variação que o canal mandou no pedido (Mercado Livre variation_attributes,
 * Shopee model_name). Pedido do Lira 10/12/2026: a separação se perdia na
 * cor/tamanho, que só existia no fim do título do anúncio. Ver VariacaoDoItem.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('order_items', 'variacao_canal')) {
            return;
        }

        Schema::table('order_items', function (Blueprint $table) {
            $table->string('variacao_canal', 191)->nullable()->after('product_name');
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('order_items', 'variacao_canal')) {
            Schema::table('order_items', function (Blueprint $table) {
                $table->dropColumn('variacao_canal');
            });
        }
    }
};
