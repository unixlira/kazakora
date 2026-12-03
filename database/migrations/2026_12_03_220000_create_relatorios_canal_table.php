<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Relatório mensal de canal (Mercado Livre primeiro, 03/12/2026): o retrato
 * de um período já fechado (vendas, visitas, ADS, lucro, anúncios e
 * reputação), guardado para o histórico, mais as otimizações que o gestor
 * escreve. Gerado por marketplace:relatorio-ml (dia 1 de cada mês ou pelo
 * botão "Gerar agora").
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('relatorios_canal', function (Blueprint $table) {
            $table->id();
            $table->string('canal', 30);
            $table->date('de');
            $table->date('ate');
            $table->json('dados');
            $table->text('otimizacoes')->nullable();
            $table->timestamp('gerado_em');
            $table->timestamps();
            $table->unique(['canal', 'de', 'ate']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('relatorios_canal');
    }
};
