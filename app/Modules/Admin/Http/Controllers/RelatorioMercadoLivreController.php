<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Marketplace\Jobs\GerarRelatorioMercadoLivreJob;
use App\Modules\Marketplace\Support\Relatorio\RelatorioMercadoLivre;
use App\Modules\Marketplace\Support\Relatorio\TextoRelatorioMercadoLivre;
use App\Support\Rbac\Permissions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Relatório mensal do Mercado Livre (03/12/2026): o histórico de relatórios,
 * o relatório aberto, as otimizações do gestor e o texto para WhatsApp.
 * O lucro só aparece para quem tem financeiro.view.
 */
class RelatorioMercadoLivreController extends Controller
{
    public function index(Request $request): Response
    {
        $historico = DB::table('relatorios_canal')
            ->where('canal', RelatorioMercadoLivre::CANAL)
            ->orderByDesc('ate')->orderByDesc('de')
            ->get(['id', 'de', 'ate', 'gerado_em']);
        $id = $request->integer('id') ?: $historico->first()?->id;
        $linha = $id ? DB::table('relatorios_canal')->where('canal', RelatorioMercadoLivre::CANAL)->find($id) : null;
        $verLucro = Permissions::has($request->user(), 'financeiro.view');

        $dados = null;
        if ($linha) {
            $dados = json_decode($linha->dados, true);
            if (! $verLucro) {
                $dados['lucro'] = null;
                foreach ($dados['produtos'] as &$p) {
                    $p['lucro'] = $p['lucro_depois_ads'] = null;
                }
                unset($p);
            }
        }
        $mesPassado = now()->subMonthNoOverflow();

        return Inertia::render('Admin/RelatorioMercadoLivre/Index', [
            'historico' => $historico->map(fn ($h) => [
                'id' => $h->id,
                'de' => $h->de,
                'ate' => $h->ate,
                'gerado_em' => $h->gerado_em,
            ])->values(),
            'relatorio' => $linha ? [
                'id' => $linha->id,
                'gerado_em' => $linha->gerado_em,
                'otimizacoes' => $linha->otimizacoes,
                'dados' => $dados,
                'texto' => TextoRelatorioMercadoLivre::gerar($dados, $linha->otimizacoes, $verLucro),
            ] : null,
            'verLucro' => $verLucro,
            'sugestao' => [
                'de' => $mesPassado->copy()->startOfMonth()->toDateString(),
                'ate' => $mesPassado->copy()->endOfMonth()->toDateString(),
            ],
        ]);
    }

    public function gerar(Request $request): RedirectResponse
    {
        $dados = $request->validate([
            'de' => ['required', 'date'],
            'ate' => ['required', 'date', 'after_or_equal:de', 'before_or_equal:today'],
        ]);
        $de = Carbon::parse($dados['de']);
        $ate = Carbon::parse($dados['ate']);
        if ($de->diffInDays($ate) > 92) {
            return back()->withErrors(['de' => 'Escolha um período de até 3 meses.']);
        }
        GerarRelatorioMercadoLivreJob::dispatch($de->toDateString(), $ate->toDateString());

        return back()->with('success', 'Gerando o relatório. Ele aparece no histórico em cerca de 1 minuto: atualize a página.');
    }

    public function otimizacoes(Request $request, int $relatorio): RedirectResponse
    {
        $dados = $request->validate(['otimizacoes' => ['nullable', 'string', 'max:10000']]);
        $ok = DB::table('relatorios_canal')->where('canal', RelatorioMercadoLivre::CANAL)->where('id', $relatorio)
            ->update(['otimizacoes' => $dados['otimizacoes'] ?? null, 'updated_at' => now()]);
        abort_unless($ok || DB::table('relatorios_canal')->where('id', $relatorio)->exists(), 404);

        return back()->with('success', 'Otimizações salvas.');
    }
}
