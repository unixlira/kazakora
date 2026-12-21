<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Models\Product;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\SkuExpedicaoDecisao;
use App\Modules\Catalog\Support\AuditoriaSkuExpedicao;
use App\Modules\Catalog\Support\SkuDeExpedicao;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Modules\Marketplace\Support\OrderImportService;
use App\Support\Rbac\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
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
    public function index(Request $request, AuditoriaSkuExpedicao $auditoria): Response
    {
        $secoes = $auditoria->secoes();
        Cache::put(AuditoriaSkuExpedicao::CACHE.':total', $secoes['total'], 600);

        return Inertia::render('Admin/Products/SkuExpedicao', [
            'secoes' => $secoes,
            'catalogo' => $auditoria->catalogo(),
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

        AuditoriaSkuExpedicao::limpar();

        return back()->with('success', "#{$product->id} agora sai na expedição como {$canonico->skuDeExpedicao()} ({$canonico->nomeDeExpedicao()}).");
    }

    public function desligar(Product $product): RedirectResponse
    {
        $antes = (int) $product->expedicao_produto_id;
        $product->forceFill(['expedicao_produto_id' => null])->save();
        // Desligado à mão: o par não volta como "duvidoso".
        if ($antes > 0) {
            SkuExpedicaoDecisao::decidir('duvidoso:'.min($product->id, $antes).'-'.max($product->id, $antes), 'duvidoso', 'desligado');
        }
        AuditoriaSkuExpedicao::limpar();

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
        AuditoriaSkuExpedicao::limpar();

        return back()->with('success', "SKU de expedição de #{$product->id}: {$product->sku_expedicao}.");
    }

    /** Duvidoso: "Sim, ligar" usa ligar(); "Não são o mesmo" grava a decisão. */
    public function naoSaoOMesmo(Request $request): RedirectResponse
    {
        $dados = $request->validate(['chave' => ['required', 'string', 'regex:/^duvidoso:\d+-\d+$/']]);
        SkuExpedicaoDecisao::decidir($dados['chave'], 'duvidoso', 'nao_sao_o_mesmo');
        AuditoriaSkuExpedicao::limpar();

        return back()->with('success', 'Anotado: são produtos diferentes. O par saiu da lista.');
    }

    /**
     * Variação do anúncio diferente do cadastro.
     *  - anuncio: o anúncio está certo. Se a família tem a variação da cor do
     *    anúncio, os vínculos do anúncio e os pedidos em aberto vão para ela;
     *    senão, a cor do cadastro passa a ser a do anúncio.
     *  - cadastro / ignorar: grava a decisão e a pendência some.
     */
    public function variacao(Request $request, Product $product, AuditoriaSkuExpedicao $auditoria): RedirectResponse
    {
        $dados = $request->validate([
            'chave' => ['required', 'string', 'max:120', 'starts_with:variacao:'.$product->id.':'],
            'certo' => ['required', Rule::in(['anuncio', 'cadastro', 'ignorar'])],
            'cor' => ['nullable', 'string', 'max:60'],
            'anuncios' => ['array'],
            'anuncios.*' => ['string', 'max:120'],
        ]);

        $mensagem = $dados['certo'] === 'ignorar' ? 'Pendência ignorada.' : 'Anotado: o cadastro está certo.';

        if ($dados['certo'] === 'anuncio') {
            if (blank($dados['cor'])) {
                return back()->with('error', 'Não sei a cor do anúncio para corrigir. Corrija no cadastro do produto.');
            }
            $irma = $auditoria->irmaDaCor($product->id, $dados['cor']);
            $mensagem = DB::transaction(function () use ($product, $dados, $irma) {
                if ($irma === null) {
                    $product->forceFill(['color' => Str::title(Str::lower($dados['cor']))])->save();

                    return "Cor do cadastro #{$product->id} corrigida para {$product->color}.";
                }
                $movidos = 0;
                foreach ($dados['anuncios'] ?? [] as $anuncio) {
                    [$canal, $externo, $modelo] = array_pad(explode('|', $anuncio, 3), 3, '');
                    $this->trocarProdutoDoAnuncio($canal, $externo, $modelo !== '' ? $modelo : null, $product->id, $irma['id'], $movidos);
                }

                return "Anúncio religado à variação #{$irma['id']} ({$irma['cor']}); {$movidos} item(ns) de pedido em aberto foram junto.";
            });
        }

        SkuExpedicaoDecisao::decidir($dados['chave'], 'variacao', $dados['certo'], ['product_id' => $product->id, 'cor' => $dados['cor'] ?? null]);
        AuditoriaSkuExpedicao::limpar();

        return back()->with('success', $mensagem);
    }

    /** Kit sem composição: grava kit_itens [{nome, quantidade, product_id}] ou "não é kit". */
    public function kit(Request $request, Product $product): RedirectResponse
    {
        if ($request->boolean('nao_e_kit')) {
            SkuExpedicaoDecisao::decidir('kit:'.$product->id, 'kit', 'nao_e_kit');
            AuditoriaSkuExpedicao::limpar();

            return back()->with('success', "Anotado: #{$product->id} não é kit montado.");
        }

        $dados = $request->validate([
            'itens' => ['required', 'array', 'min:1', 'max:20'],
            'itens.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'itens.*.quantidade' => ['required', 'integer', 'min:1', 'max:99'],
        ]);

        $itens = collect($dados['itens'])->map(function (array $i) use ($product) {
            $componente = Product::query()->findOrFail($i['product_id']);
            abort_if($componente->id === $product->id, 422, 'Um kit não pode ter ele mesmo como item.');

            return ['nome' => $componente->nomeDeExpedicao(), 'quantidade' => (int) $i['quantidade'], 'product_id' => $componente->id];
        })->values()->all();

        $product->forceFill(['kit_itens' => $itens])->save();
        AuditoriaSkuExpedicao::limpar();

        return back()->with('success', "Composição do kit #{$product->id} salva: ".collect($itens)->map(fn ($i) => $i['quantidade'].'x '.$i['nome'])->implode(' + ').'.');
    }

    /** Anúncio ligado ao produto errado: o vínculo e os pedidos em aberto vão para o produto certo. */
    public function trocarAnuncio(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'chave' => ['required', 'string', 'max:120', 'starts_with:anuncio:'],
            'canal' => ['required', 'string', 'max:40'],
            'anuncio' => ['required', 'string', 'max:80'],
            'de' => ['required', 'integer', 'exists:products,id'],
            'para' => ['nullable', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'ignorar' => ['boolean'],
        ]);

        if ($request->boolean('ignorar') || empty($dados['para'])) {
            SkuExpedicaoDecisao::decidir($dados['chave'], 'anuncio', 'vinculo_certo');
            AuditoriaSkuExpedicao::limpar();

            return back()->with('success', 'Anotado: o anúncio está no produto certo.');
        }

        $movidos = 0;
        DB::transaction(fn () => $this->trocarProdutoDoAnuncio($dados['canal'], $dados['anuncio'], null, (int) $dados['de'], (int) $dados['para'], $movidos));
        SkuExpedicaoDecisao::decidir($dados['chave'], 'anuncio', 'trocado', ['para' => (int) $dados['para']]);
        AuditoriaSkuExpedicao::limpar();

        return back()->with('success', "Anúncio {$dados['anuncio']} agora é do #{$dados['para']}; {$movidos} item(ns) de pedido em aberto foram junto.");
    }

    /** Produto que devia ser variação: vira filho do pai e sai na expedição como ele mesmo. */
    public function ligarComoVariacao(Request $request, Product $product): RedirectResponse
    {
        $dados = $request->validate([
            'pai_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'chave' => ['required', 'string', 'max:120', 'starts_with:variacao_solta:'],
        ]);
        $pai = Product::query()->findOrFail($dados['pai_id']);
        if ($pai->parent_product_id || $pai->id === $product->id) {
            return back()->with('error', "#{$pai->id} não pode ser pai de variação.");
        }
        if ($product->children()->exists()) {
            return back()->with('error', "#{$product->id} já tem variações próprias.");
        }

        $product->forceFill(['parent_product_id' => $pai->id])->save();
        SkuExpedicaoDecisao::decidir($dados['chave'], 'variacao_solta', 'ligado', ['pai_id' => $pai->id]);
        AuditoriaSkuExpedicao::limpar();

        return back()->with('success', "#{$product->id} ({$product->color}) agora é variação de #{$pai->id}.");
    }

    public function ignorarVariacaoSolta(Request $request): RedirectResponse
    {
        $dados = $request->validate(['chave' => ['required', 'string', 'max:120', 'starts_with:variacao_solta:']]);
        SkuExpedicaoDecisao::decidir($dados['chave'], 'variacao_solta', 'ignorado');
        AuditoriaSkuExpedicao::limpar();

        return back()->with('success', 'Pendência ignorada.');
    }

    /** Item de pedido sem produto (ou com produto excluído): escolhe o produto. */
    public function vincularItem(Request $request, OrderItem $item): RedirectResponse
    {
        $dados = $request->validate(['product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')]]);
        $produto = Product::query()->findOrFail($dados['product_id']);
        $antes = $item->product_id;

        $item->forceFill([
            'product_id' => $produto->id,
            'product_name' => OrderImportService::nomeProvisorio($item->product_name) ? $produto->nomeParaPedido() : $item->product_name,
        ])->save();
        $this->registrar('OrderItem', $item->id, ['product_id' => $antes], ['product_id' => $produto->id]);
        AuditoriaSkuExpedicao::limpar();

        return back()->with('success', "Item do pedido #{$item->order_id} ligado a #{$produto->id} ({$produto->skuDeExpedicao()}).");
    }

    /**
     * Move o vínculo do anúncio (product_channel_listings) e os itens de
     * pedido ainda não embalados de um produto para outro. Pedido já
     * embalado/enviado fica como está (histórico).
     */
    private function trocarProdutoDoAnuncio(string $canal, string $externo, ?string $modelo, int $de, int $para, int &$movidos): void
    {
        $listings = ProductChannelListing::query()
            ->where('channel', $canal)->where('external_id', $externo)->where('product_id', $de)
            ->when($modelo !== null, fn ($q) => $q->where(fn ($q) => $q->where('external_model_id', $modelo)->orWhereNull('external_model_id')))
            ->get();
        foreach ($listings as $l) {
            $l->forceFill(['product_id' => $para])->save();
            $this->registrar('ProductChannelListing', $l->id, ['product_id' => $de], ['product_id' => $para]);
        }

        $itens = OrderItem::query()
            ->where('external_item_id', $externo)->where('product_id', $de)
            ->when($modelo !== null, fn ($q) => $q->where('external_model_id', $modelo))
            ->whereHas('order', fn ($q) => $q->where('origin', $canal)->where('status', Order::STATUS_PAID)->whereNull('packed_at'))
            ->get();
        foreach ($itens as $item) {
            $item->forceFill(['product_id' => $para])->save();
            $this->registrar('OrderItem', $item->id, ['product_id' => $de], ['product_id' => $para]);
            $movidos++;
        }
    }

    private function registrar(string $entidade, int $id, array $antes, array $depois): void
    {
        AuditLog::query()->create([
            'user_id' => auth()->id(),
            'action' => AuditLog::ACTION_UPDATE,
            'entity' => $entidade,
            'entity_id' => $id,
            'old_values' => $antes + ['origem' => 'sku-expedicao'],
            'new_values' => $depois,
            'created_at' => now(),
        ]);
    }
}
