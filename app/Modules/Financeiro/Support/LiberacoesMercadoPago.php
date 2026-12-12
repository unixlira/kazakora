<?php

namespace App\Modules\Financeiro\Support;

use App\Modules\Financeiro\Models\MercadoPagoLiberacao;
use App\Services\MercadoPago\MercadoPagoWalletService;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Razão do Mercado Pago (auditoria de 03/12/2026): grava as linhas do
 * relatório de liberações, uma por movimento. É a fonte de verdade do que o
 * Mercado Livre pagou por venda depois de liberado: o líquido do pagamento,
 * o frete do comprador creditado à parte ("shipping"), o reembolso de
 * tarifa/frete e o débito de mediação e frete de devolução
 * ("reserve_for_bpp_shipping_return"), que o detalhe do pagamento na API
 * não mostra.
 *
 * Os relatórios se sobrepõem (janelas de 3 a 4 dias pedidas de hora em hora);
 * o movimento é identificado por data, pagamento, descrição e valores (sem o
 * saldo corrente, que muda de relatório para relatório), para não gravar o
 * mesmo movimento duas vezes.
 */
class LiberacoesMercadoPago
{
    public function __construct(private readonly MercadoPagoWalletService $wallet) {}

    /**
     * @param  list<array<string, string>>  $linhas
     */
    public function gravar(array $linhas): int
    {
        $novas = 0;
        $vistas = [];
        foreach ($linhas as $l) {
            $dados = [
                'data' => Carbon::parse($l['DATE'])->setTimezone(config('app.timezone')),
                'mp_payment_id' => (string) $l['SOURCE_ID'],
                'descricao' => mb_substr((string) ($l['DESCRIPTION'] ?? ''), 0, 60) ?: null,
                'credito' => round((float) ($l['NET_CREDIT_AMOUNT'] ?? 0), 2),
                'debito' => round((float) ($l['NET_DEBIT_AMOUNT'] ?? 0), 2),
                'bruto' => ($l['GROSS_AMOUNT'] ?? '') !== '' ? round((float) $l['GROSS_AMOUNT'], 2) : null,
                'tarifa' => ($l['MP_FEE_AMOUNT'] ?? '') !== '' ? round((float) $l['MP_FEE_AMOUNT'], 2) : null,
                'saldo' => ($l['BALANCE_AMOUNT'] ?? '') !== '' ? round((float) $l['BALANCE_AMOUNT'], 2) : null,
            ];
            // O mesmo movimento volta em todo relatório que cobre a data, e o
            // BALANCE_AMOUNT muda de um relatório para outro (é o saldo
            // corrente da janela pedida). Por isso a identidade do movimento
            // é data + pagamento + descrição + valores, SEM o saldo (11/12/2026:
            // o saldo na chave gravou o mesmo movimento até 6 vezes e deixou a
            // taxa do ML negativa). Dois movimentos iguais no MESMO relatório
            // contam como dois: a N-ésima repetição só entra se ainda não
            // houver N gravadas.
            $id = [
                $dados['data']->format('Y-m-d H:i:s'), $dados['mp_payment_id'], (string) $dados['descricao'],
                number_format($dados['credito'], 2, '.', ''), number_format($dados['debito'], 2, '.', ''),
                $dados['bruto'] === null ? '' : number_format($dados['bruto'], 2, '.', ''),
            ];
            $base = implode('|', $id);
            $vez = $vistas[$base] = ($vistas[$base] ?? 0) + 1;

            $jaGravadas = MercadoPagoLiberacao::query()
                ->where('data', $dados['data'])
                ->where('mp_payment_id', $dados['mp_payment_id'])
                ->where(fn ($q) => $dados['descricao'] === null ? $q->whereNull('descricao') : $q->where('descricao', $dados['descricao']))
                ->where('credito', $dados['credito'])
                ->where('debito', $dados['debito'])
                ->where(fn ($q) => $dados['bruto'] === null ? $q->whereNull('bruto') : $q->where('bruto', $dados['bruto']))
                ->count();
            if ($jaGravadas >= $vez) {
                continue;
            }

            MercadoPagoLiberacao::query()->firstOrCreate(['chave' => sha1($base.'|'.$vez)], $dados);
            $novas++;
        }

        return $novas;
    }

    /**
     * Baixa todos os relatórios prontos cuja janela termina a partir da data
     * e grava as linhas.
     *
     * @return array{relatorios: int, linhas: int, erros: list<string>}
     */
    public function importar(Carbon $desde): array
    {
        $resumo = ['relatorios' => 0, 'linhas' => 0, 'erros' => []];
        $relatorios = collect($this->wallet->readyReports())
            ->filter(fn ($r) => $r['end_date'] !== '' && Carbon::parse($r['end_date'])->gte($desde))
            // Uma cópia por janela (a lista repete a mesma janela pedida várias vezes): a mais nova.
            ->sortByDesc('date_created')
            ->unique(fn ($r) => $r['begin_date'].'|'.$r['end_date']);

        foreach ($relatorios as $relatorio) {
            try {
                $resumo['linhas'] += $this->gravar($this->wallet->downloadLines($relatorio['file_name']));
                $resumo['relatorios']++;
            } catch (Throwable $erro) {
                $resumo['erros'][] = $relatorio['file_name'].': '.$erro->getMessage();
            }
        }

        return $resumo;
    }

    /**
     * Líquido no razão por pagamento (crédito − débito de todas as linhas).
     *
     * @param  iterable<string|int>  $pagamentos
     * @return array<string, float>
     */
    public static function liquidoPorPagamento(iterable $pagamentos): array
    {
        $ids = collect($pagamentos)->map(fn ($id) => (string) $id)->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        return MercadoPagoLiberacao::query()
            ->whereIn('mp_payment_id', $ids)
            ->selectRaw('mp_payment_id, SUM(credito) - SUM(debito) as liquido')
            ->groupBy('mp_payment_id')
            ->pluck('liquido', 'mp_payment_id')
            ->map(fn ($v) => round((float) $v, 2))
            ->all();
    }
}
