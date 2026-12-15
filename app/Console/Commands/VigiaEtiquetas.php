<?php

namespace App\Console\Commands;

use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\PrintJob;
use App\Modules\Marketplace\Support\LabelFetchService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Vigia de etiquetas (regra do Lira, 15/12/2026: "pode imprimir sempre").
 * Achado: Amazon #5758 com a etiqueta pronta desde 14/12 18:47 e nunca
 * impressa, porque a venda entrou pela varredura e a impressão automática
 * ficou travada.
 *
 * A cada passe: pedido de marketplace pago, ainda não embalado nem coletado,
 * com etiqueta pronta e nenhuma impressão bem-sucedida → manda para a
 * impressora. Pedido cuja última impressão falhou (impressora parada) também
 * volta para a fila. Nunca imprime 2ª via: quem já tem etiqueta impressa ou na
 * fila fica de fora (a mesma dedupe do LabelFetchService).
 */
class VigiaEtiquetas extends Command
{
    protected $signature = 'etiquetas:vigia
        {--canais=amazon,shopee,mercado_livre,tiktok_shop : Canais vigiados.}
        {--dias=10 : Pedidos dos últimos N dias.}
        {--simular : Só lista o que mandaria imprimir.}';

    protected $description = 'Manda para a impressora as etiquetas prontas que nunca foram impressas.';

    public function handle(LabelFetchService $etiquetas): int
    {
        $canais = array_filter(array_map('trim', explode(',', (string) $this->option('canais'))));

        $envios = ChannelShipment::query()
            ->with('order')
            ->whereIn('status', [ChannelShipment::STATUS_LABEL_READY, ChannelShipment::STATUS_LABEL_DOWNLOADED])
            ->whereNotNull('label_path')
            ->whereHas('order', fn ($q) => $q
                ->whereIn('origin', $canais)
                ->where('status', Order::STATUS_PAID)
                ->whereNull('packed_at')
                ->whereNull('collected_at')
                ->where('created_at', '>=', now()->subDays((int) $this->option('dias'))))
            ->get();

        $impressas = 0;
        foreach ($envios as $envio) {
            $ultima = PrintJob::query()
                ->where('order_id', $envio->order_id)
                ->where('is_thank_you', false)
                ->latest('id')
                ->first();

            if ($ultima && $ultima->status !== PrintJob::STATUS_FAILED) {
                continue; // impressa, na fila ou imprimindo
            }

            $pedido = $envio->order;
            $motivo = $ultima ? 'impressão anterior falhou' : 'nunca impressa';
            if ($this->option('simular')) {
                $this->line("#{$pedido->id} {$pedido->origin} {$envio->tracking_code}: imprimiria ({$motivo})");

                continue;
            }

            if ($pedido->auto_print_blocked) {
                $pedido->forceFill(['auto_print_blocked' => false])->save();
            }

            if ($etiquetas->queuePrintInBatch($envio)) {
                $impressas++;
                $this->line("#{$pedido->id} {$pedido->origin} {$envio->tracking_code}: mandada para a impressora ({$motivo})");
                Log::info('etiquetas.vigia.impressa', ['order_id' => $pedido->id, 'origem' => $pedido->origin, 'motivo' => $motivo]);
            } else {
                $this->line("#{$pedido->id} {$pedido->origin}: não entrou na fila (pack já impresso ou etiqueta indisponível)");
            }
        }

        $this->info("{$impressas} etiqueta(s) mandada(s) para a impressora.");

        return self::SUCCESS;
    }
}
