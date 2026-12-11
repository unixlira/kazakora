<?php

namespace App\Console\Commands;

use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Support\AcompanhamentoJ3;
use App\Services\J3\J3Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reserva do webhook da J3 (11/12/2026): a cada 30 minutos lê na API da J3
 * o status dos pedidos do site que saíram pela J3 e ainda não foram
 * entregues, e reflete no pedido (AcompanhamentoJ3).
 */
class AcompanharJ3 extends Command
{
    protected $signature = 'j3:acompanhar {--dias=20 : envios criados nos últimos N dias} {--simular : só mostra, não grava nem envia}';

    protected $description = 'Atualiza pedidos do site pelo status da J3 e avisa envio e entrega no WhatsApp';

    public function handle(J3Client $j3, AcompanhamentoJ3 $acompanhamento): int
    {
        if (! $j3->isConfigured()) {
            $this->info('J3 sem chave de API.');

            return self::SUCCESS;
        }

        $simular = (bool) $this->option('simular');
        $contagem = ['consultados' => 0, 'enviados' => 0, 'entregues' => 0, 'problemas' => 0, 'sem_mudanca' => 0, 'falhas' => 0];

        ChannelShipment::query()
            ->where('channel', Order::ORIGIN_STORE)
            ->whereNotNull('j3_tracking_number')
            ->whereNull('channel_delivered_at')
            ->whereNull('channel_returned_at')
            ->whereNull('channel_cancelled_at')
            ->where('created_at', '>=', now()->subDays((int) $this->option('dias')))
            ->whereHas('order', fn ($q) => $q->where('origin', Order::ORIGIN_STORE)->whereIn('status', [Order::STATUS_PAID, Order::STATUS_SHIPPED]))
            ->chunkById(50, function ($lote) use ($j3, $acompanhamento, $simular, &$contagem) {
                foreach ($lote as $envio) {
                    try {
                        if ($simular) {
                            $info = $j3->statusPorRastreio((string) $envio->j3_tracking_number);
                            $this->line("#{$envio->order_id} {$envio->j3_tracking_number}: ".($info['status'] ?? '?'));
                            $contagem['consultados']++;

                            continue;
                        }
                        $resultado = $acompanhamento->atualizar($envio);
                        $contagem['consultados']++;
                        $contagem[$resultado]++;
                        $this->line("#{$envio->order_id} {$envio->j3_tracking_number}: {$resultado}");
                    } catch (Throwable $e) {
                        $contagem['falhas']++;
                        Log::warning('j3.acompanhar_falhou', ['order_id' => $envio->order_id, 'error' => $e->getMessage()]);
                    }
                }
            });

        $this->info(json_encode($contagem));

        return self::SUCCESS;
    }
}
