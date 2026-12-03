<?php

namespace App\Modules\Financeiro\Support;

use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Models\ShopeeCarteiraLancamento;
use App\Modules\Marketplace\Drivers\MarketplaceDriverManager;
use App\Modules\Marketplace\Models\OrderChannelFee;
use App\Services\Shopee\ShopeeClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * O que a Shopee pagou por pedido (auditoria de 03/12/2026).
 *
 *  - LIQUIDADO: o pedido tem crédito na carteira (ESCROW_VERIFIED_ADD ou
 *    _MINUS). Repasse = soma de TODOS os lançamentos da carteira com o
 *    order_sn (o crédito e os ajustes depois dele: devolução, compensação,
 *    objeto perdido). Taxa = receita − repasse, source report.
 *  - A LIQUIDAR: o escrow da Shopee (get_escrow_detail) depois dos ajustes,
 *    relido a cada rodada. A taxa gravada na importação ficava parada no
 *    valor do dia (#4642: gravado 523,91, a Shopee pagou 500,69 depois da
 *    comissão de afiliado).
 *
 * Recarga de ADS (SPM_DEDUCT) e saque (PIX) não são de pedido e ficam de fora;
 * o DIFAL (ADJUSTMENT_CENTER_DEDUCT sem pedido) segue em financeiro:lancamentos.
 */
class ConciliacaoShopee
{
    /** Lançamentos que liquidam o pedido. */
    public const LIQUIDACAO = ['ESCROW_VERIFIED_ADD', 'ESCROW_VERIFIED_MINUS'];

    public function __construct(
        private readonly ShopeeClient $client,
        private readonly MarketplaceDriverManager $drivers,
    ) {}

    /** Baixa a carteira (janelas de 7 dias, limite da API) e grava os lançamentos. */
    public function baixarCarteira(Carbon $desde): int
    {
        $novos = 0;
        for ($de = $desde->copy()->startOfDay(); $de->lt(now()); $de->addDays(7)) {
            $ate = $de->copy()->addDays(7)->min(now());
            $pagina = 1;
            do {
                $resposta = $this->client->get('/api/v2/payment/get_wallet_transaction_list', [
                    'page_no' => $pagina++, 'page_size' => 100, 'create_time_from' => $de->timestamp, 'create_time_to' => $ate->timestamp - 1,
                ])['response'] ?? [];
                foreach ($resposta['transaction_list'] ?? [] as $t) {
                    $linha = ShopeeCarteiraLancamento::query()->updateOrCreate(
                        ['transaction_id' => (string) ($t['transaction_id'] ?? md5(json_encode($t)))],
                        [
                            'order_sn' => ($t['order_sn'] ?? '') !== '' ? (string) $t['order_sn'] : null,
                            'tipo' => mb_substr((string) ($t['transaction_type'] ?? ''), 0, 60),
                            'valor' => round((float) ($t['amount'] ?? 0), 2),
                            'data' => Carbon::createFromTimestamp((int) ($t['create_time'] ?? time()), config('app.timezone')),
                            'descricao' => mb_substr((string) (($t['description'] ?? '') ?: ($t['reason'] ?? '')), 0, 190) ?: null,
                        ],
                    );
                    $novos += $linha->wasRecentlyCreated ? 1 : 0;
                }
            } while (($resposta['more'] ?? false) && $pagina < 60);
        }

        return $novos;
    }

    /**
     * Repasse liquidado por pedido (order_sn => valor), só de quem já tem crédito na carteira.
     *
     * @param  list<string>  $pedidos
     * @return array<string, float>
     */
    public static function liquidados(array $pedidos): array
    {
        if ($pedidos === []) {
            return [];
        }

        return ShopeeCarteiraLancamento::query()
            ->whereIn('order_sn', $pedidos)
            ->whereIn('order_sn', ShopeeCarteiraLancamento::query()->select('order_sn')->whereIn('tipo', self::LIQUIDACAO))
            ->selectRaw('order_sn, SUM(valor) as repasse')
            ->groupBy('order_sn')
            ->pluck('repasse', 'order_sn')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();
    }

