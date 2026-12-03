<?php

namespace App\Modules\Marketplace\Support\Relatorio;

use Illuminate\Support\Carbon;

/**
 * O relatório em texto para colar no WhatsApp (botão "Copiar texto"), no
 * mesmo formato do relatório mensal da agência: seções com emoji, setas de
 * variação e os próximos passos. Só formata: os números vêm prontos de
 * RelatorioMercadoLivre::gerar().
 */
class TextoRelatorioMercadoLivre
{
    private const LINHA = '━━━━━━━━━━━━━━━━━━━━';

    public static function gerar(array $d, ?string $otimizacoes = null, bool $comLucro = true): string
    {
        $v = $d['vendas']['atual'];
        $va = $d['vendas']['anterior'];
        $ads = $d['ads']['atual'] ?? null;
        $adsAnt = $d['ads']['anterior'] ?? null;
        $de = Carbon::parse($d['periodo']['de'])->format('d/m');
        $ate = Carbon::parse($d['periodo']['ate'])->format('d/m/Y');
        $l = [];

        $l[] = '📊 RELATÓRIO MENSAL — MERCADO LIVRE';
        $l[] = "🗓️ Período: {$de} a {$ate}";
        $l[] = '';
        $l = array_merge($l, self::secao('📦 COLETA DE DADOS'));
        $l[] = 'Vendas: '.self::reais($v['bruto']).' '.self::seta($v['bruto'], $va['bruto']);
        $l[] = 'Ticket Médio: '.self::reais($v['ticket']).' '.self::seta($v['ticket'], $va['ticket']);
        if ($d['visitas']['atual'] !== null) {
            $l[] = 'Visitas: '.self::numero($d['visitas']['atual']).' '.self::seta($d['visitas']['atual'], $d['visitas']['anterior']);
        }
        if ($v['conversao'] !== null) {
            $l[] = 'Taxa de Conversão: '.self::pct($v['conversao'], 1).' '.self::setaPp($v['conversao'], $va['conversao']);
        }
        if ($comLucro && ($d['lucro']['atual'] ?? null)) {
            $lu = $d['lucro']['atual'];
            $l[] = 'Lucro real: '.self::reais($lu['lucro']).' ('.self::pct($lu['margem'] ?? 0, 1).' da receita) '.self::seta($lu['lucro'], $d['lucro']['anterior']['lucro'] ?? null);
        }
        if ($ads) {
            $l[] = '';
            $l[] = "ADS ({$de} a {$ate})";
            $l[] = '* Investimento: '.self::reais($ads['investimento']);
            $l[] = '* Faturamento atribuído: '.self::reais($ads['faturamento_total']);
            $l[] = '* ACOS: '.self::pct($ads['acos']).' | ROAS: '.self::num2($ads['roas']);
            $l[] = '* TACOS geral da conta: '.self::pct($ads['tacos']).' | ROAS geral: '.self::num2($ads['roas_geral']);
        }
        $l[] = '';

        $l = array_merge($l, self::secao('🔍 OBSERVAÇÕES'));
        $l[] = 'Situação das vendas';
        $l[] = "No período de {$de} a {$ate}, a conta registrou ".self::reais($v['bruto'])." em vendas brutas com {$v['vendas']} vendas ({$v['unidades']} unidades), "
            .self::comparacao($v['bruto'], $va['bruto'], $d['periodo']['dias'])
            .". Houve {$v['canceladas']['n']} vendas canceladas (".self::reais($v['canceladas']['valor']).") e {$v['devolvidas']['n']} devoluções (".self::reais($v['devolvidas']['valor']).').';
        $l[] = '';
        $l[] = 'Indicadores';
        $l[] = 'Ticket médio '.self::reais($v['ticket']).' '.self::seta($v['ticket'], $va['ticket'])
            .($d['visitas']['atual'] !== null ? ', visitas '.self::numero($d['visitas']['atual']).' '.self::seta($d['visitas']['atual'], $d['visitas']['anterior']) : '')
            .($v['conversao'] !== null ? ' e conversão de '.self::pct($v['conversao'], 1).' '.self::setaPp($v['conversao'], $va['conversao']) : '').'.';

        if ($comLucro && ($d['lucro']['atual'] ?? null)) {
            $lu = $d['lucro']['atual'];
            $l[] = '';
            $l[] = 'Lucro real do canal (o que sobra no caixa)';
            $l[] = 'Receita '.self::reais($lu['receita']).' − produtos '.self::reais($lu['custo_produtos']).' − taxas do ML '.self::reais($lu['taxas'])
                .' − frete '.self::reais($lu['frete']).' − ADS '.self::reais($lu['ads']).' − imposto '.self::reais($lu['imposto'])
                .' = '.self::reais($lu['lucro']).' ('.self::pct($lu['margem'] ?? 0, 1).').';
        }

        if ($d['produtos']) {
            $l[] = '';
            $l[] = "Top 3 anúncios ({$de} a {$ate})";
            foreach (array_slice($d['produtos'], 0, 3) as $i => $p) {
                $l[] = ['🥇', '🥈', '🥉'][$i].' '.mb_strimwidth($p['nome'], 0, 32, '...').' → '.self::reais($p['receita'])." | {$p['pedidos']} pedidos"
                    .($p['conversao'] !== null ? ' | Conv. '.self::pct($p['conversao'], 1) : '')
                    .($comLucro && $p['lucro_depois_ads'] !== null ? ' | Lucro '.self::reais($p['lucro_depois_ads']) : '');
            }
        }

        if ($ads) {
            $l[] = '';
            $l[] = 'Situação dos ADS';
            $l[] = 'Investimento de '.self::reais($ads['investimento']).' '.self::seta($ads['investimento'], $adsAnt['investimento'] ?? null)
                .', '.self::reais($ads['faturamento_total'])." de receita atribuída e {$ads['vendas_ads']} vendas pelos anúncios "
                .self::seta($ads['vendas_ads'], $adsAnt['vendas_ads'] ?? null).', ROAS de '.self::num2($ads['roas']).' '.self::seta($ads['roas'], $adsAnt['roas'] ?? null)
                .' e ACOS de '.self::pct($ads['acos']).'.'
                .($ads['participacao_ads'] !== null ? " Os anúncios patrocinados fizeram {$ads['participacao_ads']}% das vendas dos itens em campanha (mais {$ads['vendas_organicas']} vendas orgânicas)." : '')
                .' TACOS geral de '.self::pct($ads['tacos']).' (ROAS geral '.self::num2($ads['roas_geral']).').';
        }

        if ($d['produtos']) {
            $l[] = '';
            $l[] = 'Análise de página';
            $top = array_slice($d['produtos'], 0, 5);
            $tipos = array_unique(array_filter(array_column($top, 'tipo')));
            $l[] = 'Os '.count($top).' principais anúncios estão '.($tipos ? 'em '.implode(' e ', $tipos) : 'ativos')
                .'; frete grátis em '.count(array_filter($top, fn ($p) => $p['frete_gratis'])).' deles'
                .'; vídeo em '.count(array_filter($top, fn ($p) => $p['video'])).'.';
            foreach ($top as $p) {
                if (($p['experiencia']['nota'] ?? null) !== null && $p['experiencia']['nota'] < 60) {
                    $l[] = '⚠️ '.mb_strimwidth($p['nome'], 0, 45, '...')." tem experiência de compra {$p['experiencia']['nota']}/100."
                        .($p['experiencia']['acao'] ? ' O ML sugere: '.$p['experiencia']['acao'] : '');
                }
            }
        }

        if ($r = $d['reputacao'] ?? null) {
            $l[] = '';
            $l[] = 'Métricas de reputação';
            $l[] = '- Cor da reputação: '.($r['cor'] ?? '—')." ({$r['vendas_60d']} vendas concluídas nos últimos 60 dias).";
            $l[] = '- MercadoLíder: '.($r['mercadolider'] ?? 'ainda não');
            foreach ($r['metricas'] as $m) {
                $l[] = "  • {$m['nome']}: ".self::pct($m['taxa'])." ({$m['quantidade']}) — limite ".self::pct($m['limite_cor']).' da cor / '.self::pct($m['limite_lider']).' MercadoLíder '.($m['ok_lider'] ? '✅' : ($m['ok_cor'] ? '⚠️' : '🔴'));
            }
        }
        $l[] = '';

        $l = array_merge($l, self::secao('✏️ OTIMIZAÇÕES'));
        $l[] = trim((string) $otimizacoes) !== '' ? trim((string) $otimizacoes) : '(A ser preenchido pelo gestor)';
        $l[] = '';

        $l = array_merge($l, self::secao('📌 PRÓXIMOS PASSOS'));
        foreach (array_slice($d['proximos_passos'] ?? [], 0, 8) as $p) {
            $l[] = '- '.$p['texto'];
        }

        return implode("\n", $l);
    }

