<?php

namespace App\Console\Commands;

use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Services\WhatsAppOutbox;
use App\Modules\WhatsApp\Support\ClienteDaConversa;
use App\Modules\WhatsApp\Support\SuporteSemPedido;
use App\Modules\WhatsApp\Support\WhatsAppNumeros;
use Illuminate\Console\Command;

/**
 * Pedido do Lira em 01/01/2027: quem pediu suporte, não teve o pedido achado e
 * ficou mais de 5 horas sem responder recebe uma despedida, uma vez só, e a
 * conversa é encerrada. Só dentro das 24 h da Meta e só com a Manuela ligada.
 */
class DespedidaSemPedido extends Command
{
    protected $signature = 'whatsapp:despedida-sem-pedido {--simular : só lista, não envia}';

    protected $description = 'Despedida da Manuela para suporte sem pedido identificado, parado há 5 horas';

    public function handle(WhatsAppOutbox $outbox, ClienteDaConversa $clientes): int
    {
        $ids = WhatsAppConversation::query()
            ->where('loja', WhatsAppNumeros::KAZAKORA)
            ->where('ai_enabled', true)
            ->where('needs_human', false)
            ->where('status', '!=', 'resolved')
            ->where('last_message_direction', 'outbound')
            ->where('last_message_at', '<=', now()->subHours(SuporteSemPedido::HORAS_OCIOSO))
            ->where('last_customer_message_at', '>', now()->subDay())
            ->pluck('id');

        foreach ($ids as $id) {
            // Relê na hora: o cliente ou o time pode ter escrito agora.
            $conversa = WhatsAppConversation::query()->find($id);
            if (! $conversa || ! $conversa->ai_enabled || $conversa->needs_human || ! $this->cabe($conversa, $clientes)) {
                continue;
            }

            $this->line(($this->option('simular') ? '[simulação] ' : '')."conversa {$id}");
            if ($this->option('simular')) {
                continue;
            }

            $outbox->sendText($conversa, SuporteSemPedido::despedida(), 'manuela', null, ['despedida_sem_pedido' => true]);
            $conversa->update(['status' => 'resolved', 'last_auto_reply_at' => now()]);
        }

        return self::SUCCESS;
    }

    private function cabe(WhatsAppConversation $conversa, ClienteDaConversa $clientes): bool
    {
        /** @var WhatsAppMessage|null $ultima */
        $ultima = $conversa->messages()
            ->whereIn('direction', ['inbound', 'outbound'])
            ->where('type', '!=', 'reaction')
            ->latest('id')
            ->first();

        if (! $ultima || $ultima->direction !== 'outbound' || $ultima->type !== 'text'
            || in_array($ultima->sent_by, [null, '', 'system', 'sistema', 'claude'], true)
            || in_array($ultima->status, ['failed', 'draft_no_token'], true)
            || ($ultima->payload['despedida_sem_pedido'] ?? false)
            || $ultima->created_at->gt(now()->subHours(SuporteSemPedido::HORAS_OCIOSO))) {
            return false;
        }

        $metadata = $conversa->metadata ?? [];
        if (isset($metadata[SuporteSemPedido::CHAVE_PEDIDO])) {
            return false;
        }

        // Marcada pela Manuela, ou o próprio time pediu os dados da compra (caso da conversa 149).
        if (! isset($metadata[SuporteSemPedido::CHAVE]) && ! SuporteSemPedido::pediuDados($ultima->body)) {
            return false;
        }

        return empty($clientes->identificar($conversa)['pedidos'] ?? []);
    }
}
