<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Data de entrega que o cliente viu no checkout (pedido do Lira 11/12/2026:
 * "quero saber quando é a data"). Ex.: #5543, TURBO numa sexta, "Chega até
 * ter., 15/12". Gravada ao finalizar o pedido (EntregaPrometida::doCheckout),
 * calculada no servidor com a mesma regra da tela; pedidos antigos pelo
 * comando loja:preencher-entrega-prometida (texto com "(estimada)").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->date('entrega_prometida_em')->nullable()->after('shipping_carrier_name');
            $table->string('entrega_prometida_texto', 160)->nullable()->after('entrega_prometida_em');
            $table->unsignedSmallInteger('entrega_prometida_prazo_dias')->nullable()->after('entrega_prometida_texto');
            $table->index('entrega_prometida_em');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['entrega_prometida_em']);
            $table->dropColumn(['entrega_prometida_em', 'entrega_prometida_texto', 'entrega_prometida_prazo_dias']);
        });
    }
};
