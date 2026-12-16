<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Checkout "pagamento primeiro" (V2 experimental, pedido do Lira 15/12/2026):
 * o pedido nasce pago e sem endereço; NF-e, etiqueta e separação esperam os
 * dados de entrega. A variante do teste A/B fica no pedido e nos leads.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            // atual | pagamento_primeiro | pagamento_primeiro_trocou (nulo = antes do teste).
            $table->string('checkout_variante', 30)->nullable();
            // Preenchido enquanto faltam nome/contato/endereço: nada de NF-e, etiqueta ou separação.
            $table->timestamp('aguardando_dados_entrega_desde')->nullable()->index();
            $table->timestamp('dados_entrega_completos_em')->nullable();
            $table->unsignedTinyInteger('lembretes_dados_entrega')->default(0);
            $table->timestamp('ultimo_lembrete_dados_em')->nullable();
            // Preço da página (sem CEP) menos o que o checkout atual cobraria com o CEP real:
            // positivo = a loja absorveu. Só relatório; nunca cobrado do cliente.
            $table->decimal('diferenca_frete_absorvida', 10, 2)->nullable();
            // Conta criada no pagamento sem o nome: boas-vindas só quando os dados chegam.
            $table->boolean('conta_nova_pagamento_primeiro')->default(false);
        });

        foreach (['leads', 'lead_checkout'] as $tabela) {
            Schema::table($tabela, function (Blueprint $table) {
                $table->string('checkout_variante', 30)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['aguardando_dados_entrega_desde']);
            $table->dropColumn([
                'checkout_variante', 'aguardando_dados_entrega_desde', 'dados_entrega_completos_em',
                'lembretes_dados_entrega', 'ultimo_lembrete_dados_em', 'diferenca_frete_absorvida',
                'conta_nova_pagamento_primeiro',
            ]);
        });

        foreach (['leads', 'lead_checkout'] as $tabela) {
            Schema::table($tabela, function (Blueprint $table) {
                $table->dropColumn('checkout_variante');
            });
        }
    }
};
