<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carteira da Shopee por lançamento (auditoria de 03/12/2026): o crédito do
 * pedido (ESCROW_VERIFIED_ADD/MINUS) e os ajustes depois dele (devolução,
 * compensação, objeto perdido) são o que a Shopee pagou de fato.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shopee_carteira_lancamentos', function (Blueprint $table) {
            $table->id();
            $table->string('transaction_id', 40)->unique();
            $table->string('order_sn', 40)->nullable()->index();
            $table->string('tipo', 60)->nullable();
            $table->decimal('valor', 12, 2);
            $table->dateTime('data');
            $table->string('descricao', 190)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shopee_carteira_lancamentos');
    }
};
