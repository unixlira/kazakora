<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Escolha do cliente depois do pagamento (pedido do Lira 06/12/2026, conector
 * iPhone/Tipo C do Mini Power Bank): o que foi perguntado e respondido
 * (escolha_cliente), desde quando o pedido espera a resposta (nulo = não
 * espera nada) e quando a equipe foi avisada da demora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            if (! Schema::hasColumn('orders', 'escolha_cliente')) {
                $table->json('escolha_cliente')->nullable();
            }
            if (! Schema::hasColumn('orders', 'escolha_pendente_desde')) {
                $table->timestamp('escolha_pendente_desde')->nullable()->index();
            }
            if (! Schema::hasColumn('orders', 'escolha_alertada_em')) {
                $table->timestamp('escolha_alertada_em')->nullable();
            }
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            foreach (['escolha_alertada_em', 'escolha_pendente_desde', 'escolha_cliente'] as $coluna) {
                if (Schema::hasColumn('orders', $coluna)) {
                    if ($coluna === 'escolha_pendente_desde') {
                        $table->dropIndex(['escolha_pendente_desde']);
                    }
                    $table->dropColumn($coluna);
                }
            }
        });
    }
};
