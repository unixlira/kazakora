<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Origem da venda (T0.3, 04/12/2026): UTMs e fbclid da visita que trouxe o
 * cliente (cookie kazakora_utm, 30 dias, UtmDoVisitante), gravados no pedido
 * do site para o admin ver a campanha e o anúncio. Nulos nos pedidos antigos
 * e nos de marketplace.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('utm_source', 100)->nullable();
            $table->string('utm_medium', 100)->nullable();
            $table->string('utm_campaign', 255)->nullable();
            $table->string('utm_content', 255)->nullable();
            $table->string('utm_term', 255)->nullable();
            $table->string('fbclid', 500)->nullable();
            $table->timestamp('utm_capturado_em')->nullable();
            $table->index('utm_campaign');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropIndex(['utm_campaign']);
            $table->dropColumn(['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'fbclid', 'utm_capturado_em']);
        });
    }
};
