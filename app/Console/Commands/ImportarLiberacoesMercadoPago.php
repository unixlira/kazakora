<?php

namespace App\Console\Commands;

use App\Modules\Financeiro\Support\LiberacoesMercadoPago;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Grava o razão do Mercado Pago (relatórios de liberação já prontos) em
 * mercado_pago_liberacoes — auditoria de 03/12/2026. Roda antes da
 * conciliação, que usa o razão para o repasse liberado das vendas do ML.
 *
 *   php artisan mercadopago:liberacoes             (janelas dos últimos 10 dias)
 *   php artisan mercadopago:liberacoes --desde=2026-10-01
 */
class ImportarLiberacoesMercadoPago extends Command
{
    protected $signature = 'mercadopago:liberacoes {--desde= : AAAA-MM-DD (padrão: 10 dias atrás)}';

    protected $description = 'Grava as linhas dos relatórios de liberação do Mercado Pago (razão da conta)';

    public function handle(LiberacoesMercadoPago $liberacoes): int
    {
        if (! config('services.mercadopago.access_token')) {
            $this->warn('MERCADOPAGO_ACCESS_TOKEN não configurado — pulando.');

            return self::SUCCESS;
        }

        $desde = $this->option('desde') ? Carbon::parse($this->option('desde'))->startOfDay() : Carbon::today()->subDays(10);
        $r = $liberacoes->importar($desde);
        $this->info("{$r['relatorios']} relatório(s), {$r['linhas']} linha(s) nova(s) no razão.");
        foreach ($r['erros'] as $erro) {
            $this->error($erro);
        }

        return self::SUCCESS;
    }
}
