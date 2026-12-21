<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Decisões da tela Produtos › SKU de expedição (pedido do Lira 21/12/2026:
 * a auditoria na tela do admin, não em planilha). Quando alguém responde
 * "não são o mesmo produto", "o cadastro está certo", "não é kit"..., a
 * pendência some da lista e não volta. Uma linha por pendência (chave).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sku_expedicao_decisoes', function (Blueprint $table) {
            $table->id();
            $table->string('chave', 120)->unique();
            $table->string('tipo', 30);
            $table->string('decisao', 40);
            $table->json('dados')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sku_expedicao_decisoes');
    }
};
