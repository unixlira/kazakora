<?php

namespace App\Modules\Marketplace\Jobs;

use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Support\MelhorEnvioCancelamento;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Cancela no Melhor Envio a etiqueta paga de um pedido que acabou de ser
 * cancelado (29/11, #4466: pedido de teste cancelado 3 min depois de a
 * etiqueta da Jadlog ser comprada; a etiqueta ficou paga). Disparado pelo
 * Order quando o status vira "cancelado" (admin, cliente, estorno, canal),
 * sempre depois do commit.
 *
 * Nunca lança: o cancelamento do pedido e o estorno não podem falhar por
 * causa da etiqueta. API fora do ar volta para a fila (release); recusa
 * do Melhor Envio vira evento de falha na linha do tempo do pedido.
 */
class CancelarEtiquetaMelhorEnvioJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 60;

    /** API fora do ar costuma voltar em minutos: 1, 5, 15 e 30 min. */
    private const ESPERAS = [60, 300, 900, 1800];

    public function __construct(public readonly int $orderId)
    {
        $this->afterCommit();
    }

    /** Põe na fila só se o pedido tem etiqueta paga/gerada ainda não postada nem cancelada. */
    public static function paraOPedido(Order $order): void
    {
        if (MelhorEnvioCancelamento::cancelavel($order) !== null) {
            self::dispatch($order->id);
        }
    }

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    public function uniqueFor(): int
    {
        return 7200;
    }

    public function handle(MelhorEnvioCancelamento $cancelamento): void
    {
        $order = Order::find($this->orderId);
        if (! $order || $order->status !== Order::STATUS_CANCELLED) {
            return;
        }

        $ultima = $this->attempts() >= $this->tries;
        try {
            $resultado = $cancelamento->cancelar($order, registrarFalhaTemporaria: $ultima);
        } catch (Throwable $e) {
            report($e);

            return;
        }

        if ($resultado === MelhorEnvioCancelamento::TENTAR_DE_NOVO && ! $ultima) {
            $this->release(self::ESPERAS[min($this->attempts(), count(self::ESPERAS)) - 1] ?? 60);
        }
    }
}
