<?php

namespace App\Modules\FerraKora\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductAdContent;
use App\Modules\Catalog\Services\CatalogoOutroSite;
use App\Modules\Catalog\Support\CartoesDeOpcoes;
use App\Modules\Catalog\Support\EscadaDeKits;
use App\Modules\Catalog\Support\FotosDoComparativo;
use App\Modules\Catalog\Support\MarcaDaLoja;
use App\Modules\Catalog\Support\OfertaBlackFriday;
use App\Modules\Checkout\Support\BlackFriday;
use App\Modules\Checkout\Support\FreteEmbutido;
use App\Modules\Checkout\Support\ParcelasCartao;
use App\Modules\FerraKora\Models\FerraKoraProduto;
use App\Support\DescontoPix;
use App\Support\SiteAtual;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Catálogo do FerraKora (loja de ferramentas, pedido 2026-10-13), no mesmo
 * formato do Beauty Kora (CatalogoOutroSite) e mais dois campos:
 * "categoria" (para o menu do site) e "kazakora_url" (página do produto na
 * loja KazaKora, onde o cliente compra).
 *
 * Preço com o frete embutido da região do visitante (2026-10-13): o mesmo
 * final_price da página do produto no KazaKora, para o cliente não ver um
 * preço no FerraKora e outro ao clicar em Comprar. "frete_gratis" diz ao
 * site que o frete já está no preço; "desconto_pix" é o % que o checkout do
 * KazaKora tira no Pix.
 *
 * Conteúdo da página (2026-10-14): a página de um produto (produtoComConteudo)
 * leva também "conteudo", o mesmo do AnuncioConteudoService que a página do
 * KazaKora usa (benefícios + blocos com foto, comparativo, dúvidas), gerado
 * pelo Gemini a partir das fotos. A lista não leva, para não pesar.
 */
class CatalogoFerraKora extends CatalogoOutroSite
{
    public function site(): string
    {
        return SiteAtual::FERRAKORA;
    }

    protected function modelo(): string
    {
        return FerraKoraProduto::class;
    }

    protected function comFreteEmbutido(): bool
    {
        return true;
    }

    protected function precoComCupom(Product $produto, float $acrescimo): array
    {
        $cupom = $acrescimo > 0 ? null : BlackFriday::precos($produto, 1, false, outroSite: true);
        if ($cupom === null) {
            return [];
        }

        return ['cupom' => [
            'code' => $cupom['code'],
            'rotulo' => $cupom['rotulo'],
            // Preço grande = o de venda, riscado o "antes" (Compressor 4 em 1, 26/11/2026).
            'principal' => $cupom['principal'],
            'antes' => $cupom['antes'] === null ? null : (int) round($cupom['antes'] * 100),
            'de' => (int) round($cupom['de'] * 100),
            'por' => (int) round($cupom['por'] * 100),
            'pix' => $cupom['pix'] === null ? null : (int) round($cupom['pix'] * 100),
        ]];
    }

    protected function camposDoItem(array $item): array
    {
        return ['categoria' => filled($item['categoria'] ?? null) ? trim((string) $item['categoria']) : null];
    }

    protected function camposExtras(Model $registro, Product $pai): array
    {
        return [
            'categoria' => $registro->categoria,
            'kazakora_url' => filled($pai->slug) ? route('produtos.ver', $pai->slug) : null,
            'frete_gratis' => app(FreteEmbutido::class)->ligado(),
            // Pix + cupom automático (BEMVINDO), que o checkout aplica sozinho (2026-10-24).
            'desconto_pix' => DescontoPix::percentualNaVitrine($pai),
            // Taxas do cartão do Mercado Pago (as mesmas da KazaKora, ParcelasCartao): a
            // parcela do card e da página sai com juros, igual à loja e ao checkout.
            'parcelamento' => ParcelasCartao::tabela(),
            // Nota e total das avaliações do KazaKora (pai + variações), as
            // mesmas da página do produto na loja (pedido 2026-10-28). O card
            // do FerraKora já lê average_rating.
            'reviewsAnalytics' => $this->resumoAvaliacoes($pai),
        ];
    }

    /** Nome de quem pediu para ocultar o nome, nas avaliações do site. */
    protected function nomeDoClienteOculto(): string
    {
        return 'Cliente FerraKora';
    }

