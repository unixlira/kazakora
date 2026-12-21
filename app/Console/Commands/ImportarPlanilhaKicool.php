<?php

namespace App\Console\Commands;

use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Models\ContaFornecedor;
use App\Modules\Financeiro\Support\ContaDoFornecedor;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Dívida antiga com a Kicool (pedido do Lira em 21/12/2026): lê a planilha
 * dele (item, quantidade, valor, total, dia da retirada) e liga cada item aos
 * pedidos embalados naquele dia, para a tela Conta do fornecedor saber quais
 * já podem ser pagos (a plataforma pagou a venda) e quais esperam.
 *
 * O valor da planilha é o que vale para a dívida (não o custo cadastrado).
 * Item da planilha sem pedido vira linha "sem pedido ligado"; o total de
 * cada dia fecha com a planilha. Sai um relatório das diferenças: item sem
 * pedido, pedido da Kicool embalado no dia sem item na planilha e preço da
 * planilha diferente do custo cadastrado.
 *
 * CSV: data,item,qtd,valor,total,produtos,vence_em,pago
 *   produtos = ids dos produtos (pai) separados por ";"; "246x2" quando uma
 *   unidade do pedido vale 2 da planilha (kit com 2). Vazio = sem pedido.
 *   vence_em = compra com prazo (ex.: cesto de bambu, 30 dias).
 *   pago = 1 quando o Lira já pagou a linha (ex.: 9 maletas 85 de 07/12, R$ 2.970):
 *   os pedidos são ligados a ela e entram como pagos, fora da dívida.
 *
 * Retirada de 30/11 (101 pedidos) e o bloco de novembro já foram pagos
 * (Lira, 21/12/2026): use --quitar-antes=2026-12-07.
 *
 *   php artisan fornecedor:planilha database/data/kicool_planilha_2026-12-21.csv --seco
 *   php artisan fornecedor:planilha ... --quitar-antes=2026-12-07   (linhas abertas antes disso = já pagas)
 */
class ImportarPlanilhaKicool extends Command
{
    protected $signature = 'fornecedor:planilha
        {arquivo : CSV da planilha}
        {--seco : só mostra o relatório, não grava}
        {--quitar-antes= : marca como pagas as linhas abertas com retirada antes deste dia (não estão na planilha = já pagas)}';

    protected $description = 'Registra a dívida antiga da planilha da Kicool ligando os itens aos pedidos embalados em cada dia';

    /** Ordem de procura do pedido em volta do dia da planilha (embalou no dia, no seguinte, no anterior...). */
    private const JANELA = [0, 1, -1, 2];

    private const ORIGENS_SEM_RETIRADA = [
        Order::ORIGIN_MANUAL_INVOICE, Order::ORIGIN_PURCHASE_RETURN_INVOICE, Order::ORIGIN_SALES_RETURN_INVOICE, Order::ORIGIN_BONUS_INVOICE,
    ];

    public function handle(): int
    {
        $caminho = (string) $this->argument('arquivo');
        $caminho = is_file($caminho) ? $caminho : base_path($caminho);
        if (! is_file($caminho)) {
            $this->error("Arquivo não encontrado: {$caminho}");

            return self::FAILURE;
        }
        $planilha = $this->ler($caminho);
        $datas = $planilha->pluck('data')->unique()->sort()->values();
        $jaTem = ContaFornecedor::query()->where('origem', ContaFornecedor::ORIGEM_PLANILHA)
            ->whereBetween('retirado_em', [$datas->first(), $datas->last().' 23:59:59'])->pluck('retirado_em')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())->intersect($datas);
        if ($jaTem->isNotEmpty()) {
            $this->error('Essa planilha já foi registrada (há linhas de planilha nesses dias). Nada foi feito.');

            return self::FAILURE;
        }

        // Unidades disponíveis: itens da Kicool de pedidos embalados perto das datas, ainda fora da conta.
        $pool = $this->unidadesDosPedidos($datas);

        // Passo 1: só o mesmo dia; passo 2: dias vizinhos (embalou no dia seguinte, etc.).
        $planilha = $planilha->all();
        foreach (self::JANELA as $distancia) {
            foreach ($planilha as &$linha) {
                if ($linha['falta'] <= 0 || $linha['produtos'] === []) {
                    continue;
                }
                $dia = Carbon::parse($linha['data'])->addDays($distancia)->toDateString();
                foreach ($linha['produtos'] as $pid => $fator) {
                    foreach ($pool as &$unidade) {
                        if ($linha['falta'] <= 0) {
                            break 2;
                        }
                        if ($unidade['pid'] !== $pid || $unidade['dia'] !== $dia || $unidade['livre'] <= 0) {
                            continue;
                        }
                        $usar = min($unidade['livre'], (int) ceil($linha['falta'] / $fator));
                        $unidade['livre'] -= $usar;
                        $linha['falta'] = max(0, $linha['falta'] - $usar * $fator);
                        $linha['ligados'][] = ['order_id' => $unidade['order_id'], 'pid' => $pid, 'nome' => $unidade['nome'], 'qtd' => $usar, 'fator' => $fator, 'cadastro' => $unidade['custo']];
                    }
                    unset($unidade);
                }
            }
            unset($linha);
        }
        $planilha = collect($planilha);

