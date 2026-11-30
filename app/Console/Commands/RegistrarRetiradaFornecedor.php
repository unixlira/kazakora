<?php

namespace App\Console\Commands;

use App\Http\Controllers\Api\DashboardAgentController;
use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Models\ContaFornecedor;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Registra os pedidos cujos produtos o Lira retirou no fornecedor sem pagar
 * (30/11/2026). O custo de cada pedido fica congelado aqui; o pagamento ao
 * fornecedor sai quando a plataforma deposita a venda (fornecedor:repasses).
 *
 *   php artisan fornecedor:registrar 4813 4808 ...   (pedidos informados)
 *   php artisan fornecedor:registrar --fila           (todo pedido pago ainda por embalar no KoraSync)
 *   php artisan fornecedor:registrar --fila --seco    (só mostra)
 */
class RegistrarRetiradaFornecedor extends Command
{
    protected $signature = 'fornecedor:registrar
        {pedidos?* : números dos pedidos}
        {--fila : todos os pedidos pagos esperando embalagem no KoraSync}
        {--data= : dia da retirada (AAAA-MM-DD); padrão hoje}
        {--seco : só mostra o que registraria}';

    protected $description = 'Registra pedidos retirados no fornecedor para pagar quando a plataforma depositar';

    public function handle(): int
    {
        $ids = array_map('intval', (array) $this->argument('pedidos'));
        if ($this->option('fila')) {
            $fila = app(DashboardAgentController::class)->queue()->getData(true);
            foreach ([...$fila['queue'], ...$fila['out_of_stock']] as $pedido) {
                if ($pedido['status'] === Order::STATUS_PAID && ! $pedido['packed_at']) {
                    $ids[] = (int) $pedido['id'];
                }
            }
        }
        $ids = array_values(array_unique(array_filter($ids)));
        if ($ids === []) {
            $this->warn('Nenhum pedido informado.');

            return self::FAILURE;
        }

        $retirada = $this->option('data') ? Carbon::parse($this->option('data')) : today();
        $total = 0.0;
        $novos = 0;
        $semCusto = [];

        foreach (Order::query()->with('items.product.parent')->whereIn('id', $ids)->orderBy('id')->get() as $order) {
            if (ContaFornecedor::query()->where('order_id', $order->id)->exists()) {
                continue;
            }
            $itens = $order->items->map(function ($item) use (&$semCusto, $order) {
                $custo = (float) ($item->product?->cost_price ?: $item->product?->parent?->cost_price ?: 0);
                if ($custo <= 0) {
                    $semCusto[] = "#{$order->id} {$item->product_name}";
                }

                return ['product_id' => $item->product_id, 'nome' => $item->product_name, 'qtd' => (int) $item->quantity, 'custo' => round($custo, 2)];
            })->values()->all();
            $custo = round(array_sum(array_map(fn ($i) => $i['qtd'] * $i['custo'], $itens)), 2);
            $total += $custo;
            $novos++;

            if (! $this->option('seco')) {
                ContaFornecedor::query()->create([
                    'order_id' => $order->id,
                    'canal' => $order->origin,
                    'external_order_id' => $order->external_order_id,
                    'vendido_em' => $order->created_at?->toDateString(),
                    'retirado_em' => $retirada->toDateString(),
                    'custo' => $custo,
                    'itens' => $itens,
                ]);
            }
        }

        $this->info(sprintf('%d pedido(s) %s, R$ %s a pagar ao fornecedor.', $novos, $this->option('seco') ? 'seriam registrados' : 'registrados', number_format($total, 2, ',', '.')));
        foreach ($semCusto as $linha) {
            $this->warn("Sem preço de custo: {$linha}");
        }

        return self::SUCCESS;
    }
}
