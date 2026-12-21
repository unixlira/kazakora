<?php

namespace App\Modules\Financeiro\Support;

use App\Models\Setting;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Models\ContaFornecedor;
use App\Modules\Financeiro\Models\MercadoPagoPagamento;
use App\Modules\Marketplace\Models\MarketplaceReturn;
use App\Modules\Marketplace\Support\ContributionMargin;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Conta com a Kicool (pedido do Lira em 21/12/2026): "toda mercadoria que eu
 * pego é fiado; o certo é pagar quando a plataforma me pagar; se der
 * devolução eu não pago e entra numa espera". Organiza fornecedor_contas por
 * dia de retirada, igual à planilha dele, e diz a cor de cada linha:
 *
 *  - VERDE (pagar): a plataforma já liberou o dinheiro da venda, ou a compra
 *    tinha prazo e venceu, ou o Lira decidiu pagar mesmo assim;
 *  - AMARELO (espera): devolução, mediação, reembolso ou pedido cancelado
 *    depois de retirado. Não entra no pagamento: espera o produto voltar e
 *    devolve à Kicool (some da dívida) ou decide pagar;
 *  - neutro (esperando): retirado, o dinheiro ainda não caiu;
 *  - pago / devolvido: histórico.
 *
 * Embaixo de cada dia, o "valor para depositar" das linhas verdes: o que
 * caiu da plataforma − Kicool − DAS − Zion = lucro para a conta da Cora.
 * Prejuízo (vermelho): repasse abaixo de custo + DAS, mais a perda lançada à
 * mão (frete de volta, produto avariado).
 */
class ContaDoFornecedor
{
    public const PAGAR = 'pagar';

    public const ESPERA = 'espera';

    public const ESPERANDO = 'esperando';

    public const PAGO = 'pago';

    public const DEVOLVIDO = 'devolvido';

    public const CANAIS = AuditoriaSemanal::CANAIS + [
        Order::ORIGIN_MAGALU => 'Magalu',
        Order::SITE_BEAUTYKORA => 'Site Beauty Kora',
        ContaFornecedor::ORIGEM_PLANILHA => 'Sem pedido',
    ];

    /** Dias aproximados entre a retirada e o dinheiro liberado, para a previsão de quem ainda espera. */
    private const DIAS_ATE_LIBERAR = [
        Order::ORIGIN_SHOPEE => 14,
        Order::ORIGIN_TIKTOK_SHOP => 21,
        Order::ORIGIN_MERCADO_LIVRE => 21,
        Order::ORIGIN_AMAZON => 14,
        Order::ORIGIN_MAGALU => 30,
        Order::ORIGIN_STORE => 2,
    ];

    /**
     * O produto é da Kicool? O campo fornecedor vazio conta como Kicool: o
     * cadastro antigo (todo produto antes de 28/11) não tem o campo, e a
     * Kicool é o fornecedor de quase tudo. Outro nome (Fashion Style's,
     * AliExpress, Mercado Livre Full...) fica de fora.
     */
    public static function ehDaKicool(?Product $produto): bool
    {
        if (! $produto) {
            return false;
        }
        $fornecedor = trim((string) ($produto->fornecedor ?: $produto->paraExpedicao()->fornecedor ?: $produto->parent?->fornecedor));

        return $fornecedor === '' || preg_match('/ki[ck]ool|c\s*&\s*t\b/i', $fornecedor) === 1;
    }

    public static function aliquota(): float
    {
        return ContributionMargin::aliquotaSimples();
    }

    /**
     * Situação de cada linha, já com o motivo da espera.
     *
     * @param  Collection<int, ContaFornecedor>  $contas  com order carregado
     * @return array<int, array{situacao: string, motivo: ?string}>
     */
    public function situacoes(Collection $contas): array
    {
        $devolucoes = MarketplaceReturn::query()
            ->whereIn('order_id', $contas->pluck('order_id')->filter()->unique()->values())
            ->where('situacao', '!=', MarketplaceReturn::CANCELADA)
            ->orderByDesc('id')
            ->get()
            ->groupBy('order_id');

        $resultado = [];
        foreach ($contas as $conta) {
            $resultado[$conta->id] = $this->situacao($conta, $devolucoes->get($conta->order_id)?->first());
        }

        return $resultado;
    }

