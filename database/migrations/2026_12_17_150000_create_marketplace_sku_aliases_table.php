<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * SKU do canal -> produto KZ (17/12/2026). product_channel_listings é
 * unique (product_id, channel): um produto só tem UM anúncio por canal. Na
 * Magalu o interruptor (#200) virou 8 SKUs de variação (TUYA-INTER-P-1..4 e
 * B-1..4) e só o P-1 cabia no listing ('200-magalu' deu Duplicate entry);
 * pedido de qualquer outra variação ficava sem produto. Tabela nova, só
 * aditiva: os listings dos outros canais não mudam.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_sku_aliases', function (Blueprint $table) {
            $table->id();
            $table->string('channel', 40);
            $table->string('external_sku');
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('obs')->nullable();
            $table->timestamps();

            $table->unique(['channel', 'external_sku']);
            $table->index('product_id');
        });

        // Só no banco onde o #200 é mesmo o interruptor (produção).
        if (DB::table('products')->where('id', 200)->where('sku', 'UTE-INT-SEM-TOU-PRE-0001')->exists()) {
            $agora = now();

            foreach (['P' => 'Preto', 'B' => 'Branco'] as $letra => $cor) {
                foreach ([1, 2, 3, 4] as $teclas) {
                    DB::table('marketplace_sku_aliases')->insertOrIgnore([
                        'channel' => 'magalu',
                        'external_sku' => "TUYA-INTER-{$letra}-{$teclas}",
                        'product_id' => 200,
                        'obs' => "Interruptor {$cor} {$teclas} tecla(s) - grupo Magalu 03b76e4e",
                        'created_at' => $agora,
                        'updated_at' => $agora,
                    ]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_sku_aliases');
    }
};
