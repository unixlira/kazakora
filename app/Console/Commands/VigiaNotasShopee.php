<?php

namespace App\Console\Commands;

use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Marketplace\Models\ChannelInvoiceSubmission;
use App\Modules\Marketplace\Support\ChannelInvoiceSubmissionService;
use App\Services\Shopee\ShopeeClient;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Vigia das notas recusadas pela Shopee (15/12/2026): na alta demanda a
 * Shopee recusa a nota com "This order cannot accept invoices yet" e só
 * libera os pedidos aos poucos. Ela não manda aviso quando o pedido passa a
 * aceitar nota, e o envio normal desiste depois das tentativas do job. Em
 * 13-15/12 isso deixou 31 pedidos sem etiqueta.
 *
 * A cada passe: pega as notas da Shopee em erro dos últimos dias, confere na
 * Shopee se o pedido ainda está para enviar (pula cancelado e já enviado) e
 * reenvia. Quando a Shopee aceita, o próprio serviço dispara a confirmação de
 * envio, e a etiqueta sai pela impressão automática, como em qualquer pedido.
 */
class VigiaNotasShopee extends Command
{
    protected $signature = 'shopee:vigia-notas
        {--dias=10 : Notas em erro criadas nos últimos N dias.}
        {--max=60 : Máximo de pedidos por passe.}
        {--simular : Só mostra o que reenviaria.}';

    protected $description = 'Reenvia à Shopee as notas recusadas ("cannot accept invoices yet") até ela aceitar.';

    private const PARA_ENVIAR = ['READY_TO_SHIP', 'PROCESSED', 'RETRY_SHIP'];

    public function handle(ChannelInvoiceSubmissionService $servico, ShopeeClient $shopee): int
    {
        $envios = ChannelInvoiceSubmission::query()
            ->where('channel', 'shopee')
            ->where('status', ChannelInvoiceSubmission::STATUS_ERROR)
            ->where('created_at', '>=', now()->subDays((int) $this->option('dias')))
            ->orderBy('order_id')
            ->limit((int) $this->option('max'))
            ->get();

        $pedidos = Order::query()
            ->with('invoice')
            ->whereIn('id', $envios->pluck('order_id'))
            ->where('status', '!=', Order::STATUS_CANCELLED)
            ->get()
            ->filter(fn (Order $o) => $o->external_order_id && $o->invoice?->status === Invoice::STATUS_AUTHORIZED)
            ->keyBy('external_order_id');

        if ($pedidos->isEmpty()) {
            $this->info('Nenhuma nota da Shopee esperando reenvio.');

            return self::SUCCESS;
        }

        $statusShopee = [];
        foreach ($pedidos->keys()->chunk(50) as $lote) {
            try {
                $r = $shopee->get('/api/v2/order/get_order_detail', ['order_sn_list' => $lote->implode(',')]);
                foreach ($r['response']['order_list'] ?? [] as $o) {
                    $statusShopee[$o['order_sn']] = $o['order_status'] ?? null;
                }
            } catch (Throwable $e) {
                Log::channel('shopee')->warning('shopee.vigia_notas.status_falhou', ['erro' => $e->getMessage()]);
                $this->error('Não deu para consultar o status na Shopee: '.$e->getMessage());

                return self::FAILURE;
            }
        }

        $aceitas = $recusadas = $puladas = 0;
        foreach ($pedidos as $sn => $pedido) {
            $status = $statusShopee[$sn] ?? null;
            if (! in_array($status, self::PARA_ENVIAR, true)) {
                $puladas++;
                $this->line("#{$pedido->id} {$sn}: pulado ({$status})");

                continue;
            }
            if ($this->option('simular')) {
                $this->line("#{$pedido->id} {$sn}: reenviaria ({$status})");

                continue;
            }
            try {
                $envio = $servico->submit($pedido, true);
                $ok = $envio->status === ChannelInvoiceSubmission::STATUS_SENT;
            } catch (Throwable $e) {
                $ok = false;
                $envio = null;
            }
            $ok ? $aceitas++ : $recusadas++;
            $this->line("#{$pedido->id} {$sn}: ".($ok ? 'nota aceita' : 'ainda recusada'));
            usleep(400_000);
        }

        Log::channel('shopee')->info('shopee.vigia_notas.passe', compact('aceitas', 'recusadas', 'puladas'));
        $this->info("Aceitas {$aceitas}, ainda recusadas {$recusadas}, puladas {$puladas}.");

        return self::SUCCESS;
    }
}
