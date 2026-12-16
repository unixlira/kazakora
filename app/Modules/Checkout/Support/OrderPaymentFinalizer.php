<?php

namespace App\Modules\Checkout\Support;

use App\Modules\Checkout\Jobs\EnviarPurchaseMetaJob;
use App\Modules\Checkout\Jobs\SendOrderApprovedWhatsAppJob;
use App\Modules\Checkout\Models\CupomUso;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Fiscal\Jobs\GenerateInvoiceJob;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Support\StockManager;
use App\Services\MercadoPago\MercadoPagoPaymentService;
use App\Services\Meta\ConversoesMeta;
use App\Services\Stripe\StripePaymentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Coordena o "tudo ou nada" do split de pagamento: só marca o pedido como
 * pago (e captura os cartões com captura manual) quando TODAS as parcelas
 * do pedido estiverem autorizadas/concluídas. Se uma falhar, cancela as
 * outras que já tiverem autorizado (sem capturar), sem tirar dinheiro de
 * ninguém pela metade.
 *
 * Chamado tanto pelo webhook do Stripe (sem sessão do cliente — não limpa
 * o carrinho) quanto pelo endpoint que o navegador do cliente chama depois
 * de confirmar os Payment Elements (esse sim limpa o carrinho da sessão).
 */
class OrderPaymentFinalizer
{
    public function __construct(
        private readonly StripePaymentService $stripe,
        private readonly MercadoPagoPaymentService $mercadoPago,
        private readonly StockManager $stock,
    ) {
    }

    public function finalize(Order $order): bool
    {
        $order->loadMissing('payments');

        if ($order->status === Order::STATUS_PAID) {
            return true;
        }

        // Pix antigo trocado por um novo (`pedidos:novo-pix`, 2026-10-23):
        // fica no histórico, mas não conta para "todas as parcelas prontas".
        $pagamentos = $order->payments->filter(fn (Payment $payment) => $payment->substituido_em === null);

        if ($pagamentos->isEmpty()) {
            return false;
        }

        // Pago depois de o pedido já ter sido cancelado (varredura dos 30 min,
        // admin): não ressuscita sozinho, porque o estoque já voltou. Pix e
        // boleto já tinham essa trava; cartão (webhook "order") e Stripe não.
        if ($order->status === Order::STATUS_CANCELLED) {
            Log::channel('mercadopago')->critical('checkout.pago_com_pedido_cancelado', ['order_id' => $order->id]);

            return false;
        }

        $allReady = $pagamentos->every(
            fn (Payment $payment) => in_array($payment->status, [Payment::STATUS_AUTHORIZED, Payment::STATUS_CAPTURED], true)
        );

        if (! $allReady) {
            return false;
        }

        foreach ($pagamentos as $payment) {
            if ($payment->status === Payment::STATUS_AUTHORIZED) {
                $payment->provider === Payment::PROVIDER_MERCADOPAGO
                    ? $this->mercadoPago->captureOrder($payment->mercadopago_order_id)
                    : $this->stripe->capture($payment->stripe_payment_intent_id);
                $payment->update(['status' => Payment::STATUS_CAPTURED]);
            }
        }

        $order->update(['status' => Order::STATUS_PAID]);

        // Cupom usado por este CPF/CNPJ (BEMVINDO, 2026-10-25): só agora,
        // com o pagamento confirmado, a pessoa perde o direito de usar de
        // novo. Nunca derruba o webhook.
        if ($order->coupon_code) {
            rescue(fn () => CupomUso::registrar($order));
        }

        // Carrinho abandonado (2026-10-24): pago com lead ainda aberto (outro
        // aparelho, mesmo e-mail/CPF) também conta como convertido. Nunca lança.
        if ($order->origin === Order::ORIGIN_STORE) {
            app(LeadsDoCheckout::class)->converter($order);
        }

        // Newsletter (pedido do Lira 25/11/2026): cliente que compra no site KazaKora passa a receber
        // o Caderno KazaKora por e-mail (Termos e Política de Privacidade); quem saiu não volta. Nunca lança.
        rescue(fn () => app(\App\Modules\Newsletter\Support\InscreverCliente::class)->doPedido($order), null, false);

        // Emissão da nota + envio do e-mail de recibo acontecem de forma
        // assíncrona, numa fila — o webhook do Stripe (chamador mais comum
        // deste método) precisa responder rápido, sem esperar SEFAZ/SMTP.
        // GenerateInvoiceJob dispara o e-mail sozinho ao final (sucesso,
        // rejeição definitiva ou falha esgotada) — ver App\Modules\Fiscal\Jobs.
        //
        // Pedido do site com a confirmação pelo WhatsApp ligada (2026-10-17):
        // a nota espera o "Tudo Certo" ou 30 min sem resposta, e quem dispara
        // é o SendOrderApprovedWhatsAppJob (ver FaturarPedidoSemResposta).
        //
        // Checkout pagamento primeiro (V2, 15/12/2026): pago sem nome, contato
        // e endereço. Nota e WhatsApp de confirmação (que leva o endereço)
        // esperam os dados; CompletarDadosDeEntrega chama liberarExpedicao().
        if (! $order->aguardandoDadosDeEntrega()) {
            $this->liberarExpedicao($order);
        }

        if ($order->origin === Order::ORIGIN_STORE) {
            // Aviso no sino da loja com link para a compra (2026-10-11).
            rescue(fn () => $order->user?->notify(new \App\Notifications\Cliente\PedidoConfirmado($order)));
        }

        // Purchase na API de Conversões da Meta (2026-10-18): kazakora.com e,
        // desde 2026-10-28, FerraKora no pixel dela; uma vez por pedido (o job
        // trava). Cobre Pix e boleto pagos depois.
        if (ConversoesMeta::siteDoPedido($order) !== false) {
            EnviarPurchaseMetaJob::dispatch($order->id)->afterCommit();
        }

        // Aviso no app de vendas KazaKora/FerraKora (2026-11-19): só pedido
        // de kazakora.com e ferrakora.com; o job trava em um aviso por pedido
        // e nunca lança. Falha de fila também não segura o pagamento.
        if (\App\Modules\Notifications\Push\AppsDeVendas::doPedido($order) !== null) {
            rescue(function () use ($order) {
                \App\Modules\Notifications\Push\Jobs\AvisarVendaPorPushJob::dispatch($order->id)->afterCommit();
            }, report: false);
        }

        return true;
    }