    /** Produto do site com o conteúdo da página. null = não está no site. */
    public function produtoComConteudo(string $idOuSlug): ?array
    {
        $lista = $this->produtos();
        $produto = $this->produtoNaLista($idOuSlug, $lista);

        if ($produto === null) {
            return null;
        }

        $pai = Product::query()->with(['images', 'adContent'])->find((int) Str::after($produto['id'], self::PREFIXO_PRODUTO));

        $conteudo = $pai ? $this->conteudoDaPagina($pai) : null;
        if ($conteudo !== null) {
            // Bloco com vídeo e link para outro kit (26/11/2026): o link abre a página dele no site.
            $conteudo['blocos'] = FotosDoComparativo::blocosComVideo($conteudo['blocos'], function (int $id) use ($lista) {
                $outro = collect($lista)->firstWhere('id', self::PREFIXO_PRODUTO.$id);

                return $outro ? '/produto/'.($outro['slug'] ?: $outro['id']) : null;
            });
        }

        // Nome da loja no texto (pedido do Lira 26/11/2026): conteúdo compartilhado com a KazaKora
        // fala FerraKora aqui.
        $produto['description'] = MarcaDaLoja::paraFerraKora($produto['description'] ?? null);

        return [
            ...$produto,
            'conteudo' => MarcaDaLoja::paraFerraKora($conteudo),
            // Card de Black Friday padrão (14/11/2026), para o produto sem oferta própria no cadastro.
            'oferta_padrao' => $pai ? OfertaBlackFriday::padrao($pai, outroSite: true) : null,
            // Escada de kits (pedido do Lira 26/11/2026): os cartões de todos os kits, com o
            // preço de cada um tirado da mesma lista (mesmo frete da região). null sem escada.
            'kits' => $pai ? MarcaDaLoja::paraFerraKora(EscadaDeKits::paraSite($pai, $lista, self::PREFIXO_PRODUTO)) : null,
            // Opções do anúncio em cartões, no formato dos kits do Livro Falante (pedido do Lira 26/11/2026):
            // nome, o que vem, vantagens e destaque de cada variante ("kzv-<id>"); o preço é o da variante.
            'cartoes_opcoes' => $pai && count($produto['variants'] ?? []) > 1 ? MarcaDaLoja::paraFerraKora(CartoesDeOpcoes::paraPagina(
                $pai,
                array_map(fn (array $variante) => (int) Str::after((string) $variante['id'], self::PREFIXO_VARIACAO), $produto['variants']),
                self::PREFIXO_VARIACAO,
            )) : null,
        ];
    }

    /**
     * O conteúdo como a página do KazaKora usa, com a URL da foto de cada
     * bloco já resolvida (o índice é a ordem das fotos do produto, a mesma
     * de "images" na API). null = ainda não gerado (o comando
     * ferrakora:gerar-conteudo e o agendador geram).
     *
     * @return array<string, mixed>|null
     */
    public function conteudoDaPagina(Product $pai): ?array
    {
        /** @var ProductAdContent|null $conteudo */
        $conteudo = $pai->adContent;

        if ($conteudo === null || empty($conteudo->blocos)) {
            return null;
        }

        $fotos = $pai->images->values();

        return [
            'destaques' => $conteudo->destaques ?? [],
            'chamada' => $conteudo->chamada,
            'blocos' => collect($conteudo->blocos)->map(fn (array $bloco) => [
                ...$bloco,
                'imagem_url' => isset($bloco['imagem']) && $bloco['imagem'] !== null ? $fotos->get((int) $bloco['imagem'])?->url : null,
            ])->values()->all(),
            'comparativo' => FotosDoComparativo::comUrls(OfertaBlackFriday::comparativoPercentual(
                $conteudo->comparativo, collect([$pai])->concat(Product::query()->where('parent_product_id', $pai->id)->get()),
            )),
            'beneficios' => $conteudo->beneficios ?? [],
            'duvidas' => $conteudo->duvidas ?? [],
            'fonte' => $conteudo->fonte,
            'gerado_em' => $conteudo->gerado_em?->toIso8601String(),
        ];
    }

    /** Pais publicados no site (ativos, com o produto ativo), na ordem do site. */
    public function paisPublicados(): Builder
    {
        return Product::query()
            ->where('is_active', true)
            ->whereIn('id', FerraKoraProduto::query()->where('ativo', true)->select('product_id'))
            ->with(['images', 'adContent'])
            ->orderBy(FerraKoraProduto::query()->select('ordem')->whereColumn('ferrakora_produtos.product_id', 'products.id')->limit(1))
            ->orderBy('id');
    }

    protected function mandaVideo(): bool
    {
        return true;
    }
}