    /** @return array{situacao: string, motivo: ?string} */
    public function situacao(ContaFornecedor $conta, ?MarketplaceReturn $devolucao = null): array
    {
        if ($conta->pago_fornecedor_em) {
            return ['situacao' => self::PAGO, 'motivo' => null];
        }
        if ($conta->devolvido_fornecedor_em) {
            return ['situacao' => self::DEVOLVIDO, 'motivo' => 'Produto devolvido à Kicool: saiu da dívida.'];
        }

        $motivo = $conta->espera_motivo ?: $this->motivoDaDevolucao($devolucao) ?: $this->motivoDoCancelamento($conta->order);
        if ($motivo && $conta->decisao !== ContaFornecedor::DECISAO_PAGAR) {
            return ['situacao' => self::ESPERA, 'motivo' => $motivo];
        }

        if ($conta->repasse_em || $conta->decisao === ContaFornecedor::DECISAO_PAGAR) {
            return ['situacao' => self::PAGAR, 'motivo' => $motivo ? 'Você decidiu pagar mesmo assim ('.$motivo.')' : null];
        }
        if ($conta->vence_em && $conta->vence_em->lte(today())) {
            return ['situacao' => self::PAGAR, 'motivo' => 'Compra com prazo: venceu em '.$conta->vence_em->format('d/m').'.'];
        }

        return ['situacao' => self::ESPERANDO, 'motivo' => $conta->order_id ? null : 'Sem pedido ligado: pague quando quiser.'];
    }

    private function motivoDaDevolucao(?MarketplaceReturn $devolucao): ?string
    {
        if (! $devolucao) {
            return null;
        }
        $tipo = $devolucao->kind === MarketplaceReturn::KIND_RECLAMACAO ? 'Reclamação' : 'Devolução';
        $situacao = MarketplaceReturn::SITUACOES[$devolucao->situacao] ?? $devolucao->situacao;
        $motivo = $devolucao->reason_label ? ' — '.$devolucao->reason_label : '';

        if (in_array($devolucao->situacao, MarketplaceReturn::EM_ABERTO, true)) {
            return "{$tipo}: {$situacao}{$motivo}. Espere o produto chegar.";
        }

        return "{$tipo} encerrada ({$situacao}){$motivo}. Devolva à Kicool ou decida pagar.";
    }

    private function motivoDoCancelamento(?Order $order): ?string
    {
        if (! $order || ! in_array($order->status, [Order::STATUS_CANCELLED, 'refunded'], true)) {
            return null;
        }

        return 'Pedido cancelado depois de retirado'.($order->motivo_cancelamento ? ' ('.$order->motivo_cancelamento.')' : '').'. Devolva o produto à Kicool.';
    }

    /**
     * A tela: os dias de retirada do período (de e ate incluídos), cada um com
     * as linhas, as cores e o valor para depositar; o total do período; o
     * prejuízo do dia, da semana e do mês da data final; e o que está aberto
     * em qualquer data (o pagamento de segunda).
     *
     * @return array<string, mixed>
     */
    public function painel(Carbon $de, Carbon $ate): array
    {
        $de = $de->copy()->startOfDay();
        $ate = $ate->copy()->startOfDay();
        // Carrega de uma vez o período, a semana e o mês da data final (prejuízo).
        $inicio = $de->copy()->min($ate->copy()->startOfWeek(Carbon::MONDAY))->min($ate->copy()->startOfMonth());
        $fim = $ate->copy()->max($ate->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay())->max($ate->copy()->endOfMonth()->startOfDay());

        $linhas = $this->linhas(ContaFornecedor::query()->with('order')
            ->whereBetween('retirado_em', [$inicio->toDateString(), $fim->toDateString().' 23:59:59'])->get());
        $doPeriodo = $linhas->filter(fn ($l) => $l['retirado_em'] >= $de->toDateString() && $l['retirado_em'] <= $ate->toDateString());

        $dias = $doPeriodo->groupBy('retirado_em')->sortKeysDesc()->map(fn (Collection $doDia, string $dia) => [
            'dia' => $dia,
            'linhas' => $doDia->sortBy([['ordem', 'asc'], ['pedido', 'asc']])->values()->all(),
            'totais' => $this->totais($doDia),
            'deposito' => $this->deposito($doDia->where('situacao', self::PAGAR), Zion::fixoDoDia(Carbon::parse($dia))),
        ])->values()->all();

        $prejuizo = fn (Carbon $a, Carbon $b) => round((float) $linhas
            ->filter(fn ($l) => $l['retirado_em'] >= $a->toDateString() && $l['retirado_em'] <= $b->toDateString())
            ->sum(fn ($l) => min(0, (float) $l['prejuizo'])), 2);

        return [
            'dias' => $dias,
            'periodo' => [
                'totais' => $this->totais($doPeriodo),
                'deposito' => $this->deposito($doPeriodo->where('situacao', self::PAGAR), Zion::fixoDoPeriodo($de, $ate)),
            ],
            'prejuizo' => [
                'periodo' => round((float) $doPeriodo->sum(fn ($l) => min(0, (float) $l['prejuizo'])), 2),
                'semana' => $prejuizo($ate->copy()->startOfWeek(Carbon::MONDAY), $ate->copy()->endOfWeek(Carbon::SUNDAY)),
                'mes' => $prejuizo($ate->copy()->startOfMonth(), $ate->copy()->endOfMonth()),
                'linhas' => $doPeriodo->filter(fn ($l) => $l['prejuizo'] !== null)->sortBy('retirado_em')->values()->all(),
            ],
            'aberto' => $this->aberto(),
            'zion' => [
                ...Zion::config(),
                'hoje' => Zion::fixoDoDia(today()),
                'acumulado_mes' => Zion::fixoAcumuladoNoMes(today()),
            ],
        ];
    }