    /**
     * NF-e (que puxa a etiqueta e a fila do KoraSync) e o WhatsApp de pedido
     * aprovado. Na hora do pagamento para todo pedido; no checkout pagamento
     * primeiro, só quando os dados de entrega ficam completos.
     */
    public function liberarExpedicao(Order $order): void
    {
        if (! SendOrderApprovedWhatsAppJob::seguraNota($order)) {
            GenerateInvoiceJob::dispatch($order->id);
        }

        // WhatsApp de pedido aprovado com o link de rastreio (pedido
        // 2026-10-10) — o job ignora pedido de marketplace e template vazio.
        if ($order->origin === Order::ORIGIN_STORE) {
            SendOrderApprovedWhatsAppJob::dispatch($order->id);
        }
    }

    public function cancelSiblingsAfterFailure(Order $order, Payment $failedPayment): void
    {
        $order->loadMissing('payments');

        foreach ($order->payments as $payment) {
            if ($payment->id === $failedPayment->id) {
                continue;
            }

            if ($payment->status === Payment::STATUS_AUTHORIZED) {
                $payment->provider === Payment::PROVIDER_MERCADOPAGO
                    ? $this->mercadoPago->cancelOrder($payment->mercadopago_order_id)
                    : $this->stripe->cancel($payment->stripe_payment_intent_id);
                $payment->update(['status' => Payment::STATUS_CANCELED]);
            }
        }

        if ($order->status !== Order::STATUS_PAID) {
            $order->update(['status' => Order::STATUS_PENDING]);
            $this->restoreStockIfNeeded($order, 'Pagamento não concluído');
        }
    }

