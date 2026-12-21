<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Financeiro\Models\ContaFornecedor;
use App\Modules\Financeiro\Support\ContaDoFornecedor;
use App\Modules\Financeiro\Support\Zion;
use App\Support\Rbac\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Financeiro › Conta do fornecedor (pedido do Lira em 21/12/2026): a dívida
 * com a Kicool por dia de retirada, igual à planilha dele, com a cor de cada
 * pedido (verde = a plataforma pagou, pode pagar; amarelo = devolução, não
 * paga; neutro = esperando) e, embaixo de cada dia, quanto vai para a Kicool,
 * DAS, Zion e o lucro para a Cora. Regras em ContaDoFornecedor.
 *
 * ?dia=AAAA-MM-DD abre direto no dia; &ver=semana|mes mostra o período.
 */
class ContaFornecedorController extends Controller
{
    private const VER = ['dia', 'semana', 'mes'];

    public function index(Request $request, ContaDoFornecedor $conta): Response
    {
        $dia = $this->data($request->query('dia')) ?? today();
        $ver = in_array($request->query('ver'), self::VER, true) ? $request->query('ver') : 'dia';
        [$de, $ate] = match ($ver) {
            'semana' => [$dia->copy()->startOfWeek(Carbon::MONDAY), $dia->copy()->endOfWeek(Carbon::SUNDAY)->startOfDay()],
            'mes' => [$dia->copy()->startOfMonth(), $dia->copy()->endOfMonth()->startOfDay()],
            default => [$dia->copy(), $dia->copy()],
        };

        return Inertia::render('Admin/Financeiro/ContaFornecedor', [
            'filtro' => ['dia' => $dia->toDateString(), 'ver' => $ver, 'de' => $de->toDateString(), 'ate' => $ate->toDateString(), 'hoje' => today()->toDateString()],
            'painel' => $conta->painel($de, $ate),
            'segunda' => $conta->segunda(),
            // Dias com retirada, para o seletor pular direto (últimos 120 dias).
            'diasComRetirada' => ContaFornecedor::query()->where('retirado_em', '>=', today()->subDays(120)->toDateString())
                ->distinct()->orderByDesc('retirado_em')->pluck('retirado_em')->map(fn ($d) => Carbon::parse($d)->toDateString())->values(),
            'aliquota' => ContaDoFornecedor::aliquota(),
            'zionBases' => Zion::BASES,
            'podeEditar' => Permissions::has($request->user(), 'financeiro.edit'),
        ]);
    }

    /** Uma ação numa linha: pagar, desfazer, pôr/tirar da espera, devolvido, perda. */
    public function acao(Request $request, ContaFornecedor $conta): RedirectResponse
    {
        $dados = $request->validate([
            'acao' => ['required', Rule::in(['pagar', 'desfazer_pago', 'espera', 'tirar_espera', 'pagar_mesmo_assim', 'devolvido', 'desfazer_devolvido', 'perda'])],
            'motivo' => ['nullable', 'string', 'max:200'],
            'valor' => ['nullable', 'numeric', 'min:0', 'max:999999'],
        ]);
        $quem = $request->user()?->name ?? 'admin';

        $mensagem = match ($dados['acao']) {
            'pagar' => $this->marcarPago($conta, $quem),
            'desfazer_pago' => tap('Pagamento desfeito: a linha voltou para a conta.', fn () => $conta->forceFill(['pago_fornecedor_em' => null, 'observacao' => $this->obs($conta, "pagamento desfeito por {$quem}")])->save()),
            'espera' => tap('Linha colocada em espera.', fn () => $conta->forceFill(['espera_motivo' => ($dados['motivo'] ?? null) ?: 'Em espera (marcado à mão)', 'decisao' => null, 'decidido_em' => now()])->save()),
            'tirar_espera' => tap('Saiu da espera.', fn () => $conta->forceFill(['espera_motivo' => null, 'decidido_em' => now()])->save()),
            'pagar_mesmo_assim' => tap('Vai entrar no pagamento.', fn () => $conta->forceFill(['decisao' => ContaFornecedor::DECISAO_PAGAR, 'espera_motivo' => null, 'decidido_em' => now()])->save()),
            'devolvido' => tap('Produto devolvido à Kicool: saiu da dívida.', fn () => $conta->forceFill(['devolvido_fornecedor_em' => now(), 'observacao' => $this->obs($conta, 'devolvido à Kicool por '.$quem.(($dados['motivo'] ?? null) ? ': '.$dados['motivo'] : ''))])->save()),
            'desfazer_devolvido' => tap('Devolução desfeita: a linha voltou para a conta.', fn () => $conta->forceFill(['devolvido_fornecedor_em' => null, 'observacao' => $this->obs($conta, "devolução desfeita por {$quem}")])->save()),
            'perda' => tap('Perda lançada.', fn () => $conta->forceFill(['perda_extra' => ($dados['valor'] ?? 0) ?: null, 'perda_motivo' => $dados['motivo'] ?? null])->save()),
        };

        return back()->with('success', $mensagem);
    }

    /** "Marcar como pago" de várias linhas verdes de uma vez (o pagamento da segunda). */
    public function pagarVarios(Request $request, ContaDoFornecedor $painel): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:2000'], 'ids.*' => ['integer']])['ids'];
        $contas = ContaFornecedor::query()->with('order')->whereIn('id', $ids)->whereNull('pago_fornecedor_em')->get();
        $situacoes = $painel->situacoes($contas);
        $verdes = $contas->filter(fn ($c) => $situacoes[$c->id]['situacao'] === ContaDoFornecedor::PAGAR);
        $quem = $request->user()?->name ?? 'admin';
        foreach ($verdes as $conta) {
            $this->marcarPago($conta, $quem);
        }

        return back()->with('success', sprintf('%d %s como pago (R$ %s). Dá para desfazer em cada linha.',
            $verdes->count(), $verdes->count() === 1 ? 'linha marcada' : 'linhas marcadas', number_format((float) $verdes->sum('custo'), 2, ',', '.')));
    }

    public function zion(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'fixo_mensal' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'percentual' => ['required', 'numeric', 'min:0', 'max:100'],
            'base' => ['required', Rule::in(array_keys(Zion::BASES))],
        ]);
        Zion::salvar((float) $dados['fixo_mensal'], (float) $dados['percentual'], $dados['base']);

        return back()->with('success', 'Zion atualizado.');
    }

    private function marcarPago(ContaFornecedor $conta, string $quem): string
    {
        $conta->forceFill(['pago_fornecedor_em' => now(), 'observacao' => $this->obs($conta, "pago por {$quem}")])->save();

        return 'Marcado como pago. Dá para desfazer.';
    }

    /** Histórico curto na observação (quem fez o quê e quando). */
    private function obs(ContaFornecedor $conta, string $texto): string
    {
        return mb_substr(trim(($conta->observacao ? $conta->observacao.' · ' : '').now()->format('d/m H:i').' '.$texto), -255);
    }

    private function data(mixed $valor): ?Carbon
    {
        if (! is_string($valor) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
            return null;
        }
        [$ano, $mes, $dia] = array_map('intval', explode('-', $valor));

        return checkdate($mes, $dia, $ano) ? Carbon::create($ano, $mes, $dia)->startOfDay() : null;
    }
}
