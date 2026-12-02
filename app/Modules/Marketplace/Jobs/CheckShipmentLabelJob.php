<?php

namespace App\Modules\Marketplace\Jobs;

use App\Models\User;
use App\Modules\Checkout\Models\OrderFulfillmentEvent;
use App\Modules\Checkout\Support\OrderFulfillmentTimeline;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Support\LabelFetchService;
use App\Notifications\LabelUnavailableNotification;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Substitui o polling por tempo (marketplace:poll-labels a cada 5 min,
 * ainda existe como fallback manual mas não roda mais agendado — ver
 * routes/console.php) por um retry orientado a evento: disparado assim que
 * o frete é confirmado (ChannelShippingService::confirm()) e de novo a
 * cada webhook do Mercado Livre que chega enquanto o envio ainda não tem
 * etiqueta (MercadoLivreController::webhook() → PokeMercadoLivreLabelChecksJob).
 * Pedido explícito do usuário 2026-08-05 ("cron nem precisa ter").
 *
 * ShouldBeUnique por shipment_id garante que múltiplos gatilhos (vários
 * webhooks chegando em sequência) não empilhem cadeias de retry duplicadas
 * pro mesmo envio — o lock fica ativo enquanto o job está "em andamento"
 * (inclusive esperando o backoff entre tentativas) e só solta quando
 * termina de vez (sucesso ou falha definitiva via failed()), que é
 * exatamente o comportamento padrão do Laravel pra ShouldBeUnique.
 *
 * Cada shipment é seu próprio job independente — um pedido travado nas
 * tentativas não atrasa nem bloqueia nenhum outro.
 */
class CheckShipmentLabelJob implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    private const RETRY_WINDOW_HOURS = 4;

    private const RETRY_INTERVAL_SECONDS = 5;

    // Teto de segurança — quem realmente decide quando parar é retryUntil().
    public int $tries = 5000;

    public CarbonImmutable $deadline;

    /**
     * Intervalo entre tentativas. TikTok passa pelo Bling, que tem limite
     * de 3 req/s pra conta inteira — lá a consulta é de minuto em minuto
     * (ver ChannelShippingService::confirm()), não de 5 em 5 segundos.
     */
    public function __construct(
        public readonly int $shipmentId,
        ?CarbonImmutable $deadline = null,
        public readonly int $retryIntervalSeconds = self::RETRY_INTERVAL_SECONDS,
    ) {
        $this->deadline = $deadline ?? CarbonImmutable::now()->addHours(self::RETRY_WINDOW_HOURS);
    }

    public function uniqueId(): string
    {
        return (string) $this->shipmentId;
    }

    /**
     * BUG REAL 2026-08-14: antes disso usava um valor FIXO (RETRY_WINDOW_
     * HOURS * 3600), mas $deadline pode vir bem mais longe que 4h agora
     * (venda agendada — ver ChannelShippingService::confirm(), que passa
     * um deadline de até 24h depois da data agendada pelo canal, e ainda
     * atrasa o dispatch em si com ->delay()). Uma trava de unicidade mais
     * curta que o deadline real expirava antes do job terminar de
     * verdade, e um novo gatilho (webhook, poke job) conseguia empilhar
     * outra instância concorrente do mesmo shipment. Calcula a partir do
     * deadline de verdade desta instância, nunca da constante.
     */
    public function uniqueFor(): int
    {
        $secondsUntilDeadline = $this->deadline->getTimestamp() - CarbonImmutable::now()->getTimestamp();

        return max(300, $secondsUntilDeadline) + 300;
    }

    public function retryUntil(): CarbonImmutable
    {
        return $this->deadline;
    }

    public function backoff(): int
    {
        return $this->retryIntervalSeconds;
    }

    public function handle(LabelFetchService $service): void
    {
        $shipment = ChannelShipment::find($this->shipmentId);

        if (! $shipment || $this->alreadyHasLabel($shipment)) {
            return;
        }

        if (! $service->attempt($shipment)) {
            // Performance/ruído 2026-09-03: até aqui isso era um `throw` —
            // o retry funcionava, mas cada tentativa virava uma exception
            // registrada pelo handler do Laravel. Com backoff de 5s dentro
            // de uma janela de 4h (mais ainda em venda agendada) e vários
            // envios em paralelo, o laravel.log passou de 350 MB num único
            // dia registrando uma condição totalmente esperada ("o canal
            // ainda não gerou a etiqueta").
            //
            // release() reagenda exatamente igual — mesmo backoff, mesmo
            // retryUntil(), e a trava do ShouldBeUnique CONTINUA segura
            // durante a espera (CallQueuedHandler só solta o lock quando o
            // job não foi released). A diferença é que não passa pelo
            // handler de exceptions. Quando retryUntil() vence, o worker
            // falha o job por conta própria e failed() roda igual antes,
            // com MaxAttemptsExceededException no lugar da nossa.
            $this->release($this->retryIntervalSeconds);
        }
    }

    /**
     * Chamado pelo Laravel quando retryUntil() vence sem sucesso — falha
     * de vez, registra na linha do tempo do pedido e avisa os admins.
     */
    public function failed(?Throwable $exception): void
    {
        $shipment = ChannelShipment::find($this->shipmentId);

        if (! $shipment || $this->alreadyHasLabel($shipment)) {
            return; // ficou pronta em algum retry concorrente antes do failed() rodar
        }

        // BUG REAL 2026-08-14: mensagem fixa em "4h" (RETRY_WINDOW_HOURS)
        // ficou errada assim que $deadline passou a poder ser bem maior
        // (venda agendada, ver ChannelShippingService::confirm() — até 24h
        // DEPOIS da data que o canal prometeu). Calcula a partir do
        // deadline de verdade desta instância.
        $message = $shipment->scheduled_for
            ? "Venda agendada pro canal liberar em {$shipment->scheduled_for->format('d/m/Y')}, mas passaram-se 24h depois disso sem a etiqueta aparecer — vale checar direto no canal."
            : ($shipment->channel === 'amazon'
                ? 'Etiqueta do DBA não veio da Amazon (nem pelo feed de documentos do Easy Ship) no prazo das tentativas. Imprima no Seller Central (pedido '.($shipment->order?->external_order_id ?? '?').').'
                : 'Etiqueta não ficou disponível no '.match ($shipment->channel) {
                    'shopee' => 'Shopee',
                    'tiktok_shop' => 'TikTok Shop',
                    default => 'Mercado Livre',
                }.' após '.self::RETRY_WINDOW_HOURS.'h de tentativas.');

        $shipment->update(['status' => ChannelShipment::STATUS_ERROR, 'error_message' => $message]);

        if (! $shipment->order) {
            return;
        }

        app(OrderFulfillmentTimeline::class)->record($shipment->order, OrderFulfillmentEvent::STEP_LABEL_GENERATED, OrderFulfillmentEvent::STATUS_FAILED, $message);

        $admins = User::query()->where('role', User::ROLE_ADMIN)->get();

        if ($admins->isNotEmpty()) {
            Notification::send($admins, new LabelUnavailableNotification($shipment->order, $message));
        }
    }

    private function alreadyHasLabel(ChannelShipment $shipment): bool
    {
        return in_array($shipment->status, [ChannelShipment::STATUS_LABEL_READY, ChannelShipment::STATUS_LABEL_DOWNLOADED], true);
    }
}
