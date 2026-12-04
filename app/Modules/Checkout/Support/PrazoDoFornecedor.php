<?php

namespace App\Modules\Checkout\Support;

use App\Modules\Catalog\Models\Product;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Prazo do fornecedor (pedido do Lira 28/11/2026): produto de dropshipping
 * (ex.: projetor #656 do AliExpress, 10 a 20 dias úteis) não pode prometer
 * "Receba SEGUNDA" nem Entrega Expressa. Com prazo_fornecedor_min/max no
 * produto (ou no pai das variações), toda promessa de prazo dele vira
 * "Chega entre DD/MM e DD/MM", contando dias úteis a partir de hoje com a
 * mesma regra dos Correios (DiaDeEntrega::correios: pula fim de semana e
 * feriados). No carrinho vale o maior prazo entre os itens. Sem o campo,
 * nada muda.
 *
 * Desde 04/12/2026 só vale para produto com origem_envio = dropshipping:
 * estoque local usa o prazo normal da loja, mesmo com o prazo preenchido
 * (fica guardado para quando voltar a comprar no fornecedor).
 */
class PrazoDoFornecedor
{
    public function __construct(private readonly DiaDeEntrega $dias) {}

    /**
     * Prazo do produto ou, vazio nele, do pai das variações. Null se o
     * produto não for dropshipping.
     *
     * @return array{min: int, max: int}|null
     */
    public static function doProduto(?Product $produto): ?array
    {
        if (! $produto) {
            return null;
        }

        // Produto carregado sem as colunas (select parcial): busca de novo.
        $atributos = $produto->getAttributes();
        if ((! array_key_exists('prazo_fornecedor_min', $atributos) || ! array_key_exists('origem_envio', $atributos)) && $produto->id) {
            $produto = Product::query()->withTrashed()->find($produto->id, ['id', 'parent_product_id', 'prazo_fornecedor_min', 'prazo_fornecedor_max', 'origem_envio']) ?? $produto;
        }

        // Só dropshipping promete o prazo do fornecedor (04/12/2026): estoque
        // local sai do galpão com o prazo normal, mesmo com o prazo guardado.
        if (! Product::ehDropshipping($produto)) {
            return null;
        }

        $prazo = self::normalizar($produto->prazo_fornecedor_min, $produto->prazo_fornecedor_max);
        if ($prazo || ! $produto->parent_product_id) {
            return $prazo;
        }

        $pai = $produto->relationLoaded('parent') && $produto->parent && array_key_exists('prazo_fornecedor_min', $produto->parent->getAttributes())
            ? $produto->parent
            : Product::query()->withTrashed()->find($produto->parent_product_id, ['id', 'prazo_fornecedor_min', 'prazo_fornecedor_max']);

        return $pai ? self::normalizar($pai->prazo_fornecedor_min, $pai->prazo_fornecedor_max) : null;
    }

    /**
     * Maior prazo entre os itens do carrinho (cada item com 'product').
     *
     * @param  iterable<array{product: Product}|mixed>  $itens
     * @return array{min: int, max: int}|null
     */
    public static function doCarrinho(iterable $itens): ?array
    {
        $prazos = collect($itens)
            ->map(fn ($item) => data_get($item, 'product'))
            ->filter(fn ($produto) => $produto instanceof Product)
            ->map(fn (Product $produto) => self::doProduto($produto))
            ->filter();

        return $prazos->isEmpty() ? null : ['min' => (int) $prazos->max('min'), 'max' => (int) $prazos->max('max')];
    }

    /**
     * Um só preenchido vale para os dois; invertidos, troca.
     *
     * @return array{min: int, max: int}|null
     */
    public static function normalizar(mixed $min, mixed $max): ?array
    {
        $min = max(0, (int) $min);
        $max = max(0, (int) $max);

        if ($min === 0 && $max === 0) {
            return null;
        }

        $min = $min ?: $max;
        $max = $max ?: $min;

        return ['min' => min($min, $max), 'max' => max($min, $max)];
    }

    /** @return array{de: Carbon, ate: Carbon} */
    public function datas(array $prazo, ?CarbonInterface $agora = null): array
    {
        return [
            'de' => $this->dias->correios((int) $prazo['min'], $agora),
            'ate' => $this->dias->correios((int) $prazo['max'], $agora),
        ];
    }

    /** "Chega entre 14/12 e 29/12" (ou "Chega até 14/12" com mínimo = máximo). */
    public function chega(array $prazo, ?CarbonInterface $agora = null): string
    {
        ['de' => $de, 'ate' => $ate] = $this->datas($prazo, $agora);

        return $de->isSameDay($ate)
            ? 'Chega até '.$ate->format('d/m')
            : 'Chega entre '.$de->format('d/m').' e '.$ate->format('d/m');
    }

    /**
     * O que a página do produto e o checkout recebem.
     *
     * @return array{min: int, max: int, de: string, ate: string, chega: string}|null
     */
    public function paraTela(?array $prazo, ?CarbonInterface $agora = null): ?array
    {
        if (! $prazo) {
            return null;
        }

        ['de' => $de, 'ate' => $ate] = $this->datas($prazo, $agora);

        return [
            'min' => (int) $prazo['min'],
            'max' => (int) $prazo['max'],
            'de' => $de->toDateString(),
            'ate' => $ate->toDateString(),
            'chega' => $this->chega($prazo, $agora),
        ];
    }
}
