<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Frete pago pelo comprador que VEIO no pagamento do MP (shipping_amount),
 * 03/12/2026. Quando vem, o líquido do MP já o soma; quando não vem (pedido
 * #5019), o ML credita à parte.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mercado_pago_pagamentos', function (Blueprint $table) {
            $table->decimal('frete_comprador', 10, 2)->nullable()->after('cupom_mp');
        });
    }

    public function down(): void
    {
        Schema::table('mercado_pago_pagamentos', function (Blueprint $table) {
            $table->dropColumn('frete_comprador');
        });
    }
};
