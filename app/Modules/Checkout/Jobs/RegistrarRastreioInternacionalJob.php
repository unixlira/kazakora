<?php

namespace App\Modules\Checkout\Jobs;

use App\Modules\Checkout\Models\RastreioInternacional;
use App\Modules\Checkout\Rastreio\RastreiosInternacionais;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

/**
 * Registra o código do fornecedor estrangeiro no provedor de rastreio
 * (28/11/2026). Uma vez por código (gasta cota); API fora = tenta de novo
 * com espera crescente. Esgotou as tentativas: o erro fica no pedido e o
 * comando rastreio:internacional tenta de novo no dia seguinte.
 */
class RegistrarRastreioInternacionalJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 60;

    public function __construct(public readonly int $rastreioId) {}

    public function backoff(): array
    {
        return [60, 300, 1800, 7200];
    }

    public function handle(RastreiosInternacionais $rastreios): void
    {
        $rastreio = RastreioInternacional::query()->find($this->rastreioId);
        if ($rastreio) {
            $rastreios->registrar($rastreio);
        }
    }

    public function failed(?Throwable $e): void
    {
        RastreioInternacional::query()->whereKey($this->rastreioId)
            ->update(['erro' => mb_substr('Não registrou depois de várias tentativas: '.($e?->getMessage() ?? ''), 0, 500)]);
    }
}
