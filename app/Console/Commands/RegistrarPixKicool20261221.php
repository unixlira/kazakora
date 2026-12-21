<?php

namespace App\Console\Commands;

use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Models\ContaFornecedor;
use App\Modules\Financeiro\Models\FornecedorPagamento;
use App\Modules\Financeiro\Support\ContaDoFornecedor;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Pix de 21/12/2026 do C6 para a Kicool (comprovante mostrado pelo Lira):
 * R$ 16.508,00 = bloco de novembro (R$ 13.538) + 9 maletas 85 de 07/12
 * (R$ 2.970). Registra o pagamento, liga a ele as linhas que o backfill já
 * marcou como pagas (retirada de 30/11 e maletas de 07/12) e cria uma linha
 * "retiradas de novembro antes de 30/11 (sem pedido ligado)" com o que falta
 * para fechar os R$ 16.508,00. Linha sem repasse vira "adiantado do C6".
 *
 * Rodar depois do deploy, primeiro só olhando:
 *   php artisan fornecedor:pix-21-12 --seco
 *   php artisan fornecedor:pix-21-12
 * --ligar=ID (repetível): pedido de novembro a ligar também, pelo custo dos
 * itens da Kicool; sai da linha "sem pedido".
 */
class RegistrarPixKicool20261221 extends Command
{
    protected $signature = 'fornecedor:pix-21-12
        {--seco : só mostra}
        {--ligar=* : pedido de novembro (id) a ligar ao pagamento}';

    protected $description = 'Registra o Pix de R$ 16.508 à Kicool (21/12/2026) e liga as linhas pagas';

    public const PIX = [
        'fornecedor' => 'Kicool',
        'pago_em' => '2026-12-21 10:23:47',
        'valor' => 16508.00,
        'conta_origem' => 'C6',
        'destino' => 'Kicool — Yanqing Cai (Nubank)',
        'transacao_id' => 'E3187249520261221132308857gBwzot',
        'autenticacao' => '01MACCBFZ3NG1R17JGNNZNJNKB',
        'observacao' => 'Já pago: bloco de novembro R$ 13.538 + 9 maletas 85 de 07/12 R$ 2.970 (comprovante do Lira, 21/12/2026).',
    ];

    public function handle(ContaDoFornecedor $conta): int
    {
        if (FornecedorPagamento::where('transacao_id', self::PIX['transacao_id'])->exists()) {
            $this->warn('Esse Pix já foi registrado. Nada foi feito.');

            return self::FAILURE;
        }
        $pagoEm = Carbon::parse(self::PIX['pago_em']);
        $brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');

        $pagas = ContaFornecedor::query()->with('order')->whereNotNull('pago_fornecedor_em')->whereNull('fornecedor_pagamento_id')
            ->where('retirado_em', '<=', '2026-12-07 23:59:59')->get();
        $novas = $this->pedidosDeNovembro(array_map('intval', (array) $this->option('ligar')));
        $ligado = round((float) $pagas->sum('custo') + $novas->sum('custo'), 2);
        $resto = round(self::PIX['valor'] - $ligado, 2);

        $this->line('Pix '.$brl(self::PIX['valor']).' de '.$pagoEm->format('d/m/Y H:i:s').' ('.self::PIX['transacao_id'].')');
        foreach ($pagas->groupBy(fn ($c) => $c->retirado_em->format('d/m').' '.$c->canal) as $chave => $grupo) {
            $semRepasse = $grupo->whereNull('repasse_em')->whereNotNull('order_id');
            $this->line(sprintf('  já pago %s: %d linhas %s%s', $chave, $grupo->count(), $brl($grupo->sum('custo')),
                $semRepasse->isNotEmpty() ? sprintf(' (%d sem repasse = adiantado %s)', $semRepasse->count(), $brl($semRepasse->sum('custo'))) : ''));
        }
        foreach ($novas as $n) {
            $this->line(sprintf('  ligar pedido #%d %s de %s: %s', $n['order_id'], $n['canal'], $n['retirado_em'], $brl($n['custo'])));
        }
        $this->line('  retiradas de novembro antes de 30/11 (sem pedido ligado): '.$brl($resto));
        if ($resto < 0) {
            $this->error('As linhas passam do valor do Pix. Nada foi feito.');

            return self::FAILURE;
        }
        if ($this->option('seco')) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($conta, $pagas, $novas, $resto) {
            $criadas = collect();
            foreach ($novas as $n) {
                $criadas->push(ContaFornecedor::create($n + ['origem' => ContaFornecedor::ORIGEM_AUTOMATICO]));
            }
            if ($resto > 0) {
                $criadas->push(ContaFornecedor::create([
                    'order_id' => null, 'canal' => ContaFornecedor::ORIGEM_PLANILHA, 'origem' => ContaFornecedor::ORIGEM_PLANILHA,
                    'retirado_em' => '2026-11-29', 'custo' => $resto, 'itens' => [],
                    'descricao' => 'Retiradas de novembro antes de 30/11 (sem pedido ligado)',
                ]));
            }
            $conta->registrarPagamento(self::PIX + ['registrado_por' => 'fornecedor:pix-21-12'], $pagas->concat($criadas));
        });
        $this->info('Pix registrado: '.$brl(self::PIX['valor']).'. Adiantado do C6 agora: '.$brl($conta->adiantado()['valor']));

        return self::SUCCESS;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function pedidosDeNovembro(array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }
        $jaNaConta = ContaFornecedor::whereIn('order_id', $ids)->pluck('order_id')->all();

        return Order::query()->with('items.product.parent')->whereIn('id', array_diff($ids, $jaNaConta))->get()
            ->map(function (Order $o) {
                $itens = RegistrarRetiradaFornecedor::itensDaKicool($o);

                return [
                    'order_id' => $o->id, 'canal' => $o->origin, 'external_order_id' => $o->external_order_id,
                    'vendido_em' => $o->created_at->toDateString(), 'retirado_em' => ($o->packed_at ?? $o->created_at)->toDateString(),
                    'custo' => round((float) collect($itens)->sum(fn ($i) => $i['custo'] * $i['qtd']), 2), 'itens' => $itens,
                ];
            })->filter(fn ($n) => $n['custo'] > 0)->values();
    }
}
