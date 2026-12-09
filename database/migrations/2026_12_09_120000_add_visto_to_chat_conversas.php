<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Marcar como vista" das mensagens dos marketplaces no admin (pedido do Lira
 * 09/12/2026). O nao_lidas vem do marketplace a cada sync e voltava a acender
 * o alerta mesmo depois de a equipe ler; agora a conversa guarda até que
 * mensagem a equipe já viu (visto_ate = ultima_mensagem_em na hora) e só volta
 * a contar quando chega mensagem mais nova. É só interno: nada vai para a API.
 */
return new class extends Migration
{
    private const TABELAS = ['shopee_chat_conversas', 'marketplace_chat_conversas'];

    public function up(): void
    {
        foreach (self::TABELAS as $tabela) {
            if (! Schema::hasTable($tabela) || Schema::hasColumn($tabela, 'visto_ate')) {
                continue;
            }
            Schema::table($tabela, function (Blueprint $table) {
                $table->timestamp('visto_em')->nullable();
                $table->timestamp('visto_ate')->nullable();
                $table->unsignedBigInteger('visto_por_user_id')->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABELAS as $tabela) {
            if (Schema::hasTable($tabela) && Schema::hasColumn($tabela, 'visto_ate')) {
                Schema::table($tabela, fn (Blueprint $table) => $table->dropColumn(['visto_em', 'visto_ate', 'visto_por_user_id']));
            }
        }
    }
};
