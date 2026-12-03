<?php

namespace App\Console\Commands;

use App\Modules\Marketplace\Support\Relatorio\RelatorioMercadoLivre;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Relatório mensal do Mercado Livre (03/12/2026). Sem datas, gera o mês
 * passado inteiro (o agendamento roda no dia 1). Gravar de novo o mesmo
 * período atualiza os números e mantém as otimizações escritas pelo gestor.
 *
 *   php artisan marketplace:relatorio-ml
 *   php artisan marketplace:relatorio-ml --de=2026-11-09 --ate=2026-11-30
 */
class GerarRelatorioMercadoLivre extends Command
{
    protected $signature = 'marketplace:relatorio-ml {--de= : primeiro dia (AAAA-MM-DD)} {--ate= : último dia (AAAA-MM-DD)}';

    protected $description = 'Gera e guarda o relatório mensal do Mercado Livre (vendas, visitas, ADS, lucro, anúncios e reputação)';

    public function handle(RelatorioMercadoLivre $relatorio): int
    {
        $de = $this->option('de') ? Carbon::parse($this->option('de')) : now()->subMonthNoOverflow()->startOfMonth();
        $ate = $this->option('ate') ? Carbon::parse($this->option('ate')) : $de->copy()->endOfMonth();
        if ($ate->lt($de)) {
            $this->error('A data final é anterior à inicial.');

            return self::FAILURE;
        }

        $id = self::salvar($relatorio->gerar($de, $ate));
        $this->info("Relatório do Mercado Livre de {$de->format('d/m/Y')} a {$ate->format('d/m/Y')} gerado (#{$id}).");

        return self::SUCCESS;
    }

    public static function salvar(array $dados): int
    {
        $chave = ['canal' => $dados['canal'], 'de' => $dados['periodo']['de'], 'ate' => $dados['periodo']['ate']];
        DB::table('relatorios_canal')->updateOrInsert($chave, [
            'dados' => json_encode($dados, JSON_UNESCAPED_UNICODE),
            'gerado_em' => now(),
            'updated_at' => now(),
        ]);
        DB::table('relatorios_canal')->where($chave)->whereNull('created_at')->update(['created_at' => now()]);

        return (int) DB::table('relatorios_canal')->where($chave)->value('id');
    }
}
