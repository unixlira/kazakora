<?php

namespace App\Modules\Checkout\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\TrackSiteVisit;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Jobs\EnviarEventoMetaJob;
use App\Services\Meta\ConversoesMeta;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POST /meta/evento (T0.1, 04/12/2026): a versão do servidor (API de
 * Conversões) dos eventos que o Pixel dispara sem passar por uma rota da
 * loja: ViewContent (página do produto) e AddPaymentInfo (forma de
 * pagamento no checkout). O navegador gera o event_id, manda ao Pixel e aqui;
 * a Meta junta os dois e conta uma vez só.
 *
 * - Lista fechada de eventos; event_id só no formato seguro.
 * - Só com o OK de cookies, como os outros eventos do servidor.
 * - Robô não manda nada. Resposta sempre vazia: rastreio nunca quebra a tela.
 */
class MetaEventoController extends Controller
{
    public const EVENTOS = ['ViewContent', 'AddPaymentInfo'];

    /** Teto do valor aceito da tela (AddPaymentInfo). */
    private const VALOR_MAXIMO = 100000;

    public function store(Request $request): Response
    {
        $evento = $request->input('evento');
        $eventId = ConversoesMeta::eventIdValido($request->input('event_id'));

        if ($eventId === null || ! in_array($evento, self::EVENTOS, true)) {
            return response()->noContent(422);
        }

        if (TrackSiteVisit::naoENavegador($request)) {
            return response()->noContent();
        }

        ConversoesMeta::semQuebrar(function () use ($request, $evento, $eventId) {
            $conversoes = app(ConversoesMeta::class);
            if (! $conversoes->consentiu($request)) {
                return;
            }

            $dados = $evento === 'ViewContent'
                ? $this->viewContent($request, $conversoes, $eventId)
                : $this->addPaymentInfo($request, $conversoes, $eventId);

            if ($dados !== null) {
                EnviarEventoMetaJob::dispatch($dados);
            }
        });

        return response()->noContent();
    }

    private function viewContent(Request $request, ConversoesMeta $conversoes, string $eventId): ?array
    {
        $id = filter_var($request->input('product_id'), FILTER_VALIDATE_INT);
        $product = $id ? Product::query()->whereKey($id)->where('is_active', true)->first() : null;

        return $product ? $conversoes->eventoViewContent($request, $product, $eventId) : null;
    }

    private function addPaymentInfo(Request $request, ConversoesMeta $conversoes, string $eventId): ?array
    {
        $valor = $request->input('valor');
        if (! is_numeric($valor) || (float) $valor < 0 || (float) $valor > self::VALOR_MAXIMO) {
            return null;
        }

        $ids = collect((array) $request->input('content_ids', []))
            ->filter(fn ($id) => is_scalar($id) && preg_match('/^\d{1,12}$/', (string) $id) === 1)
            ->map(fn ($id) => (string) $id)
            ->unique()
            ->take(30)
            ->values()
            ->all();

        return $conversoes->eventoAddPaymentInfo($request, (float) $valor, $ids, $eventId);
    }
}
