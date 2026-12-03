<?php

namespace App\Console\Commands;

use App\Modules\Marketplace\Support\ImportadorDemonstrativoTikTok;
use Illuminate\Console\Command;

/** Grava a taxa real (do extrato) em todo pedido do TikTok já liquidado (2026-10-11). */
class TaxasReaisTikTok extends Command
{
    protected $signature = 'tiktok:taxas-reais {--seco : só conta quantos pedidos mudariam, sem gravar}';

    protected $description = 'Taxa real do extrato do TikTok em todo pedido liquidado (substitui a estimativa)';

    public function handle(ImportadorDemonstrativoTikTok $importador): int
    {
        if ($this->option('seco')) {
            $this->info($importador->aplicarTaxasReais(null, true).' pedido(s) com taxa diferente do extrato (nada gravado).');

            return self::SUCCESS;
        }

        $this->info($importador->aplicarTaxasReais().' pedido(s) com taxa real do extrato.');

        return self::SUCCESS;
    }
}
