<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Checkout\Jobs\EnviarEmailPedidoEnviadoJob;
use App\Modules\Checkout\Jobs\SendOrderDeliveredWhatsAppJob;
use App\Modules\Checkout\Jobs\SendOrderShippedWhatsAppJob;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Services\J3\J3Client;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Status da J3 refletido no pedido do site (pedido do Lira em 11/12/2026: o
 * #5556 foi entregue pela J3 e continuou "pago" no app, sem WhatsApp). Mesmo
 * fluxo do Melhor Envio (AcompanhamentoMelhorEnvio):
 *
 *   - coletado, em rota ou saiu para entrega: pedido "enviado", e-mail
 *     "Seu pedido foi enviado" e WhatsApp "saiu para entrega";
 *   - entregue: pedido "concluído", hora da entrega da J3 e WhatsApp
 *     "foi entregue";
 *   - falha na entrega, devolução, extravio, avaria ou cancelamento: alerta
 *     no admin (Sistema › Alertas).
 *
 * Chamado pelo webhook da J3 (J3WebhookController) e, de reserva, pelo
 * j3:acompanhar a cada 30 minutos. O status vem sempre da API da J3, nunca
 * do corpo do webhook. Os jobs de WhatsApp têm trava própria
 * (whatsapp_enviado_em / whatsapp_entregue_em): repetir não duplica.
 */
class AcompanhamentoJ3
{
    /** Coleta ou entrega mais antiga que isso não gera aviso ao cliente (rodada atrasada). */
    private const AVISO_ATE_HORAS = 72;

    /** Pacote já está com a J3 (coletado em diante). */
    public const NA_J3 = ['Collected', 'Manifest', 'Delivering', 'Delivered', 'FailedDelivery', 'RetryDelivery', 'Confrontation', 'InternalReview'];

    /** Precisa do Lira: vira alerta no admin. */
    public const PROBLEMAS = [
        'FailedDelivery' => 'a J3 não conseguiu entregar',
        'ToReturn' => 'a J3 vai devolver o pacote',
        'Returning' => 'o pacote está voltando para a loja',
        'Returned' => 'o pacote voltou para a loja',
        'ReturnBlocked' => 'a devolução foi bloqueada na J3',
        'Canceled' => 'o pedido foi cancelado na J3',
        'Rejected' => 'a J3 recusou o pacote',
        'MisplacedPackage' => 'a J3 extraviou o pacote',
        'ProductDamaged' => 'a J3 registrou avaria no produto',
        'ZipCodeNotServed' => 'a J3 não atende o CEP',
        'PendingOutOfCoverage' => 'o CEP está fora da cobertura da J3',
    ];

    public function __construct(
        private readonly J3Client $j3,
        private readonly OrderImportService $pedidos,
    ) {}

    /** Lê o status na API da J3 e reflete. Devolve o que aconteceu. */
    public function atualizar(ChannelShipment $envio): string
    {
        $info = $this->j3->statusPorRastreio((string) $envio->j3_tracking_number);

        if ($info === null) {
            return 'sem_mudanca';
        }

        return $this->refletir($envio, $info);
    }

    /**
     * Aplica o status (resposta do GET /api/orders/status/{tracking}) no envio
     * e no pedido: enviados, entregues, problemas ou sem_mudanca.
     */
    public function refletir(ChannelShipment $envio, array $info): string
    {
        $status = (string) ($info['status'] ?? '');
        $coletadoEm = $this->quando($info, self::NA_J3);
        $entregueEm = $status === 'Delivered' ? ($this->quando($info, ['Delivered']) ?? CarbonImmutable::now()) : null;

        $envio->forceFill(array_filter([
            'channel_status' => $status ?: null,
            'channel_substatus' => $info['subStatus'] ?? null,
            'channel_status_checked_at' => now(),
            'channel_shipped_at' => $envio->channel_shipped_at ? null : $coletadoEm,
            'channel_delivered_at' => $entregueEm,
            'channel_not_delivered_at' => $status === 'FailedDelivery' ? ($this->quando($info, ['FailedDelivery']) ?? now()) : null,
            'channel_returned_at' => $status === 'Returned' ? ($this->quando($info, ['Returned']) ?? now()) : null,
            'channel_cancelled_at' => $status === 'Canceled' ? ($this->quando($info, ['Canceled']) ?? now()) : null,
        ], fn ($v) => $v !== null))->save();

        $order = $envio->order()->first();

        if (! $order || $order->origin !== Order::ORIGIN_STORE
            || ! in_array($order->status, [Order::STATUS_PAID, Order::STATUS_SHIPPED], true)) {
            return 'sem_mudanca';
        }

        if (isset(self::PROBLEMAS[$status])) {
            $this->alertar($order, $envio, $status);
        }

        if ($entregueEm) {
            $this->pedidos->syncStatus($order, Order::STATUS_COMPLETED, 'j3:entregue');
            Order::query()->whereKey($order->id)->update(['entregue_em' => $entregueEm->toDateTimeString()]);
            if ($order->whatsapp_entregue_em === null && $entregueEm->gt(now()->subHours(self::AVISO_ATE_HORAS))) {
                SendOrderDeliveredWhatsAppJob::dispatch($order->id, $entregueEm->toIso8601String(), null);
            }

            return 'entregues';
        }

        if (! $coletadoEm || in_array($status, ['Canceled', 'Rejected', 'Returned'], true)) {
            return isset(self::PROBLEMAS[$status]) ? 'problemas' : 'sem_mudanca';
        }

        $recente = $coletadoEm->gt(now()->subHours(self::AVISO_ATE_HORAS));
        // A J3 entrega no mesmo dia ou no seguinte, dentro de São Paulo.
        $previsao = $coletadoEm->addWeekday()->toDateString();
        $resultado = isset(self::PROBLEMAS[$status]) ? 'problemas' : 'sem_mudanca';

        if ($order->status === Order::STATUS_PAID) {
            $this->pedidos->syncStatus($order, Order::STATUS_SHIPPED, 'j3:coletado');
            $resultado = $resultado === 'problemas' ? $resultado : 'enviados';
            if ($recente) {
                EnviarEmailPedidoEnviadoJob::dispatch($order->id, $previsao);
            }
        }

        if ($order->whatsapp_enviado_em === null && $recente) {
            SendOrderShippedWhatsAppJob::dispatch($order->id, $previsao);
        }

        return $resultado;
    }

    /** Primeira vez que o pedido entrou num desses status, pelo histórico da J3. */
    private function quando(array $info, array $statuses): ?CarbonImmutable
    {
        foreach ((array) ($info['history'] ?? []) as $passo) {
            if (in_array($passo['newStatus'] ?? null, $statuses, true) && filled($passo['timestamp'] ?? null)) {
                return CarbonImmutable::parse($passo['timestamp'], 'UTC')->setTimezone(config('app.timezone'));
            }
        }

        return in_array($info['status'] ?? null, $statuses, true) ? CarbonImmutable::now() : null;
    }

    private function alertar(Order $order, ChannelShipment $envio, string $status): void
    {
        Log::warning('j3.problema_na_entrega', ['order_id' => $order->id, 'status' => $status, 'tracking' => $envio->j3_tracking_number]);

        rescue(fn () => app(AlertasAdmin::class)->disparar(
            AlertasAdmin::J3_ENTREGA,
            "j3:{$order->id}:{$status}",
            "J3: pedido #{$order->id}: ".self::PROBLEMAS[$status],
            "Rastreio J3 {$envio->j3_tracking_number}, status {$status}".(filled($envio->channel_substatus) ? " ({$envio->channel_substatus})" : '').". Veja no painel da J3 e fale com o cliente se precisar.",
            rescue(fn () => route('admin.pedidos.exibir', $order), null, false),
        ), report: false);
    }
}