    /**
     * Tudo o que ainda não foi pago nem devolvido, de qualquer dia: o que
     * pagar na segunda (verde), o que espera a plataforma e o que está em
     * espera por devolução.
     *
     * @return array<string, mixed>
     */
    public function aberto(?Carbon $semanaDe = null, ?Carbon $semanaAte = null): array
    {
        $linhas = $this->linhas(ContaFornecedor::query()->with('order')
            ->whereNull('pago_fornecedor_em')->whereNull('devolvido_fornecedor_em')->get());
        $verdes = $linhas->where('situacao', self::PAGAR);
        $semanaAte ??= today();
        $semanaDe ??= $semanaAte->copy()->subDays(6);

        return [
            'pagar' => round((float) $verdes->sum('custo'), 2),
            'esperando' => round((float) $linhas->where('situacao', self::ESPERANDO)->sum('custo'), 2),
            'espera' => round((float) $linhas->where('situacao', self::ESPERA)->sum('custo'), 2),
            'total' => round((float) $linhas->sum('custo'), 2),
            'sem_custo' => $linhas->where('sem_custo', true)->count(),
            'deposito' => $this->deposito($verdes, Zion::fixoDoPeriodo($semanaDe, $semanaAte)),
            'pagar_por_dia' => $verdes->groupBy('retirado_em')->sortKeys()
                ->map(fn (Collection $l, string $dia) => ['dia' => $dia, 'valor' => round((float) $l->sum('custo'), 2), 'linhas' => $l->count()])->values()->all(),
            'espera_linhas' => $linhas->where('situacao', self::ESPERA)->sortBy('retirado_em')->values()->all(),
            'verdes_ids' => $verdes->pluck('id')->values()->all(),
        ];
    }

