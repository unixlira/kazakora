<?php

namespace App\Console\Commands;

use App\Modules\Marketplace\Support\FlexControlService;
use App\Notifications\FlexShipmentAlertNotification;
use Illuminate\Console\Command;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Tira do sino os avisos antigos do Flex que não são de atraso do dia
 * (21/12: o Lira quer só "Atrasado hoje" no sino). Roda uma vez depois do
 * deploy; os alertas continuam visíveis na tela Envios Flex.
 *
 * Aviso de atraso é o que traz data.codigo = 'atrasado_hoje'
 * (FlexShipmentAlertNotification desde 21/12). Os antigos não têm código e
 * nenhum deles era de atraso do dia, então todos saem.
 *
 * Rodar primeiro com --seco para ver quantos sairiam.
 */
class LimparSinoFlex extends Command
{
    protected $signature = 'flex:limpar-sino {--seco : Só mostra o que seria apagado}';

    protected $description = 'Apaga do sino as notificações do Flex que não são de envio atrasado hoje';

    public function handle(): int
    {
        $apagar = DatabaseNotification::query()
            ->where('type', FlexShipmentAlertNotification::class)
            ->get(['id', 'data', 'read_at', 'notifiable_id'])
            ->filter(fn (DatabaseNotification $n) => ($n->data['codigo'] ?? null) !== FlexControlService::ALERTA_ATRASADO_HOJE);

        $naoLidas = $apagar->whereNull('read_at')->count();

        foreach ($apagar->take(10) as $n) {
            $this->line('  '.($n->data['message'] ?? '—').' (usuário '.$n->notifiable_id.($n->read_at ? ', lida' : ', não lida').')');
        }

        if ($this->option('seco')) {
            $this->info("SECO: {$apagar->count()} notificação(ões) do Flex sairiam do sino ({$naoLidas} não lida(s)). Nada foi apagado.");

            return self::SUCCESS;
        }

        $total = 0;

        foreach ($apagar->pluck('id')->chunk(500) as $ids) {
            $total += DatabaseNotification::query()->whereIn('id', $ids->all())->delete();
        }

        $this->info("{$total} notificação(ões) do Flex apagada(s) do sino ({$naoLidas} não lida(s)).");

        return self::SUCCESS;
    }
}
