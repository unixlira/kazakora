<?php

namespace App\Modules\Checkout\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\OrderBump;
use Illuminate\Support\Collection;

/**
 * "Leve junto" (order bump) no pagamento do checkout do site (pedido do Lira
 * 15/12/2026): um cartão logo acima do "Finalizar pedido" com 1 ou 2 unidades
 * de um produto por um preço fechado (tabela order_bumps).
 *
 * Regras (o preço vale SEMPRE o do servidor, nunca o que vem da tela):
 * - Só aparece se o carrinho ainda não tem o produto (nem da mesma família).
 * - Preço total de 2 unidades vira preço unitário arredondado ao centavo
 *   (79,90 → 2 × 39,95), para a NF-e e o Mercado Pago somarem igual.
 * - Nunca mais caro que o próprio site: se o preço da loja para aquela
 *   quantidade (com o frete embutido do CEP) sair menor, vale o da loja.
 * - Fora de cupom, desconto do Pix e "desconto da plataforma": o preço da
 *   oferta já é o preço final (decisão de 15/12/2026). Também não cobra
 *   frete: vai na mesma caixa, e o peso entra na etiqueta pelo item do pedido.
 */
final class LeveJunto
{
    public const QUANTIDADES = [1, 2];

    /**
     * Oferta para a tela do pagamento (null = não mostra).
     *
     * @return array{id: int, produto_id: int, titulo: string, descricao: ?string, imagem: ?string, opcoes: list<array{quantidade: int, unitario: float, total: float, de: ?float}>}|null
     */
    public static function paraCheckout(Collection $cartItems): ?array
    {
        if ($cartItems->isEmpty()) {
            return null;
        }

        foreach (OrderBump::query()->ativos()->get() as $bump) {
            $produto = self::produtoDisponivel($bump, $cartItems);
            if (! $produto) {
                continue;
            }

            $opcoes = self::opcoes($bump, $produto);
            if ($opcoes === []) {
                continue;
            }

            $produto->loadMissing('images');
            $imagem = $produto->images->firstWhere('is_primary', true) ?? $produto->images->first();

            return [
                'id' => $bump->id,
                'produto_id' => $produto->id,
                'titulo' => filled($bump->titulo) ? (string) $bump->titulo : (string) $produto->name,
                'descricao' => filled($bump->descricao) ? (string) $bump->descricao : null,
                'imagem' => $imagem?->thumb_url ?? $imagem?->url,
                'opcoes' => array_values($opcoes),
            ];
        }

        return null;
    }

    /**
     * O que o cliente marcou no "Finalizar pedido", conferido e com o preço
     * do servidor. Null = não marcou. Pediu e não vale mais (oferta desligada,
     * produto no carrinho, sem estoque, quantidade fora de 1/2, valor da tela
     * diferente do atual) = LeveJuntoMudouException, sem cobrar nada.
     *
     * @return array{bump_id: int, produto_id: int, quantidade: int, unitario: float, total: float}|null
     */
    public static function escolha(Collection $cartItems, mixed $bumpId, mixed $quantidade, mixed $totalVisto = null): ?array
    {
        if (blank($bumpId) || (string) $quantidade === '0' || blank($quantidade)) {
            return null;
        }

        if (! is_numeric($bumpId) || ! is_numeric($quantidade) || ! in_array((int) $quantidade, self::QUANTIDADES, true)
            || (float) $quantidade !== (float) (int) $quantidade) {
            throw new LeveJuntoMudouException();
        }

        $bump = OrderBump::query()->where('ativo', true)->find((int) $bumpId);
        $produto = $bump ? self::produtoDisponivel($bump, $cartItems) : null;
        $opcao = $produto ? (self::opcoes($bump, $produto)[(int) $quantidade] ?? null) : null;

        if (! $opcao) {
            throw new LeveJuntoMudouException();
        }

        // Valor que a tela mostrou: se mudou (preço trocado, CEP com outro
        // frete), o cliente confere antes de pagar.
        if ($totalVisto !== null && $totalVisto !== '' && (! is_numeric($totalVisto) || abs((float) $totalVisto - $opcao['total']) >= 0.005)) {
            throw new LeveJuntoMudouException();
        }

        return [
            'bump_id' => $bump->id,
            'produto_id' => $produto->id,
            'quantidade' => $opcao['quantidade'],
            'unitario' => $opcao['unitario'],
            'total' => $opcao['total'],
        ];
    }

    /**
     * @return array<int, array{quantidade: int, unitario: float, total: float, de: ?float}> por quantidade
     */
    private static function opcoes(OrderBump $bump, Product $produto): array
    {
        $opcoes = [];

        foreach (self::QUANTIDADES as $quantidade) {
            $preco = $bump->precoPara($quantidade);
            if ($preco === null || (int) $produto->stock < $quantidade) {
                continue;
            }

            // Nunca mais caro que comprar pelo site.
            $unitario = min(round($preco / $quantidade, 2), round($produto->unitPriceForQuantity($quantidade), 2));
            if ($unitario <= 0) {
                continue;
            }
            $total = round($unitario * $quantidade, 2);
            // Riscado: o mesmo "de" que a página do produto mostra (ou o preço da loja).
            $de = round((float) ($produto->preco_de ?? $produto->final_price) * $quantidade, 2);

            $opcoes[$quantidade] = [
                'quantidade' => $quantidade,
                'unitario' => $unitario,
                'total' => $total,
                'de' => $de > $total ? $de : null,
            ];
        }

        return $opcoes;
    }

    private static function produtoDisponivel(OrderBump $bump, Collection $cartItems): ?Product
    {
        $produto = Product::query()->with('quantityDiscounts')->find($bump->product_id);
        if (! $produto || ! $produto->is_active || (int) $produto->stock < 1) {
            return null;
        }

        // O carrinho já tem o produto (ou outra variação da mesma família): não oferece.
        $familia = array_map('intval', array_filter([$produto->id, $produto->parent_product_id]));
        foreach ($cartItems as $item) {
            $noCarrinho = data_get($item, 'product');
            if (! $noCarrinho) {
                continue;
            }
            if (in_array((int) $noCarrinho->id, $familia, true) || in_array((int) $noCarrinho->parent_product_id, $familia, true)) {
                return null;
            }
        }

        return $produto;
    }
}
