<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Admin\Support\Publicidade\PlataformaDeAnuncio;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Financeiro\Support\ConciliacaoShopee;
use App\Modules\Marketplace\Models\ChannelAdSpend;
use App\Modules\Marketplace\Models\CorreiosPrePostagem;
use App\Modules\Marketplace\Models\MarketplaceReturn;
use App\Modules\Marketplace\Models\MelhorEnvioEnvio;
use App\Modules\Marketplace\Models\OrderChannelFee;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Margem de contribuição — o que sobra no bolso de cada venda depois de
 * TODO custo variável dela (pedido explícito 2026-09-25: "o que vem pro
 * meu bolso limpinho"):
 *
 *   receita das vendas
 *   − custo dos produtos
 *   − taxa da plataforma (comissão)
 *   − frete pago pela loja (pré-postagem dos Correios e etiqueta do Melhor
 *     Envio menos o TURBO que o cliente do site pagou, Flex)
 *   − insumos (materiais lançados na tela Insumos)
 *   − ADS (Shopee/ML Ads e o GMV Max do TikTok, cobrado no extrato)
 *   = margem
 *   − imposto (Simples Nacional sobre o valor da nota)
 *   = lucro (lucro líquido: é o número que o painel e o Financeiro mostram)
 *
 * Antes cada tela fazia a sua conta: o painel inicial subtraía o frete que
 * o COMPRADOR paga, o KoraSync só tirava a taxa, e o Financeiro deixava a
 * Amazon zerada. As peças ficam aqui pra todas usarem a mesma definição.
 *
 * Auditoria de 12/11/2026 (pedido do Lira em 12/11/2026), lacunas fechadas:
 *  1. insumos: R$ por pedido (config loja.insumos_por_pedido, R$ 2,00) +
 *     lançamentos da tela Insumos (insumos_lancamentos);
 *  2. etiqueta do Melhor Envio (site desde 03/11) no frete, como os Correios;
 *  3. devolução concluída sai da venda efetiva (semDevolucao);
 *  4. Meta da FerraKora em channel_ad_spends com canal `ferrakora`
 *     (SyncChannelAdSpend), que já entra no ADS daqui.
 *
 * Revisão de 02/12/2026 (pedido do Lira, precificação da Zaio): o R$ 2,00
 * de embalagem por pedido saiu do lucro. O custo cadastrado do produto já
 * tem os insumos, então ele era descontado duas vezes. 'insumos_embalagem'
 * continua nas contas, sempre zero, para as telas antigas não quebrarem.
 * O R$ por pedido (insumosPorPedido) segue só nas calculadoras de preço.
 * ADS é só o gasto real (consumo do canal e GMV Max do extrato); os 10% de
 * ADS/afiliados da precificação são previsão e não entram aqui. Taxa, frete
 * e afiliado que o canal já tirou do repasse ficam só em order_channel_fees.
 */
class ContributionMargin
{
    public const REVENUE_STATUSES = [Order::STATUS_PAID, Order::STATUS_SHIPPED, Order::STATUS_COMPLETED];

    /**
     * Etiqueta do Melhor Envio que a loja já pagou (saldo da carteira): paga
     * ou gerada, e não cancelada. Pedido do Lira em 12/11/2026.
     */
    public const MELHOR_ENVIO_PAGAS = [MelhorEnvioEnvio::STATUS_PAGA, MelhorEnvioEnvio::STATUS_GERADA];

    /**
     * Receita de um pedido: o valor dos produtos (subtotal; no site, menos
     * os descontos da loja). O frete fica
     * de fora — na Shopee/ML/TikTok ele é pago pelo comprador direto à
     * logística do canal. EXCEÇÃO Amazon: pelo Bling ela sai pelos
     * Correios da própria loja (envio do vendedor), e o frete que o
     * comprador paga entra no repasse ao vendedor — então é receita, e o
     * custo dos Correios sai na linha de frete (postage_price).
     */
    public static function receitaSql(string $orders = 'orders'): string
    {
        // TikTok (2026-10-11): o subtotal é o preço CHEIO, antes do desconto
        // que a própria loja financia (ex.: R$ 239,90 com R$ 150 de desconto
        // do vendedor). Receita real = "Vendas líquidas dos produtos" do
        // demonstrativo; enquanto ele não chega, as vendas líquidas que o
        // TikTok prevê na tela Em espera (EmEsperaTikTok, 04/11/2026); sem
        // nenhum dos dois, o valor que o cliente pagou.
        $tiktok = "COALESCE((SELECT SUM(msd.product_net_sales) FROM marketplace_settlement_details msd"
            ." WHERE msd.channel = 'tiktok_shop' AND msd.transaction_type = 'Pedido' AND msd.external_order_id = {$orders}.external_order_id),"
            ." (SELECT MAX(ocf.gross_amount) FROM order_channel_fees ocf WHERE ocf.order_id = {$orders}.id AND ocf.source = '".OrderChannelFee::SOURCE_PREVISTO."'),"
            ." CASE WHEN {$orders}.total - COALESCE({$orders}.shipping_cost, 0) > 0 THEN {$orders}.total - COALESCE({$orders}.shipping_cost, 0) ELSE 0 END)";

        // Site (2026-10-12): os descontos são da própria loja (cupom, Pix e o
        // desconto da plataforma do frete embutido, todos em discount_amount),
        // então a receita é o que sobra dos produtos depois deles.
        $loja = "CASE WHEN {$orders}.subtotal - COALESCE({$orders}.discount_amount, 0) > 0"
            ." THEN {$orders}.subtotal - COALESCE({$orders}.discount_amount, 0) ELSE 0 END";

        return "(CASE WHEN {$orders}.origin = 'tiktok_shop' THEN {$tiktok}"
            ." WHEN {$orders}.origin = 'loja' THEN {$loja}"
            ." ELSE {$orders}.subtotal + CASE WHEN {$orders}.origin = 'amazon' THEN COALESCE({$orders}.shipping_cost, 0) ELSE 0 END END)";
    }

    /**
     * Custo dos produtos de uma linha. Produto vinculado: custo unitário
     * do cadastro × quantidade. Item sem produto: manual_cost_price, que
     * já é o TOTAL da linha (ver migration add_manual_cost_price e
     * CashFlowController::updateItemCost) — antes as somas multiplicavam
     * esse total pela quantidade de novo.
     */
    public static function custoSql(string $items = 'order_items', string $products = 'products'): string
    {
        return "COALESCE({$items}.quantity * {$products}.cost_price, {$items}.manual_cost_price, 0)";
    }

    /**
     * Frete que a LOJA pagou nos Correios: o preço cotado da pré-postagem
     * gerada pra cada pedido (CorreiosAutoShipping / menu Correios),
     * atribuído ao mês da venda. Agrupado por canal quando pedido.
     *
     * Melhor Envio (pedido do Lira em 12/11/2026): desde 03/11 o site envia
     * pelo Melhor Envio (melhor_envio_envios). O preço da etiqueta paga ou
     * gerada, não cancelada, entra aqui do mesmo jeito, no mês da venda.
     *
     * J3 (11/12/2026): pedido do site que saiu pela J3 (pós-paga) entra com o
     * custo fixo dela (channel_shipments.j3_custo_frete / J3_CUSTO_FRETE).
     *
     * @return float|array<string, float>
     */
    public static function correios(?Carbon $desde, ?Carbon $ate = null, bool $porCanal = false): float|array
    {
        $vendas = fn ($q) => $q
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->when($desde, fn ($q) => $q->where('orders.created_at', '>=', $desde))
            ->when($ate, fn ($q) => $q->where('orders.created_at', '<', $ate))
            ->tap(fn ($q) => self::semDevolucao($q));

        $etiquetas = [
            [fn () => $vendas(DB::table('correios_pre_postagens')
                ->join('orders', 'orders.id', '=', 'correios_pre_postagens.order_id')
                ->where('correios_pre_postagens.status', CorreiosPrePostagem::STATUS_GERADA)
                // Devolução (cliente → loja) não é frete de envio da venda.
                ->where('correios_pre_postagens.devolucao', false)), 'correios_pre_postagens.postage_price'],
            [fn () => $vendas(DB::table('melhor_envio_envios')
                ->join('orders', 'orders.id', '=', 'melhor_envio_envios.order_id')
                ->tap(fn ($q) => self::etiquetaMelhorEnvioPaga($q))), 'melhor_envio_envios.preco'],
            // J3 (pós-paga, 11/12/2026): custo fixo por pedido do site que saiu por ela.
            [fn () => $vendas(DB::table('channel_shipments')
                ->join('orders', 'orders.id', '=', 'channel_shipments.order_id')
                ->tap(fn ($q) => self::envioJ3DoSite($q))), self::custoJ3Sql()],
        ];

        $turbo = self::turboCobrado($desde, $ate);

        if (! $porCanal) {
            $total = 0.0;
            foreach ($etiquetas as [$query, $coluna]) {
                $total += (float) $query()->sum(DB::raw($coluna));
            }

            return round($total - array_sum($turbo), 2);
        }

        $total = [];
        foreach ($etiquetas as [$query, $coluna]) {
            $query()
                // Apelido próprio (canal_cm): a tabela channel_shipments da J3
                // tem coluna "channel" e o MariaDB agrupava por ela em vez do
                // apelido (erro 1055 em produção, 11/12/2026).
                ->selectRaw(Order::canalSql().' as canal_cm, COALESCE(SUM('.$coluna.'), 0) as total')
                ->groupBy('canal_cm')
                ->pluck('total', 'canal_cm')
                ->each(function ($valor, $canal) use (&$total) {
                    $total[$canal] = ($total[$canal] ?? 0.0) + (float) $valor;
                });
        }

        foreach ($total as $canal => $valor) {
            $total[$canal] = round($valor - ($turbo[$canal] ?? 0), 2);
        }

        return $total;
    }

    /**
     * Taxa do pagamento do site que a conciliação do Mercado Pago ainda não
     * trouxe (auditoria de 02/12/2026). Pedido pago no site sem linha em
     * order_channel_fees ficava com taxa ZERO no painel, e o card "Últimos
     * pedidos dos sites" (LucroPorPedido) já estimava: as duas telas não
     * batiam, e o pedido de hoje aparecia sem a taxa do gateway. Mesma
     * estimativa do card, pelo meio do pagamento aprovado: Pix 0,99%,
     * cartão 4,98%, boleto R$ 3,49. Some quando a taxa real chega
     * (mercadopago:conciliar, toda madrugada). Pedido sem pagamento aprovado
     * no gateway (lançado à mão, entrega em mãos sem cobrança) não tem taxa.
     *
     * @param  string|list<string>|null  $canal  canal de métrica ou lista (grupo)
     * @return array<int, array{canal: string, valor: float}> por pedido
     */
    public static function taxasEstimadasDoSite(Carbon $desde, Carbon $ate, string|array|null $canal = null): array
    {
        $pedidos = DB::table('orders')
            ->where('orders.origin', Order::ORIGIN_STORE)
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->when($canal !== null, fn ($q) => Order::filtrarCanal($q, $canal))
            ->tap(fn ($q) => self::semDevolucao($q))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('order_channel_fees')->whereColumn('order_channel_fees.order_id', 'orders.id'))
            ->selectRaw('orders.id, orders.total, '.Order::canalSql().' as canal')
            ->get();
        if ($pedidos->isEmpty()) {
            return [];
        }

        $meios = self::meiosDePagamento($pedidos->pluck('id')->all());
        $estimadas = [];
        foreach ($pedidos as $pedido) {
            $meio = $meios[(int) $pedido->id] ?? null;
            if ($meio === null) {
                continue;
            }
            $estimadas[(int) $pedido->id] = [
                'canal' => (string) $pedido->canal,
                'valor' => self::taxaEstimadaDoPagamento($meio, (float) $pedido->total),
            ];
        }

        return $estimadas;
    }

    /**
     * Meio do pagamento APROVADO de cada pedido (capturado ou autorizado).
     * Pedido sem pagamento aprovado fica de fora.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public static function meiosDePagamento(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('payments')
            ->whereIn('order_id', $ids)
            ->whereIn('status', [Payment::STATUS_CAPTURED, Payment::STATUS_AUTHORIZED, 'succeeded'])
            ->orderBy('id')
            ->get(['order_id', 'method_type'])
            ->groupBy('order_id')
            ->mapWithKeys(fn ($pagamentos, $orderId) => [(int) $orderId => (string) $pagamentos->first()->method_type])
            ->all();
    }

    /**
     * Taxa estimada do gateway: Pix e cartão pelas taxas das Ofertas do dia
     * (config/ofertas.php), boleto pela tarifa fixa. Meio desconhecido:
     * cartão (pior caso).
     */
    public static function taxaEstimadaDoPagamento(?string $meio, float $pago): float
    {
        return round(match ($meio) {
            Payment::METHOD_PIX => $pago * (float) config('ofertas.taxa_pix', 0.99) / 100,
            Payment::METHOD_BOLETO => (float) config('ofertas.taxa_boleto', 3.49),
            default => $pago * (float) config('ofertas.taxa_cartao', 4.98) / 100,
        }, 2);
    }

    /**
     * Taxas estimadas do site somadas por canal.
     *
     * @param  array<int, array{canal: string, valor: float}>  $estimadas
     * @return array<string, float>
     */
    private static function somarPorCanal(array $estimadas): array
    {
        $total = [];
        foreach ($estimadas as $linha) {
            $total[$linha['canal']] = round(($total[$linha['canal']] ?? 0.0) + $linha['valor'], 2);
        }

        return $total;
    }

    /** Filtro da etiqueta do Melhor Envio que a loja pagou (MELHOR_ENVIO_PAGAS). */
    public static function etiquetaMelhorEnvioPaga($query, string $tabela = 'melhor_envio_envios'): void
    {
        $query->whereIn("{$tabela}.status", self::MELHOR_ENVIO_PAGAS)
            ->whereNull("{$tabela}.cancelada_em")
            ->whereNotNull("{$tabela}.preco");
    }

    /** Filtro do envio do site que saiu pela J3 (rastreio da J3 no envio do site). */
    public static function envioJ3DoSite($query, string $tabela = 'channel_shipments'): void
    {
        $query->where("{$tabela}.channel", Order::ORIGIN_STORE)
            ->whereNotNull("{$tabela}.j3_tracking_number")
            ->where("{$tabela}.j3_tracking_number", '!=', '');
    }

    /**
     * Custo da J3 do envio: o gravado no envio ou, sem ele (rastreio colado
     * à mão), o J3_CUSTO_FRETE atual (J3FlexLabel::custoFrete()).
     */
    public static function custoJ3Sql(string $tabela = 'channel_shipments'): string
    {
        return "COALESCE({$tabela}.j3_custo_frete, ".number_format(J3FlexLabel::custoFrete(), 2, '.', '').')';
    }

    /**
     * Frete que o cliente do SITE pagou à parte (TURBO, 2026-10-12: o cliente
     * paga só a diferença SEDEX − PAC e a loja paga o SEDEX inteiro). O que o
     * cliente pagou NÃO é receita: abate o frete do pedido. Só de pedido com
     * pré-postagem gerada (ou etiqueta paga do Melhor Envio, pedido do Lira
     * em 12/11/2026), para o frete não ficar negativo antes da etiqueta.
     *
     * Auditoria de 02/12/2026: vale para todo frete cobrado do cliente do
     * site, não só o TURBO. O pedido #4562 ("Frete Grátis" com R$ 4,05 de
     * frete pago pelo cliente) tinha a etiqueta inteira como custo e os
     * R$ 4,05 recebidos em lugar nenhum. Nos marketplaces o frete do
     * comprador é do canal e não passa por aqui.
     *
     * @return array<string, float> por canal
     */
    public static function turboCobrado(?Carbon $desde, ?Carbon $ate = null): array
    {
        return DB::table('orders')
            ->where('orders.origin', Order::ORIGIN_STORE)
            ->where('orders.shipping_cost', '>', 0)
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->when($desde, fn ($q) => $q->where('orders.created_at', '>=', $desde))
            ->when($ate, fn ($q) => $q->where('orders.created_at', '<', $ate))
            ->where(fn ($comEtiqueta) => $comEtiqueta
                ->whereExists(fn ($q) => $q->from('correios_pre_postagens')
                    ->whereColumn('correios_pre_postagens.order_id', 'orders.id')
                    ->where('correios_pre_postagens.status', CorreiosPrePostagem::STATUS_GERADA)
                    ->where('correios_pre_postagens.devolucao', false))
                ->orWhereExists(fn ($q) => $q->from('melhor_envio_envios')
                    ->whereColumn('melhor_envio_envios.order_id', 'orders.id')
                    ->tap(fn ($me) => self::etiquetaMelhorEnvioPaga($me)))
                ->orWhereExists(fn ($q) => $q->from('channel_shipments')
                    ->whereColumn('channel_shipments.order_id', 'orders.id')
                    ->tap(fn ($j3) => self::envioJ3DoSite($j3))))
            ->tap(fn ($q) => self::semDevolucao($q))
            ->selectRaw(Order::canalSql().' as canal, COALESCE(SUM(orders.shipping_cost), 0) as total')
            ->groupBy('canal')
            ->pluck('total', 'canal')
            ->map(fn ($total) => (float) $total)
            ->all();
    }

    /**
     * R$ de insumos de embalagem por pedido (pedido do Lira em 12/11/2026).
     * Desde 02/12/2026 só as calculadoras de preço usam (Relâmpago, CPA): o
     * lucro não desconta mais, o custo cadastrado já tem os insumos.
     */
    public static function insumosPorPedido(): float
    {
        return max(0.0, (float) config('loja.insumos_por_pedido', 2.0));
    }

    /**
     * Pedidos que a loja embalou, por canal: venda efetiva (mesmos filtros
     * da receita), menos o Full do Mercado Livre (quem embala é o ML).
     *
     * @return array<string, int>
     */
    public static function pedidosEmbalados(Carbon $desde, Carbon $ate): array
    {
        return DB::table('orders')
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->tap(fn ($q) => self::semDevolucao($q))
            ->tap(fn ($q) => self::semFull($q))
            ->selectRaw(Order::canalSql().' as canal, COUNT(*) as pedidos')
            ->groupBy('canal')
            ->pluck('pedidos', 'canal')
            ->map(fn ($pedidos) => (int) $pedidos)
            ->all();
    }

    /**
     * Materiais de escritório e galpão lançados na tela Insumos (pedido do
     * Lira em 12/11/2026), pela data do lançamento.
     *
     * Embalagem não conta em dobro (decisão do Lira em 12/11/2026: "mantém os
     * 2 reais por pedido"): enquanto a embalagem por pedido estiver ligada
     * (loja.insumos_por_pedido > 0), o lançamento da categoria "embalagem"
     * fica só registrado na tela, como histórico do que foi comprado, e não
     * sai do lucro de novo. Com a embalagem por pedido desligada (0), entra.
     */
    public static function insumosLancados(Carbon $desde, Carbon $ate): float
    {
        if (! Schema::hasTable('insumos_lancamentos')) {
            return 0.0;
        }

        return round((float) DB::table('insumos_lancamentos')
            ->where('data', '>=', $desde->toDateString())
            ->where('data', '<', $ate->toDateString())
            ->when(self::insumosPorPedido() > 0, fn ($q) => $q->where('categoria', '!=', 'embalagem'))
            ->sum('valor'), 2);
    }

    /**
     * Lançamentos da tela Insumos repartidos entre os canais pelo número de
     * pedidos embalados no período (é custo da operação inteira, não de um
     * canal). O último canal leva o resto do arredondamento, então a soma é
     * exatamente insumosLancados(), e periodo() continua igual à soma de
     * porCanal(). Período sem pedido embalado: tudo no site (loja).
     *
     * @return array<string, float>
     */
    public static function insumosLancadosPorCanal(Carbon $desde, Carbon $ate, ?array $pedidos = null): array
    {
        $total = self::insumosLancados($desde, $ate);
        if ($total == 0.0) {
            return [];
        }

        $pedidos = array_filter($pedidos ?? self::pedidosEmbalados($desde, $ate));
        $soma = array_sum($pedidos);
        if ($soma <= 0) {
            return [Order::ORIGIN_STORE => $total];
        }

        ksort($pedidos);
        $rateio = [];
        $restante = $total;
        $canais = array_keys($pedidos);
        foreach ($canais as $i => $canal) {
            $parte = $i === count($canais) - 1 ? round($restante, 2) : round($total * $pedidos[$canal] / $soma, 2);
            $rateio[$canal] = $parte;
            $restante -= $parte;
        }

        return $rateio;
    }

    /** Tira o pedido do Full do ML (channel_shipments.shipping_method = fulfillment). */
    public static function semFull($query, string $orders = 'orders'): void
    {
        $query->whereNotExists(fn ($q) => $q->selectRaw('1')
            ->from('channel_shipments as cm_full')
            ->whereColumn('cm_full.order_id', "{$orders}.id")
            ->where('cm_full.shipping_method', MercadoLivreFull::LOGISTIC_TYPE));
    }

    /**
     * A conta inteira pra um intervalo [desde, ate) — usada no painel
     * inicial (hoje) e no KoraSync.
     *
     * 'insumos' = insumos_lancados (tela Insumos). 'insumos_embalagem' é
     * sempre 0 desde 02/12/2026 (o custo do produto já tem os insumos).
     *
     * @return array{receita: float, custo_produtos: float, taxas: float, frete: float, insumos: float, insumos_embalagem: float, insumos_lancados: float, ads: float, bonificacoes: float, margem: float, imposto: float, lucro: float}
     */
    public function periodo(Carbon $desde, Carbon $ate): array
    {
        $receita = round((float) Order::query()->vendaEfetiva()
            ->whereIn('status', self::REVENUE_STATUSES)
            ->where('created_at', '>=', $desde)
            ->where('created_at', '<', $ate)
            ->sum(DB::raw(self::receitaSql())), 2);

        $custo = round((float) DB::table('orders')
            ->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->tap(fn ($q) => self::semDevolucao($q))
            ->selectRaw('COALESCE(SUM('.self::custoSql().'), 0) as total')
            ->value('total'), 2);

        $taxas = round((float) OrderChannelFee::query()
            ->join('orders', 'orders.id', '=', 'order_channel_fees.order_id')
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->tap(fn ($q) => self::semDevolucao($q))
            ->sum('order_channel_fees.fee_amount') + array_sum(self::cobrancasSemPedido($desde, $ate))
            + array_sum(array_column(self::taxasEstimadasDoSite($desde, $ate), 'valor')), 2);

        $flex = app(FlexDeliveryService::class)->summaryForPeriod($desde, $ate->copy()->subSecond())['total'];
        $frete = round(self::correios($desde, $ate) + $flex, 2);
        $lancados = self::insumosLancados($desde, $ate);
        $insumos = $lancados;

        $bonificacoes = self::bonificacoes($desde, $ate);

        $ads = round((float) ChannelAdSpend::query()
            ->where('date', '>=', $desde->toDateString())
            ->where('date', '<', $ate->toDateString())
            ->sum('spend') + array_sum(self::adsDoExtrato($desde, $ate)), 2);

        $zaio = self::zaioNoPainel() ? round(array_sum(self::zaio($desde, $ate)), 2) : 0.0;
        $margem = round($receita - $custo - $taxas - $frete - $insumos - $ads + $bonificacoes - $zaio, 2);
        $imposto = round(array_sum(self::imposto($desde, $ate)), 2);

        return [
            'receita' => $receita,
            'custo_produtos' => $custo,
            'taxas' => $taxas,
            'frete' => $frete,
            'insumos' => $insumos,
            'insumos_embalagem' => 0.0,
            'insumos_lancados' => $lancados,
            'ads' => $ads,
            'bonificacoes' => $bonificacoes,
            'zaio' => $zaio,
            'margem' => $margem,
            'imposto' => $imposto,
            'lucro' => round($margem - $imposto, 2),
        ];
    }

    /**
     * A mesma conta de periodo(), separada por canal (auditoria 2026-10-11:
     * o Financeiro fazia uma conta própria por canal e não batia com o
     * painel nem com o e-mail). Flex e bônus do Flex ficam no Mercado Livre.
     *
     * Insumos: os lançamentos da tela Insumos são rateados pelos pedidos
     * embalados (insumosLancadosPorCanal). Embalagem por pedido não entra
     * desde 02/12/2026.
     *
     * @return array<string, array{pedidos: int, receita: float, custo_produtos: float, taxas: float, frete: float, insumos: float, insumos_embalagem: float, insumos_lancados: float, ads: float, bonificacoes: float, margem: float, imposto: float, lucro: float}>
     */
    public function porCanal(Carbon $desde, Carbon $ate): array
    {
        $vendas = fn () => DB::table('orders')
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->tap(fn ($q) => self::semDevolucao($q));

        $receita = $vendas()->selectRaw(Order::canalSql().' as canal, COUNT(*) as pedidos, COALESCE(SUM('.self::receitaSql().'), 0) as receita')
            ->groupBy('canal')->get()->keyBy('canal');
        $custo = $vendas()->join('order_items', 'order_items.order_id', '=', 'orders.id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->selectRaw(Order::canalSql().' as canal, COALESCE(SUM('.self::custoSql().'), 0) as total')
            ->groupBy('canal')->pluck('total', 'canal');
        $taxas = $vendas()->join('order_channel_fees', 'order_channel_fees.order_id', '=', 'orders.id')
            ->selectRaw(Order::canalSql().' as canal, COALESCE(SUM(order_channel_fees.fee_amount), 0) as total')
            ->groupBy('canal')->pluck('total', 'canal');
        $cobrancas = self::cobrancasSemPedido($desde, $ate);
        foreach (self::somarPorCanal(self::taxasEstimadasDoSite($desde, $ate)) as $canalSite => $estimada) {
            $cobrancas[$canalSite] = round(($cobrancas[$canalSite] ?? 0.0) + $estimada, 2);
        }
        $correios = self::correios($desde, $ate, porCanal: true);
        $lancados = self::insumosLancadosPorCanal($desde, $ate);
        $ads = ChannelAdSpend::query()
            ->where('date', '>=', $desde->toDateString())
            ->where('date', '<', $ate->toDateString())
            ->selectRaw('channel, COALESCE(SUM(spend), 0) as total')
            ->groupBy('channel')->pluck('total', 'channel');
        // Meta Ads (2026-10-31): anúncio do site, não é origem de pedido.
        if (isset($ads[PlataformaDeAnuncio::META])) {
            $ads[Order::ORIGIN_STORE] = (float) ($ads[Order::ORIGIN_STORE] ?? 0) + (float) $ads[PlataformaDeAnuncio::META];
            unset($ads[PlataformaDeAnuncio::META]);
        }
        foreach (self::adsDoExtrato($desde, $ate) as $canal => $valor) {
            $ads[$canal] = (float) ($ads[$canal] ?? 0) + $valor;
        }
        $imposto = self::imposto($desde, $ate);
        $flex = app(FlexDeliveryService::class)->summaryForPeriod($desde, $ate->copy()->subSecond())['total'];
        $bonus = self::bonificacoes($desde, $ate);
        $zaio = self::zaioNoPainel() ? self::zaio($desde, $ate) : [];

        $canais = collect([$receita->keys(), $custo->keys(), $taxas->keys(), array_keys($correios), array_keys($lancados), $ads->keys(), array_keys($cobrancas)])
            ->flatten()->filter()->unique()->values();
        if ($flex > 0 || $bonus > 0) {
            $canais->push(Order::ORIGIN_MERCADO_LIVRE);
        }

        return $canais->unique()->mapWithKeys(function ($canal) use ($receita, $custo, $taxas, $cobrancas, $correios, $lancados, $ads, $imposto, $flex, $bonus, $zaio) {
            $ml = $canal === Order::ORIGIN_MERCADO_LIVRE;
            $linha = [
                'pedidos' => (int) ($receita->get($canal)?->pedidos ?? 0),
                'receita' => round((float) ($receita->get($canal)?->receita ?? 0), 2),
                'custo_produtos' => round((float) ($custo[$canal] ?? 0), 2),
                'taxas' => round((float) ($taxas[$canal] ?? 0) + ($cobrancas[$canal] ?? 0), 2),
                'frete' => round((float) ($correios[$canal] ?? 0) + ($ml ? $flex : 0), 2),
                'insumos' => round((float) ($lancados[$canal] ?? 0), 2),
                'insumos_embalagem' => 0.0,
                'insumos_lancados' => round((float) ($lancados[$canal] ?? 0), 2),
                'ads' => round((float) ($ads[$canal] ?? 0), 2),
                'bonificacoes' => $ml ? $bonus : 0.0,
                'zaio' => round((float) ($zaio[$canal] ?? 0), 2),
            ];
            $linha['margem'] = round($linha['receita'] - $linha['custo_produtos'] - $linha['taxas'] - $linha['frete'] - $linha['insumos'] - $linha['ads'] + $linha['bonificacoes'] - $linha['zaio'], 2);
            $linha['imposto'] = round((float) ($imposto[$canal] ?? 0), 2);
            $linha['lucro'] = round($linha['margem'] - $linha['imposto'], 2);

            return [$canal => $linha];
        })->all();
    }

    /**
     * A mesma conta de porCanal(), aberta por linha de pedido (Oportunidades,
     * 2026-10-12: curva ABC com lucro por produto). Nada de conta nova: a
     * receita do pedido (receitaSql), a taxa (order_channel_fees) e o frete
     * dos Correios do pedido são repartidos entre os itens pelo peso do item
     * no pedido (subtotal; sem subtotal, quantidade). Custo é custoSql() do
     * próprio item. Pedido do Lira em 12/11/2026: o frete inclui a etiqueta
     * do Melhor Envio. A embalagem por pedido saiu em 02/12/2026 ('insumos'
     * da linha fica zero). Os lançamentos da tela Insumos
     * são da operação inteira: ficam em 'canal' (insumos_lancados), como o ADS.
     *
     * ADS, Flex e bônus do Flex são do canal inteiro, não de um pedido: ficam
     * em 'canal' e NÃO entram na margem de cada linha. Por isso
     *   soma(linhas.margem) − ads − flex + bonificacoes − cobrancas − insumos_lancados = porCanal()[canal].margem
     * (o teste OportunidadesCurvaAbcTest confere essa igualdade).
     *
     * @return array{linhas: list<array{order_id: int, product_id: ?int, product_name: string, quantidade: int, receita: float, custo_produtos: float, taxas: float, frete: float, insumos: float, margem: float}>, canal: array{ads: float, flex: float, bonificacoes: float, cobrancas: float, insumos_lancados: float}}
     */
    public function porItem(Carbon $desde, Carbon $ate, string|array|null $canal = null): array
    {
        $taxas = DB::table('order_channel_fees')
            ->selectRaw('order_id, SUM(fee_amount) as total, MAX(CASE WHEN source = ? THEN 1 ELSE 0 END) as estimada', [OrderChannelFee::SOURCE_ESTIMATE])
            ->groupBy('order_id');
        $correios = DB::table('correios_pre_postagens')
            ->where('status', CorreiosPrePostagem::STATUS_GERADA)
            ->where('devolucao', false)
            ->selectRaw('order_id, SUM(postage_price) as total')->groupBy('order_id');
        $melhorEnvio = DB::table('melhor_envio_envios')
            ->tap(fn ($q) => self::etiquetaMelhorEnvioPaga($q))
            ->selectRaw('order_id, SUM(preco) as total')->groupBy('order_id');
        $j3 = DB::table('channel_shipments')
            ->tap(fn ($q) => self::envioJ3DoSite($q))
            ->selectRaw('order_id, SUM('.self::custoJ3Sql().') as total')->groupBy('order_id');
        // Taxa do gateway do site ainda não conciliada: a mesma estimativa de periodo()/porCanal().
        $estimadasSite = self::taxasEstimadasDoSite($desde, $ate, $canal);
        $linhas = DB::table('orders')
            ->leftJoin('order_items', 'order_items.order_id', '=', 'orders.id')
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->leftJoinSub($taxas, 'taxa_pedido', 'taxa_pedido.order_id', '=', 'orders.id')
            ->leftJoinSub($correios, 'correios_pedido', 'correios_pedido.order_id', '=', 'orders.id')
            ->leftJoinSub($melhorEnvio, 'me_pedido', 'me_pedido.order_id', '=', 'orders.id')
            ->leftJoinSub($j3, 'j3_pedido', 'j3_pedido.order_id', '=', 'orders.id')
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->when($canal, fn ($q) => Order::filtrarCanal($q, $canal))
            ->tap(fn ($q) => self::semDevolucao($q))
            ->selectRaw('orders.id as order_id, orders.created_at as pedido_em, '.Order::canalSql().' as canal_pedido,
                order_items.id as item_id, order_items.product_id, order_items.product_name,
                CASE WHEN products.cost_price IS NOT NULL OR order_items.manual_cost_price IS NOT NULL THEN 1 ELSE 0 END as tem_custo,
                CASE WHEN taxa_pedido.order_id IS NULL THEN 0 ELSE 1 END as tem_taxa,
                COALESCE(taxa_pedido.estimada, 0) as taxa_estimada,
                COALESCE(order_items.quantity, 0) as quantidade, COALESCE(order_items.subtotal, 0) as subtotal,
                '.self::receitaSql().' as receita_pedido,
                CASE WHEN order_items.id IS NULL THEN 0 ELSE '.self::custoSql().' END as custo,
                COALESCE(taxa_pedido.total, 0) as taxa_pedido,
                COALESCE(correios_pedido.total, 0) + COALESCE(me_pedido.total, 0) + COALESCE(j3_pedido.total, 0)
                    - CASE WHEN (correios_pedido.total IS NOT NULL OR me_pedido.total IS NOT NULL OR j3_pedido.total IS NOT NULL) AND orders.origin = ? AND orders.shipping_cost > 0
                    THEN orders.shipping_cost ELSE 0 END as frete_pedido', [Order::ORIGIN_STORE])
            ->orderBy('orders.id')->orderBy('order_items.id')
            ->get()
            ->groupBy('order_id')
            ->flatMap(function ($itens) use ($estimadasSite) {
                $somaSubtotal = (float) $itens->sum('subtotal');
                $somaQuantidade = (float) $itens->sum('quantidade');
                $estimadaSite = $estimadasSite[(int) $itens->first()->order_id]['valor'] ?? null;

                return $itens->map(function ($item) use ($itens, $somaSubtotal, $somaQuantidade, $estimadaSite) {
                    if ($estimadaSite !== null && ! $item->tem_taxa) {
                        $item->taxa_pedido = $estimadaSite;
                        $item->tem_taxa = 1;
                        $item->taxa_estimada = 1;
                    }
                    $peso = match (true) {
                        $somaSubtotal > 0 => (float) $item->subtotal / $somaSubtotal,
                        $somaQuantidade > 0 => (float) $item->quantidade / $somaQuantidade,
                        default => 1 / $itens->count(),
                    };
                    $receita = (float) $item->receita_pedido * $peso;
                    $taxas = (float) $item->taxa_pedido * $peso;
                    $frete = (float) $item->frete_pedido * $peso;
                    $insumos = 0.0;
                    $custo = (float) $item->custo;

                    return [
                        'order_id' => (int) $item->order_id,
                        // Campos de exibição da aba Vendas do Fluxo de Caixa
                        // (2026-10-19); não entram em nenhuma soma.
                        'item_id' => $item->item_id !== null ? (int) $item->item_id : null,
                        'pedido_em' => (string) $item->pedido_em,
                        'canal' => (string) $item->canal_pedido,
                        'tem_custo' => (bool) $item->tem_custo,
                        'tem_taxa' => (bool) $item->tem_taxa,
                        'taxa_estimada' => (bool) $item->taxa_estimada,
                        'product_id' => $item->product_id !== null ? (int) $item->product_id : null,
                        'product_name' => (string) ($item->product_name ?? ''),
                        'quantidade' => (int) $item->quantidade,
                        'receita' => $receita,
                        'custo_produtos' => $custo,
                        'taxas' => $taxas,
                        'frete' => $frete,
                        'insumos' => $insumos,
                        'margem' => $receita - $custo - $taxas - $frete - $insumos,
                    ];
                });
            })
            ->values()
            ->all();

        // Grupo (lista de canais, Marketplaces/E-commerces): a parte do canal
        // é a soma da de cada canal da lista.
        $lista = is_array($canal) ? array_values(array_unique($canal)) : ($canal === null ? null : [$canal]);
        $ml = $lista === null || in_array(Order::ORIGIN_MERCADO_LIVRE, $lista, true);
        $cobrancas = self::cobrancasSemPedido($desde, $ate);
        $adsExtrato = self::adsDoExtrato($desde, $ate);
        $canaisAds = $lista === null ? null : array_values(array_unique(array_merge(...array_map(
            fn ($c) => $c === Order::ORIGIN_STORE ? [$c, PlataformaDeAnuncio::META] : [$c], $lista ?: ['__nenhum__']))));
        $somaLista = fn (array $valores) => $lista === null
            ? array_sum($valores)
            : array_sum(array_map(fn ($c) => (float) ($valores[$c] ?? 0), $lista));

        return [
            'linhas' => $linhas,
            'canal' => [
                'ads' => round((float) ChannelAdSpend::query()
                    ->where('date', '>=', $desde->toDateString())
                    ->where('date', '<', $ate->toDateString())
                    ->when($canaisAds !== null, fn ($q) => $q->whereIn('channel', $canaisAds))
                    ->sum('spend') + $somaLista($adsExtrato), 2),
                'flex' => $ml ? (float) app(FlexDeliveryService::class)->summaryForPeriod($desde, $ate->copy()->subSecond())['total'] : 0.0,
                'bonificacoes' => $ml ? self::bonificacoes($desde, $ate) : 0.0,
                'cobrancas' => round($somaLista($cobrancas), 2),
                // Tela Insumos (pedido do Lira em 12/11/2026): custo da operação inteira.
                'insumos_lancados' => $lista === null
                    ? self::insumosLancados($desde, $ate)
                    : round($somaLista(self::insumosLancadosPorCanal($desde, $ate)), 2),
            ],
        ];
    }

    /**
     * Anúncio cobrado dentro do extrato do canal, por canal (auditoria
     * 2026-10-18): o GMV Max do TikTok vem como linha própria "Pagamento de
     * GMV para anúncios do TikTok", sem pedido, e ficava fora do ADS (R$ 209
     * em out/2026). Pela data do demonstrativo, que é o dia da cobrança. A
     * taxa real do pedido (vendas líquidas − liquidado) não inclui essa
     * linha, então não há dupla contagem. Uma linha por demonstrativo: o
     * mesmo lançamento já chegou com o SKU vazio, nulo ou "/".
     *
     * @return array<string, float>
     */
    public static function adsDoExtrato(Carbon $desde, Carbon $ate): array
    {
        if (! Schema::hasTable('marketplace_settlement_details')) {
            return [];
        }

        $linhas = DB::table('marketplace_settlement_details')
            ->where('transaction_type', 'like', 'Pagamento de GMV%')
            ->where('settlement_date', '>=', $desde->toDateString())
            ->where('settlement_date', '<', $ate->toDateString())
            ->selectRaw('channel, statement_id, external_order_id, MIN(payout_amount) as valor')
            ->groupBy('channel', 'statement_id', 'external_order_id');

        return DB::query()->fromSub($linhas, 'gmv')
            ->selectRaw('channel, COALESCE(SUM(-valor), 0) as total')
            ->groupBy('channel')
            ->pluck('total', 'channel')
            ->map(fn ($total) => round(max(0.0, (float) $total), 2))
            ->all();
    }

    /**
     * Dinheiro do canal que não pertence a uma venda efetiva (auditoria
     * 2026-10-31), por canal; positivo é custo, negativo é crédito. Entra na
     * linha de taxas:
     *  - financeiro_lancamentos: Full e Minha página do ML, DIFAL da Shopee;
     *  - extrato do TikTok: reembolso de logística/plataforma (crédito) e
     *    cobrança em pedido que não conta como venda;
     *  - frete do comprador recebido no Mercado Pago (marketplace_shipment);
     *  - etiqueta dos Correios gerada para pedido que não conta como venda;
     *  - etiqueta paga do Melhor Envio de pedido que não conta como venda
     *    (pedido do Lira em 12/11/2026).
     *
     * @return array<string, float>
     */
    public static function cobrancasSemPedido(Carbon $desde, Carbon $ate): array
    {
        $total = [];
        $somar = function (string $canal, float $valor) use (&$total) {
            $total[$canal] = ($total[$canal] ?? 0.0) + $valor;
        };
        $efetiva = fn ($q) => $q->whereIn('orders.status', self::REVENUE_STATUSES)->tap(fn ($v) => self::semDevolucao($v));

        if (Schema::hasTable('financeiro_lancamentos')) {
            DB::table('financeiro_lancamentos')
                ->where('data', '>=', $desde->toDateString())
                ->where('data', '<', $ate->toDateString())
                ->selectRaw('canal, SUM(valor) as total')->groupBy('canal')->get()
                ->each(fn ($l) => $somar($l->canal, (float) $l->total));
        }

        if (Schema::hasTable('marketplace_settlement_details')) {
            $reembolso = (float) DB::table('marketplace_settlement_details')
                ->where('channel', Order::ORIGIN_TIKTOK_SHOP)
                ->where('transaction_type', 'like', 'Reembolso%')
                ->where('settlement_date', '>=', $desde->toDateString())
                ->where('settlement_date', '<', $ate->toDateString())
                ->sum('payout_amount');
            $somar(Order::ORIGIN_TIKTOK_SHOP, -$reembolso);

            // Pacote extraviado (auditoria do Lira em 27/11/2026): o "Reembolso de logística" é a
            // indenização do TikTok por um pedido que ficou cancelado e nunca entrou na venda, então o
            // custo do produto que saiu do estoque e se perdeu não estava em lugar nenhum. A indenização
            // entrava inteira como lucro, sem o custo do kit perdido. O custo do produto
            // perdido sai junto, na mesma data da indenização.
            $perdido = (float) DB::table('marketplace_settlement_details as d')
                ->join('orders', fn ($j) => $j->on('orders.external_order_id', '=', 'd.related_order_id')->where('orders.origin', Order::ORIGIN_TIKTOK_SHOP))
                ->join('order_items', 'order_items.order_id', '=', 'orders.id')
                ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
                ->where('d.channel', Order::ORIGIN_TIKTOK_SHOP)
                ->where('d.transaction_type', 'Reembolso de logística')
                ->where('d.settlement_date', '>=', $desde->toDateString())
                ->where('d.settlement_date', '<', $ate->toDateString())
                ->whereNotIn('orders.id', fn ($q) => $efetiva($q->from('orders')->select('orders.id')))
                ->sum(DB::raw(self::custoSql()));
            $somar(Order::ORIGIN_TIKTOK_SHOP, $perdido);

            $foraDaVenda = (float) DB::table('marketplace_settlement_details as d')
                ->join('orders', fn ($j) => $j->on('orders.external_order_id', '=', 'd.external_order_id')->where('orders.origin', Order::ORIGIN_TIKTOK_SHOP))
                ->where('d.channel', Order::ORIGIN_TIKTOK_SHOP)
                ->where('d.transaction_type', 'Pedido')
                ->where('d.payout_amount', '<', 0)
                ->where('orders.created_at', '>=', $desde)
                ->where('orders.created_at', '<', $ate)
                ->whereNotIn('orders.id', fn ($q) => $efetiva($q->from('orders')->select('orders.id')))
                ->sum('d.payout_amount');
            $somar(Order::ORIGIN_TIKTOK_SHOP, -$foraDaVenda);
        }

        // Amazon (auditoria de 03/12/2026): pedido que saiu da venda (estorno,
        // devolução, cancelado depois de enviado) mas teve dinheiro lançado
        // pela Amazon. O repasse real dele (venda + reembolso; ex. #1872:
        // 61,95 − 64,40 = −2,45, a comissão que a Amazon não devolve) não
        // aparecia em lugar nenhum. Pelo mês da venda, como a taxa.
        $somar(Order::ORIGIN_AMAZON, -(float) DB::table('order_channel_fees')
            ->join('orders', 'orders.id', '=', 'order_channel_fees.order_id')
            ->where('orders.origin', Order::ORIGIN_AMAZON)
            ->where('order_channel_fees.source', OrderChannelFee::SOURCE_REPORT)
            ->whereNotNull('order_channel_fees.payout_amount')
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->whereNotIn('orders.id', fn ($q) => $efetiva($q->from('orders')->select('orders.id')))
            ->sum('order_channel_fees.payout_amount'));

        if (Schema::hasTable('shopee_carteira_lancamentos')) {
            // Shopee fora da venda (auditoria de 03/12/2026): o que a carteira
            // creditou ou debitou de pedido cancelado/devolvido (frete de
            // devolução, compensação, venda que a Shopee concluiu e pagou mas
            // ficou cancelada aqui). Quando a Shopee pagou (saldo positivo), o
            // produto ficou com o comprador: o custo dele sai junto.
            $somar(Order::ORIGIN_SHOPEE, -ConciliacaoShopee::foraDaVenda($desde, $ate, $efetiva));
            $somar(Order::ORIGIN_SHOPEE, (float) DB::table('orders')
                ->join('order_items', 'order_items.order_id', '=', 'orders.id')
                ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
                ->where('orders.origin', Order::ORIGIN_SHOPEE)
                ->where('orders.created_at', '>=', $desde)
                ->where('orders.created_at', '<', $ate)
                ->whereNotIn('orders.id', fn ($q) => $efetiva($q->from('orders')->select('orders.id')))
                ->whereIn('orders.external_order_id', fn ($q) => $q->from('shopee_carteira_lancamentos')->select('order_sn')
                    ->whereNotNull('order_sn')->groupBy('order_sn')->havingRaw('SUM(valor) > 0'))
                ->sum(DB::raw(self::custoSql())));
        }

        if (Schema::hasTable('mercado_pago_pagamentos') && Schema::hasTable('mercado_pago_liberacoes')) {
            // Frete do comprador pago à parte que não achou o pedido (auditoria de
            // 03/12/2026): só o que o razão do MP creditou. Antes entrava o valor
            // do pagamento, e o ML nem sempre o credita (#4003: 38,99 nunca
            // entrou); o que achou o pedido já está no repasse dele.
            $somar(Order::ORIGIN_MERCADO_LIVRE, -(float) DB::table('mercado_pago_pagamentos as mpp')
                ->join('mercado_pago_liberacoes as mpl', 'mpl.mp_payment_id', '=', 'mpp.mp_payment_id')
                ->whereNull('mpp.order_id')
                ->where('mpp.descricao', 'marketplace_shipment')
                ->where('mpp.data_criacao', '>=', $desde)
                ->where('mpp.data_criacao', '<', $ate)
                ->sum(DB::raw('mpl.credito - mpl.debito')));

            // Venda do ML que não conta como venda (cancelada, estornada,
            // devolvida): o que o razão do MP mostra que ficou com a loja, pelo
            // mês da venda. Na devolução o ML devolve o pagamento mas cobra o
            // frete de ida e o de volta (#3673: −45,15; #4235: −20,04).
            $somar(Order::ORIGIN_MERCADO_LIVRE, -(float) DB::table('mercado_pago_pagamentos as mpp')
                ->join('mercado_pago_liberacoes as mpl', 'mpl.mp_payment_id', '=', 'mpp.mp_payment_id')
                ->join('orders', 'orders.id', '=', 'mpp.order_id')
                ->where('orders.origin', Order::ORIGIN_MERCADO_LIVRE)
                ->where('orders.created_at', '>=', $desde)
                ->where('orders.created_at', '<', $ate)
                ->whereNotIn('orders.id', fn ($q) => $efetiva($q->from('orders')->select('orders.id')))
                ->sum(DB::raw('mpl.credito - mpl.debito')));
        }

        DB::table('correios_pre_postagens')
            ->join('orders', 'orders.id', '=', 'correios_pre_postagens.order_id')
            ->where('correios_pre_postagens.status', CorreiosPrePostagem::STATUS_GERADA)
            ->where('correios_pre_postagens.devolucao', false)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->whereNotIn('orders.id', fn ($q) => $efetiva($q->from('orders')->select('orders.id')))
            ->selectRaw(Order::canalSql().' as canal, COALESCE(SUM(correios_pre_postagens.postage_price), 0) as total')
            ->groupBy('canal')->get()
            ->each(fn ($l) => $somar((string) $l->canal, (float) $l->total));

        DB::table('melhor_envio_envios')
            ->join('orders', 'orders.id', '=', 'melhor_envio_envios.order_id')
            ->tap(fn ($q) => self::etiquetaMelhorEnvioPaga($q))
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->whereNotIn('orders.id', fn ($q) => $efetiva($q->from('orders')->select('orders.id')))
            ->selectRaw(Order::canalSql().' as canal, COALESCE(SUM(melhor_envio_envios.preco), 0) as total')
            ->groupBy('canal')->get()
            ->each(fn ($l) => $somar((string) $l->canal, (float) $l->total));

        return array_filter(array_map(fn (float $v) => round($v, 2), $total), fn (float $v) => $v != 0.0);
    }

    /**
     * Comissão da Zaio (agência dos marketplaces), em % do preço de venda
     * (config loja.zaio.percentual, env ZAIO_PERCENTUAL; pedido do Lira em
     * 02/12/2026). Só nos canais de loja.zaio.canais.
     */
    public static function zaioPercentual(): float
    {
        return max(0.0, (float) config('loja.zaio.percentual', 2));
    }

    /** Canal administrado pela Zaio (a linha só existe nele). */
    public static function zaioNoCanal(string $canal): bool
    {
        return in_array($canal, (array) config('loja.zaio.canais', []), true);
    }

    /**
     * O painel desconta a Zaio? Desligado desde o revert do #1795: o lucro
     * das telas não tem a Zaio, e a tela de pedidos de cada marketplace
     * mostra a linha à parte. ZAIO_NO_PAINEL=true liga nas duas.
     */
    public static function zaioNoPainel(): bool
    {
        return (bool) config('loja.zaio.no_painel', false);
    }

    /**
     * Zaio por canal: percentual × preço de venda (a mesma base do imposto:
     * nota de venda autorizada, sem nota a receita), só nos canais da Zaio.
     *
     * @return array<string, float>
     */
    public static function zaio(Carbon $desde, Carbon $ate): array
    {
        $percentual = self::zaioPercentual();
        if ($percentual <= 0) {
            return [];
        }

        $zaio = [];
        foreach (self::basePorCanal($desde, $ate) as $canal => $base) {
            if (self::zaioNoCanal((string) $canal)) {
                $zaio[$canal] = round($base * $percentual / 100, 2);
            }
        }

        return $zaio;
    }

    /** Alíquota efetiva do Simples (%), informada pelo contador. */
    public static function aliquotaSimples(): float
    {
        return (float) config('loja.simples.aliquota', 4.5);
    }

    /**
     * Imposto do Simples por canal (auditoria 2026-10-11, entrou na conta de
     * todas as telas em 2026-10-18): alíquota × valor da NOTA de venda
     * autorizada (o que o cliente pagou, frete incluso quando vai na nota);
     * pedido sem nota importada ainda usa a receita. Só pedidos a partir de
     * LOJA_SIMPLES_DESDE (antes a empresa era MEI). Estimativa do DAS: o
     * oficial é a guia, que vence dia 20 do mês seguinte.
     *
     * @return array<string, float>
     */
    public static function imposto(Carbon $desde, Carbon $ate): array
    {
        $inicio = Carbon::parse((string) config('loja.simples.desde', '2026-09-01'))->startOfDay();
        $desde = $desde->copy()->max($inicio);
        if ($desde->gte($ate) || self::aliquotaSimples() <= 0) {
            return [];
        }

        return array_map(
            fn (float $base) => round($base * self::aliquotaSimples() / 100, 2),
            self::basePorCanal($desde, $ate),
        );
    }

    /**
     * Faturamento em nota por canal (Fluxo de Caixa, 2026-10-19): a base do
     * imposto, ou seja, o valor da NF-e de venda autorizada de cada pedido
     * (sem nota importada ainda, a receita). imposto() = base × alíquota,
     * só a partir de LOJA_SIMPLES_DESDE; aqui a base vale para qualquer data.
     *
     * @return array<string, float>
     */
    public static function baseImposto(Carbon $desde, Carbon $ate): array
    {
        return array_map(fn (float $base) => round($base, 2), self::basePorCanal($desde, $ate));
    }

    /**
     * Pedido sem nota própria num carrinho do ML cuja nota única (emitida em
     * outro pedido do pacote) cobre o pacote inteiro: a base dele já está na
     * nota do irmão (03/12/2026: pacote 2000016422602059, nota 76,90 no #5020
     * cobre o #5021; antes o #5021 pagava imposto e Zaio de novo sobre 36,00).
     */
    public static function notaDoPacoteSql(string $orders = 'orders'): string
    {
        return "({$orders}.channel_pack_id IS NOT NULL AND EXISTS (SELECT 1 FROM orders cm_pk JOIN invoices cm_pk_nf ON cm_pk_nf.order_id = cm_pk.id"
            ." AND cm_pk_nf.status = 'authorized' AND cm_pk_nf.operation_type = 'saida' AND cm_pk_nf.cancelada_em IS NULL"
            ." WHERE cm_pk.channel_pack_id = {$orders}.channel_pack_id AND cm_pk.id <> {$orders}.id"
            ." AND cm_pk_nf.valor_total >= (SELECT SUM(cm_pk_t.total) FROM orders cm_pk_t WHERE cm_pk_t.channel_pack_id = {$orders}.channel_pack_id) - 0.05))";
    }

    /** @return array<string, float> */
    private static function basePorCanal(Carbon $desde, Carbon $ate): array
    {
        $nota = 'SELECT i.valor_total FROM invoices i WHERE i.order_id = orders.id AND i.status = \'authorized\''
            ." AND i.operation_type = 'saida' AND i.cancelada_em IS NULL LIMIT 1";

        return DB::table('orders')
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->tap(fn ($q) => self::semDevolucao($q))
            ->selectRaw(Order::canalSql().' as canal, COALESCE(SUM(COALESCE(('.$nota.'), CASE WHEN '.self::notaDoPacoteSql().' THEN 0 ELSE '.self::receitaSql().' END)), 0) as base')
            ->groupBy('canal')
            ->pluck('base', 'canal')
            ->map(fn ($base) => (float) $base)
            ->all();
    }

    /**
     * Vendas brutas (Fluxo de Caixa, 2026-10-19): o que os clientes pagaram,
     * com frete (orders.total), das mesmas vendas efetivas da receita.
     */
    public static function vendasBrutas(Carbon $desde, Carbon $ate, string|array|null $canal = null): float
    {
        return round((float) DB::table('orders')
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->when($canal, fn ($q) => Order::filtrarCanal($q, $canal))
            ->tap(fn ($q) => self::semDevolucao($q))
            ->sum('orders.total'), 2);
    }

    /**
     * Linha zerada da conta, para canal ou período sem venda.
     *
     * @return array<string, float|int>
     */
    public static function contaVazia(): array
    {
        return ['pedidos' => 0, 'receita' => 0.0, 'custo_produtos' => 0.0, 'taxas' => 0.0, 'frete' => 0.0,
            'insumos' => 0.0, 'insumos_embalagem' => 0.0, 'insumos_lancados' => 0.0, 'ads' => 0.0,
            'bonificacoes' => 0.0, 'zaio' => 0.0, 'margem' => 0.0, 'imposto' => 0.0, 'lucro' => 0.0];
    }

    /**
     * A conta de um intervalo inteiro, ou de um canal só (porCanal()).
     *
     * @return array<string, float|int>
     */
    public function conta(Carbon $desde, Carbon $ate, string|array|null $canal = null): array
    {
        if ($canal === null) {
            return $this->periodo($desde, $ate);
        }

        // Grupo (Marketplaces ou E-commerces): soma das linhas de porCanal()
        // dos canais dele, campo a campo. Nenhuma conta nova.
        if (is_array($canal)) {
            $porCanal = $this->porCanal($desde, $ate);
            $soma = self::contaVazia();
            foreach (array_unique($canal) as $um) {
                foreach ($porCanal[$um] ?? [] as $campo => $valor) {
                    if (is_numeric($valor)) {
                        $soma[$campo] = ($soma[$campo] ?? 0) + $valor;
                    }
                }
            }
            foreach ($soma as $campo => $valor) {
                $soma[$campo] = $campo === 'pedidos' ? (int) $valor : round((float) $valor, 2);
            }

            return $soma;
        }

        return array_merge(self::contaVazia(), $this->porCanal($desde, $ate)[$canal] ?? []);
    }

    /**
     * Série do Fluxo de Caixa (2026-10-19): a MESMA conta de periodo() (ou de
     * porCanal() com canal) chamada balde a balde (dia, semana ISO ou mês,
     * cortados no intervalo). Nenhuma fórmula nova: a soma dos baldes é a
     * conta do intervalo inteiro. Balde que já fechou fica 10 min em cache;
     * o que inclui hoje é sempre recalculado.
     *
     * @return list<array<string, mixed>>
     */
    public function serie(Carbon $desde, Carbon $ate, string $agrupamento = 'dia', string|array|null $canal = null): array
    {
        $hoje = Carbon::today();
        $baldes = [];
        $cursor = $desde->copy()->startOfDay();
        while ($cursor->lt($ate)) {
            $fim = match ($agrupamento) {
                'mes' => $cursor->copy()->startOfMonth()->addMonthNoOverflow(),
                'semana' => $cursor->copy()->startOfWeek(Carbon::MONDAY)->addWeek(),
                default => $cursor->copy()->addDay(),
            };
            $fim = $fim->min($ate);
            $baldes[] = [$cursor->copy(), $fim->copy()];
            $cursor = $fim;
        }

        return array_map(function (array $balde) use ($canal, $hoje) {
            [$inicio, $fim] = $balde;
            $calcular = fn () => $this->conta($inicio, $fim, $canal);
            $conta = $fim->lte($hoje)
                ? \Illuminate\Support\Facades\Cache::remember('cm:serie:'.(is_array($canal) ? implode(',', $canal) : ($canal ?? 'todos')).':'.$inicio->toDateTimeString().':'.$fim->toDateTimeString(), now()->addMinutes(10), $calcular)
                : $calcular();

            return ['inicio' => $inicio->toDateString(), 'fim' => $fim->copy()->subDay()->toDateString()] + $conta;
        }, $baldes);
    }

    /**
     * Quanto da taxa do período já é real (API, relatório, extrato, manual)
     * e quanto ainda é estimada, por canal (Fluxo de Caixa, 2026-10-19).
     *
     * @return array<string, array{real: float, estimada: float, pedidos_real: int, pedidos_estimada: int}>
     */
    public static function qualidadeTaxas(Carbon $desde, Carbon $ate): array
    {
        $qualidade = DB::table('orders')
            ->join('order_channel_fees', 'order_channel_fees.order_id', '=', 'orders.id')
            ->whereIn('orders.status', self::REVENUE_STATUSES)
            ->where('orders.created_at', '>=', $desde)
            ->where('orders.created_at', '<', $ate)
            ->tap(fn ($q) => self::semDevolucao($q))
            ->selectRaw(Order::canalSql().' as canal,
                COALESCE(SUM(CASE WHEN order_channel_fees.source = ? THEN 0 ELSE order_channel_fees.fee_amount END), 0) as real_total,
                COALESCE(SUM(CASE WHEN order_channel_fees.source = ? THEN order_channel_fees.fee_amount ELSE 0 END), 0) as estimada_total,
                COUNT(DISTINCT CASE WHEN order_channel_fees.source = ? THEN NULL ELSE orders.id END) as pedidos_real,
                COUNT(DISTINCT CASE WHEN order_channel_fees.source = ? THEN orders.id ELSE NULL END) as pedidos_estimada',
                array_fill(0, 4, OrderChannelFee::SOURCE_ESTIMATE))
            ->groupBy('canal')
            ->get()
            ->mapWithKeys(fn ($l) => [$l->canal => [
                'real' => round((float) $l->real_total, 2),
                'estimada' => round((float) $l->estimada_total, 2),
                'pedidos_real' => (int) $l->pedidos_real,
                'pedidos_estimada' => (int) $l->pedidos_estimada,
            ]])
            ->all();

        // Taxa do site ainda sem conciliação (taxasEstimadasDoSite) é estimada.
        foreach (self::taxasEstimadasDoSite($desde, $ate) as $estimada) {
            $linha = $qualidade[$estimada['canal']] ?? ['real' => 0.0, 'estimada' => 0.0, 'pedidos_real' => 0, 'pedidos_estimada' => 0];
            $linha['estimada'] = round($linha['estimada'] + $estimada['valor'], 2);
            $linha['pedidos_estimada']++;
            $qualidade[$estimada['canal']] = $linha;
        }

        return $qualidade;
    }

    /**
     * Bônus do Flex que o Mercado Livre deposita no Mercado Pago
     * ("bonificaciones_flex", ver ConciliacaoMercadoPago) — dinheiro que
     * entra e abate o custo do motoboy. Pela data em que caiu.
     */
    public static function bonificacoes(Carbon $desde, Carbon $ate): float
    {
        if (! Schema::hasTable('mercado_pago_pagamentos')) {
            return 0.0;
        }

        return round((float) DB::table('mercado_pago_pagamentos')
            ->where('canal', 'bonificacao')
            ->where('status', 'approved')
            ->where('data_criacao', '>=', $desde)
            ->where('data_criacao', '<', $ate)
            ->sum(DB::raw('liquido - reembolsado')), 2);
    }

    /** Só venda efetiva — mesmo filtro de Order::vendaEfetiva(). */
    public static function semDevolucao($query, string $orders = 'orders'): void
    {
        $query
            ->where(fn ($q) => $q->where("{$orders}.origin", '!=', Order::ORIGIN_MANUAL_INVOICE)->orWhereNull("{$orders}.origin"))
            ->whereNull("{$orders}.estornado_em")
            ->whereNull("{$orders}.amostra_em")
            ->where(fn ($q) => $q->whereNotIn("{$orders}.origin", Order::ORIGENS_FISCAIS_TECNICAS)->orWhereNull("{$orders}.origin"))
            ->where(fn ($q) => $q->whereNotIn("{$orders}.fiscal_operation_type", ['purchase_return', 'sales_return'])->orWhereNull("{$orders}.fiscal_operation_type"));

        self::semDevolucaoConcluida($query, $orders);
    }

    /**
     * Devolução concluída deixa de ser venda (pedido do Lira em 12/11/2026;
     * caso real: Shopee #3435, status shipped, devolução conferida e
     * entregue, reembolso de R$ 60,30 e NF-e de devolução emitida, e ainda
     * contava receita, custo e imposto). Sai da venda efetiva o pedido que:
     *  - tem caso de devolução (kind devolucao) em que o produto voltou:
     *    situação conferida/entregue ou return_status delivered, salvo
     *    veredito "não recebemos"; OU
     *  - tem NF-e de devolução de venda AUTORIZADA (pedido técnico
     *    nota_devolucao_venda) referenciando a chave da nota de venda dele.
     *
     * Simplificações (não há dado confiável, por pedido, do que o canal
     * devolveu):
     *  - a devolução vale para o pedido inteiro, mesmo se só um item voltou;
     *  - a taxa do canal sai junto com a venda (Shopee e ML devolvem a
     *    comissão no reembolso total; no TikTok a cobrança do extrato em
     *    pedido fora da venda já volta como custo em cobrancasSemPedido);
     *  - o frete que a loja pagou (Correios/Melhor Envio) continua custo:
     *    cobrancasSemPedido() pega a etiqueta de pedido que não é venda.
     *
     * Performance: NOT EXISTS por order_id (índice da FK em
     * marketplace_returns e invoices) e pela chave referenciada (índice novo
     * em orders.fiscal_referenced_nfe_key, migration de 12/11/2026).
     */
    public static function semDevolucaoConcluida($query, string $orders = 'orders'): void
    {
        $query
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('marketplace_returns as cm_dev')
                ->whereColumn('cm_dev.order_id', "{$orders}.id")
                ->where('cm_dev.kind', MarketplaceReturn::KIND_DEVOLUCAO)
                ->where(fn ($voltou) => $voltou
                    ->whereIn('cm_dev.situacao', [MarketplaceReturn::CONFERIDA, MarketplaceReturn::ENTREGUE])
                    ->orWhere('cm_dev.return_status', 'delivered'))
                ->where(fn ($veredito) => $veredito->whereNull('cm_dev.verdict')->orWhere('cm_dev.verdict', '!=', 'nao_recebido')))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')
                ->from('invoices as cm_venda')
                ->join('orders as cm_dev_pedido', 'cm_dev_pedido.fiscal_referenced_nfe_key', '=', 'cm_venda.chave_acesso')
                ->join('invoices as cm_dev_nota', 'cm_dev_nota.order_id', '=', 'cm_dev_pedido.id')
                ->whereColumn('cm_venda.order_id', "{$orders}.id")
                ->where('cm_dev_pedido.origin', Order::ORIGIN_SALES_RETURN_INVOICE)
                ->where('cm_dev_nota.status', 'authorized')
                ->whereNull('cm_dev_nota.cancelada_em'));
    }
}
