<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Pedido do site pago depois (pedido do Lira 04/12/2026, #4880: boleto gerado
 * em 01/12 e pago em 04/12 não contava hoje no KoraSync nem no app de vendas):
 * pago_em = quando o pagamento foi confirmado. As métricas de venda contam
 * pelo COALESCE(pago_em, created_at) (Order::dataDaVendaSql); created_at do
 * pedido não muda.
 *
 * Preenche o histórico da loja com a hora do pagamento autorizado/capturado
 * mais antigo. Pedido sem esse pagamento fica nulo e segue pelo created_at.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('pago_em')->nullable()->after('status');
            $table->index('pago_em');
        });

        DB::table('orders')
            ->where('origin', 'loja')
            ->whereIn('status', ['paid', 'shipped', 'completed'])
            ->whereNull('pago_em')
            ->update(['pago_em' => DB::raw(
                "(select min(payments.updated_at) from payments where payments.order_id = orders.id and payments.status in ('authorized', 'captured'))"
            )]);
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['pago_em']);
            $table->dropColumn('pago_em');
        });
    }
};
