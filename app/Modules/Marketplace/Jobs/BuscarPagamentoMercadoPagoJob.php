<?php

namespace App\Modules\Marketplace\Jobs;

use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Support\ConciliacaoMercadoPago;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

/**
 * Taxa real do pedido do Mercado Livre logo que ele entra (03/12/2026): o
 * pagamento do Mercado Pago (GET /v1/payments/{id}) é a fonte da verdade do
 * "Pago pela plataforma" e de cada cobrança. Antes o painel ficava com a
 * estimativa da API do ML até a conciliação da madrugada (#5031: 51,12
 * estimado, o MP paga 37,94 por causa do cupom de 13,18).
 *
 * Roda de novo a cada webhook do pedido (pago, enviado, entregue), o que
 * pega a mudança de money_release_status.
 */
class BuscarPagamentoMercadoPagoJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    /** O pagamento sai segundos depois do pedido; o ML às vezes demora mais. */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 3600 * 6];
    }

    public function __construct(public readonly int $orderId) {}

    public static function paraOPedido(Order $order): void
    {
        if ($order->origin === Order::ORIGIN_MERCADO_LIVRE && config('services.mercadopago.access_token')) {
            self::dispatch($order->id)->delay(now()->addSeconds(20));
        }
    }

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    public function uniqueFor(): int
    {
        return 60;
    }

    public function handle(ConciliacaoMercadoPago $conciliacao): void
    {
        $pedido = Order::query()->find($this->orderId);
        if (! $pedido) {
            return;
        }

        if ($conciliacao->atualizarPedidoMl($pedido) === 0) {
            // O ML ainda não listou o pagamento: tenta de novo (backoff).
            throw new RuntimeException("Pedido #{$pedido->id}: o Mercado Livre ainda não informou o pagamento.");
        }
    }
}
