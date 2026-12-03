<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Avaliação da loja e do atendimento (pedido do Lira 03/12/2026): no mesmo
 * link de avaliação do pedido, o cliente dá uma nota para a loja (site,
 * entrega, embalagem) e outra para o atendimento. Uma por pedido.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('avaliacoes_loja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->unsignedTinyInteger('nota_loja')->nullable();
            $table->unsignedTinyInteger('nota_atendimento')->nullable();
            $table->text('comentario')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('avaliacoes_loja');
    }
};
