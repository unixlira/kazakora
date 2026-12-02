<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Celulares que recebem aviso de mensagem nova do WhatsApp (app de conversas,
 * pedido do Lira 29/11/2026). Uma linha por navegador/aparelho inscrito no
 * Web Push; some sozinha quando o serviço de push responde 404/410.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_push_inscricoes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Endpoint passa de 500 caracteres em alguns serviços: guarda o texto e um hash único.
            $t->text('endpoint');
            $t->char('endpoint_hash', 64)->unique();
            $t->string('p256dh', 200);
            $t->string('auth', 100);
            $t->string('aparelho', 255)->nullable();
            $t->timestamp('ultimo_aviso_em')->nullable();
            $t->timestamps();
            $t->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_push_inscricoes');
    }
};
