<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Models\PdfEscolhido;
use App\Modules\Admin\Models\PdfOferta;
use App\Modules\Admin\Models\PdfOfertaAnuncio;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Oportunidades em PDF (2026-11-17): as ofertas de infoproduto em PDF mais
 * quentes do mundo, com dados reais da Biblioteca de Anúncios da Meta
 * (coletor do Homer + `pdf-oportunidades:importar`). Antes a tela era um
 * ranking por "sinais públicos e proxy" (PdfOpportunityResearchService, que
 * continua alimentando o Mkt Digital).
 *
 * Desde 2026-12-21 são duas listas (?radar=): "Low ticket Latam" (padrão;
 * infoproduto de US$ 1–30 em espanhol, ordenado pela pontuação de escala de
 * PdfOferta::pontuacaoEscala) e "PDF no mundo" (coleta de 17/11). Oferta
 * marcada "não copiar" vai para o fim e nunca fica em destaque.
 */
class PdfOpportunityController extends Controller
{
    public function index(Request $request): Response
    {
        $contagem = PdfOferta::query()->where('ativa', true)->selectRaw('radar, count(*) as total')->groupBy('radar')->pluck('total', 'radar');
        $radar = (string) $request->query('radar', '');
        if (! array_key_exists($radar, PdfOferta::RADARES)) {
            $radar = ($contagem[PdfOferta::RADAR_LOW_TICKET] ?? 0) > 0 ? PdfOferta::RADAR_LOW_TICKET : PdfOferta::RADAR_PDF_MUNDO;
        }

        $consulta = PdfOferta::query()
            ->with('escolhido:id,pdf_oferta_id')
            ->where('ativa', true)
            ->where('radar', $radar)
            ->orderByRaw('nao_copiar is not null');
        $radar === PdfOferta::RADAR_LOW_TICKET
            ? $consulta->orderByDesc('pontuacao')
            : $consulta->orderByRaw('posicao is null')->orderBy('posicao')->orderByDesc('pontuacao');

        $ofertas = $consulta->limit(200)->get()->map(fn (PdfOferta $o): array => $this->resumo($o));

        return Inertia::render('Admin/PdfOpportunities/Index', [
            'ofertas' => $ofertas,
            'radar' => $radar,
            'radares' => collect(PdfOferta::RADARES)->map(fn (string $nome, string $chave): array => [
                'chave' => $chave, 'nome' => $nome, 'total' => (int) ($contagem[$chave] ?? 0),
            ])->values(),
            'formatos' => PdfOferta::FORMATOS,
            'destinos' => PdfOferta::DESTINOS,
            'latam' => PdfOferta::LATAM,
            'coletadoEm' => PdfOferta::query()->where('ativa', true)->where('radar', $radar)->max('coletado_em'),
            'totalEscolhidos' => PdfEscolhido::query()->count(),
        ]);
    }

    public function show(PdfOferta $oferta): Response
    {
        $oferta->load(['escolhido:id,pdf_oferta_id', 'anuncios' => fn ($q) => $q->orderByDesc('variacoes')->orderBy('iniciado_em')]);

        return Inertia::render('Admin/PdfOpportunities/Show', [
            'oferta' => $this->resumo($oferta) + [
                'urlDestino' => $oferta->url_destino,
                'observacao' => $oferta->observacao,
                'paginaBiblioteca' => $oferta->pagina_id ? 'https://www.facebook.com/ads/library/?active_status=active&ad_type=all&country=ALL&view_all_page_id='.$oferta->pagina_id : null,
            ],
            'anuncios' => $oferta->anuncios->map(fn (PdfOfertaAnuncio $a): array => [
                'id' => $a->id,
                'adId' => $a->ad_archive_id,
                'link' => $a->linkBiblioteca(),
                'texto' => $a->texto,
                'titulo' => $a->titulo,
                'cta' => $a->cta,
                'urlDestino' => $a->url_destino,
                'iniciadoEm' => $a->iniciado_em?->format('d/m/Y'),
                'diasRodando' => $a->iniciado_em ? (int) $a->iniciado_em->diffInDays(now()) : null,
                'variacoes' => $a->variacoes,
                'formato' => $a->formato ? (PdfOferta::FORMATOS[$a->formato] ?? $a->formato) : null,
                'duracao' => $a->duracao_s,
                'destino' => $a->destino ? (PdfOferta::DESTINOS[$a->destino] ?? $a->destino) : null,
                'plataformas' => $a->plataformas ?? [],
                'midias' => collect($a->midias ?? [])->map(fn (array $m): array => [
                    'tipo' => $m['tipo'] ?? 'imagem',
                    'url' => $this->url($m['caminho'] ?? null),
                    'poster' => $this->url($m['poster'] ?? null),
                ])->filter(fn (array $m) => $m['url'])->values(),
            ]),
        ]);
    }

    private function resumo(PdfOferta $o): array
    {
        return [
            'id' => $o->id,
            'posicao' => $o->posicao,
            'nome' => $o->nome,
            'nicho' => $o->nicho,
            'idioma' => $o->idioma,
            'anunciante' => $o->anunciante,
            'dominio' => $o->dominio,
            'plataforma' => $o->plataforma,
            'preco' => $o->preco !== null ? (float) $o->preco : null,
            'moeda' => $o->moeda,
            'paises' => $o->paises ?? [],
            'anunciosAtivos' => $o->anuncios_ativos,
            'variacoes' => $o->variacoes,
            'diasRodando' => $o->dias_rodando,
            'inicioMaisAntigo' => $o->inicio_mais_antigo?->format('d/m/Y'),
            'pontuacao' => (float) $o->pontuacao,
            'radar' => $o->radar,
            'precoUsd' => $o->preco_usd !== null ? (float) $o->preco_usd : null,
            'faixaPreco' => PdfOferta::faixaPreco($o->preco_usd !== null ? (float) $o->preco_usd : null),
            'formato' => $o->formato,
            'formatoNome' => $o->formato ? (PdfOferta::FORMATOS[$o->formato] ?? $o->formato) : null,
            'destino' => $o->destino,
            'destinoNome' => $o->destino ? (PdfOferta::DESTINOS[$o->destino] ?? $o->destino) : null,
            'anunciantes' => $o->anunciantes,
            'melhorPosicao' => $o->melhor_posicao,
            'naoCopiar' => $o->nao_copiar,
            'concorrenteZman' => $o->concorrente_zman,
            'miniatura' => $this->url($o->miniatura),
            'escolhidoId' => $o->escolhido?->id,
        ];
    }

    private function url(?string $caminho): ?string
    {
        return $caminho ? Storage::disk('public')->url($caminho) : null;
    }
}
