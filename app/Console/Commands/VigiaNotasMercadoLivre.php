<?php

namespace App\Console\Commands;

use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Marketplace\Models\ChannelInvoiceSubmission;
use App\Modules\Marketplace\Support\ChannelInvoiceSubmissionService;
use App\Services\MercadoLivre\MercadoLivreClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Vigia das notas do Mercado Livre (16/12/2026): envio "buffered" (pending)
 * recusa a nota com "Shipment X's status is wrong". Quando o ML libera o
 * envio ele passa a ready_to_ship/invoice_pending e fica parado esperando a
 * nota, sem aviso nenhum. Em 16/12 isso deixou 6 pedidos pagos sem etiqueta
 * (#5804, #5869, #5886, #5891, #5927, #5945): bastou reenviar a nota e a
 * etiqueta saiu na impressora.
 *
 * A cada passe: pedidos do ML pagos, com NF-e autorizada e sem envio de nota
 * aceito; confere no ML se o envio está em invoice_pending e reenvia. Depois
 * que o ML aceita, o fluxo normal busca e imprime a etiqueta.
 */
class VigiaNotasMercadoLivre extends Command
{
    protected $signature = 'mercadolivre:vigia-notas
        {--dias=20 : Pedidos criados nos últimos N dias.}
        {--max=80 : Máximo de pedidos por passe.}
        {--simular : Só mostra o que reenviaria.}';

    protected $description = 'Reenvia ao Mercado Livre a nota dos envios que ficaram em invoice_pending.';

    public function handle(ChannelInvoiceSubmissionService $servico, MercadoLivreClient $ml): int
    {
        $pedidos = Order::query()
            ->with('invoice')
            ->where('origin', Order::ORIGIN_MERCADO_LIVRE)
            ->where('status', Order::STATUS_PAID)
            ->where('created_at', '>=', now()->subDays((int) $this->option('dias')))
            ->whereHas('invoice', fn ($q) => $q->where('status', Invoice::STATUS_AUTHORIZED))
            ->whereNotExists(fn ($q) => $q->from('channel_invoice_submissions')
                ->whereColumn('channel_invoice_submissions.order_id', 'orders.id')
                ->where('channel_invoice_submissions.status', ChannelInvoiceSubmission::STATUS_SENT))
            ->orderBy('id')
            ->limit((int) $this->option('max'))
            ->get();

        if ($pedidos->isEmpty()) {
            $this->info('Nenhuma nota do Mercado Livre esperando envio.');

            return self::SUCCESS;
        }

        $aceitas = $recusadas = $esperando = 0;
        foreach ($pedidos as $pedido) {
            $envioId = DB::table('channel_shipments')->where('order_id', $pedido->id)->latest('id')->value('external_shipment_id');
            if (! $envioId) {
                continue;
            }
            try {
                $envio = $ml->get("/shipments/{$envioId}");
            } catch (Throwable $e) {
                Log::channel('mercadolivre')->warning('ml.vigia_notas.status_falhou', ['pedido' => $pedido->id, 'erro' => $e->getMessage()]);

                continue;
            }
            $status = ($envio['status'] ?? '').'/'.($envio['substatus'] ?? '');
            if ($status !== 'ready_to_ship/invoice_pending') {
                $esperando++;

                continue;
            }
            if ($this->option('simular')) {
                $this->line("#{$pedido->id}: reenviaria ({$status})");

                continue;
            }
            try {
                $ok = $servico->submit($pedido, true)->status === ChannelInvoiceSubmission::STATUS_SENT;
            } catch (Throwable $e) {
                $ok = false;
            }
            $ok ? $aceitas++ : $recusadas++;
            $this->line("#{$pedido->id}: ".($ok ? 'nota aceita' : 'ainda recusada'));
            usleep(300_000);
        }

        Log::channel('mercadolivre')->info('ml.vigia_notas.passe', compact('aceitas', 'recusadas', 'esperando'));
        $this->info("Aceitas {$aceitas}, recusadas {$recusadas}, ainda esperando o ML {$esperando}.");

        return self::SUCCESS;
    }
}
