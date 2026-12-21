<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SKU de expedição (pedido do Lira 21/12/2026: "tem sku diferente no
 * korasync, mesmo que de marketplaces diferentes deve seguir corretamente
 * para a expedição"). O mesmo item físico pode existir como vários
 * cadastros (um por anúncio/canal, nascidos no auto-import). Nenhum é
 * apagado nem fundido: o cadastro duplicado só aponta para o canônico, e a
 * fila do KoraSync, as etiquetas e a conta do fornecedor passam a usar o
 * SKU, o nome, a foto e o kit do canônico. Nulo = o próprio produto.
 *
 * sku_expedicao: SKU legível para a separação quando o SKU do cadastro é o
 * automático do anúncio ("ML-MLB7217644920-asdI"). Caso real 21/12/2026,
 * pedido #6111: ring light embalado como máquina de algodão doce porque os
 * dois SKUs eram "ML-MLB…" quase iguais. O sku original fica (o
 * auto-import e os canais casam por ele).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->foreignId('expedicao_produto_id')->nullable()->after('parent_product_id')
                ->constrained('products')->nullOnDelete();
            $table->string('sku_expedicao', 60)->nullable()->unique()->after('sku');
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['sku_expedicao']);
            $table->dropColumn('sku_expedicao');
            $table->dropConstrainedForeignId('expedicao_produto_id');
        });
    }
};
