<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Marketplace\Models\ProductChannelListing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Acha o produto local de um anúncio de canal sem cair em produto excluído,
 * e evita criar duplicata quando o anúncio já tem produto.
 *
 * BUG REAL 2026-12-19 (pedido #6111, Mercado Livre MLB7217644920): o
 * anúncio tinha DOIS vínculos — um antigo, apontando para um produto
 * excluído (#9, soft delete), e o atual, do produto #805 com nota fiscal
 * em dia. A busca pegava o primeiro vínculo, o produto excluído vinha null
 * e o auto-import criava o #807 ("ML-MLB7217644920-asdI", sem dados
 * fiscais). A NF-e travou e ficou repetindo o erro a cada rodada. A
 * bicicleta MLB7451221386 já tinha 4 cópias assim (525, 528, 799, 809).
 */
class ProdutoDoAnuncio
{
    /**
     * Vínculo do anúncio cujo produto ainda existe: a variação exata
     * primeiro, depois o vínculo genérico (sem variação).
     */
    public static function listing(string $channel, string $externalId, ?string $externalModelId): ?ProductChannelListing
    {
        $query = self::listingsVivos($channel, $externalId);

        if ($externalModelId !== null && $externalModelId !== '') {
            $exato = (clone $query)->where('external_model_id', $externalModelId)->orderBy('id')->first();

            if ($exato) {
                return $exato;
            }
        }

        return (clone $query)->whereNull('external_model_id')->orderBy('id')->first();
    }

    public static function existente(string $channel, string $externalId, ?string $externalModelId): ?Product
    {
        return self::listing($channel, $externalId, $externalModelId)?->product;
    }

    /** Vínculos do anúncio cujo produto não foi excluído. */
    public static function listingsVivos(string $channel, string $externalId): Builder
    {
        return ProductChannelListing::query()
            ->where('channel', $channel)
            ->where('external_id', $externalId)
            ->whereHas('product');
    }

    /**
     * Produto já criado antes pelo auto-import deste anúncio (SKU sintético
     * "ML-{id}" ou "ML-{id}-xxxx"), ainda vivo. Só para anúncio sem
     * variação: com variação, cada uma tem o seu produto e o SKU sintético
     * é o mesmo para todas.
     */
    public static function porSkuSintetico(string $skuBase, ?string $externalModelId): ?Product
    {
        if ($externalModelId !== null && $externalModelId !== '') {
            return null;
        }

        return Product::query()
            ->where(fn ($q) => $q->where('sku', $skuBase)->orWhere('sku', 'like', $skuBase.'-____'))
            ->orderByRaw('CASE WHEN sku = ? THEN 0 ELSE 1 END', [$skuBase])
            ->orderBy('id')
            ->first();
    }

    /**
     * Produto novo de um anúncio que já teve outro produto (excluído, ou
     * outra variação): copia os dados fiscais do irmão para a NF-e não
     * travar. Melhor esforço: nunca derruba a importação do pedido.
     */
    public static function herdarDadosFiscais(Product $novo, string $externalId, string $skuBase): void
    {
        try {
            if ($novo->fiscalData()->exists()) {
                return;
            }

            $irmaos = Product::withTrashed()
                ->whereKeyNot($novo->id)
                ->where(fn ($q) => $q
                    ->whereIn('id', ProductChannelListing::query()->where('external_id', $externalId)->select('product_id'))
                    ->orWhere('sku', $skuBase)
                    ->orWhere('sku', 'like', $skuBase.'-____'))
                ->pluck('id');

            if ($irmaos->isEmpty()) {
                return;
            }

            $fonte = ProductFiscalData::query()
                ->whereIn('product_id', $irmaos)
                ->whereNotNull('ncm')
                ->where('ncm', '!=', '')
                ->latest('updated_at')
                ->first();

            if (! $fonte) {
                return;
            }

            $dados = collect($fonte->getAttributes())
                ->only($fonte->getFillable())
                ->except(['product_id'])
                ->all();

            $novo->fiscalData()->create($dados);

            Log::info('marketplace.auto_import.fiscal_herdado', [
                'product_id' => $novo->id,
                'de_product_id' => $fonte->product_id,
                'external_id' => $externalId,
            ]);
        } catch (Throwable $exception) {
            Log::warning('marketplace.auto_import.fiscal_herdado_falhou', [
                'product_id' => $novo->id,
                'external_id' => $externalId,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
