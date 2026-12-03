<?php

namespace App\Console\Commands;

use App\Modules\Financeiro\Support\ConciliacaoShopee;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Repasse real dos pedidos da Shopee pela carteira (auditoria de 03/12/2026).
 *
 *   php artisan shopee:conciliar                         (pedidos dos últimos 60 dias)
 *   php artisan shopee:conciliar --desde=2026-10-01 --seco
 */
class ConciliarShopee extends Command
{
    protected $signature = 'shopee:conciliar
        {--desde= : pedidos criados desde AAAA-MM-DD (padrão: 60 dias atrás)}
        {--seco : só mostra o que mudaria}
        {--sem-escrow : não relê o escrow dos pedidos a liquidar}';

    protected $description = 'Grava a carteira da Shopee e o repasse real de cada pedido (liquidado pela carteira, a liquidar pelo escrow)';

    public function handle(ConciliacaoShopee $conciliacao): int
    {
        $desde = $this->option('desde') ? Carbon::parse($this->option('desde'))->startOfDay() : Carbon::today()->subDays(60);
        $seco = (bool) $this->option('seco');

        try {
            $novos = $conciliacao->baixarCarteira($desde->copy());
            $this->info("Carteira da Shopee: {$novos} lançamento(s) novo(s) desde {$desde->format('d/m/Y')}.");
        } catch (Throwable $erro) {
            $this->error('Carteira da Shopee: '.$erro->getMessage());
        }

        $r = $conciliacao->aplicar($desde, $seco, ! $this->option('sem-escrow'));
        $this->info(($seco ? '[seco] ' : '')."Liquidados: {$r['liquidados']} · a liquidar (escrow): {$r['a_liquidar']} · sem dado: {$r['sem_dado']} · manuais: {$r['manuais']}");
        $this->info('Taxas: R$ '.number_format($r['taxa_antes'], 2, ',', '.').' antes → R$ '.number_format($r['taxa_depois'], 2, ',', '.'));

        return self::SUCCESS;
    }
}
