<?php

namespace App\Console\Commands;

use App\Modules\Checkout\Jobs\RegistrarRastreioInternacionalJob;
use App\Modules\Checkout\Models\RastreioInternacional;
use App\Modules\Checkout\Rastreio\RastreiosInternacionais;
use Illuminate\Console\Command;

/**
 * Reserva do webhook do rastreio internacional (28/11/2026), 2x por dia:
 * consulta os códigos registrados que ainda não foram entregues e manda
 * registrar de novo os que falharam (até 10 tentativas). Sem chave do
 * provedor não faz nada.
 */
class AtualizarRastreioInternacional extends Command
{
    protected $signature = 'rastreio:internacional';

    protected $description = 'Atualiza o rastreio internacional (17TRACK) dos pedidos de dropshipping';

    public function handle(RastreiosInternacionais $rastreios): int
    {
        if (! $rastreios->ligado()) {
            $this->info('Provedor de rastreio sem chave: nada a fazer.');

            return self::SUCCESS;
        }

        $pendentes = RastreioInternacional::query()
            ->whereNull('registrado_em')
            ->where('tentativas', '<', 10)
            ->where('created_at', '>=', now()->subDays(60))
            ->pluck('id');
        $pendentes->each(fn ($id) => RegistrarRastreioInternacionalJob::dispatch($id));

        $atualizados = 0;
        RastreioInternacional::query()
            ->whereNotNull('registrado_em')
            ->where(fn ($q) => $q->whereNull('status')->orWhere('status', '!=', 'Delivered'))
            ->where(fn ($q) => $q->whereNull('sub_status')->orWhere('sub_status', '!=', 'Exception_Returned'))
            ->where('registrado_em', '>=', now()->subDays(90))
            ->chunkById(40, function ($lote) use ($rastreios, &$atualizados) {
                $atualizados += $rastreios->atualizar($lote);
            });

        $this->info("Registrar de novo: {$pendentes->count()}. Atualizados: {$atualizados}.");

        return self::SUCCESS;
    }
}
