<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Support\ContributionMargin;
use App\Modules\Marketplace\Support\PedidosDoMarketplace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Painel › Marketplaces › pedidos de um canal (pedido do Lira em
 * 02/12/2026): /admin/painel/marketplaces/{shopee|mercado-livre|...}.
 * Lista cada pedido com preço de venda (nota), custo, pago pela
 * plataforma, descontos da plataforma e margem de contribuição; o olho
 * abre o detalhe do pagamento (detalhe(), JSON).
 *
 * A conta é a do painel (PedidosDoMarketplace sobre ContributionMargin).
 * Só marketplaces; site próprio não tem esta tela. Lucro é financeiro:
 * só quem tem financeiro.view (a mesma regra do Resultado do painel; quem
 * só vê relatorios.view não vê lucro em nenhuma tela).
 */
class MarketplacePedidosController extends Controller
{
    private const POR_PAGINA = 50;

    private const PERIODOS = ['mes', 'mes_passado', '30dias', 'personalizado'];

    public function __construct(private PedidosDoMarketplace $pedidos) {}

    public function index(Request $request, string $canal): Response|JsonResponse
    {
        $canalMetrica = PedidosDoMarketplace::canalDoSlug($canal);
        abort_if($canalMetrica === null, 404);

        $filtro = $this->filtro($request);
        $busca = trim((string) $request->query('busca', ''));
        $cancelados = $request->boolean('cancelados');

        // Buscar um pedido pelo número acha em qualquer data (03/12/2026: o
        // Lira procurou um pedido de novembro com o filtro em dezembro e não
        // achou). Com busca, o período vira os últimos 12 meses.
        $buscaAmpliada = $busca !== '';
        if ($buscaAmpliada) {
            $filtro['de'] = Carbon::today()->subDays(365);
            $filtro['ate'] = Carbon::today();
            $filtro['fim'] = Carbon::tomorrow();
        }

        $lista = $this->pedidos->listar($filtro['de'], $filtro['fim'], $canalMetrica, $cancelados);

        $linhas = collect($lista['linhas']);
        if ($busca !== '') {
            $termo = Str::lower(Str::ascii($busca));
            $linhas = $linhas->filter(fn ($l) => str_contains(Str::lower(Str::ascii($l['numero'].' '.($l['numeros'] ?? '').' '.$l['id'].' '.$l['produto'])), $termo));
        }

        $pagina = max(1, (int) $request->query('page', 1));
        $paginador = new LengthAwarePaginator(
            $linhas->forPage($pagina, self::POR_PAGINA)->values(),
            $linhas->count(),
            self::POR_PAGINA,
            $pagina,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        // A lista embutida no Dashboard financeiro (03/12/2026) busca a mesma
        // lista em JSON; a navegação Inertia continua recebendo a página.
        if ($request->wantsJson() && ! $request->header('X-Inertia')) {
            return response()->json([
                'canal' => ['slug' => $canal, 'nome' => PedidosDoMarketplace::NOMES[$canalMetrica]],
                'pedidos' => $paginador,
                'totais' => $lista['totais'],
                'busca_ampliada' => $buscaAmpliada,
            ]);
        }

        return Inertia::render('Admin/MarketplacePedidos/Index', [
            'canal' => [
                'slug' => $canal,
                'chave' => $canalMetrica,
                'nome' => PedidosDoMarketplace::NOMES[$canalMetrica],
                'zaio' => ContributionMargin::zaioNoCanal($canalMetrica),
            ],
            'canais' => collect(PedidosDoMarketplace::CANAIS)->map(fn ($c, $slug) => ['slug' => $slug, 'nome' => PedidosDoMarketplace::NOMES[$c]])->values(),
            'filtro' => [
                'periodo' => $filtro['periodo'],
                'de' => $filtro['de']->toDateString(),
                'ate' => $filtro['ate']->toDateString(),
                'busca' => $busca,
                'busca_ampliada' => $buscaAmpliada,
                'cancelados' => $cancelados,
                'hoje' => Carbon::today()->toDateString(),
            ],
            'pedidos' => $paginador,
            'totais' => $lista['totais'],
            'conciliacao' => $lista['conciliacao'],
            'regras' => [
                'aliquota' => ContributionMargin::aliquotaSimples(),
                'zaio_percentual' => ContributionMargin::zaioPercentual(),
                'zaio_no_painel' => ContributionMargin::zaioNoPainel(),
            ],
        ]);
    }

    /** Detalhe do pagamento de um pedido (modal do olho). */
    public function detalhe(Request $request, string $canal, Order $order): JsonResponse
    {
        $canalMetrica = PedidosDoMarketplace::canalDoSlug($canal);
        $doPedido = (string) DB::table('orders')->where('id', $order->id)->value(DB::raw(Order::canalSql()));
        abort_if($canalMetrica === null || $doPedido !== $canalMetrica, 404);

        $filtro = $this->filtro($request);

        return response()->json($this->pedidos->detalhe($order, $filtro['de'], $filtro['fim']));
    }

    /**
     * Período em America/Sao_Paulo, [de, até + 1 dia). Padrão: mês atual até
     * hoje (igual ao Resultado do painel).
     *
     * @return array{periodo: string, de: Carbon, ate: Carbon, fim: Carbon}
     */
    private function filtro(Request $request): array
    {
        $hoje = Carbon::today();
        $periodo = (string) $request->query('periodo', 'mes');
        $periodo = in_array($periodo, self::PERIODOS, true) ? $periodo : 'mes';

        $data = function (?string $valor): ?Carbon {
            if ($valor === null || $valor === '') {
                return null;
            }
            try {
                return Carbon::createFromFormat('!Y-m-d', substr($valor, 0, 10));
            } catch (\Throwable) {
                return null;
            }
        };

        [$de, $ate] = match ($periodo) {
            'mes_passado' => [$hoje->copy()->subMonthNoOverflow()->startOfMonth(), $hoje->copy()->subMonthNoOverflow()->endOfMonth()->startOfDay()],
            '30dias' => [$hoje->copy()->subDays(29), $hoje->copy()],
            'personalizado' => [$data($request->query('de')) ?? $hoje->copy()->startOfMonth(), $data($request->query('ate')) ?? $hoje->copy()],
            default => [$hoje->copy()->startOfMonth(), $hoje->copy()],
        };
        if ($de->gt($ate)) {
            [$de, $ate] = [$ate, $de];
        }
        // Um ano no máximo: a lista é calculada inteira no servidor.
        if ($de->diffInDays($ate) > 366) {
            $de = $ate->copy()->subDays(366);
        }

        return ['periodo' => $periodo, 'de' => $de, 'ate' => $ate, 'fim' => $ate->copy()->addDay()];
    }
}
