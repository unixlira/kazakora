<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Texto alternativo de cada foto do produto (pedido do Lira 06/12/2026, SEO
 * do Google Imagens): descreve o que a foto mostra. Sem texto, a página usa
 * o nome do produto, como antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('product_images', 'alt')) {
            Schema::table('product_images', function (Blueprint $table) {
                $table->string('alt', 160)->nullable()->after('mini_path');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('product_images', 'alt')) {
            Schema::table('product_images', function (Blueprint $table) {
                $table->dropColumn('alt');
            });
        }
    }
};
