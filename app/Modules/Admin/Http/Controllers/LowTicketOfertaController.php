<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Models\PdfOferta;
use App\Modules\Admin\Support\LowTicket\ChecklistPaginaDeVendas;
use App\Modules\Admin\Support\LowTicket\FunilKorachekout;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Montar oferta (Lira, 2026-12-21: "a tela deve oferecer tudo para uma boa
 * oferta"). Aba de Marketing › Oportunidades de infoproduto com o método do
 * vídeo do Guilherme Emanoel: checklist da página (conferida sozinha numa URL
 * nossa), funil lido do catálogo do korachekout e a campanha de teste.
 * Com ?oferta=<id> vem preenchida com o concorrente escolhido no radar.
 */
class LowTicketOfertaController extends Controller
{
    /** Orçamento do teste do vídeo: ABO, 3 conjuntos × R$ 30/dia, 7 dias sem mexer. */
    public const CONJUNTOS = 3;

    public const VERBA_DIA = 30;

    public const DIAS = 7;

    public function montar(Request $request, FunilKorachekout $funis, ChecklistPaginaDeVendas $checklist): Response
    {
        $catalogo = $funis->catalogo();
        $principais = $catalogo ? $funis->principais($catalogo) : [];

        $slug = (string) $request->query('produto', '');
        if (! $catalogo || ! isset($catalogo[$slug])) {
            $slug = collect($principais)->firstWhere('slug', 'z-man')['slug'] ?? ($principais[0]['slug'] ?? '');
        }
        $funil = $catalogo && $slug !== '' ? $funis->funil($slug, $catalogo) : null;

        $url = trim((string) $request->query('url', ''));
        if ($url === '' && $slug !== '') {
            $url = 'https://digitalmktseller.com/'.$slug.'/';
        }
        $pagina = $url !== '' ? $checklist->conferir($url) : null;

        $referencia = null;
        if ($request->filled('oferta')) {
            $o = PdfOferta::query()->find((int) $request->query('oferta'));
            if ($o) {
                $referencia = [
                    'id' => $o->id,
                    'nome' => $o->nome,
                    'anunciante' => $o->anunciante,
                    'nicho' => $o->nicho,
                    'precoUsd' => $o->preco_usd !== null ? (float) $o->preco_usd : null,
                    'formato' => $o->formato,
                    'formatoNome' => $o->formato ? (PdfOferta::FORMATOS[$o->formato] ?? $o->formato) : null,
                    'destino' => $o->destino,
                    'destinoNome' => $o->destino ? (PdfOferta::DESTINOS[$o->destino] ?? $o->destino) : null,
                    'versoes' => $o->anuncios_ativos,
                    'dias' => $o->dias_rodando,
                    'pontuacao' => (float) $o->pontuacao,
                    'naoCopiar' => $o->nao_copiar,
                    'miniatura' => $o->miniatura ? Storage::disk('public')->url($o->miniatura) : null,
                    'paginaBiblioteca' => $o->pagina_id ? 'https://www.facebook.com/ads/library/?active_status=active&ad_type=all&country=ALL&view_all_page_id='.$o->pagina_id : null,
                ];
            }
        }

        $entrada = $funil['ticket']['entrada'] ?? ($referencia['precoUsd'] ?? 5.0);
        $cotacao = (float) config('services.korachekout.cotacao_usd_brl', 5.6);

        return Inertia::render('Admin/PdfOpportunities/MontarOferta', [
            'produtos' => $principais,
            'produto' => $slug,
            'catalogoLido' => $catalogo !== null,
            'funil' => $funil,
            'url' => $url,
            'pagina' => $pagina,
            'dominiosPermitidos' => $checklist->dominios(),
            'referencia' => $referencia,
            'campanha' => [
                'conjuntos' => self::CONJUNTOS,
                'verbaDia' => self::VERBA_DIA,
                'dias' => self::DIAS,
                'verbaTotal' => self::CONJUNTOS * self::VERBA_DIA * self::DIAS,
                'precoEntradaUsd' => $entrada,
                'cotacao' => $cotacao,
                // Corte: conjunto que gastou R$ 100 (≈ 3× o preço de entrada, no mínimo R$ 100) sem venda é pausado.
                'corteReais' => (int) max(100, ceil($entrada * 3 * $cotacao / 5) * 5),
            ],
        ]);
    }
}