    private static function secao(string $titulo): array
    {
        return [self::LINHA, $titulo, self::LINHA, ''];
    }

    public static function seta(?float $atual, ?float $anterior): string
    {
        $var = RelatorioMercadoLivre::variacao($atual, $anterior);
        if ($var === null) {
            return '';
        }

        return ($var >= 0 ? '▲ ' : '▼ ').self::pct(abs($var), 1);
    }

    private static function setaPp(?float $atual, ?float $anterior): string
    {
        if ($atual === null || $anterior === null) {
            return '';
        }
        $d = round($atual - $anterior, 1);

        return ($d >= 0 ? '▲ ' : '▼ ').number_format(abs($d), 1, ',', '.').' p.p.';
    }

    private static function comparacao(float $atual, float $anterior, int $dias): string
    {
        $var = RelatorioMercadoLivre::variacao($atual, $anterior);
        if ($var === null) {
            return 'sem período anterior para comparar';
        }

        return ($var >= 0 ? 'alta de ▲ ' : 'retração de ▼ ').self::pct(abs($var), 1)." em relação ao período anterior equivalente ({$dias} dias)";
    }

    private static function reais(?float $v): string
    {
        return 'R$ '.number_format((float) $v, 2, ',', '.');
    }

    private static function numero(?float $v): string
    {
        return number_format((float) $v, 0, ',', '.');
    }

    private static function num2(?float $v): string
    {
        return $v === null ? '—' : number_format($v, 2, ',', '.');
    }

    private static function pct(?float $v, int $casas = 2): string
    {
        return $v === null ? '—' : number_format($v, $casas, ',', '.').'%';
    }
}
