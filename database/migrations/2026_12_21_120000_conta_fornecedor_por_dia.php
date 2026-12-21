<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tela "Conta do fornecedor" (pedido do Lira em 21/12/2026): a dívida com a
 * Kicool organizada por dia de retirada, igual à planilha dele. Cada linha
 * continua sendo um pedido retirado, mas agora também pode ser:
 *  - uma linha da planilha sem pedido ligado (order_id vazio, descricao);
 *  - uma compra de estoque com prazo (vence_em, ex.: cesto de bambu 03/11);
 *  - um pedido em espera (devolução, mediação, cancelamento) que só é pago
 *    ou devolvido à Kicool depois que o Lira decide (decisao).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('fornecedor_contas', function (Blueprint $table) {
            $table->foreignId('order_id')->nullable()->change();
            $table->string('fornecedor', 60)->default('Kicool')->after('id');
            $table->string('origem', 20)->default('automatico')->after('observacao');
            $table->string('descricao')->nullable()->after('origem');
            $table->date('vence_em')->nullable()->after('descricao');
            $table->string('espera_motivo')->nullable()->after('vence_em');
            $table->string('decisao', 20)->nullable()->after('espera_motivo');
            $table->dateTime('decidido_em')->nullable()->after('decisao');
            $table->dateTime('devolvido_fornecedor_em')->nullable()->after('decidido_em');
            $table->decimal('perda_extra', 12, 2)->nullable()->after('devolvido_fornecedor_em');
            $table->string('perda_motivo')->nullable()->after('perda_extra');

            $table->index('retirado_em');
        });
    }

    public function down(): void
    {
        Schema::table('fornecedor_contas', function (Blueprint $table) {
            $table->dropIndex(['retirado_em']);
            $table->dropColumn(['fornecedor', 'origem', 'descricao', 'vence_em', 'espera_motivo', 'decisao', 'decidido_em', 'devolvido_fornecedor_em', 'perda_extra', 'perda_motivo']);
        });
    }
};
