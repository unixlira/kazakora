<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Frete e cupom que o Mercado Pago desconta de cada pagamento (03/12/2026).
 * O líquido do MP desconta a tarifa CHEIA de envio e não soma o frete que o
 * comprador pagou (o ML credita à parte); a conciliação troca esse frete
 * pelo frete líquido do ML, igual ao "Total" do detalhe da venda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mercado_pago_pagamentos', function (Blueprint $table) {
            $table->decimal('frete_mp', 10, 2)->nullable()->after('reembolsado');
            $table->decimal('cupom_mp', 10, 2)->nullable()->after('frete_mp');
        });
    }

    public function down(): void
    {
        Schema::table('mercado_pago_pagamentos', function (Blueprint $table) {
            $table->dropColumn(['frete_mp', 'cupom_mp']);
        });
    }
};
