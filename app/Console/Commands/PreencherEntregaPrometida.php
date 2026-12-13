<?php

namespace App\Console\Commands;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Http\Controllers\CheckoutController;
use App\Modules\Checkout\Models\FreteTrava;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Checkout\Support\DiaDeEntrega;
use App\Modules\Checkout\Support\EntregaExpressa;
use App\Modules\Checkout\Support\EntregaPrometida;
use App\Modules\Checkout\Support\EntregasDaLoja;
use App\Modules\Checkout\Support\FreteEmbutido;
use App\Modules\Checkout\Support\PrazoDoFornecedor;
use App\Modules\Checkout\Support\PrazoPorCep;
use App\Modules\Checkout\Support\TabelaFreteLocalidades;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Entrega prometida dos pedidos antigos (pedido do Lira 11/12/2026): pedidos
 * pagos do site sem a data ganham uma ESTIMATIVA pela hora do pedido, pelo
 * serviço (shipping_carrier_name) e pelo prazo que o sistema tinha: a trava
 * de frete do visitante (frete_travas, mesmo CEP e produto, a mais perto da
 * hora do pedido) ou a tabela de frete (frete_tabela, PAC/SEDEX do CEP). O
 * texto leva "(estimada)". Mesma regra de dias da tela (DiaDeEntrega).
 *
 *   php artisan loja:preencher-entrega-prometida --dry-run
 *   php artisan loja:preencher-entrega-prometida
 *   php artisan loja:preencher-entrega-prometida --pedido=5543 --dry-run
 */
class PreencherEntregaPrometida extends Command
{
    protected $signature = 'loja:preencher-entrega-prometida
        {--dias=30 : pedidos dos últimos N dias}
        {--pedido= : só este pedido (id)}
        {--dry-run : só mostra, não grava}';

    protected $description = 'Estima a data de entrega prometida dos pedidos pagos do site que ainda não têm';

    public function handle(DiaDeEntrega $dias, TabelaFreteLocalidades $tabela, FreteEmbutido $frete): int
    {
        $simular = (bool) $this->option('dry-run');
        $pedidos = Order::query()
            ->where('origin', Order::ORIGIN_STORE)
            ->whereIn('status', Order::STATUS_DE_VENDA)
            ->whereNull('entrega_prometida_em')
            ->where(fn ($q) => $q->whereNull('shipping_carrier_name')->orWhere('shipping_carrier_name', '!=', Order::ENTREGA_EM_MAOS))
            ->when($this->option('pedido'), fn ($q, $id) => $q->whereKey((int) $id))
            ->when(! $this->option('pedido'), fn ($q) => $q->where('created_at', '>=', now()->subDays(max(1, (int) $this->option('dias')))->startOfDay()))
            ->with('items.product')
            ->orderBy('id')
            ->get();

        $linhas = [];
        $gravados = 0;
        foreach ($pedidos as $order) {
            $estimativa = $this->estimar($order, $dias, $tabela, $frete);
            $linhas[] = [
                $order->id,
                $order->created_at?->timezone('America/Sao_Paulo')->format('d/m H:i'),
                (string) $order->shipping_carrier_name,
                $estimativa ? $dias->diaCurto(Carbon::parse($estimativa['entrega_prometida_em'])) : '—',
                $estimativa['entrega_prometida_texto'] ?? 'sem prazo para estimar',
            ];

            if ($estimativa && ! $simular) {
                $order->forceFill($estimativa)->saveQuietly();
                $gravados++;
            }
        }

        $this->table(['Pedido', 'Feito em', 'Serviço', 'Entrega', 'Texto'], $linhas);
        $this->info($simular
            ? count($linhas).' pedido(s) sem a data. --dry-run: nada gravado.'
            : "{$gravados} de ".count($linhas).' pedido(s) preenchidos.');

        return self::SUCCESS;
    }

