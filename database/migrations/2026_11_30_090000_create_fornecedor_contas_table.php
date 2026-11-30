<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conta com o fornecedor por pedido (pedido do Lira em 30/11/2026): ele
 * retira o produto no fornecedor sem pagar e só paga quando a plataforma
 * deposita o dinheiro daquela venda. Cada linha é um pedido retirado, com o
 * custo congelado no dia da retirada e o repasse real da plataforma quando
 * ele aparece (ver ContaFornecedor e RepasseDoPedido).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fornecedor_contas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->string('canal', 40);
            $table->string('external_order_id')->nullable();
            $table->date('vendido_em')->nullable();
            $table->date('retirado_em');
            $table->decimal('custo', 12, 2);
            $table->json('itens');
            $table->dateTime('repasse_em')->nullable();
            $table->decimal('repasse_valor', 12, 2)->nullable();
            $table->string('repasse_fonte', 120)->nullable();
            $table->dateTime('avisado_em')->nullable();
            $table->dateTime('pago_fornecedor_em')->nullable();
            $table->string('observacao')->nullable();
            $table->timestamps();

            $table->index(['repasse_em', 'avisado_em']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fornecedor_contas');
    }
};
