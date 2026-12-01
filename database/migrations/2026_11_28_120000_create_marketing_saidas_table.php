<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quem pediu para sair do marketing (pedido do Lira 28/11/2026): botão "Sair"
 * do WhatsApp, "sair" digitado ou o link do e-mail. Um registro por e-mail e
 * por telefone (chave do WhatsApp, sem o nono dígito), para valer também para
 * quem não tem conta na loja. Todo disparo de marketing (carrinho abandonado,
 * blog, promoções, campanhas) consulta esta tabela antes de enviar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketing_saidas', function (Blueprint $t) {
            $t->id();
            $t->string('tipo', 10); // email, telefone
            $t->string('valor', 160);
            $t->string('origem', 40);
            $t->timestamps();
            $t->unique(['tipo', 'valor']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketing_saidas');
    }
};
