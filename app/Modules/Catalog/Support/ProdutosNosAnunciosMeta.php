<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSlugAntigo;
use App\Services\Meta\MetaAdsService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Produtos que estão rodando agora nos anúncios da Meta Ads da KazaKora
 * (pedido do Lira em 04/12/2026: "coloca na oferta relâmpago sempre os que
 * estão rodando no meta ads"). Anúncio com effective_status ACTIVE cujo link
 * de destino é kazakora.com/produtos/{slug}; variação vira o produto pai e
 * slug antigo segue o redirecionamento da loja.
 *
 * A home NUNCA chama a Meta: ela só lê o cache (ids()). Quem chama a Meta é o
 * comando loja:ofertas-anuncios-meta, de hora em hora. Se a Meta falhar ou
 * não estiver configurada, fica a última lista boa (reserva sem prazo).
 */
class ProdutosNosAnunciosMeta
{
    public const CHAVE = 'home:produtos-anuncios-meta';

    public const CHAVE_RESERVA = 'home:produtos-anuncios-meta:reserva';

    public function __construct(private readonly MetaAdsService $meta) {}

    /**
     * Ids dos produtos nos anúncios ativos, na ordem dos anúncios (o mais novo
     * primeiro). Só cache: lista vazia se ainda não houve leitura.
     *
     * @return list<int>
     */
    public function ids(): array
    {
        $ids = Cache::get(self::CHAVE) ?? Cache::get(self::CHAVE_RESERVA) ?? [];

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    /**
     * Lê a Meta (conta da KazaKora) e grava o cache. Em falha, o cache
     * anterior continua valendo e a exceção sobe para quem chamou.
     *
     * @return array{ids: list<int>, anuncios: list<array{id: string, nome: string, link: ?string, product_id: ?int}>}
     *
     * @throws Throwable
     */
    public function atualizar(): array
    {
        try {
            $anuncios = $this->meta->anunciosAtivosComLink();
        } catch (Throwable $e) {
            Log::warning('Ofertas da home: não deu para ler os anúncios da Meta; segue a última lista.', ['erro' => $e->getMessage()]);

            throw $e;
        }

        $memo = [];
        $anuncios = array_map(function (array $ad) use (&$memo) {
            $link = $ad['link'] ?? null;
            $ad['product_id'] = $link === null ? null : ($memo[$link] ??= self::produtoDoLink($link));

            return $ad;
        }, $anuncios);

        $ids = collect($anuncios)->pluck('product_id')->filter()->unique()->values()->all();

        Cache::put(self::CHAVE, $ids, now()->addMinutes(90));
        Cache::forever(self::CHAVE_RESERVA, $ids);

        return ['ids' => $ids, 'anuncios' => $anuncios];
    }

    /**
     * Produto da vitrine para o link do anúncio: kazakora.com/produtos/{slug}
     * (com ou sem www, com UTMs). Slug antigo e link da Nuvemshop seguem o
     * mesmo 301 da loja; variação e produto fora da vitrine viram a página
     * para onde a loja redireciona (o pai).
     */
    public static function produtoDoLink(?string $link): ?int
    {
        if (! is_string($link) || ! preg_match('#^https?://(?:www\.)?kazakora\.com(?:\.br)?/produtos/([^/?\#]+)#i', trim($link), $m)) {
            return null;
        }
        $slug = urldecode($m[1]);

        $produto = Product::query()->where('slug', $slug)->first()
            ?? ProductSlugAntigo::query()->where('slug', $slug)->first()?->product
            ?? ProdutoDaLojaAntiga::encontrar($slug);
        if (! $produto) {
            return null;
        }

        if ($redirecionamento = $produto->redirecionamentoNaKazaKora()) {
            $produto = $redirecionamento[0];
        }

        return (int) ($produto->parent_product_id ?: $produto->id);
    }
}
