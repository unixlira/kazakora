<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Catalog\Models\Product;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * SKU do canal que aponta para um produto KZ, além do listing do produto
 * (ex.: as 8 variações do interruptor na Magalu, todas no produto #200).
 */
class MarketplaceSkuAlias extends Model
{
    protected $fillable = ['channel', 'external_sku', 'product_id', 'obs'];

    public static function produto(string $channel, ?string $sku): ?Product
    {
        $sku = trim((string) $sku);

        if ($sku === '') {
            return null;
        }

        return static::query()
            ->where('channel', $channel)
            ->where('external_sku', $sku)
            ->first()
            ?->product;
    }

    /**
     * Guarda o código extra para o próximo pedido já chegar com produto. Só
     * para anúncio sem variação separada: quando o canal manda o código da
     * variação (ML e Shopee), o do anúncio serve a vários produtos.
     */
    public static function guardar(string $channel, string $sku, ?string $variacao, Product $product): void
    {
        if (trim($sku) === '' || filled($variacao)) {
            return;
        }

        static::query()->updateOrCreate(
            ['channel' => $channel, 'external_sku' => trim($sku)],
            ['product_id' => $product->id, 'obs' => 'Guardado ao vincular o item do pedido'],
        );
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
