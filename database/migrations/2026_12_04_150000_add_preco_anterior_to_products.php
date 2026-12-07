<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plano da página de produto (T1.3, pedido do Lira 04/12/2026): preço "de" só com o preço
 * anterior praticado (CDC). regra_preco_anterior liga a regra por produto (por enquanto, só
 * o compressor): ligada, o riscado e o % saem de preco_anterior, e só se preco_anterior_data
 * for dos últimos 90 dias.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('regra_preco_anterior')->default(false)->after('discount_amount');
            $table->decimal('preco_anterior', 10, 2)->nullable()->after('regra_preco_anterior');
            $table->date('preco_anterior_data')->nullable()->after('preco_anterior');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['regra_preco_anterior', 'preco_anterior', 'preco_anterior_data']);
        });
    }
};
