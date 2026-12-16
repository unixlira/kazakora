<?php

namespace App\Modules\Checkout\Mail;

use App\Modules\Checkout\Models\Order;
use App\Support\MarcaDoEmail;
use Illuminate\Mail\Mailable;

/**
 * Lembrete do checkout pagamento primeiro (V2, 15/12/2026): o pagamento foi
 * aprovado e faltam nome, WhatsApp e endereço. Sai aos 15 min, 2 h e 24 h
 * (checkout:lembrar-dados-entrega), com o link assinado para completar e o
 * botão do suporte humano no WhatsApp.
 */
class CompletarDadosDeEntregaMail extends Mailable
{
    public function __construct(
        public readonly Order $order,
        public readonly string $link,
        public readonly string $suporte,
        public readonly int $lembrete = 1,
    ) {
    }

    public function build(): self
    {
        return $this
            ->subject($this->lembrete === 1
                ? "Pagamento aprovado! Falta o endereço do pedido {$this->order->numero}"
                : "Seu pedido {$this->order->numero} está pago e esperando o endereço")
            ->view('emails.completar-dados-entrega', [
                'marcaEmail' => MarcaDoEmail::doPedido($this->order),
            ]);
    }
}
