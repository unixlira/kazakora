<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Negociação com fornecedor (Fashion Style's, 30/11/2026): o Lira quer ver,
 * lado a lado, o preço de atacado que o fornecedor passou no catálogo e o
 * que o marketplace (Shopee, Mercado Livre, TikTok Shop) repassa para a loja
 * do próprio fornecedor em cada anúncio dele.
 *
 * - preco_catalogo_fornecedor: preço unitário do catálogo do fornecedor.
 * - repasse_marketplace_fornecedor: por canal, {preco, taxa, repasse, url,
 *   fonte, conferido_em}. "repasse" é o que sobra para a loja dele depois da
 *   comissão e da taxa fixa do marketplace.
 *
 * Dado interno: fica em Product::$hidden, nunca vai para a página pública.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('preco_catalogo_fornecedor', 10, 2)->nullable()->after('fornecedor_link');
            $table->json('repasse_marketplace_fornecedor')->nullable()->after('preco_catalogo_fornecedor');
        });
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['preco_catalogo_fornecedor', 'repasse_marketplace_fornecedor']));
    }
};