        [$contas, $semPedido] = $this->montar($planilha);
        $relatorio = $this->relatorio($planilha, $pool, $contas, $semPedido);
        $this->line($relatorio);
        $arquivoRelatorio = 'fornecedor/planilha-kicool-'.now()->format('Ymd-His').($this->option('seco') ? '-seco' : '').'.txt';
        Storage::disk('local')->put($arquivoRelatorio, $relatorio);
        $this->info('Relatório salvo em storage/app/'.$arquivoRelatorio);
        // Ligação de cada linha da planilha aos pedidos (para conferir ou montar a planilha de volta).
        Storage::disk('local')->put(str_replace('.txt', '-ligacoes.json', $arquivoRelatorio), json_encode($planilha->map(fn ($l) => [
            'linha' => $l['linha'], 'data' => $l['data'], 'item' => $l['item'], 'qtd' => $l['qtd'], 'valor' => $l['valor'], 'total' => $l['total'],
            'pago' => $l['pago'], 'sem_pedido' => $l['falta'], 'vence_em' => $l['vence_em'],
            'pedidos' => array_map(fn ($x) => ['order_id' => $x['order_id'], 'unidades' => $x['qtd'] * $x['fator'], 'nome' => $x['nome']], $l['ligados']),
        ])->values(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        if ($this->option('seco')) {
            return self::SUCCESS;
        }

        DB::transaction(function () use ($contas, $semPedido) {
            $pedidos = Order::query()->whereIn('id', array_keys($contas))->get()->keyBy('id');
            foreach ($contas as $orderId => $conta) {
                $order = $pedidos[$orderId];
                ContaFornecedor::query()->create([
                    'order_id' => $orderId,
                    'canal' => $order->origin,
                    'external_order_id' => $order->external_order_id,
                    'vendido_em' => $order->created_at?->toDateString(),
                    'retirado_em' => $conta['data'],
                    'custo' => round($conta['custo'], 2),
                    'itens' => $conta['itens'],
                    'origem' => ContaFornecedor::ORIGEM_PLANILHA,
                    'pago_fornecedor_em' => $conta['pago'] ? now() : null,
                    'observacao' => $conta['pago'] ? 'Já pago (planilha de pagos do Lira, 21/12/2026)' : null,
                ]);
            }
            foreach ($semPedido as $linha) {
                ContaFornecedor::query()->create([
                    'order_id' => null,
                    'canal' => ContaFornecedor::ORIGEM_PLANILHA,
                    'retirado_em' => $linha['data'],
                    'custo' => $linha['custo'],
                    'itens' => [['product_id' => null, 'nome' => $linha['item'], 'planilha' => $linha['item'], 'qtd' => $linha['qtd'], 'custo' => $linha['unitario']]],
                    'origem' => ContaFornecedor::ORIGEM_PLANILHA,
                    'descricao' => $linha['qtd'].'× '.$linha['item'].' (planilha, sem pedido ligado)',
                    'vence_em' => $linha['vence_em'],
                    'pago_fornecedor_em' => $linha['pago'] ? now() : null,
                    'observacao' => $linha['pago'] ? 'Já pago (planilha de pagos do Lira, 21/12/2026)' : null,
                ]);
            }

            if ($antes = $this->option('quitar-antes')) {
                $n = ContaFornecedor::query()->where('retirado_em', '<', Carbon::parse($antes)->toDateString())
                    ->where('origem', '!=', ContaFornecedor::ORIGEM_PLANILHA)
                    ->whereNull('pago_fornecedor_em')->whereNull('devolvido_fornecedor_em')
                    ->update(['pago_fornecedor_em' => now(), 'observacao' => 'Fora da planilha da Kicool de 21/12/2026: já pago']);
                $this->info("{$n} linha(s) antigas marcadas como pagas.");
            }
        });

        $this->info(sprintf('%d pedido(s) ligados e %d linha(s) sem pedido registradas.', count($contas), count($semPedido)));

        return self::SUCCESS;
    }

    /** @return Collection<int, array<string, mixed>> */
    private function ler(string $caminho): Collection
    {
        $linhas = array_map('str_getcsv', file($caminho, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
        $cabecalho = array_map('trim', array_shift($linhas));

        return collect($linhas)->map(function (array $l, int $i) use ($cabecalho) {
            $r = array_combine($cabecalho, array_pad($l, count($cabecalho), ''));
            $produtos = [];
            foreach (array_filter(explode(';', (string) $r['produtos'])) as $p) {
                [$id, $fator] = array_pad(explode('x', strtolower(trim($p))), 2, 1);
                $produtos[(int) $id] = max(1, (int) $fator);
            }
            $qtd = (int) $r['qtd'];
            $total = round((float) $r['total'], 2);

            return [
                'linha' => $i + 2,
                'data' => Carbon::parse($r['data'])->toDateString(),
                'item' => trim((string) $r['item']),
                'qtd' => $qtd,
                'valor' => round((float) $r['valor'], 2),
                'total' => $total,
                // O total da planilha manda (às vezes qtd × valor não fecha).
                'unitario' => $qtd > 0 ? round($total / $qtd, 4) : $total,
                'produtos' => $produtos,
                'vence_em' => filled($r['vence_em'] ?? null) ? Carbon::parse($r['vence_em'])->toDateString() : null,
                'falta' => $qtd,
                'ligados' => [],
                // Linha que o Lira já pagou (ex.: maleta 85 de 07/12): liga aos pedidos, mas entra como paga.
                'pago' => in_array(strtolower(trim((string) ($r['pago'] ?? ''))), ['1', 'sim', 's', 'pago'], true),
            ];
        });
    }

    /** @return list<array<string, mixed>> uma entrada por item de pedido (unidades livres) */
    private function unidadesDosPedidos(Collection $datas): array
    {
        $de = Carbon::parse($datas->first())->subDays(2)->startOfDay();
        $ate = Carbon::parse($datas->last())->addDays(3)->startOfDay();
        $jaNaConta = ContaFornecedor::query()->whereNotNull('order_id')->pluck('order_id')->all();

        $pool = [];
        Order::query()->with('items.product.parent')
            ->whereNotNull('packed_at')->whereBetween('packed_at', [$de, $ate])
            ->whereNotIn('origin', self::ORIGENS_SEM_RETIRADA)
            ->whereNotIn('id', $jaNaConta)
            ->orderBy('packed_at')->orderBy('id')
            ->chunk(200, function ($pedidos) use (&$pool) {
                foreach ($pedidos as $order) {
                    foreach ($order->items as $item) {
                        if (! ContaDoFornecedor::ehDaKicool($item->product)) {
                            continue;
                        }
                        $pool[] = [
                            'order_id' => $order->id,
                            'canal' => $order->origin,
                            'dia' => $order->packed_at->toDateString(),
                            'pid' => (int) ($item->product?->parent_product_id ?: $item->product_id),
                            'nome' => (string) $item->product_name,
                            'qtd' => (int) $item->quantity,
                            'livre' => (int) $item->quantity,
                            'custo' => round((float) ($item->product?->cost_price ?: $item->product?->parent?->cost_price ?: 0), 2),
                        ];
                    }
                }
            });

        return $pool;
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: list<array<string, mixed>>} */
    private function montar(Collection $planilha): array
    {
        $contas = [];
        $semPedido = [];
        foreach ($planilha as $linha) {
            foreach ($linha['ligados'] as $l) {
                $conta = &$contas[$l['order_id']];
                $conta ??= ['data' => $linha['data'], 'custo' => 0.0, 'itens' => [], 'pago' => true];
                $conta['pago'] = $conta['pago'] && $linha['pago'];
                // A dívida conta no dia da planilha mais antigo que o pedido atendeu.
                $conta['data'] = min($conta['data'], $linha['data']);
                $unitario = round($linha['unitario'] * $l['fator'], 2);
                $conta['itens'][] = ['product_id' => $l['pid'], 'nome' => $l['nome'], 'planilha' => $linha['item'], 'qtd' => $l['qtd'], 'custo' => $unitario];
                // Última unidade de uma linha que não fecha (kit 2, total quebrado): acerta o centavo pelo total.
                $conta['custo'] += $unitario * $l['qtd'];
                unset($conta);
            }
            if ($linha['falta'] > 0) {
                $semPedido[] = [
                    'data' => $linha['data'], 'item' => $linha['item'], 'qtd' => $linha['falta'],
                    'unitario' => round($linha['unitario'], 2), 'custo' => round($linha['unitario'] * $linha['falta'], 2), 'vence_em' => $linha['vence_em'], 'pago' => $linha['pago'],
                ];
            }
        }

        // O total de cada dia tem que fechar com a planilha: a diferença de
        // arredondamento (total ÷ qtd, kit de 2 com unidade ímpar) vai na linha sem pedido ou no último pedido.
        foreach ($planilha->groupBy(fn ($l) => $l['data'].'|'.($l['pago'] ? 1 : 0)) as $chave => $linhas) {
            [$dia, $pago] = explode('|', $chave);
            $pago = $pago === '1';
            $doGrupo = fn (array $l) => $l['data'] === $dia && $l['pago'] === $pago;
            $esperado = round((float) $linhas->sum('total'), 2);
            $registrado = round(collect($contas)->filter($doGrupo)->sum('custo') + collect($semPedido)->filter($doGrupo)->sum('custo'), 2);
            $diferenca = round($esperado - $registrado, 2);
            if (abs($diferenca) < 0.005) {
                continue;
            }
            $ultimo = collect($contas)->filter($doGrupo)->keys()->last();
            if ($ultimo !== null) {
                $contas[$ultimo]['custo'] = round($contas[$ultimo]['custo'] + $diferenca, 2);
            }
        }

        return [$contas, $semPedido];
    }

    private function relatorio(Collection $planilha, array $pool, array $contas, array $semPedido): string
    {
        $brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');
        $saida = ['PLANILHA DA KICOOL x PEDIDOS EMBALADOS — '.now()->format('d/m/Y H:i'), ''];

        $pagas = $planilha->where('pago', true);
        $planilha = $planilha->where('pago', false);
        $contas = array_filter($contas, fn ($c) => ! $c['pago']);
        $semPedido = array_values(array_filter($semPedido, fn ($l) => ! $l['pago']));

        $saida[] = 'TOTAL POR DIA, SÓ O QUE ESTÁ EM ABERTO (planilha = registrado)';
        foreach ($planilha->groupBy('data') as $dia => $linhas) {
            $registrado = collect($contas)->where('data', $dia)->sum('custo') + collect($semPedido)->where('data', $dia)->sum('custo');
            $saida[] = sprintf('  %s  planilha %s  registrado %s  (%d pedidos, %s sem pedido)', Carbon::parse($dia)->format('d/m'), $brl($linhas->sum('total')),
                $brl($registrado), collect($contas)->where('data', $dia)->count(), $brl(collect($semPedido)->where('data', $dia)->sum('custo')));
        }
        $saida[] = sprintf('  TOTAL planilha %s  registrado %s', $brl($planilha->sum('total')), $brl(collect($contas)->sum('custo') + collect($semPedido)->sum('custo')));

        if ($pagas->isNotEmpty()) {
            $saida[] = '';
            $saida[] = 'JÁ PAGAS (ligadas aos pedidos e marcadas como pagas)';
            foreach ($pagas as $l) {
                $saida[] = sprintf('  %s  %d× %s = %s (%d sem pedido)', Carbon::parse($l['data'])->format('d/m'), $l['qtd'], $l['item'], $brl($l['total']), $l['falta']);
            }
        }

        $saida[] = '';
        $saida[] = 'ITEM DA PLANILHA SEM PEDIDO (vira linha "sem pedido ligado")';
        foreach ($semPedido as $l) {
            $saida[] = sprintf('  %s  %d× %s = %s', Carbon::parse($l['data'])->format('d/m'), $l['qtd'], $l['item'], $brl($l['custo']));
        }

        $saida[] = '';
        $saida[] = 'PEDIDO DA KICOOL EMBALADO NO DIA SEM ITEM NA PLANILHA (não entrou na dívida)';
        $datas = $planilha->pluck('data')->unique()->all();
        foreach ($pool as $u) {
            if ($u['livre'] > 0 && in_array($u['dia'], $datas, true)) {
                $saida[] = sprintf('  %s  #%d %s  %d× %s (custo cadastrado %s)', Carbon::parse($u['dia'])->format('d/m'), $u['order_id'], $u['canal'], $u['livre'], $u['nome'], $brl($u['custo']));
            }
        }

        $saida[] = '';
        $saida[] = 'PREÇO DA PLANILHA DIFERENTE DO CUSTO CADASTRADO (vale o da planilha)';
        $vistos = [];
        foreach ($planilha as $linha) {
            if (abs($linha['qtd'] * $linha['valor'] - $linha['total']) >= 0.01) {
                $saida[] = sprintf('  %s  %s: %d × %s = %s, mas a planilha diz %s', Carbon::parse($linha['data'])->format('d/m'), $linha['item'], $linha['qtd'], $brl($linha['valor']), $brl($linha['qtd'] * $linha['valor']), $brl($linha['total']));
            }
            foreach ($linha['ligados'] as $l) {
                $planilhaUn = round($linha['valor'] * $l['fator'], 2);
                $chave = $l['pid'].'|'.$planilhaUn;
                if (isset($vistos[$chave]) || abs($planilhaUn - $l['cadastro']) < 0.01) {
                    continue;
                }
                $vistos[$chave] = true;
                $saida[] = sprintf('  %s: planilha %s, cadastro %s (%s)', $linha['item'], $brl($planilhaUn), $l['cadastro'] > 0 ? $brl($l['cadastro']) : 'SEM CUSTO', $l['nome']);
            }
        }

        return implode("\n", $saida)."\n";
    }
}
