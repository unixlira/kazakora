<?php

namespace App\Modules\Financeiro\Support;

use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Financeiro\Models\MercadoPagoPagamento;
use App\Modules\Financeiro\Models\ShopeeCarteiraLancamento;
use App\Services\Shopee\ShopeeClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Quando e quanto a plataforma pagou de verdade por um pedido, achado pelo
 * número da venda (pedido do Lira em 30/11/2026: "rastrear o pagamento pelo
 * identificador da venda"). Só dinheiro já depositado conta; previsão não.
 *
 *  - TikTok Shop: linhas "Pedido"/"Order" do demonstrativo com status Pagos
 *    (marketplace_settlement_details, importado todo dia).
 *  - Mercado Livre: pagamentos do Mercado Pago da venda (ou do carrinho),
 *    aprovados e com data de liberação que já passou (mercadopago:conciliar
 *    roda às 05:40 e atualiza a data quando a entrega muda).
 *  - Shopee: crédito ESCROW_VERIFIED na carteira com o order_sn da venda
 *    (get_wallet_transaction_list; carregarShopee() busca uma vez por rodada).
 *  - Amazon: linhas "Order" do relatório de liquidação com status RELEASED.
 *  - Site: Pix aprovado cai na hora; cartão pela liberação do Mercado Pago.
 */
class RepasseDoPedido
{
    /** @var array<string, array{em: Carbon, valor: float}> order_sn => crédito na carteira */
    private array $shopee = [];

    public function __construct(private readonly ShopeeClient $shopeeClient) {}

    /** Lê os créditos de venda da carteira Shopee desde a data (janelas de 7 dias, limite da API). */
    public function carregarShopee(Carbon $desde): ?string
    {
        $this->shopee = [];
        $vistos = [];
        try {
            for ($de = $desde->copy()->startOfDay(); $de->lt(now()); $de->addDays(7)) {
                $ate = $de->copy()->addDays(7)->min(now());
                $pagina = 1;
                do {
                    $resposta = $this->shopeeClient->get('/api/v2/payment/get_wallet_transaction_list', [
                        'page_no' => $pagina++, 'page_size' => 100, 'create_time_from' => $de->timestamp, 'create_time_to' => $ate->timestamp - 1,
                    ])['response'] ?? [];
                    foreach ($resposta['transaction_list'] ?? [] as $t) {
                        $sn = (string) ($t['order_sn'] ?? '');
                        if ($sn === '' || ! str_starts_with((string) ($t['transaction_type'] ?? ''), 'ESCROW_VERIFIED')) {
                            continue;
                        }
                        // A mesma transação pode voltar em duas janelas vizinhas.
                        $id = (string) ($t['transaction_id'] ?? md5(json_encode($t)));
                        if (isset($vistos[$id])) {
                            continue;
                        }
                        $vistos[$id] = true;
                        $em = Carbon::createFromTimestamp((int) $t['create_time'], config('app.timezone'));
                        $atual = $this->shopee[$sn] ?? ['em' => $em, 'valor' => 0.0];
                        $this->shopee[$sn] = ['em' => $em->max($atual['em']), 'valor' => $atual['valor'] + (float) $t['amount']];
                    }
                } while (($resposta['more'] ?? false) && $pagina < 30);
            }

            return null;
        } catch (Throwable $erro) {
            return 'Carteira da Shopee: '.$erro->getMessage();
        }
    }

    /** @return array{em: Carbon, valor: float, fonte: string}|null */
    public function para(Order $order): ?array
    {
        return match ($order->origin) {
            Order::ORIGIN_TIKTOK_SHOP => $this->extrato($order, 'tiktok_shop', ['Pedido', 'Order'], 'Pagos', 'Demonstrativo TikTok'),
            Order::ORIGIN_AMAZON => $this->extrato($order, 'amazon', ['Order'], 'RELEASED', 'Liquidação Amazon'),
            Order::ORIGIN_MERCADO_LIVRE => $this->mercadoPago($order, 'Mercado Pago (liberado)'),
            Order::ORIGIN_SHOPEE => $this->carteiraShopee($order),
            Order::ORIGIN_STORE => $this->site($order),
            default => null,
        };
    }

    private function extrato(Order $order, string $canal, array $tipos, string $status, string $fonte): ?array
    {
        if (! $order->external_order_id) {
            return null;
        }
        $linhas = DB::table('marketplace_settlement_details')
            ->where('channel', $canal)
            ->where('external_order_id', $order->external_order_id)
            ->whereIn('transaction_type', $tipos)
            ->where('status', $status)
            ->whereNotNull('settlement_date')
            ->where('settlement_date', '<=', now()->toDateString())
            ->get(['settlement_date', 'payout_amount']);

        if ($linhas->isEmpty()) {
            return null;
        }

        return [
            'em' => Carbon::parse($linhas->max('settlement_date')),
            'valor' => round((float) $linhas->sum('payout_amount'), 2),
            'fonte' => $fonte,
        ];
    }

    private function mercadoPago(Order $order, string $fonte): ?array
    {
        $ids = array_values(array_filter([$order->external_order_id, $order->channel_pack_id]));
        $pagamentos = MercadoPagoPagamento::query()
            ->where(function ($q) use ($order, $ids) {
                $q->where('order_id', $order->id);
                if ($ids !== []) {
                    $q->orWhereIn('ml_order_id', $ids);
                }
            })
            ->whereIn('status', ['approved', 'authorized'])
            ->get();

        // Só conta quando todo pagamento da venda já foi liberado.
        if ($pagamentos->isEmpty() || $pagamentos->contains(fn ($p) => ! $p->data_liberacao || $p->data_liberacao->isFuture())) {
            return null;
        }

        return [
            'em' => $pagamentos->max('data_liberacao'),
            'valor' => round((float) $pagamentos->sum(fn ($p) => (float) $p->liquido - (float) $p->reembolsado), 2),
            'fonte' => $fonte,
        ];
    }

    private function carteiraShopee(Order $order): ?array
    {
        $credito = $this->shopee[(string) $order->external_order_id] ?? null;
        if ($credito) {
            return ['em' => $credito['em'], 'valor' => round($credito['valor'], 2), 'fonte' => 'Carteira Shopee'];
        }

        // Sem a API (falhou ou não foi carregada): a carteira já gravada pela
        // conciliação da Shopee (shopee_carteira_lancamentos) também vale.
        if (! $order->external_order_id) {
            return null;
        }
        $linhas = ShopeeCarteiraLancamento::query()
            ->where('order_sn', $order->external_order_id)
            ->where('tipo', 'like', 'ESCROW_VERIFIED%')
            ->get(['valor', 'data']);

        return $linhas->isEmpty() ? null : [
            'em' => Carbon::parse($linhas->max('data')),
            'valor' => round((float) $linhas->sum('valor'), 2),
            'fonte' => 'Carteira Shopee (conciliação)',
        ];
    }

    private function site(Order $order): ?array
    {
        if ($mp = $this->mercadoPago($order, 'Mercado Pago do site')) {
            return $mp;
        }
        $pix = Payment::query()->where('order_id', $order->id)->where('method_type', 'pix')
            ->whereIn('status', [Payment::STATUS_CAPTURED, 'succeeded'])->latest('id')->first();

        return $pix ? ['em' => $pix->updated_at, 'valor' => round((float) $order->total, 2), 'fonte' => 'Pix do site'] : null;
    }
}
