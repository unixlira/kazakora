<?php

namespace App\Modules\Checkout\Jobs;

use App\Modules\Checkout\Models\Order;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Upsell do PlayKora (Lira, 29/12/2026): depois de assinar o PlayKora, a
 * pessoa vê a oferta do carregador (produto 220) e compra aqui, com a origem
 * da URL gravada no pedido (utm_source=playkora, utm_content upsell/downsell,
 * UtmDoVisitante) ou o cupom PLAYKORA10. Quando o pagamento aprova
 * (OrderPaymentFinalizer), este job avisa o PlayKora por webhook, que troca o
 * aviso de venda do Lira por "assinatura + carregador portátil".
 *
 * - Sempre em fila e depois do commit: falha do PlayKora nunca mexe no pedido.
 * - POST JSON {evento, pedido, email, valor_centavos, pago_em, origem} com
 *   X-Kora-Timestamp e X-Kora-Assinatura = HMAC-SHA256("timestamp.corpo",
 *   PLAYKORA_UPSELL_TOKEN). O PlayKora confere a assinatura e a janela de 5 min.
 * - 5 tentativas com espera crescente; o PlayKora ignora pedido repetido.
 */
class AvisarPlayKoraUpsellJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public const CUPOM = 'PLAYKORA10';

    public int $tries = 5;

    public int $timeout = 20;

    /** Um aviso na fila por pedido. */
    public int $uniqueFor = 3600;

    public function __construct(public readonly int $orderId)
    {
    }

    public function uniqueId(): string
    {
        return (string) $this->orderId;
    }

    public function backoff(): array
    {
        return [30, 120, 600, 1800];
    }

    /** Pedido de kazakora.com com o carregador e origem PlayKora (URL ou cupom). */
    public static function ehDoPlayKora(Order $order): bool
    {
        if ($order->origin !== Order::ORIGIN_STORE || $order->site_origem !== null) {
            return false;
        }
        $daOferta = $order->utm_source === 'playkora' || mb_strtoupper((string) $order->coupon_code) === self::CUPOM;
        if (! $daOferta) {
            return false;
        }
        $order->loadMissing('items');

        return $order->items->contains('product_id', self::produtoId());
    }

    public static function produtoId(): int
    {
        return (int) config('services.playkora.upsell_produto_id', 220);
    }

    /** Corpo do webhook (público para o teste conferir). */
    public static function corpo(Order $order): array
    {
        $order->loadMissing(['items', 'user']);
        $doUpsell = $order->items->where('product_id', self::produtoId());
        // Só o carregador no pedido: vale o que a pessoa pagou (cupom e Pix
        // já descontados). Com outros produtos junto, só os itens do 220.
        $valor = $doUpsell->count() === $order->items->count() ? (float) $order->total : (float) $doUpsell->sum('subtotal');
        $cupom = mb_strtoupper((string) $order->coupon_code) === self::CUPOM;

        return [
            'evento' => 'upsell.pago',
            'pedido' => $order->id,
            'email' => mb_strtolower(trim((string) ($order->shipping_email ?: $order->user?->email))),
            'valor_centavos' => (int) round($valor * 100),
            'pago_em' => Carbon::parse($order->pago_em ?? $order->created_at)->toIso8601String(),
            'origem' => $cupom || $order->utm_content === 'downsell' ? 'downsell' : 'upsell',
        ];
    }

    public static function assinatura(string $timestamp, string $corpo, string $segredo): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$corpo, $segredo);
    }

    public function handle(): void
    {
        $order = Order::query()->with(['items', 'user'])->find($this->orderId);
        if (! $order || ! in_array($order->status, Order::STATUS_DE_VENDA, true) || ! self::ehDoPlayKora($order)) {
            return;
        }

        $segredo = (string) config('services.playkora.upsell_token');
        $url = (string) config('services.playkora.upsell_webhook_url');
        if ($segredo === '' || $url === '') {
            Log::warning('playkora.upsell.sem_config', ['order_id' => $order->id]);

            return;
        }

        $dados = self::corpo($order);
        if ($dados['email'] === '') {
            return;
        }
        $corpo = json_encode($dados, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $ts = (string) time();

        $resposta = Http::withHeaders([
            'X-Kora-Timestamp' => $ts,
            'X-Kora-Assinatura' => self::assinatura($ts, $corpo, $segredo),
            'Accept' => 'application/json',
        ])->withBody($corpo, 'application/json')->timeout(10)->post($url);

        $resposta->throw();

        Log::info('playkora.upsell.avisado', ['order_id' => $order->id, 'status' => $resposta->status(), 'resposta' => mb_substr($resposta->body(), 0, 200)]);
    }

    public function failed(Throwable $e): void
    {
        Log::error('playkora.upsell.desistiu', ['order_id' => $this->orderId, 'erro' => mb_substr($e->getMessage(), 0, 300)]);
    }
}