    /** @return array{entrega_prometida_em: string, entrega_prometida_texto: string, entrega_prometida_prazo_dias: ?int}|null */
    private function estimar(Order $order, DiaDeEntrega $dias, TabelaFreteLocalidades $tabela, FreteEmbutido $frete): ?array
    {
        $cep = preg_replace('/\D/', '', (string) $order->shipping_zip);
        $base = Carbon::instance($order->created_at)->setTimezone('America/Sao_Paulo');
        $produtos = $order->items->map(fn (OrderItem $i) => $i->product)->filter()->values();
        $servico = $order->shipping_carrier_name;

        // Prazo do fornecedor: o maior entre os itens.
        if ($fornecedor = PrazoDoFornecedor::doCarrinho($produtos->map(fn (Product $p) => ['product' => $p]))) {
            return $this->resultado($dias->correios($fornecedor['max'], $base), EntregasDaLoja::NORMAL, $fornecedor['max'], $dias);
        }

        if ($servico === CheckoutController::MOTOBOY) {
            return $this->resultado($base->copy()->startOfDay(), EntregasDaLoja::EXPRESSA, 0, $dias);
        }

        if (strlen($cep) !== 8) {
            return null;
        }

        if ($servico === FreteEmbutido::TURBO) {
            $prazo = $this->prazoDaTabela($tabela, $frete, $cep, $produtos, 'prazo_sedex');

            return $prazo ? $this->resultado($dias->correios($prazo, $base), EntregasDaLoja::EXPRESSA, $prazo, $dias) : null;
        }

        // Grátis: Full na área dele; senão o prazo + folga (mesma conta de EntregasDaLoja::gratis).
        if ($full = app(EntregaExpressa::class)->consultar($cep, $base)) {
            return $this->resultado(Carbon::parse($full['dia'], 'America/Sao_Paulo'), EntregasDaLoja::RAPIDA, null, $dias);
        }

        $prazo = $this->prazoDaTrava($order, $cep, $produtos) ?? $this->prazoDaTabela($tabela, $frete, $cep, $produtos, 'prazo_pac');
        $ate = PrazoPorCep::faixa($prazo)['ate'];
        $rapida = EntregasDaLoja::grandeSp($cep) || ($prazo !== null && $prazo <= PrazoPorCep::DIAS_FLEX);

        return $this->resultado($dias->correios($ate, $base), $rapida ? EntregasDaLoja::RAPIDA : EntregasDaLoja::NORMAL, $ate, $dias);
    }

    /** Maior prazo das travas do CEP para os produtos do pedido, cada uma a mais perto da hora do pedido. */
    private function prazoDaTrava(Order $order, string $cep, $produtos): ?int
    {
        $prazos = [];
        foreach ($produtos as $produto) {
            $ids = array_values(array_filter([$produto->id, $produto->parent_product_id]));
            $trava = FreteTrava::query()
                ->where('cep', $cep)
                ->whereIn('product_id', $ids)
                ->whereNotNull('prazo_dias')
                ->where('created_at', '<=', $order->created_at->copy()->addHour())
                ->get()
                ->sortBy(fn (FreteTrava $t) => abs(($t->updated_at ?? $t->created_at)->diffInSeconds($order->created_at, false)))
                ->first();
            if ($trava) {
                $prazos[] = (int) $trava->prazo_dias;
            }
        }

        return $prazos ? max($prazos) : null;
    }

    /** Maior prazo (PAC ou SEDEX) da tabela de frete do CEP para as categorias dos produtos. */
    private function prazoDaTabela(TabelaFreteLocalidades $tabela, FreteEmbutido $frete, string $cep, $produtos, string $coluna): ?int
    {
        $categorias = $tabela->paraCep($cep)['categorias'] ?? [];
        $prazos = [];
        foreach ($produtos as $produto) {
            $linha = $categorias[$frete->categoriaFrete($produto) ?? ''] ?? null;
            if (! empty($linha[$coluna])) {
                $prazos[] = (int) $linha[$coluna];
            }
        }
        // Produto sem categoria de frete: o maior prazo do CEP.
        if (! $prazos) {
            $prazos = array_filter(array_map(fn ($l) => (int) ($l[$coluna] ?? 0), $categorias));
        }

        return $prazos ? max($prazos) : null;
    }

    private function resultado(Carbon $dia, string $nome, ?int $prazo, DiaDeEntrega $dias): array
    {
        return [
            'entrega_prometida_em' => $dia->toDateString(),
            'entrega_prometida_texto' => "{$nome} · Chega até {$dias->diaCurto($dia)} ".EntregaPrometida::ESTIMADA,
            'entrega_prometida_prazo_dias' => $prazo,
        ];
    }
}