    /**
     * O estoque é debitado na hora que o pedido é criado (antes do
     * pagamento confirmar — reserva otimista, evita vender a mesma unidade
     * duas vezes enquanto um pagamento está em andamento), mas nada
     * devolvia esse estoque se o pagamento falhasse/expirasse/fosse
     * cancelado — bug real, encontrado ao construir a sincronização
     * multi-canal (um carrinho abandonado no site "sumia" estoque que
     * continuava disponível nos outros canais). `stock_restored_at` evita
     * devolver duas vezes o mesmo pedido.
     */
    public function restoreStockIfNeeded(Order $order, string $reason): void
    {
        if ($order->stock_restored_at) {
            return;
        }

        DB::transaction(function () use ($order, $reason) {
            // BUG REAL 2026-09-29: o check acima olha só o modelo EM
            // MEMÓRIA — webhook de cancelamento + varredura horária (ou o
            // admin cancelando ao mesmo tempo) carregavam o mesmo pedido
            // com stock_restored_at nulo e os dois devolviam o estoque. O
            // UPDATE condicional é a trava de verdade: só quem vira a marca
            // de nulo pra preenchida (affected = 1) devolve. Na mesma
            // transação da devolução — se ela falhar no meio, a marca volta
            // a ser nula e a próxima tentativa refaz tudo.
            $now = now();
            $claimed = Order::query()
                ->whereKey($order->id)
                ->whereNull('stock_restored_at')
                ->update(['stock_restored_at' => $now]);

            $order->forceFill(['stock_restored_at' => $now])->syncOriginalAttribute('stock_restored_at');

            if ($claimed !== 1) {
                return;
            }

            $order->loadMissing('items.product');

            // BUG REAL 2026-09-29: devolvia a quantidade CHEIA do item, mas
            // StockManager::adjust() clampa em 0 — venda de 3 com estoque 1
            // só debitou 1, e o cancelamento devolvia 3 (estoque fantasma
            // de 2 unidades que não existem). Agora devolve só o que este
            // pedido de fato ainda segura daquele produto: a soma (negativa)
            // dos movimentos com reference = este pedido — débito da venda,
            // correções do admin (updateItems), re-débito de cancelamento
            // revertido, tudo já referencia o pedido. Limitado à quantidade
            // dos itens por segurança (movimentos antigos, de antes desta
            // correção, gravavam o delta cheio).
            $byProduct = $order->items
                ->filter(fn ($item) => $item->product)
                ->groupBy('product_id');

            foreach ($byProduct as $productId => $items) {
                $netMovements = (int) StockMovement::query()
                    ->where('product_id', $productId)
                    ->where('reference_type', $order->getMorphClass())
                    ->where('reference_id', $order->id)
                    ->sum('quantity');

                $toRestore = min(max(0, -$netMovements), (int) $items->sum('quantity'));

                if ($toRestore > 0) {
                    $this->stock->adjust($items->first()->product, $toRestore, StockMovement::TYPE_RETURN, reason: $reason, reference: $order);
                }
            }
        });
    }

    /**
     * Disparado quando o admin cancela um pedido (OrderController::update).
     * Pagamento capturado (dinheiro já saiu de verdade) → reembolso real via
     * API; pagamento só autorizado (nunca capturado) → apenas cancela, sem
     * reembolso, porque o dinheiro nunca chegou a sair. Nunca lança — cada
     * falha vira uma mensagem na lista de retorno, pra não travar o
     * cancelamento do pedido em si por causa de um problema no Stripe.
     *
     * @return array<int, string>
     */
    public function refundOrder(Order $order): array
    {
        $order->loadMissing('payments');
        $errors = [];

        foreach ($order->payments as $payment) {
            $isMercadoPago = $payment->provider === Payment::PROVIDER_MERCADOPAGO;
            // Pix (Mercado Pago) é sempre a API de Payments clássica, sem
            // mercadopago_order_id — cartão (Mercado Pago) é sempre a API
            // de Orders. Ver MercadoPagoPaymentService.
            $isMercadoPagoOrder = $isMercadoPago && $payment->mercadopago_order_id;
            $reference = match (true) {
                $isMercadoPagoOrder => $payment->mercadopago_order_id,
                $isMercadoPago => $payment->mercadopago_payment_id,
                default => $payment->stripe_payment_intent_id,
            };

            try {
                if ($payment->boletoPendente()) {
                    // Boleto ainda não pago: cancela no Mercado Pago para o
                    // cliente não pagar um pedido cancelado (2026-10-14).
                    $this->mercadoPago->cancelPayment($reference);
                    $payment->update(['status' => Payment::STATUS_CANCELED]);
                } elseif ($payment->status === Payment::STATUS_CAPTURED) {
                    // Chave fixa por pagamento (2026-10-18): o estorno do
                    // cancelamento pelo cliente tenta de novo na fila, e
                    // uma resposta perdida no caminho não pode virar um
                    // segundo estorno do mesmo pagamento.
                    $chave = "estorno-pagamento-{$payment->id}";
                    match (true) {
                        $isMercadoPagoOrder => $this->mercadoPago->refundOrder($reference, idempotencyKey: $chave),
                        $isMercadoPago => $this->mercadoPago->refundPayment($reference, $chave),
                        default => $this->stripe->refund($reference, $chave),
                    };
                    $payment->update(['status' => Payment::STATUS_REFUNDED]);
                } elseif ($payment->status === Payment::STATUS_AUTHORIZED) {
                    match (true) {
                        $isMercadoPagoOrder => $this->mercadoPago->cancelOrder($reference),
                        $isMercadoPago => $this->mercadoPago->cancelPayment($reference),
                        default => $this->stripe->cancel($reference),
                    };
                    $payment->update(['status' => Payment::STATUS_CANCELED]);
                }
            } catch (\Throwable $exception) {
                $errors[] = "Pagamento {$reference}: {$exception->getMessage()}";
            }
        }

        return $errors;
    }
}