    /**
     * Card do topo da tela e aviso de segunda (pedido do Lira, 21/12/2026):
     * quanto pagar na próxima segunda = tudo que a plataforma já liberou e
     * ainda não foi pago à Kicool (inclui o atrasado). Cada dia desde a última
     * segunda mostra quanto entrou na soma e de qual marketplace, pelo dia em
     * que a plataforma liberou o dinheiro. Marcou como pago, sai da soma.
     *
     * @return array<string, mixed>
     */
    public function segunda(?Carbon $hoje = null): array
    {
        $hoje = ($hoje ?? today())->copy()->startOfDay();
        $alvo = $hoje->isMonday() ? $hoje->copy() : $hoje->copy()->next(Carbon::MONDAY);
        $desde = $alvo->copy()->subDays(7);

        $linhas = $this->linhas(ContaFornecedor::query()->with('order')
            ->whereNull('pago_fornecedor_em')->whereNull('devolvido_fornecedor_em')->get());
        $verdes = $linhas->where('situacao', self::PAGAR)->map(function (array $l) use ($hoje) {
            // Dia em que entrou na soma: o dia em que a plataforma liberou;
            // sem venda (prazo vencido, "pagar mesmo assim"), o vencimento ou hoje.
            $l['entrou_em'] = min($l['repasse_em'] ?? $l['vence_em'] ?? $hoje->toDateString(), $hoje->toDateString());

            return $l;
        });

        $porCanal = fn (Collection $l) => $l->groupBy('canal_nome')->map(fn (Collection $c, string $nome) => ['canal' => $nome, 'valor' => round((float) $c->sum('custo'), 2), 'linhas' => $c->count()])
            ->sortByDesc('valor')->values()->all();
        $antes = $verdes->filter(fn ($l) => $l['entrou_em'] < $desde->toDateString());
        $dias = [];
        for ($d = $desde->copy(); $d->lte($hoje); $d->addDay()) {
            $doDia = $verdes->where('entrou_em', $d->toDateString());
            $dias[] = ['dia' => $d->toDateString(), 'valor' => round((float) $doDia->sum('custo'), 2), 'linhas' => $doDia->count(), 'canais' => $porCanal($doDia)];
        }

        $atualizado = Setting::get(self::CHAVE_ATUALIZADO);

        return [
            'segunda' => $alvo->toDateString(),
            'desde' => $desde->toDateString(),
            'pagar' => round((float) $verdes->sum('custo'), 2),
            'atrasado' => ['valor' => round((float) $antes->sum('custo'), 2), 'linhas' => $antes->count(), 'canais' => $porCanal($antes)],
            'dias' => $dias,
            'canais' => $porCanal($verdes),
            'esperando' => round((float) $linhas->where('situacao', self::ESPERANDO)->sum('custo'), 2),
            'espera' => round((float) $linhas->where('situacao', self::ESPERA)->sum('custo'), 2),
            'verdes_ids' => $verdes->pluck('id')->values()->all(),
            'atualizado_em' => $atualizado ? Carbon::parse($atualizado)->toIso8601String() : null,
        ];
    }

    /** Setting com a hora da última conferência dos repasses (tela: "Atualizado em"). */
    public const CHAVE_ATUALIZADO = 'fornecedor.repasses_conferidos_em';

    /**
     * Quanto vai para cada lugar quando as linhas verdes forem pagas.
     * Linha sem venda (planilha sem pedido, compra com prazo) entra na Kicool
     * mas não tem dinheiro de plataforma: sai do que caiu das outras.
     *
     * @param  Collection<int, array<string, mixed>>  $verdes
     * @return array<string, float|int>
     */
    public function deposito(Collection $verdes, float $zionFixo = 0.0): array
    {
        $comVenda = $verdes->whereNotNull('repasse');
        $caiu = round((float) $comVenda->sum('repasse'), 2);
        $vendas = round((float) $comVenda->sum('venda'), 2);
        $kicool = round((float) $verdes->sum('custo'), 2);
        $imposto = round((float) $comVenda->sum('imposto'), 2);
        $zionPercentual = Zion::percentual($vendas, $caiu, $caiu - $kicool - $imposto);
        $zion = round($zionFixo + $zionPercentual, 2);

        return [
            'caiu' => $caiu,
            'vendas' => $vendas,
            'kicool' => $kicool,
            'imposto' => $imposto,
            'zion_fixo' => round($zionFixo, 2),
            'zion_percentual' => $zionPercentual,
            'zion' => $zion,
            'cora' => round($caiu - $kicool - $imposto - $zion, 2),
            'pedidos' => $comVenda->count(),
        ];
    }

    /**
     * @param  Collection<int, ContaFornecedor>  $contas
     * @return Collection<int, array<string, mixed>>
     */
    public function linhas(Collection $contas): Collection
    {
        $situacoes = $this->situacoes($contas);
        $liberacoes = $this->liberacoesFuturas($contas);

        return $contas->map(fn (ContaFornecedor $c) => $this->linha($c, $situacoes[$c->id], $liberacoes))->values();
    }

    /** @param  Collection<int, array<string, mixed>>  $linhas */
    private function totais(Collection $linhas): array
    {
        $soma = fn (string $situacao) => round((float) $linhas->where('situacao', $situacao)->sum('custo'), 2);

        return [
            'custo' => round((float) $linhas->sum('custo'), 2),
            self::PAGAR => $soma(self::PAGAR),
            self::ESPERA => $soma(self::ESPERA),
            self::ESPERANDO => $soma(self::ESPERANDO),
            self::PAGO => $soma(self::PAGO),
            self::DEVOLVIDO => $soma(self::DEVOLVIDO),
            'prejuizo' => round((float) $linhas->sum(fn ($l) => min(0, (float) $l['prejuizo'])), 2),
            'linhas' => $linhas->count(),
            'pedidos' => $linhas->whereNotNull('pedido')->count(),
        ];
    }

