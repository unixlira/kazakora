<?php

namespace App\Modules\Checkout\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Checkout\Rastreio\RastreiosInternacionais;
use App\Modules\Checkout\Rastreio\SeventeenTrack;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Webhook do 17TRACK (28/11/2026): TRACKING_UPDATED / TRACKING_STOPPED.
 * Confere a assinatura (cabeçalho "sign" = sha256(corpo + "/" + chave)).
 * Sem chave: 404. Assinatura errada: 401. O resto responde 200 (o 17TRACK
 * reenvia 3x quando não recebe 200), mesmo para código que não é nosso.
 */
class SeventeenTrackWebhookController extends Controller
{
    public function __invoke(Request $request, SeventeenTrack $provedor, RastreiosInternacionais $rastreios): JsonResponse
    {
        if (! $provedor->ligado()) {
            abort(404);
        }
        if (! $provedor->notificacaoValida($request)) {
            return response()->json(['ok' => false], 401);
        }

        try {
            $rastreios->aplicarNotificacao((array) json_decode($request->getContent(), true));
        } catch (Throwable $e) {
            Log::warning('Webhook 17TRACK: não aplicou', ['erro' => $e->getMessage()]);
        }

        return response()->json(['ok' => true]);
    }
}
