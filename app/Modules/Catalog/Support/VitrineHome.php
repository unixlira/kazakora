<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Analytics\Models\SiteVisit;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\OfertaRelampago;
use App\Modules\Catalog\Models\Product;
use App\Support\SiteAtual;
use Illuminate\Support\Facades\Cache;

/**
 * Seções da home (pedido 2026-10-10), nesta ordem: Ofertas do dia, Mais
 * buscados da semana, Utilidades para casa, Últimas novidades e Você também
 * pode gostar. As listas de IDs ficam em cache (a home tem que ser rápida);
 * os produtos são carregados na hora, numa consulta só, pra preço e estoque
 * estarem sempre certos.
 */
class VitrineHome
{
    private const SORTEADOS_POR_DIA = 3;

    private const PALAVRAS_CASA = ['casa', 'cozinha', 'organiza', 'utens', 'utilidade', 'limpeza', 'banheiro', 'lavanderia'];

    public function montar(): array
    {
        $relampago = $this->relampago();
        $ids = [
            'ofertas' => $this->ofertas($relampago),
            'maisBuscados' => Cache::remember('home:mais-buscados', now()->addHour(), fn () => $this->maisBuscados()),
            'utilidades' => Cache::remember('home:utilidades', now()->addHour(), fn () => $this->utilidades()),
            'novidades' => $this->ativos()->latest()->limit(8)->pluck('id')->all(),
            'gostar' => Cache::remember('home:gostar:'.now()->toDateString(), now()->endOfDay(), fn () => $this->ativos()->inRandomOrder()->limit(8)->pluck('id')->all()),
        ];

        $produtos = Product::query()->forCard()->whereIn('id', collect($ids)->flatten()->unique()->all())->get()->keyBy('id');
        $montar = fn (array $lista) => collect($lista)->map(fn ($id) => $produtos->get($id))->filter()->values();

        return [
            'ofertas' => $montar($ids['ofertas']),
            'ofertasTerminamEm' => $this->ofertasTerminamEm($relampago),
            'maisBuscados' => $montar($ids['maisBuscados']),
            'utilidades' => $montar($ids['utilidades']),
            'utilidadesLink' => $this->utilidadesLink(),
            'novidades' => $montar($ids['novidades']),
            'gostar' => $montar($ids['gostar']),
        ];
    }

    /**
     * Ofertas Relâmpago da home (pedido do Lira em 04/12/2026), nesta ordem e
     * sem repetir produto:
     *  1. as Ofertas Relâmpago da KazaKora no ar agora, a que acaba primeiro
     *     na frente (pedido 2026-10-18: agendada entra sozinha quando começa;
     *     pausada ou encerrada sai na hora);
     *  2. os produtos que estão rodando nos anúncios ativos da Meta Ads
     *     (ProdutosNosAnunciosMeta: só cache, a home nunca chama a Meta);
     *  3. mais 3 produtos sorteados por dia (os mesmos o dia inteiro).
     * Os itens 2 e 3 entram com o preço atual: nada de desconto novo.
     *
     * @param  list<int>  $relampago
     * @return list<int>
     */
    private function ofertas(array $relampago): array
    {
        $anuncios = app(ProdutosNosAnunciosMeta::class)->ids();
        $sorteio = $this->sorteioDoDia();

        $validos = array_flip($this->ativos()->whereIn('id', array_unique([...$anuncios, ...$sorteio]))->pluck('id')->all());
        $lista = collect($relampago)
            ->concat(collect($anuncios)->filter(fn ($id) => isset($validos[$id])))
            ->unique()
            ->values();

        $doDia = collect($sorteio)
            ->filter(fn ($id) => isset($validos[$id]) && ! $lista->contains($id))
            ->take(self::SORTEADOS_POR_DIA);

        return $lista->concat($doDia)->values()->all();
    }

    /**
     * Relâmpagos da KazaKora no ar, só produto pai ativo e com estoque, a que
     * acaba primeiro na frente.
     *
     * @return list<int>
     */
    private function relampago(): array
    {
        $noAr = collect(OfertaRelampago::ativasAgora(SiteAtual::KAZAKORA))->sortBy('fim_em');
        $validos = $this->ativos()->whereIn('id', $noAr->keys())->pluck('id')->all();

        return $noAr->keys()->filter(fn ($id) => in_array($id, $validos))->values()->all();
    }

    /**
     * Candidatos do sorteio do dia: os produtos da vitrine embaralhados com a
     * data como semente (mesma ordem o dia todo, muda à meia-noite). Guarda
     * uma folga além dos 3 para pular quem já está na seção ou esgotou.
     *
     * @return list<int>
     */
    private function sorteioDoDia(): array
    {
        $dia = now()->toDateString();

        return Cache::remember('home:ofertas-sorteio:'.$dia, now()->endOfDay(), fn () => $this->ativos()
            ->pluck('id')
            ->sortBy(fn ($id) => md5($dia.'|'.$id))
            ->take(60)
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all());
    }

    /** Fim da Relâmpago que acaba primeiro na seção (relógio "Termina em"). */
    private function ofertasTerminamEm(array $ids): ?string
    {
        return collect(OfertaRelampago::ativasAgora(SiteAtual::KAZAKORA))
            ->only($ids)
            ->min('fim_em')
            ?->toIso8601String();
    }

    /** Produtos mais vistos nos últimos 7 dias (visitas em /produtos/{slug}). */
    private function maisBuscados(): array
    {
        $slugs = SiteVisit::query()->daLoja()
            ->where('created_at', '>=', now()->subDays(7))
            ->where('path', 'like', '/produtos/%')
            ->selectRaw('path, count(*) as total')
            ->groupBy('path')
            ->orderByDesc('total')
            ->limit(30)
            ->pluck('path')
            ->map(fn ($path) => substr($path, strlen('/produtos/')))
            ->all();

        $porSlug = $this->ativos()->whereIn('slug', $slugs)->pluck('id', 'slug');
        $ids = collect($slugs)->map(fn ($slug) => $porSlug[$slug] ?? null)->filter()->unique()->take(10)->values();

        if ($ids->count() < 10) {
            $ids = $ids->concat($this->ativos()->whereNotIn('id', $ids)->latest()->limit(10 - $ids->count())->pluck('id'));
        }

        return $ids->all();
    }

    private function utilidades(): array
    {
        $categorias = $this->categoriasCasa()->pluck('id');

        return $categorias->isEmpty() ? [] : $this->ativos()->whereIn('category_id', $categorias)->latest()->limit(8)->pluck('id')->all();
    }

    /** Slug da categoria de casa com mais produtos: destino de "Utilidades para casa" na home e no menu do celular. */
    public function utilidadesLink(): ?string
    {
        return Cache::remember('home:utilidades-link', now()->addHour(), fn () => $this->categoriasCasa()->first()?->slug);
    }

    private function categoriasCasa()
    {
        return Category::query()
            ->where(fn ($query) => collect(self::PALAVRAS_CASA)->each(fn ($palavra) => $query->orWhere('name', 'like', "%{$palavra}%")))
            ->withCount(['products' => fn ($query) => $query->naKazaKora()->whereNull('parent_product_id')->comEstoque()])
            ->orderByDesc('products_count')
            ->get(['id', 'slug', 'name']);
    }

    private function ativos()
    {
        return Product::query()->naKazaKora()->whereNull('parent_product_id')->comEstoque();
    }
}
