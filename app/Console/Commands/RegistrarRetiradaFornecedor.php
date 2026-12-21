<?php

namespace App\Console\Commands;

use App\Modules\Marketplace\Support\ItemDeExpedicao;
use App\Http\Controllers\Api\DashboardAgentController;
use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Models\ContaFornecedor;
use App\Modules\Financeiro\Support\ContaDoFornecedor;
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
 *   php artisan fornecedor:registrar --embalados      (automático, a cada 15 min)
 *
 * Desde 21/12/2026 o registro é automático: todo pedido embalado no KoraSync
 * (packed_at) a partir de loja.fornecedor.registrar_desde entra na conta no
 * dia em que foi embalado, só com os itens da Kicool (ContaDoFornecedor::
 * ehDaKicool). Pedido sem item da Kicool não entra; item sem preço de custo
 * entra com custo 0 e aparece marcado na tela.
 */
class RegistrarRetiradaFornecedor extends Command
{
    /** Notas avulsas, devoluções e bonificações não são retirada no fornecedor. */
    private const ORIGENS_SEM_RETIRADA = [
        Order::ORIGIN_MANUAL_INVOICE, Order::ORIGIN_PURCHASE_RETURN_INVOICE, Order::ORIGIN_SALES_RETURN_INVOICE, Order::ORIGIN_BONUS_INVOICE,
    ];

    protected $signature = 'fornecedor:registrar
        {pedidos?* : números dos pedidos}
        {--fila : todos os pedidos pagos esperando embalagem no KoraSync}
        {--embalados : pedidos embalados desde loja.fornecedor.registrar_desde (dia da retirada = dia da embalagem)}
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
        if ($this->option('embalados')) {
            return $this->embalados();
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
            $itens = self::itensDaKicool($order);
            if ($itens === []) {
                continue;
            }
            foreach ($itens as $item) {
                if ($item['custo'] <= 0) {
                    $semCusto[] = "#{$order->id} {$item['nome']}";
                }
            }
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

    /**
     * Itens da Kicool do pedido, com o custo do produto (ou do produto pai).
     *
     * @return list<array{product_id: ?int, nome: string, qtd: int, custo: float}>
     */
    public static function itensDaKicool(Order $order): array
    {
        return $order->items
            ->filter(fn ($item) => ContaDoFornecedor::ehDaKicool($item->product))
            // SKU de expedição (21/12/2026): o mesmo item físico aparece com o
            // mesmo nome e SKU na conta, venda de qualquer canal. Custo do
            // próprio cadastro, senão do canônico, senão do pai.
            ->map(fn ($item) => [
                'product_id' => $item->product_id,
                'sku' => ItemDeExpedicao::sku($item),
                'nome' => ItemDeExpedicao::nome($item),
                'qtd' => (int) $item->quantity,
                'custo' => round((float) ($item->product?->cost_price ?: $item->product?->paraExpedicao()->cost_price ?: $item->product?->parent?->cost_price ?: 0), 2),
            ])->values()->all();
    }

    /** Registro automático: pedidos embalados ainda fora da conta. */
    private function embalados(): int
    {
        $desde = Carbon::parse((string) config('loja.fornecedor.registrar_desde'))->startOfDay()->max(now()->subDays(10)->startOfDay());
        $pedidos = Order::query()->with('items.product.parent')
            ->whereNotNull('packed_at')
            ->where('packed_at', '>=', $desde)
            ->whereNotIn('origin', self::ORIGENS_SEM_RETIRADA)
            ->whereNotIn('id', ContaFornecedor::query()->whereNotNull('order_id')->select('order_id'))
            ->orderBy('id')
            ->get();

        $novos = 0;
        $total = 0.0;
        foreach ($pedidos as $order) {
            $itens = self::itensDaKicool($order);
            if ($itens === []) {
                continue;
            }
            $custo = round(array_sum(array_map(fn ($i) => $i['qtd'] * $i['custo'], $itens)), 2);
            $novos++;
            $total += $custo;
            if (! $this->option('seco')) {
                ContaFornecedor::query()->create([
                    'order_id' => $order->id,
                    'canal' => $order->origin,
                    'external_order_id' => $order->external_order_id,
                    'vendido_em' => $order->created_at?->toDateString(),
                    'retirado_em' => $order->packed_at->toDateString(),
                    'custo' => $custo,
                    'itens' => $itens,
                    'origem' => ContaFornecedor::ORIGEM_AUTOMATICO,
                ]);
            }
        }

        $this->info(sprintf('%d pedido(s) embalado(s) %s, R$ %s da Kicool.', $novos, $this->option('seco') ? 'entrariam na conta' : 'entraram na conta', number_format($total, 2, ',', '.')));

        return self::SUCCESS;
    }
}
