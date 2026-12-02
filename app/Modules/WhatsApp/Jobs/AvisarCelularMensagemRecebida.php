<?php

namespace App\Modules\WhatsApp\Jobs;

use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Support\AvisoNoCelular;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Aviso no celular de mensagem nova do cliente (app de conversas, 29/11/2026).
 * Sai da fila depois que o webhook gravou a mensagem: o webhook nunca espera
 * pelo serviço de push nem quebra se ele falhar.
 */
class AvisarCelularMensagemRecebida implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 30;

    public function __construct(public int $messageId)
    {
        $this->afterCommit();
    }

    public function backoff(): array
    {
        return [10];
    }

    public function handle(AvisoNoCelular $aviso): void
    {
        $message = WhatsAppMessage::query()->with('conversation')->find($this->messageId);

        // Aviso velho não serve: se a fila atrasou mais de 15 min, não toca.
        if (! $message || ($message->received_at ?? $message->created_at)?->lt(now()->subMinutes(15))) {
            return;
        }

        $aviso->enviar($message);
    }
}
