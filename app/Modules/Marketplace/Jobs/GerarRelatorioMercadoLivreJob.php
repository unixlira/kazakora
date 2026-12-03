<?php

namespace App\Modules\Marketplace\Jobs;

use App\Console\Commands\GerarRelatorioMercadoLivre;
use App\Modules\Marketplace\Support\Relatorio\RelatorioMercadoLivre;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

/** Botão "Gerar agora" do relatório do Mercado Livre: são ~40 chamadas à API, fora da requisição. */
class GerarRelatorioMercadoLivreJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $timeout = 300;

    public int $uniqueFor = 600;

    public function __construct(public string $de, public string $ate) {}

    public function uniqueId(): string
    {
        return "{$this->de}:{$this->ate}";
    }

    public function handle(RelatorioMercadoLivre $relatorio): void
    {
        GerarRelatorioMercadoLivre::salvar($relatorio->gerar(Carbon::parse($this->de), Carbon::parse($this->ate)));
    }
}
