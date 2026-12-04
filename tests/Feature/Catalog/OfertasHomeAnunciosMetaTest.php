<?php

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Models\OfertaRelampago;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSlugAntigo;
use App\Modules\Catalog\Support\ProdutosNosAnunciosMeta;
use App\Support\SiteAtual;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Ofertas Relâmpago da home (pedido do Lira em 04/12/2026): relâmpagos no ar,
 * depois os produtos dos anúncios ativos da Meta e mais 3 sorteados por dia,
 * sem repetir. A home só lê o cache; a Meta fora do ar não quebra nada.
 */
class OfertasHomeAnunciosMetaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->setTime(12, 0));
        config([
            'services.meta_ads.access_token' => 'token-teste', 'services.meta_ads.page_id' => '456',
            'services.meta_ads.ad_account_id' => '111', 'services.meta_ads.graph_url' => 'https://graph.facebook.com/v23.0',
        ]);
    }

    private function produto(array $extra = []): Product
    {
        return Product::factory()->create(array_merge(['price' => 100, 'stock' => 10, 'is_active' => true, 'discount_percentage' => null, 'discount_amount' => null], $extra));
    }

    private function anuncio(string $id, array $criativo): array
    {
        return ['id' => $id, 'name' => "AD {$id}", 'creative' => $criativo];
    }

    /** null = a Meta responde com erro. */
    private ?array $naMeta = [];

    private function fakeMeta(?array $anuncios): void
    {
        $this->naMeta = $anuncios;
        Http::fake(fn () => $this->naMeta === null
            ? Http::response(['error' => ['message' => 'fora do ar', 'code' => 2]], 500)
            : Http::response(['data' => $this->naMeta]));
    }

    private function ofertasDaHome(): array
    {
        $ids = [];
        $this->get('/')->assertOk()->assertInertia(function ($page) use (&$ids) {
            $ids = collect($page->toArray()['props']['vitrine']['ofertas'])->pluck('id')->all();
        });

        return $ids;
    }

    public function test_ordem_relampago_anuncios_e_tres_do_dia_sem_repetir(): void
    {
        $relampago = $this->produto(['slug' => 'trena']);
        $video = $this->produto(['slug' => 'compressor']);
        $imagem = $this->produto(['slug' => 'travesseiro']);
        $variacaoPai = $this->produto(['slug' => 'livro-falante']);
        $variacao = $this->produto(['slug' => 'livro-falante-azul', 'parent_product_id' => $variacaoPai->id]);
        $renomeado = $this->produto(['slug' => 'blocos-novos']);
        ProductSlugAntigo::query()->create(['product_id' => $renomeado->id, 'slug' => 'blocos-antigos']);
        $esgotado = $this->produto(['slug' => 'esgotado', 'stock' => 0]);
        $outros = collect(range(1, 6))->map(fn ($i) => $this->produto(['slug' => "outro-{$i}"]));

        OfertaRelampago::create(['site' => SiteAtual::KAZAKORA, 'product_id' => $relampago->id, 'desconto_pct' => 10, 'inicio_em' => now()->subHour(), 'fim_em' => now()->addHours(3)]);

        $this->fakeMeta([
            $this->anuncio('1', ['object_story_spec' => ['video_data' => ['call_to_action' => ['type' => 'SHOP_NOW', 'value' => ['link' => 'https://kazakora.com/produtos/compressor?utm_source=meta']]]]]),
            $this->anuncio('2', ['object_story_spec' => ['link_data' => ['link' => 'https://www.kazakora.com/produtos/travesseiro']]]),
            // Repetido e o da relâmpago: não duplicam.
            $this->anuncio('3', ['object_story_spec' => ['link_data' => ['link' => 'https://kazakora.com/produtos/compressor']]]),
            $this->anuncio('4', ['asset_feed_spec' => ['link_urls' => [['website_url' => 'https://kazakora.com/produtos/trena']]]]),
            $this->anuncio('5', ['asset_feed_spec' => ['link_urls' => [['website_url' => 'https://kazakora.com/produtos/livro-falante-azul']]]]),
            $this->anuncio('6', ['object_story_spec' => ['link_data' => ['link' => 'https://kazakora.com/produtos/blocos-antigos']]]),
            $this->anuncio('7', ['object_story_spec' => ['link_data' => ['link' => 'https://kazakora.com/produtos/esgotado']]]),
            $this->anuncio('8', ['object_story_spec' => ['link_data' => ['link' => 'https://ferrakora.com/produto/martelo']]]),
        ]);

        $this->artisan('loja:ofertas-anuncios-meta')->assertSuccessful();
        Http::assertSent(fn ($r) => str_contains($r->url(), 'act_111/ads') && str_contains(urldecode($r->url()), '"ACTIVE"'));

        $ids = $this->ofertasDaHome();

        $this->assertSame([$relampago->id, $video->id, $imagem->id, $variacaoPai->id, $renomeado->id], array_slice($ids, 0, 5));
        $this->assertCount(8, $ids);
        $this->assertSame($ids, array_values(array_unique($ids)));
        $sorteados = array_slice($ids, 5);
        $this->assertEmpty(array_diff($sorteados, $outros->pluck('id')->all()));
        $this->assertNotContains($esgotado->id, $ids);
        $this->assertNotContains($variacao->id, $ids);

        // Os 3 do dia são os mesmos o dia inteiro (mesmo sem o cache do sorteio).
        Cache::forget('home:ofertas-sorteio:'.now()->toDateString());
        $this->travelTo(now()->setTime(14, 30));
        $this->assertSame($ids, $this->ofertasDaHome());
    }

    public function test_home_funciona_com_a_meta_fora_do_ar_e_mantem_a_ultima_lista(): void
    {
        $anunciado = $this->produto(['slug' => 'compressor']);
        collect(range(1, 5))->each(fn ($i) => $this->produto(['slug' => "outro-{$i}"]));

        $this->fakeMeta([$this->anuncio('1', ['object_story_spec' => ['link_data' => ['link' => 'https://kazakora.com/produtos/compressor']]])]);
        $this->artisan('loja:ofertas-anuncios-meta')->assertSuccessful();

        // A Meta cai e o cache de 1 hora venceu: fica a reserva.
        $this->naMeta = null;
        Cache::forget(ProdutosNosAnunciosMeta::CHAVE);
        $this->artisan('loja:ofertas-anuncios-meta')->assertFailed();

        $ids = $this->ofertasDaHome();
        $this->assertSame($anunciado->id, $ids[0]);
        $this->assertCount(4, $ids);
    }

    public function test_sem_leitura_nenhuma_e_sem_relampago_a_home_mostra_os_tres_do_dia_sem_relogio(): void
    {
        Http::fake(fn () => throw new \RuntimeException('a home não pode chamar a Meta'));
        collect(range(1, 5))->each(fn ($i) => $this->produto(['slug' => "p-{$i}"]));

        $this->get('/')->assertOk()->assertInertia(fn ($page) => $page
            ->has('vitrine.ofertas', 3)
            ->where('vitrine.ofertasTerminamEm', null));
        Http::assertNothingSent();
    }

    public function test_meta_nao_configurada_nao_falha_o_comando(): void
    {
        config(['services.meta_ads.access_token' => null]);
        Http::fake();

        $this->artisan('loja:ofertas-anuncios-meta')->assertSuccessful();
        Http::assertNothingSent();
    }
}
