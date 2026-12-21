<?php

namespace App\Modules\Financeiro\Support;

use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * Zion = salário do funcionário de marketing (Lira, 21/12/2026): R$ 2.500
 * fixos por mês + uma porcentagem fixa sobre uma base (vendas brutas, o que
 * a plataforma pagou ou o lucro). Sai ANTES do lucro que vai para a Cora.
 *
 * Os valores ficam em Setting (editáveis na tela Conta do fornecedor); o
 * padrão vem do .env (ZION_FIXO_MENSAL, ZION_PERCENTUAL, ZION_BASE): 2% sobre
 * o valor total vendido, como o Lira disse em 21/12 ("2% sobre o valor total,
 * eu acho") — por isso fica editável.
 *
 * Fixo por dia = fixo do mês ÷ dias do mês (dezembro: 2.500 ÷ 31 = 80,65).
 */
class Zion
{
    public const BASES = [
        'vendas_brutas' => 'vendas brutas (valor do pedido)',
        'repasse' => 'o que a plataforma pagou',
        'lucro' => 'lucro (caiu − Kicool − DAS)',
    ];

    /** @return array{fixo_mensal: float, percentual: float, base: string} */
    public static function config(): array
    {
        $base = (string) Setting::get('zion.base', (string) config('loja.zion.base'));

        return [
            'fixo_mensal' => round((float) Setting::get('zion.fixo_mensal', (string) config('loja.zion.fixo_mensal')), 2),
            'percentual' => round((float) Setting::get('zion.percentual', (string) config('loja.zion.percentual')), 2),
            'base' => isset(self::BASES[$base]) ? $base : 'vendas_brutas',
        ];
    }

    public static function salvar(float $fixoMensal, float $percentual, string $base): void
    {
        Setting::set('zion.fixo_mensal', (string) round($fixoMensal, 2));
        Setting::set('zion.percentual', (string) round($percentual, 2));
        Setting::set('zion.base', isset(self::BASES[$base]) ? $base : 'vendas_brutas');
    }

    /** Parte fixa de um dia (fixo do mês ÷ dias daquele mês). */
    public static function fixoDoDia(Carbon $dia): float
    {
        return round(self::config()['fixo_mensal'] / $dia->daysInMonth, 2);
    }

    /** Parte fixa dos dias de um período (de e ate incluídos). */
    public static function fixoDoPeriodo(Carbon $de, Carbon $ate): float
    {
        $total = 0.0;
        for ($dia = $de->copy()->startOfDay(); $dia->lte($ate); $dia->addDay()) {
            $total += self::config()['fixo_mensal'] / $dia->daysInMonth;
        }

        return round($total, 2);
    }

    /** Parte fixa acumulada no mês até o dia (para "R$ Y acumulado no mês"). */
    public static function fixoAcumuladoNoMes(Carbon $dia): float
    {
        return round(self::config()['fixo_mensal'] / $dia->daysInMonth * $dia->day, 2);
    }

    /** Porcentagem sobre a base escolhida. */
    public static function percentual(float $vendas, float $repasse, float $lucro): float
    {
        $config = self::config();
        $base = match ($config['base']) {
            'repasse' => $repasse,
            'lucro' => max(0.0, $lucro),
            default => $vendas,
        };

        return round($base * $config['percentual'] / 100, 2);
    }
}
