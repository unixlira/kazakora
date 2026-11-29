<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderFulfillmentEvent;
use App\Modules\Checkout\Support\OrderFulfillmentTimeline;
use App\Modules\Marketplace\Models\MelhorEnvioEnvio;
use App\Services\MelhorEnvio\Exceptions\MelhorEnvioException;
use App\Services\MelhorEnvio\MelhorEnvioClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Cancela no Melhor Envio a etiqueta de um pedido cancelado (29/11, #4466)
 * e marca aqui como cancelada: deixa de ser a etiqueta do pedido e de
 * contar como frete pago. Só etiqueta paga ou gerada, ainda não postada.
 *
 *   me/shipment/cancellable (pode cancelar?) → me/shipment/cancel
 *   {"order": {"id", "reason_id": "2", "description"}}
 *
 * O resultado (cancelada ou o motivo da recusa) vai para a linha do tempo
 * do pedido. Precisa do escopo shipping-cancel no token (reconectar o
 * Melhor Envio em Logística depois de 29/11).
 */
class MelhorEnvioCancelamento
{
    public const CANCELADA = 'cancelada';

    public const NADA = 'nada';

    public const FALHOU = 'falhou';

    /** API fora do ar ou sem resposta: vale tentar de novo. */
    public const TENTAR_DE_NOVO = 'tentar_de_novo';

    /** Motivo de cancelamento para integrações (doc do Melhor Envio: "sempre 2"). */
    private const MOTIVO = '2';

    public function __construct(
        private readonly MelhorEnvioClient $client,
        private readonly OrderFulfillmentTimeline $timeline,
    ) {}

    /** A etiqueta que precisa ser cancelada (null = nada a fazer). */
    public static function cancelavel(Order $order): ?MelhorEnvioEnvio
    {
        return MelhorEnvioEnvio::query()
            ->where('order_id', $order->id)
            ->whereIn('status', [MelhorEnvioEnvio::STATUS_PAGA, MelhorEnvioEnvio::STATUS_GERADA])
            ->whereNotNull('me_order_id')
            ->whereNull('postada_em')
            ->whereNull('cancelada_em')
            ->first();
    }

    public function cancelar(Order $order, bool $registrarFalhaTemporaria = true): string
    {
        $envio = self::cancelavel($order);
        if (! $envio) {
            return self::NADA;
        }
        $id = (string) $envio->me_order_id;

        try {
            if ($this->podeCancelar($id) === false) {
                return $this->falhou($order, $envio, 'o Melhor Envio diz que esta etiqueta não pode mais ser cancelada (transportadora já avisada ou pacote postado).');
            }

            $resposta = $this->client->post('me/shipment/cancel', ['order' => [
                'id' => $id,
                'reason_id' => self::MOTIVO,
                'description' => "Pedido #{$order->id} cancelado",
            ]]);
        } catch (MelhorEnvioException $e) {
            $temporaria = $e->statusCode() === 0 || $e->statusCode() >= 500;
            if ($temporaria && ! $registrarFalhaTemporaria) {
                Log::channel(config('melhorenvio.log_channel'))->warning('melhorenvio.cancelamento_tentar_de_novo', ['order_id' => $order->id, 'message' => $e->getMessage()]);

                return self::TENTAR_DE_NOVO;
            }
            $semPermissao = in_array($e->statusCode(), [401, 403], true) || str_contains(mb_strtolower($e->getMessage()), 'unauthorized');
            $this->falhou($order, $envio, $e->getMessage().($semPermissao ? ' Reconecte o Melhor Envio em Logística (falta a permissão de cancelar etiqueta) e cancele a etiqueta no painel do Melhor Envio.' : ''));

            return $temporaria ? self::TENTAR_DE_NOVO : self::FALHOU;
        } catch (Throwable $e) {
            return $this->falhou($order, $envio, $e->getMessage());
        }

        $item = $resposta[$id] ?? null;
        if (is_array($item) && array_key_exists('canceled', $item) && ! $item['canceled']) {
            return $this->falhou($order, $envio, 'o Melhor Envio não cancelou a etiqueta'.(isset($item['message']) ? ": {$item['message']}" : '.'));
        }

        $envio->forceFill([
            'status' => MelhorEnvioEnvio::STATUS_CANCELADA,
            'cancelada_em' => now(),
            'erro' => null,
        ])->save();

        $this->timeline->record($order, OrderFulfillmentEvent::STEP_LABEL_CANCELLED, OrderFulfillmentEvent::STATUS_SUCCESS,
            'Etiqueta do Melhor Envio cancelada'.($envio->servico ? " ({$envio->servico})" : '').': o valor volta para a carteira do Melhor Envio.',
            ['me_order_id' => $id, 'protocolo' => $envio->protocolo]);

        return self::CANCELADA;
    }

    /** false = o Melhor Envio disse que não dá; null = não deu para saber (segue para o cancel). */
    private function podeCancelar(string $id): ?bool
    {
        try {
            $resposta = $this->client->post('me/shipment/cancellable', ['orders' => [$id]]);
        } catch (Throwable $e) {
            Log::channel(config('melhorenvio.log_channel'))->info('melhorenvio.cancelavel_indisponivel', ['me_order_id' => $id, 'message' => $e->getMessage()]);

            return null;
        }

        $item = $resposta[$id] ?? null;

        return is_array($item) && array_key_exists('cancellable', $item) ? (bool) $item['cancellable'] : null;
    }

    private function falhou(Order $order, MelhorEnvioEnvio $envio, string $motivo): string
    {
        $mensagem = Str::limit('Etiqueta do Melhor Envio NÃO foi cancelada: '.$motivo, 480, '');
        $envio->forceFill(['erro' => $mensagem])->save();
        Log::channel(config('melhorenvio.log_channel'))->warning('melhorenvio.cancelamento_falhou', ['order_id' => $order->id, 'message' => $motivo]);
        $this->timeline->record($order, OrderFulfillmentEvent::STEP_LABEL_CANCELLED, OrderFulfillmentEvent::STATUS_FAILED, $mensagem, ['me_order_id' => $envio->me_order_id]);

        return self::FALHOU;
    }
}
