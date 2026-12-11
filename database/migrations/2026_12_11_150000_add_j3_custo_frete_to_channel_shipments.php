<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Custo da J3 (pós-paga) gravado no envio do pedido do site que saiu por ela
 * (decisão do Lira em 11/12/2026). Guardado no envio para o custo de um
 * pedido antigo não mudar quando J3_CUSTO_FRETE mudar. Envio sem valor
 * gravado (rastreio colado à mão) usa o J3_CUSTO_FRETE atual.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_shipments', function (Blueprint $table) {
            $table->decimal('j3_custo_frete', 10, 2)->nullable()->after('j3_order_code');
        });
    }

    public function down(): void
    {
        Schema::table('channel_shipments', function (Blueprint $table) {
            $table->dropColumn('j3_custo_frete');
        });
    }
};
