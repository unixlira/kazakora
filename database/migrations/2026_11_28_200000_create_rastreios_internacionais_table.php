<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Rastreio internacional do pedido (28/11/2026): código do fornecedor
 * estrangeiro (AliExpress/Cainiao, LP...) registrado num provedor de rastreio
 * (17TRACK hoje; a API do AliExpress Dropshipping depois) e o cache dos
 * eventos, atualizado pelo webhook e pelo comando de reserva. A tela do
 * cliente lê só daqui, nunca chama a API na hora.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('rastreios_internacionais', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained('orders')->cascadeOnDelete();
            $table->string('codigo', 64);
            $table->string('provedor', 32)->default('17track');
            // Transportadora que o provedor detectou (uso interno: só o admin vê).
            $table->string('transportadora', 120)->nullable();
            $table->string('status', 40)->nullable();
            $table->string('sub_status', 60)->nullable();
            $table->json('eventos')->nullable();
            $table->timestamp('registrado_em')->nullable();
            $table->timestamp('ultimo_evento_em')->nullable();
            $table->timestamp('consultado_em')->nullable();
            $table->timestamp('parado_em')->nullable();
            $table->unsignedSmallInteger('tentativas')->default(0);
            $table->string('erro', 500)->nullable();
            $table->timestamps();

            $table->unique(['order_id', 'codigo']);
            $table->index('codigo');
            $table->index(['registrado_em', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('rastreios_internacionais');
    }
};
