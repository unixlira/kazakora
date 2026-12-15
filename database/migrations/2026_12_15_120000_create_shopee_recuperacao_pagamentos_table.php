<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Histórico da mensagem de recuperação de pagamento da Shopee (15/12/2026):
 * uma linha por pedido (order_sn único), gravada ANTES de chamar a Shopee.
 * É o que impede mandar duas vezes para o mesmo pedido, inclusive depois de
 * reiniciar, e o que limita a uma mensagem por cliente em 24 h.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('shopee_recuperacao_pagamentos')) {
            return;
        }

        Schema::create('shopee_recuperacao_pagamentos', function (Blueprint $table) {
            $table->id();
            $table->string('order_sn', 40)->unique();
            $table->unsignedBigInteger('buyer_user_id')->index();
            $table->dateTime('pedido_criado_em')->nullable();
            // enviando | enviado | ignorado | erro_verificacao | falhou | incerto
            $table->string('status', 20)->index();
            $table->string('status_shopee', 30)->nullable();
            $table->string('message_id', 60)->nullable();
            $table->unsignedTinyInteger('tentativas')->default(0);
            $table->text('detalhe')->nullable();
            $table->dateTime('enviado_em')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopee_recuperacao_pagamentos');
    }
};
