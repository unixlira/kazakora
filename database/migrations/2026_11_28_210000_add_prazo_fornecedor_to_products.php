<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Prazo do fornecedor (pedido do Lira 28/11/2026, projetor #656 do
 * AliExpress): dias úteis mínimo e máximo que o fornecedor leva para entregar.
 * Preenchido no produto (ou no pai das variações), toda promessa de prazo do
 * produto passa a ser "Chega entre DD/MM e DD/MM" por ele. Vazio = como antes.
 * Ver App\Modules\Checkout\Support\PrazoDoFornecedor.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedSmallInteger('prazo_fornecedor_min')->nullable()->after('fornecedor_link');
            $table->unsignedSmallInteger('prazo_fornecedor_max')->nullable()->after('prazo_fornecedor_min');
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['prazo_fornecedor_min', 'prazo_fornecedor_max']));
    }
};
