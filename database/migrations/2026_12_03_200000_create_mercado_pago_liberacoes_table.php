<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Auditoria do financeiro (03/12/2026): o razão do Mercado Pago
 * (relatório de liberações, uma linha por movimento) é o que de fato entrou
 * e saiu da conta por venda. Com ele o repasse do ML deixa de ser previsto
 * quando o dinheiro é liberado, e o custo de devolução (frete de retorno,
 * mediação perdida) aparece mesmo em venda cancelada.
 *
 * Em mercado_pago_pagamentos:
 *  - envio_id: envio do ML da cobrança de frete do pagamento (ou, no
 *    pagamento de frete do comprador "marketplace_shipment", o próprio envio);
 *  - cobrancas_devolvidas: cobranças da loja que o MP devolveu (tarifa,
 *    frete) — o reembolso bruto não as desconta;
 *  - status_liberacao: money_release_status (released/pending).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mercado_pago_pagamentos', function (Blueprint $table) {
            $table->string('envio_id', 30)->nullable()->after('ml_order_id')->index();
            $table->decimal('cobrancas_devolvidas', 10, 2)->nullable()->after('frete_comprador');
            $table->string('status_liberacao', 20)->nullable()->after('data_liberacao');
        });

        Schema::create('mercado_pago_liberacoes', function (Blueprint $table) {
            $table->id();
            $table->dateTime('data');
            $table->string('mp_payment_id', 30)->index();
            $table->string('descricao', 60)->nullable();
            $table->decimal('credito', 12, 2)->default(0);
            $table->decimal('debito', 12, 2)->default(0);
            $table->decimal('bruto', 12, 2)->nullable();
            $table->decimal('tarifa', 12, 2)->nullable();
            $table->decimal('saldo', 14, 2)->nullable();
            $table->string('chave', 40)->unique();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mercado_pago_liberacoes');
        Schema::table('mercado_pago_pagamentos', function (Blueprint $table) {
            $table->dropColumn(['envio_id', 'cobrancas_devolvidas', 'status_liberacao']);
        });
    }
};
