<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Carrinho salvo no aparelho (pedido 2026-12-04): o cookie kazakora_carrinho
 * guarda um código aleatório que aponta para o registro do carrinho. Sessão
 * nova (expirou, fechou o navegador, saiu da conta) com o carrinho vazio
 * recupera os itens por ele.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cart_snapshots', function (Blueprint $table) {
            $table->string('token', 64)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('cart_snapshots', function (Blueprint $table) {
            $table->dropUnique(['token']);
            $table->dropColumn('token');
        });
    }
};