    /** @return array<string, mixed> */
    private function linha(ContaFornecedor $conta, array $situacao, array $liberacoes): array
    {
        $order = $conta->order;
        $venda = $order ? round((float) $order->total, 2) : null;
        $imposto = $venda !== null ? round($venda * self::aliquota() / 100, 2) : 0.0;
        $repasse = $conta->repasse_em ? round((float) $conta->repasse_valor, 2) : null;
        $custo = round((float) $conta->custo, 2);
        $perdaExtra = round((float) $conta->perda_extra, 2);

        // Resultado só quando já se sabe quanto a plataforma pagou (ou o Lira
        // decidiu pagar sem receber: devolução sem o produto voltar).
        $resultado = null;
        if ($repasse !== null || ($conta->decisao === ContaFornecedor::DECISAO_PAGAR && $order)) {
            $resultado = round(($repasse ?? 0) - $custo - $imposto - $perdaExtra, 2);
        } elseif ($perdaExtra > 0) {
            $resultado = -$perdaExtra;
        }

        $itens = collect($conta->itens ?? []);
        $ordem = [self::PAGAR => 0, self::ESPERA => 1, self::ESPERANDO => 2, self::PAGO => 3, self::DEVOLVIDO => 4];
        $canal = $conta->order_id ? $conta->canal : ContaFornecedor::ORIGEM_PLANILHA;

        return [
            'id' => $conta->id,
            'ordem' => $ordem[$situacao['situacao']],
            'pedido' => $conta->order_id,
            'canal' => $canal,
            'canal_nome' => self::CANAIS[$canal] ?? $canal,
            'externo' => $conta->external_order_id,
            'descricao' => $conta->descricao,
            'retirado_em' => $conta->retirado_em->toDateString(),
            'vendido_em' => $conta->vendido_em?->toDateString(),
            'itens' => $itens->map(fn ($i) => [
                'nome' => $i['nome'] ?? '',
                'sku' => $i['sku'] ?? null,
                'planilha' => $i['planilha'] ?? null,
                'qtd' => (int) ($i['qtd'] ?? 0),
                'custo' => round((float) ($i['custo'] ?? 0), 2),
            ])->values()->all(),
            'sem_custo' => $itens->contains(fn ($i) => (float) ($i['custo'] ?? 0) <= 0),
            'custo' => $custo,
            'venda' => $venda,
            'imposto' => $imposto,
            'repasse' => $repasse,
            'repasse_em' => $conta->repasse_em?->toDateString(),
            'vence_em' => $conta->vence_em?->toDateString(),
            'repasse_fonte' => $conta->repasse_fonte,
            'previsao' => $situacao['situacao'] === self::ESPERANDO && $conta->order_id ? $this->previsao($conta, $liberacoes) : null,
            'situacao' => $situacao['situacao'],
            'motivo' => $situacao['motivo'],
            'decisao' => $conta->decisao,
            'espera_manual' => filled($conta->espera_motivo),
            'pago_em' => $conta->pago_fornecedor_em?->toDateString(),
            'devolvido_em' => $conta->devolvido_fornecedor_em?->toDateString(),
            'perda_extra' => $perdaExtra ?: null,
            'perda_motivo' => $conta->perda_motivo,
            'resultado' => $resultado,
            'prejuizo' => $resultado !== null && $resultado < 0 ? $resultado : null,
            'observacao' => $conta->observacao,
        ];
    }

    /** Liberação futura do Mercado Pago (ML e site) por pedido, para a previsão. */
    private function liberacoesFuturas(Collection $contas): array
    {
        $ids = $contas->whereNull('repasse_em')->pluck('order_id')->filter()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return MercadoPagoPagamento::query()
            ->whereIn('order_id', $ids)
            ->whereIn('status', ['approved', 'authorized'])
            ->whereNotNull('data_liberacao')
            ->get(['order_id', 'data_liberacao'])
            ->groupBy('order_id')
            ->map(fn ($p) => Carbon::parse($p->max('data_liberacao'))->toDateString())
            ->all();
    }

    private function previsao(ContaFornecedor $conta, array $liberacoes): ?string
    {
        if (isset($liberacoes[$conta->order_id])) {
            return $liberacoes[$conta->order_id];
        }
        $dias = self::DIAS_ATE_LIBERAR[$conta->canal] ?? null;

        return $dias ? Carbon::parse($conta->retirado_em)->addDays($dias)->max(today())->toDateString() : null;
    }
}
