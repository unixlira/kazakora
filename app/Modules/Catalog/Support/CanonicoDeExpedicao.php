<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Fiscal\Models\ProductFiscalData;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * SKU de expedição (pedido do Lira 21/12/2026): acha o cadastro canônico
 * de um produto que é o MESMO item físico de outro (anúncio de outro canal
 * importado sozinho) e liga os dois sem apagar nem fundir nada
 * (products.expedicao_produto_id).
 *
 * Ligação automática só com certeza alta:
 *  - GTIN igual (EAN válido, não "SEM GTIN");
 *  - nome igual, letra por letra depois de normalizar, ao nome de outro
 *    cadastro ou ao título de uma venda já ligada a outro cadastro.
 * O que é só parecido vira sugestão na tela Produtos › SKU de expedição,
 * para alguém confirmar.
 */
class CanonicoDeExpedicao
{
    /** @var array<int, true>|null ids de produtos que são pai de variações */
    private ?array $pais = null;

    private function ehPai(Product $produto): bool
    {
        $this->pais ??= Product::query()->whereNotNull('parent_product_id')->distinct()->pluck('parent_product_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();

        return isset($this->pais[(int) $produto->id]);
    }

    /**
     * @return array{produto: Product, motivo: string}|null
     */
    public function certeza(Product $produto): ?array
    {
        if (! $this->podeSerLigado($produto)) {
            return null;
        }

        $gtin = $this->gtin($produto);
        if ($gtin !== null) {
            $outro = ProductFiscalData::query()
                ->where('gtin', $gtin)
                ->where('product_id', '!=', $produto->id)
                ->whereHas('product')
                ->orderBy('product_id')
                ->pluck('product_id')
                ->map(fn ($id) => Product::query()->find($id))
                ->first(fn (?Product $p) => $p && $this->serveDeCanonico($p, $produto));
            if ($outro) {
                return ['produto' => $outro->paraExpedicao(), 'motivo' => "GTIN {$gtin} igual"];
            }
        }

        $nomes = collect([$produto->name, $produto->nome_interno])->map(fn ($n) => self::normalizar((string) $n))->filter()->unique();
        if ($nomes->isEmpty()) {
            return null;
        }

        $porNome = Product::query()
            ->whereKeyNot($produto->id)
            ->where(fn ($q) => $q->whereIn('name', [$produto->name, $produto->nome_interno])->orWhereIn('nome_interno', array_filter([$produto->name, $produto->nome_interno])))
            ->orderBy('id')
            ->get()
            ->first(fn (Product $p) => $this->serveDeCanonico($p, $produto)
                && $nomes->intersect([self::normalizar((string) $p->name), self::normalizar((string) $p->nome_interno)])->isNotEmpty());
        if ($porNome) {
            return ['produto' => $porNome->paraExpedicao(), 'motivo' => 'nome igual ao de outro cadastro'];
        }

        // Título de venda já ligada a outro cadastro: o canal manda o mesmo
        // título para o mesmo anúncio, então é o mesmo item físico.
        $porVenda = OrderItem::query()
            ->whereIn('product_name', array_filter([$produto->name, $produto->nome_interno]))
            ->whereNotNull('product_id')
            ->where('product_id', '!=', $produto->id)
            ->selectRaw('product_id, COUNT(*) as vendas')
            ->groupBy('product_id')
            ->orderByDesc('vendas')
            ->pluck('product_id')
            ->map(fn ($id) => Product::query()->find($id))
            ->first(fn (?Product $p) => $p && $this->serveDeCanonico($p, $produto));
        if ($porVenda) {
            return ['produto' => $porVenda->paraExpedicao(), 'motivo' => 'título igual ao de vendas de outro cadastro'];
        }

        return null;
    }

    /**
     * Liga sozinho quando há certeza (auto-import). Devolve o canônico ligado.
     */
    public function ligarSeCerto(Product $produto, string $origem): ?Product
    {
        $achado = $this->certeza($produto);
        if (! $achado || $achado['produto']->id === $produto->id) {
            return null;
        }

        $produto->forceFill(['expedicao_produto_id' => $achado['produto']->id])->save();

        Log::info('catalogo.sku_expedicao.ligado', [
            'product_id' => $produto->id,
            'canonico_id' => $achado['produto']->id,
            'motivo' => $achado['motivo'],
            'origem' => $origem,
        ]);

        return $achado['produto'];
    }

    /**
     * Parecidos para alguém confirmar: nome com 75% das palavras em comum e,
     * quando os dois têm custo, o mesmo custo. Nunca liga sozinho.
     *
     * @param  iterable<Product>  $universo
     * @return list<array{produto: Product, parecido: float}>
     */
    public function parecidos(Product $produto, iterable $universo, float $minimo = 0.75): array
    {
        $meu = self::palavras((string) ($produto->nome_interno ?: $produto->name));
        if ($meu === []) {
            return [];
        }

        $achados = [];
        foreach ($universo as $outro) {
            if ($outro->id === $produto->id || ! $this->serveDeCanonico($outro, $produto)) {
                continue;
            }
            $dele = self::palavras((string) ($outro->nome_interno ?: $outro->name));
            if ($dele === []) {
                continue;
            }
            $comum = count(array_intersect($meu, $dele));
            $parecido = $comum / count(array_unique([...$meu, ...$dele]));
            $custoBate = ! $produto->cost_price || ! $outro->cost_price || abs((float) $produto->cost_price - (float) $outro->cost_price) < 0.01;
            if ($parecido >= $minimo && $custoBate) {
                $achados[] = ['produto' => $outro, 'parecido' => round($parecido, 2)];
            }
        }
        usort($achados, fn ($a, $b) => $b['parecido'] <=> $a['parecido']);

        return array_slice($achados, 0, 3);
    }

    /** Já ligado, ou pai de variações (cada variação é outro SKU), não entra. */
    public function podeSerLigado(Product $produto): bool
    {
        return ! $produto->expedicao_produto_id && ! $this->ehPai($produto);
    }

    /** Canônico não pode ser da mesma família, nem pai de variações, nem de outra cor. */
    private function serveDeCanonico(Product $candidato, Product $produto): bool
    {
        if ($candidato->id === $produto->id) {
            return false;
        }
        $familia = array_filter([$produto->id, $produto->parent_product_id]);
        if (in_array($candidato->id, $familia, true) || ($candidato->parent_product_id && in_array($candidato->parent_product_id, $familia, true))) {
            return false;
        }
        if ($this->ehPai($candidato)) {
            return false;
        }
        $cor = fn (Product $p) => self::normalizar((string) $p->color);
        $vaga = ['', 'sortido', 'sortida', 'unica', 'multicolorido', 'colorido'];

        return in_array($cor($candidato), $vaga, true) || in_array($cor($produto), $vaga, true) || $cor($candidato) === $cor($produto);
    }

    private function gtin(Product $produto): ?string
    {
        $gtin = preg_replace('/\D/', '', (string) $produto->fiscalData?->gtin);

        return $gtin !== null && in_array(strlen($gtin), [8, 12, 13, 14], true) ? $gtin : null;
    }

    public static function normalizar(string $texto): string
    {
        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z0-9]+/', ' ', Str::lower(Str::ascii($texto)))));
    }

    /** @return list<string> palavras que dizem o que é o produto */
    public static function palavras(string $texto): array
    {
        $fora = ['de', 'da', 'do', 'das', 'dos', 'e', 'com', 'para', 'pra', 'a', 'o', 'em', 'no', 'na', 'sem', 'por', 'um', 'uma', 'mais', 'que', 'x'];

        return array_values(array_unique(array_filter(
            explode(' ', self::normalizar($texto)),
            fn ($p) => strlen($p) > 1 && ! in_array($p, $fora, true),
        )));
    }
}
