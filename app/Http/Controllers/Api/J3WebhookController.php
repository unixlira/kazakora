<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Support\AcompanhamentoJ3;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Webhook de status da J3 (orderStatusWebhookUrl da loja na J3, cadastrado
 * por j3:cadastrar-webhook em 11/12/2026). A J3 chama por POST quando um
 * pedido da loja muda de status. Ela não assina o aviso e o formato do corpo
 * não está documentado: a URL leva um segredo (J3_WEBHOOK_SECRET), do corpo
 * só se tira o rastreio, e o status é relido na API da J3 antes de mexer no
 * pedido (AcompanhamentoJ3). Se o aviso não chegar, o j3:acompanhar pega em
 * até 30 minutos.
 */
class J3WebhookController extends Controller
{
    /** Chaves do corpo que podem trazer o rastreio ou o id do pedido na loja. */
    private const CHAVES = ['trackingnumber', 'tracking_number', 'tracking', 'shippingintegrationid', 'shipping_integration_id', 'ordercode', 'order_code'];

    public function __invoke(Request $request, string $segredo, AcompanhamentoJ3 $acompanhamento): JsonResponse
    {
        $esperado = (string) config('services.j3.webhook_secret');

        if ($esperado === '' || ! hash_equals($esperado, $segredo)) {
            abort(404);
        }

        if (! $request->isMethod('post')) {
            return response()->json(['ok' => true]);
        }

        $codigos = self::codigos($request->all());
        // Em warning de propósito: a produção só grava warning para cima, e o
        // formato do aviso da J3 só se conhece pelo que chega.
        Log::warning('j3.webhook', ['codigos' => $codigos, 'corpo' => mb_substr($request->getContent(), 0, 2000)]);

        if ($codigos === []) {
            return response()->json(['ok' => true]);
        }

        $envios = ChannelShipment::query()
            ->where('channel', Order::ORIGIN_STORE)
            ->where(fn ($q) => $q->whereIn('j3_tracking_number', $codigos)->orWhereIn('j3_order_code', $codigos)->orWhereIn('external_shipment_id', $codigos))
            ->whereNotNull('j3_tracking_number')
            ->get();

        $resultados = [];
        foreach ($envios as $envio) {
            try {
                $resultados[$envio->order_id] = $acompanhamento->atualizar($envio);
            } catch (Throwable $e) {
                Log::warning('j3.webhook_falhou', ['order_id' => $envio->order_id, 'error' => $e->getMessage()]);
                $resultados[$envio->order_id] = 'falha';
            }
        }

        return response()->json(['ok' => true, 'resultados' => $resultados]);
    }

    /**
     * Valores das chaves de rastreio em qualquer nível do corpo.
     *
     * @return list<string>
     */
    public static function codigos(array $corpo): array
    {
        $achados = [];
        array_walk_recursive($corpo, function ($valor, $chave) use (&$achados) {
            if (is_string($chave) && in_array(strtolower($chave), self::CHAVES, true) && (is_string($valor) || is_int($valor)) && (string) $valor !== '') {
                $achados[] = trim((string) $valor);
            }
        });

        return array_values(array_unique($achados));
    }
}
