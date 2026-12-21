<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Radar low ticket Latam (Lira, 2026-12-21): o radar de PDF passa a ter duas
 * listas — "pdf-mundo" (a coleta de 17/11) e "low-ticket-latam" (infoproduto
 * de US$ 1–30 em espanhol, método do Guilherme Emanoel: Z-MAN, Agencia 3IA).
 * Reimportar uma lista só inativa ofertas da mesma lista.
 *
 * Novos sinais: formato do criativo, destino (página, checkout, WhatsApp,
 * DM, quiz), preço convertido em dólar, anunciantes distintos, melhor posição
 * por impressões e a marca "não copiar" (sexual, remédio, dinheiro fácil).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pdf_ofertas', function (Blueprint $table) {
            $table->string('radar', 30)->default('pdf-mundo')->after('chave')->index();
            $table->decimal('preco_usd', 10, 2)->nullable()->after('moeda');
            $table->string('formato', 30)->nullable()->after('preco_usd')->index();
            $table->string('destino', 20)->nullable()->after('formato')->index();
            $table->unsignedInteger('anunciantes')->default(1)->after('variacoes');
            $table->unsignedSmallInteger('melhor_posicao')->nullable()->after('anunciantes');
            $table->string('nao_copiar', 80)->nullable()->after('pontuacao');
            $table->boolean('concorrente_zman')->default(false)->after('nao_copiar');
        });

        Schema::table('pdf_oferta_anuncios', function (Blueprint $table) {
            $table->string('formato', 30)->nullable()->after('variacoes');
            $table->unsignedSmallInteger('duracao_s')->nullable()->after('formato');
            $table->string('destino', 20)->nullable()->after('duracao_s');
        });
    }

    public function down(): void
    {
        Schema::table('pdf_oferta_anuncios', function (Blueprint $table) {
            $table->dropColumn(['formato', 'duracao_s', 'destino']);
        });

        Schema::table('pdf_ofertas', function (Blueprint $table) {
            $table->dropIndex(['radar']);
            $table->dropIndex(['formato']);
            $table->dropIndex(['destino']);
            $table->dropColumn(['radar', 'preco_usd', 'formato', 'destino', 'anunciantes', 'melhor_posicao', 'nao_copiar', 'concorrente_zman']);
        });
    }
};
