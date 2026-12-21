<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CanonicoDeExpedicao;
use App\Modules\Catalog\Support\SkuDeExpedicao;
use App\Support\Rbac\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Produtos › SKU de expedição (pedido do Lira 21/12/2026: "tem sku
 * diferente no korasync... mesmo que diferentes marketplaces deve seguir
 * corretamente para a expedição"). Mostra:
 *  - pendências: produto vendido com SKU automático de anúncio ("ML-MLB…")
 *    e sem canônico, que chega na separação como SKU PROVISÓRIO (#6111);
 *  - grupos: o canônico e os cadastros de outros anúncios ligados a ele;
 * e deixa ligar/desligar um cadastro ao canônico e dar SKU legível.
 * Nada é apagado nem fundido: só products.expedicao_produto_id e
 * products.sku_expedicao.
 */
class SkuExpedicaoController extends Controller
{
    public function index(Request $request, CanonicoDeExpedicao $canonicos): Response
    {
        $vendas = $this->vendas60Dias();
        $abertos = $this->emPedidoAberto();

        $produtos = Product::query()
            ->with(['produtoExpedicao:id,sku,sku_expedicao,name,nome_interno,expedicao_produto_id', 'channelListings:id,product_id,channel'])
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $vendas->keys())->orWhereNotNull('expedicao_produto_id'))
            ->orderBy('id')
            ->get(['id', 'sku', 'sku_expedicao', 'name', 'nome_interno', 'color', 'variation', 'cost_price', 'parent_product_id', 'expedicao_produto_id', 'is_active', 'category_id']);

        $linha = fn (Product $p) => [
            'id' => $p->id,
            'sku' => $p->sku,
            'sku_expedicao' => $p->skuDeExpedicao(),
            'provisorio' => $p->skuProvisorio(),
            'nome' => $p->nomeDeExpedicao(),
            'nome_cadastro' => $p->name,
            'cor' => trim(implode(' · ', array_filter([$p->color, $p->variation]))) ?: null,
            'custo' => $p->cost_price !== null ? (float) $p->cost_price : null,
            'canais' => $p->channelListings->pluck('channel')->unique()->values(),
            'vendas' => (int) ($vendas[$p->id] ?? 0),
            'em_aberto' => (int) ($abertos[$p->id] ?? 0),
            'ativo' => (bool) $p->is_active,
        ];

        $comSkuBom = $produtos->filter(fn (Product $p) => ! $p->expedicao_produto_id && ! SkuDeExpedicao::automatico($p->sku_expedicao ?: $p->sku));

        $pendentes = $produtos
            ->filter(fn (Product $p) => ! $p->expedicao_produto_id && $p->skuProvisorio() && (($vendas[$p->id] ?? 0) > 0 || ($abertos[$p->id] ?? 0) > 0))
            ->sortByDesc(fn (Product $p) => [($abertos[$p->id] ?? 0), ($vendas[$p->id] ?? 0)])
            ->map(fn (Product $p) => [
                ...$linha($p),
                'sugestoes' => collect($canonicos->parecidos($p, $comSkuBom, 0.5))
                    ->map(fn (array $s) => [...$linha($s['produto']), 'parecido' => $s['parecido']])->values(),
            ])
            ->values();

        $grupos = $produtos->whereNotNull('expedicao_produto_id')
            ->groupBy(fn (Product $p) => $p->paraExpedicao()->id)
            ->map(function (Collection $duplicados, int $canonicoId) use ($linha, $produtos) {
                $canonico = $produtos->firstWhere('id', $canonicoId) ?? Product::query()->find($canonicoId);

                return [
                    'canonico' => $canonico ? $linha($canonico) : ['id' => $canonicoId],
                    'duplicados' => $duplicados->map($linha)->values(),
                ];
            })
            ->sortByDesc(fn ($g) => collect($g['duplicados'])->sum('vendas') + ($g['canonico']['vendas'] ?? 0))
            ->values();

        return Inertia::render('Admin/Products/SkuExpedicao', [
            'pendentes' => $pendentes,
            'grupos' => $grupos,
            'busca' => $comSkuBom->map(fn (Product $p) => ['id' => $p->id, 'sku' => $p->sku_expedicao ?: $p->sku, 'nome' => $p->nomeDeExpedicao(), 'cor' => $p->color])->values(),
            'podeEditar' => Permissions::has($request->user(), 'cadastros.edit'),
        ]);
    }

    /** Liga o cadastro ao canônico (o canônico do canônico, se ele já for duplicata). */
    public function ligar(Request $request, Product $product): RedirectResponse
    {
        $dados = $request->validate(['canonico_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')]]);
        $canonico = Product::query()->findOrFail($dados['canonico_id'])->paraExpedicao();

        if ($canonico->id === $product->id || (int) $canonico->expedicao_produto_id === $product->id) {
            return back()->with('error', 'Um produto não pode ser canônico dele mesmo.');
        }
        if ($product->children()->exists()) {
            return back()->with('error', "#{$product->id} é pai de variações: ligue cada variação ao canônico da mesma cor/voltagem.");
        }

        DB::transaction(function () use ($product, $canonico) {
            $product->forceFill(['expedicao_produto_id' => $canonico->id])->save();
            // Quem apontava para este cadastro passa a apontar direto para o canônico.
            Product::query()->where('expedicao_produto_id', $product->id)->update(['expedicao_produto_id' => $canonico->id]);
        });

        return back()->with('success', "#{$product->id} agora sai na expedição como {$canonico->skuDeExpedicao()} ({$canonico->nomeDeExpedicao()}).");
    }

    public function desligar(Product $product): RedirectResponse
    {
        $product->forceFill(['expedicao_produto_id' => null])->save();

        return back()->with('success', "#{$product->id} voltou a usar o próprio SKU na expedição.");
    }

    /** SKU legível de expedição: o informado, ou um gerado no padrão dos produtos antigos. */
    public function skuLegivel(Request $request, Product $product, SkuDeExpedicao $skus): RedirectResponse
    {
        $dados = $request->validate([
            'sku' => ['nullable', 'string', 'max:60', 'regex:/^[A-Z0-9][A-Z0-9\-]+$/', Rule::unique('products', 'sku_expedicao')->ignore($product->id), Rule::unique('products', 'sku')->ignore($product->id)],
        ], ['sku.regex' => 'Use só letras maiúsculas, números e hífen.']);

        $sku = $dados['sku'] ?? null;
        if ($sku !== null && SkuDeExpedicao::automatico($sku)) {
            return back()->with('error', 'Esse é o formato do SKU automático de anúncio. Use um legível (ex.: ELE-RIN-LIG-PRE-0001).');
        }

        $product->forceFill(['sku_expedicao' => $sku ?? $skus->propor($product)])->save();

        return back()->with('success', "SKU de expedição de #{$product->id}: {$product->sku_expedicao}.");
    }

    /** @return Collection<int, int> pedidos por produto nos últimos 60 dias (sem cancelado) */
    private function vendas60Dias(): Collection
    {
        return DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.created_at', '>=', now()->subDays(60))
            ->where('orders.status', '!=', 'cancelled')
            ->whereNotNull('order_items.product_id')
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, COUNT(DISTINCT orders.id) as n')
            ->pluck('n', 'product_id');
    }

    /** @return Collection<int, int> pedidos pagos ainda não embalados, por produto */
    private function emPedidoAberto(): Collection
    {
        return DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.status', 'paid')
            ->whereNull('orders.packed_at')
            ->where('orders.created_at', '>=', now()->subDays(30))
            ->whereNotNull('order_items.product_id')
            ->groupBy('order_items.product_id')
            ->selectRaw('order_items.product_id, COUNT(DISTINCT orders.id) as n')
            ->pluck('n', 'product_id');
    }
}
