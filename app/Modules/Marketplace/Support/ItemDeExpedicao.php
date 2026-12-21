<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Checkout\Models\OrderItem;

/**
 * Como a expedição enxerga um item de pedido (SKU de expedição, pedido do
 * Lira 21/12/2026: "tem sku diferente no korasync"). O mesmo item físico
 * vendido em canais diferentes chega com título diferente e, às vezes,
 * ligado a outro cadastro (anúncio importado sozinho). Aqui tudo converge
 * para o canônico (Product::paraExpedicao()): mesmo SKU, mesmo nome curto,
 * mesma foto e mesmo kit em qualquer canal. A variação (cor, voltagem,
 * tamanho) continua vindo do item, por VariacaoDoItem.
 */
class ItemDeExpedicao
{
    /** Colunas do produto que a resolução precisa (somar no select do eager load). */
    public const COLUNAS_PRODUTO = 'id,name,sku,sku_expedicao,nome_interno,parent_product_id,expedicao_produto_id,kit_itens,brinde_fisico';

    /** id do produto canônico (agrupa a fila e busca a foto), null sem vínculo. */
    public static function produtoId(OrderItem $item): ?int
    {
        return $item->product ? (int) $item->product->paraExpedicao()->id : ($item->product_id ? (int) $item->product_id : null);
    }

    public static function sku(OrderItem $item): ?string
    {
        return $item->product?->skuDeExpedicao();
    }

    /** SKU ainda é o automático do anúncio (ver Product::skuProvisorio()). */
    public static function skuProvisorio(OrderItem $item): bool
    {
        return $item->product !== null && $item->product->skuProvisorio();
    }

    /**
     * O que a fila do KoraSync mostra no lugar do SKU: o legível, ou o aviso
     * quando ainda é o automático do anúncio (pedido #6111, 21/12/2026).
     */
    public static function skuParaSeparacao(OrderItem $item): ?string
    {
        return self::skuProvisorio($item) ? self::AVISO_PROVISORIO : self::sku($item);
    }

    public const AVISO_PROVISORIO = 'SKU PROVISÓRIO — confira pela foto/nome';

    /**
     * O que vai estampado na etiqueta (declaração "SKU | QTD"): o SKU
     * legível; SKU automático de anúncio vira o nome curto, que não se
     * confunde com outro "ML-MLB…".
     */
    public static function rotuloEtiqueta(OrderItem $item): string
    {
        if (! $item->product) {
            return (string) $item->product_name;
        }

        return self::skuProvisorio($item)
            ? 'CONFERIR '.mb_strtoupper(mb_substr(self::nome($item), 0, 32))
            : (string) self::sku($item);
    }

    /** Nome curto do canônico; item sem produto fica com o título do canal. */
    public static function nome(OrderItem $item): string
    {
        return $item->product ? $item->product->nomeDeExpedicao() : (string) $item->product_name;
    }
}