    /**
     * Regrava o repasse dos pedidos Shopee criados desde a data.
     *
     * @return array{liquidados: int, a_liquidar: int, sem_dado: int, manuais: int, taxa_antes: float, taxa_depois: float}
     */
    public function aplicar(Carbon $desde, bool $seco = false, bool $releEscrow = true): array
    {
        $r = ['liquidados' => 0, 'a_liquidar' => 0, 'sem_dado' => 0, 'manuais' => 0, 'taxa_antes' => 0.0, 'taxa_depois' => 0.0];
        $pedidos = Order::query()->with('channelFee')
            ->where('origin', Order::ORIGIN_SHOPEE)
            ->where('created_at', '>=', $desde)
            ->whereNotNull('external_order_id')
            ->orderBy('id')
            ->get();
        $liquidados = self::liquidados($pedidos->pluck('external_order_id')->map(fn ($v) => (string) $v)->all());
        $driver = $releEscrow ? $this->drivers->driver(Order::ORIGIN_SHOPEE) : null;

        foreach ($pedidos as $pedido) {
            $atual = $pedido->channelFee;
            if ($atual?->source === OrderChannelFee::SOURCE_MANUAL) {
                $r['manuais']++;

                continue;
            }
            $sn = (string) $pedido->external_order_id;
            $quebra = null;
            // Escrow: a quebra (comissão, serviço, frete) e, sem carteira, o repasse previsto.
            // Pedido cancelado sem dinheiro na carteira não precisa da consulta.
            $precisaEscrow = $driver && (! isset($liquidados[$sn]) || $atual === null || $atual->commission_fee === null)
                && ($pedido->status !== Order::STATUS_CANCELLED || isset($liquidados[$sn]));
            if ($precisaEscrow) {
                try {
                    $quebra = $driver->resolveFeeBreakdown($sn, (float) $pedido->subtotal);
                } catch (Throwable) {
                    $quebra = null;
                }
                usleep(200000);
            }

            if (isset($liquidados[$sn])) {
                $repasse = $liquidados[$sn];
                $source = OrderChannelFee::SOURCE_REPORT;
                $r['liquidados']++;
            } elseif ($quebra && $quebra['payout_amount'] !== null) {
                $repasse = (float) $quebra['payout_amount'];
                $source = OrderChannelFee::SOURCE_API;
                $r['a_liquidar']++;
            } else {
                $r['sem_dado']++;

                continue;
            }

            $taxa = round((float) $pedido->subtotal - $repasse, 2);
            $r['taxa_antes'] += (float) ($atual?->fee_amount ?? 0);
            $r['taxa_depois'] += $taxa;
            if ($seco) {
                continue;
            }

            $componentes = $quebra ? array_intersect_key($quebra, array_flip(['commission_fee', 'service_fee', 'shipping_fee', 'seller_discount', 'platform_discount'])) : [];
            $breakdown = $quebra['breakdown'] ?? (is_array($atual?->breakdown) ? $atual->breakdown : []);
            $breakdown['liquidado'] = $source === OrderChannelFee::SOURCE_REPORT;
            if ($source === OrderChannelFee::SOURCE_REPORT) {
                $breakdown['carteira'] = $repasse;
            }

            OrderChannelFee::query()->updateOrCreate(['order_id' => $pedido->id], [
                'channel' => Order::ORIGIN_SHOPEE,
                'gross_amount' => $pedido->subtotal,
                'fee_amount' => $taxa,
                ...$componentes,
                'payout_amount' => $repasse,
                'breakdown' => $breakdown,
                'source' => $source,
                'computed_at' => now(),
            ]);
        }

        $r['taxa_antes'] = round($r['taxa_antes'], 2);
        $r['taxa_depois'] = round($r['taxa_depois'], 2);

        return $r;
    }

    /**
     * Dinheiro da carteira de pedidos Shopee que não contam como venda
     * (cancelado, devolvido), por mês da venda: frete de devolução cobrado
     * (ESCROW_VERIFIED_MINUS), compensação, e venda que a Shopee concluiu e
     * pagou mas ficou cancelada no sistema (a devolução foi recusada; #4391).
     * Positivo = entrou.
     *
     * @param  \Closure  $efetiva  filtro de venda efetiva (ContributionMargin)
     */
    public static function foraDaVenda(Carbon $desde, Carbon $ate, \Closure $efetiva): float
    {
        return round((float) DB::table('shopee_carteira_lancamentos as scl')
            ->join('orders', fn ($j) => $j->on('orders.external_order_id', '=', 'scl.order_sn')->where('orders.origin', Order::ORIGIN_SHOPEE))
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->whereNotIn('orders.id', fn ($q) => $efetiva($q->from('orders')->select('orders.id')))
            ->sum('scl.valor'), 2);
    }
}
