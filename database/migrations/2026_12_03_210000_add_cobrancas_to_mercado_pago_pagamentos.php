<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cobranças do pagamento do MP, uma por coluna (03/12/2026): a tarifa de venda
 * do ML (ml_sale_fee), o custo de cobrança do MP (mp_processing_fee) e o que
 * não tem nome conhecido (outras_tarifas, com os nomes). O pagamento é a fonte
 * da verdade do repasse do Mercado Livre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mercado_pago_pagamentos', function (Blueprint $table) {
            $table->decimal('tarifa_ml', 10, 2)->nullable()->after('cupom_mp');
            $table->decimal('custo_mp', 10, 2)->nullable()->after('tarifa_ml');
            $table->decimal('outras_tarifas', 10, 2)->nullable()->after('custo_mp');
            $table->string('outras_tarifas_nomes', 190)->nullable()->after('outras_tarifas');
        });
    }

    public function down(): void
    {
        Schema::table('mercado_pago_pagamentos', function (Blueprint $table) {
            $table->dropColumn(['tarifa_ml', 'custo_mp', 'outras_tarifas', 'outras_tarifas_nomes']);
        });
    }
};
