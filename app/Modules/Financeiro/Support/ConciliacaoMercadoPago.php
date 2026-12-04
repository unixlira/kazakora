<?php

namespace App\Modules\Financeiro\Support;

use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Financeiro\Models\MercadoPagoPagamento;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\OrderChannelFee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Conciliação da conta do Mercado Pago (pedido 2026-10-11: "a mesma API do
 * Mercado Livre é a que retorna dados do Mercado Pago do KazaKora... pelo
 * número da transação do KazaKora você sabe diferenciar o que é do site do
 * que é do Mercado Livre").
 *
 * 1. baixar(): todos os pagamentos da conta no período (/v1/payments/search).
 *    Site = número da transação guardado em payments.mercadopago_payment_id;
 *    ML = order.type "mercadolibre" (order.id = pedido do ML); bônus do
 *    Flex = transferência "bonificaciones_flex".
 * 2. aplicar(): pra cada pedido, o que entrou de verdade (net_received_amount
 *    menos o que foi devolvido) vira a taxa real (source report): taxa =
 *    receita do pedido − líquido. Em setembro/2026 o ML ficava com ~29% da
 *    venda (comissão + frete cobrado do vendedor), e o sistema só via ~16%.
 *    Pedido com todos os pagamentos estornados sai da receita (estornado_em).
 */
class ConciliacaoMercadoPago
{
    private const API = 'https://api.mercadopago.com/v1/payments/search';

    /** Descrição do pagamento do frete que o comprador pagou à parte do produto. */
    public const FRETE_DO_COMPRADOR = 'marketplace_shipment';

    /** @return array{baixados: int, por_canal: array<string, int>} */
    public function baixar(Carbon $desde, Carbon $ate): array
    {
        $token = config('services.mercadopago.access_token');
        if (! $token) {
            throw new RuntimeException('MERCADOPAGO_ACCESS_TOKEN não configurado.');
        }

        $transacoesDoSite = Payment::query()->whereNotNull('mercadopago_payment_id')->pluck('order_id', 'mercadopago_payment_id');
        $baixados = 0;
        $porCanal = [];

        // Janelas de 7 dias: a busca do MP pagina por offset e fica lenta/instável em offsets altos.
        for ($inicio = $desde->copy(); $inicio->lt($ate); $inicio->addDays(7)) {
            $fim = $inicio->copy()->addDays(7)->min($ate);
            $offset = 0;

            do {
                $resposta = Http::withToken($token)->timeout(60)->retry(3, 2000)->get(self::API, [
                    'sort' => 'date_created',
                    'criteria' => 'asc',
                    'range' => 'date_created',
                    'begin_date' => $inicio->copy()->format('Y-m-d\TH:i:s.vP'),
                    'end_date' => $fim->copy()->format('Y-m-d\TH:i:s.vP'),
                    'limit' => 100,
                    'offset' => $offset,
                ]);

                if ($resposta->failed()) {
                    throw new RuntimeException('Mercado Pago recusou a busca de pagamentos: HTTP '.$resposta->status());
                }

                $resultados = $resposta->json('results') ?? [];
                foreach ($resultados as $pagamento) {
                    $canal = $this->guardar($pagamento, $transacoesDoSite);
                    $porCanal[$canal] = ($porCanal[$canal] ?? 0) + 1;
                    $baixados++;
                }

                $offset += 100;
                $total = (int) $resposta->json('paging.total', 0);
            } while ($resultados && $offset < $total);
        }

        return ['baixados' => $baixados, 'por_canal' => $porCanal];
    }

    /** @param Collection<string, int> $transacoesDoSite */
    private function guardar(array $p, Collection $transacoesDoSite): string
    {
        $id = (string) $p['id'];
        $ordem = $p['order'] ?? [];
        $descricao = (string) ($p['description'] ?? '');
        $orderId = null;
        $mlOrderId = null;

        if ($transacoesDoSite->has($id)) {
            $canal = MercadoPagoPagamento::CANAL_LOJA;
            $orderId = $transacoesDoSite->get($id);
        } elseif (($ordem['type'] ?? null) === 'mercadolibre' && ! empty($ordem['id'])) {
            $canal = MercadoPagoPagamento::CANAL_MERCADO_LIVRE;
            $mlOrderId = (string) $ordem['id'];
            $orderId = $descricao === self::FRETE_DO_COMPRADOR
                // Frete do comprador pago à parte: o "pedido" do MP é o envio do ML.
                ? $this->pedidoDoEnvio($mlOrderId)
                : $this->pedidoDoPagamentoMl($mlOrderId, $id, (float) ($p['transaction_amount'] ?? 0));
        } elseif (($pedidoDoSite = $this->pedidoDoSitePelaReferencia($p['external_reference'] ?? null)) !== null) {
            // Cartão do site (auditoria de 02/12/2026): o checkout guarda o
            // número da ORDEM do Mercado Pago (PAY01...) e não o do
            // pagamento, então a busca não achava a transação e o pagamento
            // caía em "outro", sem taxa. A referência externa é nossa
            // ("order-{pedido}-payment-N"), igual no Pix, cartão e boleto.
            $canal = MercadoPagoPagamento::CANAL_LOJA;
            $orderId = $pedidoDoSite;
        } elseif (($p['operation_type'] ?? null) === 'money_transfer' && str_starts_with($descricao, 'bonificaciones')) {
            $canal = MercadoPagoPagamento::CANAL_BONIFICACAO;
        } else {
            $canal = MercadoPagoPagamento::CANAL_OUTRO;
        }

        $data = fn ($valor) => $valor ? Carbon::parse($valor)->setTimezone(config('app.timezone')) : null;

        MercadoPagoPagamento::query()->updateOrCreate(['mp_payment_id' => $id], [
            'data_criacao' => $data($p['date_created'] ?? null),
            'data_aprovacao' => $data($p['date_approved'] ?? null),
            'data_liberacao' => $data($p['money_release_date'] ?? null),
            'status_liberacao' => isset($p['money_release_status']) ? mb_substr((string) $p['money_release_status'], 0, 20) : null,
            'status' => (string) ($p['status'] ?? ''),
            'status_detalhe' => isset($p['status_detail']) ? mb_substr((string) $p['status_detail'], 0, 60) : null,
            'tipo_operacao' => $p['operation_type'] ?? null,
            'canal' => $canal,
            'ml_order_id' => $mlOrderId,
            'envio_id' => match (true) {
                $descricao === self::FRETE_DO_COMPRADOR => $mlOrderId,
                $canal === MercadoPagoPagamento::CANAL_BONIFICACAO => self::envioDaBonificacao($p),
                default => $this->envioDaCobranca($p),
            },
            'referencia_externa' => isset($p['external_reference']) ? mb_substr((string) $p['external_reference'], 0, 120) : null,
            'descricao' => mb_substr($descricao, 0, 190) ?: null,
            'meio_pagamento' => $p['payment_method_id'] ?? null,
            'valor' => round((float) ($p['transaction_amount'] ?? 0), 2),
            'liquido' => round((float) ($p['transaction_details']['net_received_amount'] ?? 0), 2),
            'reembolsado' => round((float) ($p['transaction_amount_refunded'] ?? 0), 2),
            'frete_mp' => $this->cobrado($p, fn ($c) => ($c['type'] ?? null) === 'shipping'),
            'cupom_mp' => $this->cobrado($p, fn ($c) => ($c['type'] ?? null) === 'coupon'),
            'tarifa_ml' => $this->cobrado($p, fn ($c) => ($c['name'] ?? null) === 'ml_sale_fee'),
            'custo_mp' => $this->cobrado($p, fn ($c) => ($c['name'] ?? null) === 'mp_processing_fee'),
            'outras_tarifas' => $this->cobrado($p, fn ($c) => self::outraTarifa($c)),
            'outras_tarifas_nomes' => $this->nomesDasOutras($id, $p),
            'frete_comprador' => round((float) ($p['shipping_amount'] ?? 0), 2),
            'cobrancas_devolvidas' => $this->devolvido($p),
            'order_id' => $orderId,
        ]);

        return $canal;
    }

    /** @var array<string, array<string, int>> pack_id => [mp_payment_id => order_id] */
    private array $pagamentosDoPacote = [];

    /**
     * Pedido do ML de um pagamento do MP. No carrinho (order.id do MP = pack_id)
     * cada pedido tem o PRÓPRIO pagamento, com as próprias cobranças (03/12/2026,
     * pacote 2000016422602059: o alicate recebeu 25,50 e o limpador 7,84, com os
     * 20,80 de frete só no pagamento do limpador). Antes o pagamento ia para o
     * primeiro pedido do carrinho e o líquido era rateado pela receita.
     * Liga pelo pagamento listado em /orders/{id} do ML; sem API, pelo valor
     * quando só um pedido do carrinho tem aquele valor.
     */
    private function pedidoDoPagamentoMl(string $mlOrderId, string $mpPaymentId, float $valor): ?int
    {
        $doCarrinho = Order::query()
            ->where('origin', Order::ORIGIN_MERCADO_LIVRE)
            ->where(fn ($q) => $q->where('external_order_id', $mlOrderId)->orWhere('channel_pack_id', $mlOrderId))
            ->orderBy('id')
            ->get(['id', 'external_order_id', 'subtotal', 'total']);

        if ($doCarrinho->count() <= 1) {
            return $doCarrinho->first()?->id;
        }

        if (! array_key_exists($mlOrderId, $this->pagamentosDoPacote)) {
            $mapa = [];
            try {
                $ml = app(\App\Services\MercadoLivre\MercadoLivreClient::class);
                foreach ($doCarrinho as $pedido) {
                    foreach (($ml->get('/orders/'.$pedido->external_order_id)['payments'] ?? []) as $pagamento) {
                        if (! empty($pagamento['id'])) {
                            $mapa[(string) $pagamento['id']] = (int) $pedido->id;
                        }
                    }
                }
            } catch (\Throwable $e) {
                report($e);
            }
            $this->pagamentosDoPacote[$mlOrderId] = $mapa;
        }

        if (isset($this->pagamentosDoPacote[$mlOrderId][$mpPaymentId])) {
            return $this->pagamentosDoPacote[$mlOrderId][$mpPaymentId];
        }

        $mesmoValor = $doCarrinho->filter(fn ($o) => abs((float) $o->total - $valor) < 0.01 || abs((float) $o->subtotal - $valor) < 0.01);

        return $mesmoValor->count() === 1 ? (int) $mesmoValor->first()->id : (int) $doCarrinho->first()->id;
    }

    /**
     * Soma do que o MP cobrou da loja (charges_details do vendedor) num tipo
     * de cobrança, já tirando o que foi devolvido. Null quando o pagamento
     * não traz o detalhe (pagamentos antigos ou de outra natureza).
     *
     * @param  array<string, mixed>  $p
     */
    private function cobrado(array $p, callable $filtro): ?float
    {
        if (! isset($p['charges_details']) || ! is_array($p['charges_details'])) {
            return null;
        }

        return round((float) collect($p['charges_details'])
            ->filter(fn ($c) => ($c['accounts']['from'] ?? null) === 'collector' && $filtro($c))
            ->sum(fn ($c) => (float) ($c['amounts']['original'] ?? 0) - (float) ($c['amounts']['refunded'] ?? 0)), 2);
    }

    /**
     * Cobrança da loja sem nome conhecido. O financing_fee fica de fora: o
     * comprador paga o mesmo valor de volta (financing_transfer, payer →
     * collector), e o líquido dele é zero.
     *
     * @param  array<string, mixed>  $c
     */
    private static function outraTarifa(array $c): bool
    {
        $nome = (string) ($c['name'] ?? '');

        return ! in_array($nome, ['ml_sale_fee', 'mp_processing_fee', 'financing_fee'], true)
            && ($c['type'] ?? null) !== 'coupon'
            && ($c['type'] ?? null) !== 'shipping'
            && ! str_starts_with($nome, 'shp_');
    }

    /** Nomes das cobranças sem nome conhecido (vão para o log, para ganharem linha própria). */
    private function nomesDasOutras(string $id, array $p): ?string
    {
        $nomes = collect($p['charges_details'] ?? [])
            ->filter(fn ($c) => is_array($c) && ($c['accounts']['from'] ?? null) === 'collector' && self::outraTarifa($c))
            ->pluck('name')->filter()->unique()->values();
        if ($nomes->isEmpty()) {
            return null;
        }
        Log::info('Mercado Pago: cobrança sem linha própria no pagamento '.$id, ['nomes' => $nomes->all()]);

        return mb_substr($nomes->implode(', '), 0, 190);
    }

    /**
     * Busca na hora os pagamentos de um pedido do ML (e do pacote dele) em
     * GET /v1/payments/{id} e grava a taxa real. Chamado na entrada do pedido
     * (webhook do ML); a conciliação da madrugada vira só conferência.
     *
     * @return int pagamentos gravados (0 = o ML ainda não informou nenhum)
     */
    public function atualizarPedidoMl(Order $pedido): int
    {
        $token = config('services.mercadopago.access_token');
        if (! $token || $pedido->origin !== Order::ORIGIN_MERCADO_LIVRE) {
            return 0;
        }

        $pacote = $pedido->channel_pack_id
            ? Order::query()->where('origin', Order::ORIGIN_MERCADO_LIVRE)->where('channel_pack_id', $pedido->channel_pack_id)->orderBy('id')->get()
            : collect([$pedido]);
        if ($pacote->isEmpty()) {
            $pacote = collect([$pedido]);
        }

        $ml = app(\App\Services\MercadoLivre\MercadoLivreClient::class);
        $gravados = 0;
        foreach ($pacote as $o) {
            $ids = collect($ml->get('/orders/'.$o->external_order_id)['payments'] ?? [])->pluck('id')->filter()->map(fn ($v) => (string) $v);
            foreach ($ids as $id) {
                $resposta = Http::withToken($token)->timeout(30)->retry(2, 1000, throw: false)->get('https://api.mercadopago.com/v1/payments/'.$id);
                if ($resposta->failed()) {
                    throw new RuntimeException("Mercado Pago recusou o pagamento {$id}: HTTP ".$resposta->status());
                }
                $this->pagamentosDoPacote[(string) ($resposta->json('order.id') ?? $o->external_order_id)][$id] = (int) $o->id;
                $this->guardar($resposta->json(), collect());
                $gravados++;
            }
        }

        if ($gravados > 0) {
            $resumo = ['taxas' => 0, 'estornos' => 0, 'desfeitos' => 0, 'manuais' => 0, 'taxa_antes' => 0.0, 'taxa_depois' => 0.0, 'divergencias' => []];
            $pacote = Order::query()->with(['channelFee', 'channelShipment'])->whereIn('id', $pacote->pluck('id'))->orderBy('id')->get();
            $this->aplicarMl($pacote, MercadoPagoPagamento::query()->whereIn('order_id', $pacote->pluck('id'))->get(), false, $resumo);
        }

        return $gravados;
    }

    /**
     * Cobranças da loja (tarifa, frete, financiamento) que o MP devolveu. O
     * reembolso bruto do pagamento (transaction_amount_refunded) não as
     * desconta: no pedido #3459 o ML devolveu os 15,05 de frete sem
     * reembolsar nada do comprador e o razão creditou 15,05.
     *
     * @param  array<string, mixed>  $p
     */
    private function devolvido(array $p): ?float
    {
        if (! isset($p['charges_details']) || ! is_array($p['charges_details'])) {
            return null;
        }

        return round((float) collect($p['charges_details'])
            ->filter(fn ($c) => ($c['accounts']['from'] ?? null) === 'collector')
            ->sum(fn ($c) => (float) ($c['amounts']['refunded'] ?? 0)), 2);
    }

    /** Envio do ML da cobrança de frete do pagamento (charges_details tipo shipping). */
    private function envioDaCobranca(array $p): ?string
    {
        $envio = collect($p['charges_details'] ?? [])
            ->first(fn ($c) => ($c['type'] ?? null) === 'shipping' && ! empty($c['metadata']['shipment_id']));

        return $envio ? (string) $envio['metadata']['shipment_id'] : null;
    }

    /**
     * Envio do ML a que o bônus do Flex ("bonificaciones_flex") se refere
     * (04/12/2026, venda 2000019953175062: o ML creditou R$ 1,09 à parte, no
     * pagamento 193012646408, e o detalhe do pedido não mostrava). O MP
     * informa em point_of_interaction.transaction_data, reference_type
     * "shipment"; o pedido sai de channel_shipments. Sem a referência, null.
     *
     * @param  array<string, mixed>  $p
     */
    public static function envioDaBonificacao(array $p): ?string
    {
        $dados = $p['point_of_interaction']['transaction_data'] ?? null;
        if (! is_array($dados) || ($dados['reference_type'] ?? null) !== 'shipment' || empty($dados['reference_id'])) {
            return null;
        }

        return mb_substr((string) $dados['reference_id'], 0, 30);
    }

    /** Pedido do ML pelo número do envio (channel_shipments). */
    private function pedidoDoEnvio(string $envio): ?int
    {
        $id = ChannelShipment::query()
            ->join('orders', 'orders.id', '=', 'channel_shipments.order_id')
            ->where('orders.origin', Order::ORIGIN_MERCADO_LIVRE)
            ->where('channel_shipments.external_shipment_id', $envio)
            ->orderBy('orders.id')
            ->value('orders.id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * O que o Mercado Livre paga por uma venda (ou carrinho), auditoria de
     * 03/12/2026, conferida contra o razão do MP em 286 de 286 vendas
     * liberadas de out a dez/2026:
     *
     *  - LIBERADO (todos os pagamentos aprovados, liberados e no razão): a
     *    soma do razão dos pagamentos e do frete do comprador creditado à
     *    parte. É o dinheiro que entrou, com reembolso de tarifa/frete e
     *    mediação.
     *  - A LIBERAR: o líquido de cada pagamento − o reembolsado + as
     *    cobranças devolvidas (#3459: frete de 15,05 devolvido), mais o frete
     *    do comprador pago à parte quando o pagamento TEM a cobrança de envio
     *    (#5019: 20,35 + 19,99 = 40,34, o "Total a receber" do MP). Sem
     *    cobrança de envio no pagamento, o ML desconta o frete na liberação
     *    (#4003: 23,32 − 6,95 = 16,37), então sai o frete da API do ML; no
     *    Flex não há desconto (#2853: liberou 37,66 com frete da API 9,99) e o
     *    frete do comprador pago à parte nunca é creditado (#4003: 38,99).
     *
     * @param  Collection<int, MercadoPagoPagamento>  $pagamentos  do pedido/carrinho, inclusive o frete à parte
     * @param  Collection<int, Order>  $pedidos
     * @return array{liquido: float, liquidado: bool, frete_creditado: float, frete_descontado: float, frete_loja: float}
     */
    private function repasseMl(Collection $pagamentos, Collection $pedidos): array
    {
        $fretes = $pagamentos->filter(fn ($p) => $p->descricao === self::FRETE_DO_COMPRADOR);
        $principais = $pagamentos->reject(fn ($p) => $p->descricao === self::FRETE_DO_COMPRADOR)
            ->filter(fn ($p) => in_array($p->status, MercadoPagoPagamento::STATUS_VALIDOS, true));

        $comCobrancaDeEnvio = $principais->contains(fn ($p) => $p->envio_id !== null || (float) ($p->frete_mp ?? 0) > 0);
        $flex = $pedidos->isNotEmpty() && $pedidos->every(fn ($o) => $o->channelShipment?->shipping_method === 'self_service');
        $freteApi = round((float) $pedidos->sum(fn ($o) => (float) ($o->channelFee?->shipping_fee ?? 0)), 2);
        // Frete que a loja pagou de fato: a cobrança de envio do pagamento menos o
        // frete do comprador creditado; sem cobrança, o da API (descontado na
        // liberação); no Flex, nenhum (a entrega é paga à parte, linha Flex).
        // O frete que o comprador pagou DENTRO do pagamento (shipping_amount,
        // #2876: cobrança 73,64, comprador 51,99, loja 21,65) também abate.
        $doComprador = round((float) $principais->sum(fn ($p) => (float) ($p->frete_comprador ?? 0)), 2);
        $freteDaLoja = fn (float $creditado) => $comCobrancaDeEnvio
            ? round(max(0.0, (float) $principais->sum(fn ($p) => (float) ($p->frete_mp ?? 0)) - $creditado - $doComprador), 2)
            : ($flex ? 0.0 : $freteApi);

        $razao = LiberacoesMercadoPago::liquidoPorPagamento($pagamentos->pluck('mp_payment_id'));
        $liberado = $principais->isNotEmpty() && $principais->every(fn ($p) => $p->status === 'approved'
            && ($p->status_liberacao === 'released' || ($p->status_liberacao === null && $p->data_liberacao && $p->data_liberacao->isPast()))
            && array_key_exists((string) $p->mp_payment_id, $razao));

        if ($liberado) {
            $doFrete = round((float) $fretes->sum(fn ($p) => $razao[(string) $p->mp_payment_id] ?? 0), 2);

            return [
                'liquido' => round((float) $principais->sum(fn ($p) => $razao[(string) $p->mp_payment_id]) + $doFrete, 2),
                'liquidado' => true,
                'frete_creditado' => $doFrete,
                'frete_descontado' => 0.0,
                'frete_loja' => $freteDaLoja($doFrete),
            ];
        }

        $liquido = (float) $principais->sum(fn ($p) => (float) $p->liquido - (float) $p->reembolsado + (float) ($p->cobrancas_devolvidas ?? 0));
        $creditado = $comCobrancaDeEnvio
            ? round((float) $fretes->whereIn('status', ['approved', 'refunded'])->sum(fn ($p) => (float) $p->valor - (float) $p->reembolsado), 2)
            : 0.0;
        $descontado = ! $comCobrancaDeEnvio && ! $flex ? $freteApi : 0.0;

        return [
            'liquido' => round($liquido + $creditado - $descontado, 2),
            'liquidado' => false,
            'frete_creditado' => $creditado,
            'frete_descontado' => $descontado,
            'frete_loja' => $freteDaLoja($creditado),
        ];
    }

    /**
     * Pedido do site pela referência externa que o próprio checkout manda ao
     * Mercado Pago ("order-123-payment-1", "order-123-novo-pix-..."). Só vale
     * pedido que existe e é do site (origin loja: KazaKora, FerraKora, Beauty
     * Kora); qualquer outra coisa continua "outro".
     */
    private function pedidoDoSitePelaReferencia(mixed $referencia): ?int
    {
        if (! is_string($referencia) || ! preg_match('/^order-(\d+)-/', $referencia, $m)) {
            return null;
        }

        $id = Order::query()->whereKey((int) $m[1])->where('origin', Order::ORIGIN_STORE)->value('id');

        return $id !== null ? (int) $id : null;
    }

    /**
     * Grava a taxa real e os estornos dos pedidos com pagamento no período.
     *
     * @return array{taxas: int, estornos: int, desfeitos: int, manuais: int, taxa_antes: float, taxa_depois: float, divergencias: list<string>}
     */
    public function aplicar(Carbon $desde, Carbon $ate, bool $seco = false): array
    {
        $resumo = ['taxas' => 0, 'estornos' => 0, 'desfeitos' => 0, 'manuais' => 0, 'taxa_antes' => 0.0, 'taxa_depois' => 0.0, 'divergencias' => []];

        $pagamentos = MercadoPagoPagamento::query()
            ->whereIn('canal', [MercadoPagoPagamento::CANAL_LOJA, MercadoPagoPagamento::CANAL_MERCADO_LIVRE])
            ->whereNotNull('order_id')
            ->whereIn('order_id', MercadoPagoPagamento::query()->select('order_id')->whereNotNull('order_id')
                ->where('data_criacao', '>=', $desde)->where('data_criacao', '<', $ate))
            ->get()
            ->groupBy('order_id');

        $pedidos = Order::query()->with(['channelFee', 'channelShipment'])->whereIn('id', $pagamentos->keys())->get()->keyBy('id');
        $feitos = [];

        foreach ($pagamentos as $orderId => $doPedido) {
            $pedido = $pedidos->get($orderId);
            if (! $pedido || isset($feitos[$pedido->id])) {
                continue;
            }

            if ($pedido->origin === Order::ORIGIN_MERCADO_LIVRE) {
                // Carrinho do ML: o pagamento é do pacote (order.id do MP = pack_id) e o
                // líquido é dividido pela receita de cada pedido.
                $pacote = $pedido->channel_pack_id
                    ? Order::query()->with(['channelFee', 'channelShipment'])->where('origin', Order::ORIGIN_MERCADO_LIVRE)->where('channel_pack_id', $pedido->channel_pack_id)->orderBy('id')->get()
                    : collect([$pedido]);
                if ($pacote->count() < 1) {
                    $pacote = collect([$pedido]);
                }
                foreach ($pacote as $o) {
                    $feitos[$o->id] = true;
                }
                $doGrupo = $pacote->count() > 1
                    ? MercadoPagoPagamento::query()->whereIn('order_id', $pacote->pluck('id'))->get()
                    : $doPedido;
                $this->aplicarMl($pacote, $doGrupo, $seco, $resumo);

                continue;
            }

            $validos = $doPedido->filter(fn ($p) => in_array($p->status, MercadoPagoPagamento::STATUS_VALIDOS, true));
            $estornados = $doPedido->filter(fn ($p) => in_array($p->status, MercadoPagoPagamento::STATUS_ESTORNO, true));

            if ($validos->isEmpty()) {
                $this->marcarEstorno($pedido, $estornados, $seco, $resumo);

                continue;
            }
            $this->desfazerEstorno($pedido, $seco, $resumo);

            $atual = $pedido->channelFee;
            if ($atual?->source === OrderChannelFee::SOURCE_MANUAL) {
                $resumo['manuais']++;

                continue;
            }

            // Site: a taxa é só a do MP (o cliente pagou frete/desconto à parte).
            $liquido = round((float) $validos->sum(fn ($p) => (float) $p->liquido - (float) $p->reembolsado), 2);
            $bruto = round((float) $validos->sum('valor'), 2);
            $taxa = round($bruto - $liquido, 2);

            $resumo['taxa_antes'] += (float) ($atual?->fee_amount ?? 0);
            $resumo['taxa_depois'] += $taxa;
            $resumo['taxas']++;

            if ($seco) {
                continue;
            }

            OrderChannelFee::query()->updateOrCreate(['order_id' => $pedido->id], [
                'channel' => $pedido->origin,
                'gross_amount' => $pedido->subtotal,
                'fee_amount' => $taxa,
                'payout_amount' => $liquido,
                'breakdown' => [
                    'fonte' => 'mercado_pago',
                    'pagamentos' => $validos->pluck('mp_payment_id')->values()->all(),
                    'bruto_mp' => $bruto,
                    'liquido_mp' => $liquido,
                    'liquido' => $liquido,
                ],
                'source' => OrderChannelFee::SOURCE_REPORT,
                'computed_at' => now(),
            ]);
        }

        $resumo['taxa_antes'] = round($resumo['taxa_antes'], 2);
        $resumo['taxa_depois'] = round($resumo['taxa_depois'], 2);

        return $resumo;
    }

    /** Venda devolvida por inteiro: nada ficou na conta. */
    private function marcarEstorno(Order $pedido, Collection $estornados, bool $seco, array &$resumo): void
    {
        if ($estornados->isEmpty() || $pedido->estornado_em) {
            return;
        }
        $resumo['estornos']++;
        if (in_array($pedido->status, [Order::STATUS_PAID, Order::STATUS_SHIPPED, Order::STATUS_COMPLETED], true)) {
            $resumo['divergencias'][] = "#{$pedido->id} ({$pedido->origin} {$pedido->external_order_id}) está \"{$pedido->status}\" no sistema, mas foi estornado no Mercado Pago (R$ ".number_format((float) $estornados->sum('valor'), 2, ',', '.').')';
        }
        if (! $seco) {
            $pedido->forceFill(['estornado_em' => now(), 'estorno_origem' => 'mercado_pago'])->save();
        }
    }

    /** Estorno marcado antes, mas o pagamento voltou a valer (mediação ganha). */
    private function desfazerEstorno(Order $pedido, bool $seco, array &$resumo): void
    {
        if ($pedido->estornado_em && $pedido->estorno_origem === 'mercado_pago') {
            $resumo['desfeitos']++;
            if (! $seco) {
                $pedido->forceFill(['estornado_em' => null, 'estorno_origem' => null])->save();
            }
        }
    }

    /**
     * Venda do ML (um pedido ou um carrinho): repasse pelo repasseMl(),
     * dividido pela receita de cada pedido no carrinho.
     *
     * @param  Collection<int, Order>  $pacote
     * @param  Collection<int, MercadoPagoPagamento>  $pagamentos
     */
    private function aplicarMl(Collection $pacote, Collection $pagamentos, bool $seco, array &$resumo): void
    {
        $principais = $pagamentos->reject(fn ($p) => $p->descricao === self::FRETE_DO_COMPRADOR);
        $validos = $principais->filter(fn ($p) => in_array($p->status, MercadoPagoPagamento::STATUS_VALIDOS, true));
        $estornados = $principais->filter(fn ($p) => in_array($p->status, MercadoPagoPagamento::STATUS_ESTORNO, true));

        if ($validos->isEmpty()) {
            foreach ($pacote as $pedido) {
                $this->marcarEstorno($pedido, $estornados, $seco, $resumo);
            }

            return;
        }
        foreach ($pacote as $pedido) {
            $this->desfazerEstorno($pedido, $seco, $resumo);
        }

        $receitaTotal = (float) $pacote->sum('subtotal');
        if ($receitaTotal <= 0) {
            return;
        }
        $repasse = $this->repasseMl($pagamentos, $pacote);
        $cupom = $validos->contains(fn ($p) => $p->cupom_mp === null) ? null : round((float) $validos->sum('cupom_mp'), 2);
        $bruto = round((float) $validos->sum('valor'), 2);
        $restante = $repasse['liquido'];
        $porPedido = $pacote->count() > 1 ? $this->repassePorPedido($pacote, $validos, $repasse) : null;

        foreach ($pacote->values() as $i => $pedido) {
            if ($porPedido !== null) {
                // Carrinho com um pagamento por pedido: cada um com o seu.
                $parte = $porPedido[$pedido->id]['liquido'];
            } else {
                // Sem pagamento por pedido: rateio pela receita; o último leva o resto.
                $parte = $i === $pacote->count() - 1 ? round($restante, 2) : round($repasse['liquido'] * (float) $pedido->subtotal / $receitaTotal, 2);
                $restante -= $parte;
            }

            if ($pedido->channelFee?->source === OrderChannelFee::SOURCE_MANUAL) {
                $resumo['manuais']++;

                continue;
            }
            $taxa = round((float) $pedido->subtotal - $parte, 2);
            $resumo['taxa_antes'] += (float) ($pedido->channelFee?->fee_amount ?? 0);
            $resumo['taxa_depois'] += $taxa;
            $resumo['taxas']++;
            if ($seco) {
                continue;
            }
            $atual = $pedido->channelFee;
            $linhas = $this->cobrancasDe($porPedido !== null ? $validos->where('order_id', $pedido->id) : $validos, $pedido);
            if ($linhas && $linhas['divergencia'] !== null) {
                $resumo['divergencias'][] = "#{$pedido->id} (ML {$pedido->external_order_id}): preço − cobranças do MP difere do líquido em R$ ".number_format($linhas['divergencia'], 2, ',', '.');
            }
            OrderChannelFee::query()->updateOrCreate(['order_id' => $pedido->id], [
                'channel' => $pedido->origin,
                'gross_amount' => $pedido->subtotal,
                'fee_amount' => $taxa,
                'payout_amount' => $parte,
                ...($linhas ? ['commission_fee' => round($linhas['tarifa_ml'] + $linhas['custo_mp'] + $linhas['outras'], 2), 'seller_discount' => $linhas['cupom'], 'service_fee' => 0.0] : []),
                ...($cupom !== null && $pacote->count() === 1 ? ['seller_discount' => $cupom] : []),
                ...($pacote->count() === 1 ? ['shipping_fee' => $repasse['frete_loja']] : []),
                ...($porPedido !== null ? [
                    'shipping_fee' => $porPedido[$pedido->id]['frete_loja'],
                    ...($porPedido[$pedido->id]['cupom'] !== null ? ['seller_discount' => $porPedido[$pedido->id]['cupom']] : []),
                ] : []),
                'breakdown' => [
                    'fonte' => $repasse['liquidado'] ? 'razao_mercado_pago' : 'mercado_pago',
                    'liquidado' => $repasse['liquidado'],
                    'pagamentos' => $pagamentos->pluck('mp_payment_id')->values()->all(),
                    'bruto_mp' => $bruto,
                    'liquido_mp' => round((float) $validos->sum(fn ($p) => (float) $p->liquido - (float) $p->reembolsado), 2),
                    'liquido' => $repasse['liquido'],
                    'frete_comprador_creditado' => $repasse['frete_creditado'],
                    'frete_descontado_na_liberacao' => $repasse['frete_descontado'],
                    'frete_ml_api' => $atual?->breakdown['frete_ml_api'] ?? ($atual?->source === OrderChannelFee::SOURCE_API ? (float) $atual->shipping_fee : ($atual?->breakdown['frete_ml'] ?? null)),
                    'liberacao' => $validos->max('data_liberacao')?->toDateString(),
                    'status_liberacao' => $validos->pluck('status_liberacao')->filter()->unique()->implode(','),
                    ...($linhas ? ['cobrancas' => $linhas] : []),
                    ...($pacote->count() > 1 ? ['pacote' => $pedido->channel_pack_id, 'rateio' => $porPedido === null ? 'receita' : 'pagamento_do_pedido'] : []),
                    ...($porPedido !== null ? ['pagamentos_do_pedido' => $porPedido[$pedido->id]['pagamentos'], 'liquido_do_pedido_mp' => $porPedido[$pedido->id]['liquido_mp']] : []),
                ],
                'source' => OrderChannelFee::SOURCE_REPORT,
                'computed_at' => now(),
            ]);
        }
    }

    /**
     * Cobranças do MP de um pedido, linha a linha (charges_details da loja):
     * tarifa de venda do ML, custo de cobrança do MP, cupom, frete (shp_*) e
     * outras. Confere preço − cobranças = líquido (net_received_amount); se
     * não bater, a diferença vai para o log e para a marca "divergência".
     * Null quando algum pagamento não traz o detalhe.
     *
     * @param  Collection<int, MercadoPagoPagamento>  $ps
     * @return array{tarifa_ml: float, custo_mp: float, cupom: float, frete: float, outras: float, outras_nomes: ?string, comissao: float, bruto: float, liquido: float, divergencia: ?float}|null
     */
    private function cobrancasDe(Collection $ps, Order $pedido): ?array
    {
        if ($ps->isEmpty() || $ps->contains(fn ($p) => $p->tarifa_ml === null || $p->custo_mp === null)) {
            return null;
        }
        $soma = fn (string $campo) => round((float) $ps->sum(fn ($p) => (float) ($p->{$campo} ?? 0)), 2);
        $l = [
            'tarifa_ml' => $soma('tarifa_ml'),
            'custo_mp' => $soma('custo_mp'),
            'cupom' => $soma('cupom_mp'),
            'frete' => $soma('frete_mp'),
            'outras' => $soma('outras_tarifas'),
            'outras_nomes' => $ps->pluck('outras_tarifas_nomes')->filter()->unique()->implode(', ') ?: null,
            'bruto' => $soma('valor'),
            'liquido' => $soma('liquido'),
        ];
        $l['comissao'] = round($l['tarifa_ml'] + $l['custo_mp'] + $l['cupom'] + $l['outras'], 2);
        $diferenca = round($l['bruto'] - $l['comissao'] - $l['frete'] - $l['liquido'], 2);
        // O frete que o comprador pagou dentro do pagamento entra no líquido.
        $diferenca = round($diferenca + $soma('frete_comprador'), 2);
        $l['divergencia'] = abs($diferenca) > 0.01 ? $diferenca : null;
        if ($l['divergencia'] !== null) {
            Log::warning('Mercado Pago: preço − cobranças ≠ líquido', ['pedido' => $pedido->id, 'ml' => $pedido->external_order_id, 'diferenca' => $diferenca, 'cobrancas' => $l]);
        }

        return $l;
    }

    /**
     * Repasse de cada pedido de um carrinho em que cada pedido tem o próprio
     * pagamento: o líquido do pagamento do pedido (do razão, se liberado) e o
     * ajuste de frete do carrinho (frete do comprador creditado à parte ou frete
     * descontado na liberação) no pedido que carrega a cobrança de envio. Sem
     * cobrança de envio, o frete descontado vai para cada pedido pelo frete da
     * API dele. A soma fecha com o repasse do carrinho.
     *
     * @return array<int, array{liquido: float, liquido_mp: float, frete_loja: float, cupom: ?float, pagamentos: list<string>}>|null
     */
    private function repassePorPedido(Collection $pacote, Collection $validos, array $repasse): ?array
    {
        $ids = $pacote->pluck('id')->all();
        $doPedido = $validos->groupBy('order_id');
        if ($validos->contains(fn ($p) => ! in_array((int) $p->order_id, $ids, true))
            || collect($ids)->contains(fn ($id) => ! $doPedido->has($id))) {
            return null;   // algum pagamento ainda não ligado ao pedido certo: rateio
        }

        $razao = $repasse['liquidado'] ? LiberacoesMercadoPago::liquidoPorPagamento($validos->pluck('mp_payment_id')) : [];
        $bruto = fn (Collection $ps) => round((float) $ps->sum(fn ($p) => $repasse['liquidado']
            ? (float) ($razao[(string) $p->mp_payment_id] ?? 0)
            : (float) $p->liquido - (float) $p->reembolsado + (float) ($p->cobrancas_devolvidas ?? 0)), 2);

        $saida = [];
        foreach ($pacote as $pedido) {
            $ps = $doPedido->get($pedido->id);
            $saida[$pedido->id] = [
                'liquido' => $bruto($ps),
                'liquido_mp' => $bruto($ps),
                'frete_loja' => 0.0,
                'cupom' => $ps->contains(fn ($p) => $p->cupom_mp === null) ? null : round((float) $ps->sum('cupom_mp'), 2),
                'pagamentos' => $ps->pluck('mp_payment_id')->map(fn ($v) => (string) $v)->values()->all(),
            ];
        }

        $ajuste = round($repasse['liquido'] - array_sum(array_column($saida, 'liquido')), 2);
        $comEnvio = $pacote->first(fn ($o) => $doPedido->get($o->id)->contains(fn ($p) => (float) ($p->frete_mp ?? 0) > 0));

        if ($comEnvio) {
            $saida[$comEnvio->id]['liquido'] = round($saida[$comEnvio->id]['liquido'] + $ajuste, 2);
            $saida[$comEnvio->id]['frete_loja'] = $repasse['frete_loja'];
        } else {
            $freteApi = $pacote->mapWithKeys(fn ($o) => [$o->id => (float) ($o->channelFee?->shipping_fee ?? 0)]);
            $totalApi = (float) $freteApi->sum();
            $resto = $ajuste;
            foreach ($pacote->values() as $i => $pedido) {
                $parte = $i === $pacote->count() - 1 ? round($resto, 2)
                    : round($totalApi > 0 ? $ajuste * $freteApi[$pedido->id] / $totalApi : $ajuste / $pacote->count(), 2);
                $resto -= $parte;
                $saida[$pedido->id]['liquido'] = round($saida[$pedido->id]['liquido'] + $parte, 2);
                $saida[$pedido->id]['frete_loja'] = round(-$parte, 2) > 0 ? round(-$parte, 2) : 0.0;
            }
        }

        return $saida;
    }
}
