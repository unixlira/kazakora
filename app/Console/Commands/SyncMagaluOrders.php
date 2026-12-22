<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Support\AlertaVendaNaoImportada;
use App\Modules\Marketplace\Support\OrderImportService;
use App\Notifications\OrderImportFailedNotification;
use App\Services\Magalu\MagaluClient;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Varredura dos pedidos da Magalu (22/12/2026).
 *
 * A Magalu entrou pela API direta em 16/12 só com importação à mão: não
 * havia webhook nem cron. Em 22/12 quatro vendas aprovadas (3 com despacho
 * atrasado) estavam só no painel da Magalu. Agora a lista de entregas é
 * lida a cada 10 min e toda entrega aprovada/faturada que ainda não existe
 * no admin entra pelo mesmo OrderImportService dos outros canais (nota,
 * etiqueta e impressão seguem o fluxo normal).
 *
 * Pedido que já existe não é tocado, a não ser que a Magalu o tenha
 * cancelado: aí o pedido é cancelado no KZ (e a nota, pelo fluxo normal).
 * Cancelada que nunca entrou ou ainda sem pagamento é ignorada.
 * Falha de importação (ou da própria listagem, ex.: token caído)
 * vai para o mesmo alerta da Shopee/ML (AlertaVendaNaoImportada + e-mail).
 */
class SyncMagaluOrders extends Command
{
    /** Status da entrega que viram venda paga (ver MagaluDriver::mapOrderStatus). */
    public const STATUS_IMPORTAR = ['approved', 'invoiced'];

    public const STATUS_CANCELADA = ['cancelled', 'canceled'];

    private const POR_PAGINA = 50;

    private const MAX_PAGINAS = 20;

    protected $signature = 'orders:sync-magalu
        {--dias=7 : Janela em dias pela data da compra}
        {--desde= : Data inicial (Y-m-d); tem prioridade sobre --dias}
        {--ate= : Data final (Y-m-d), padrão: agora}
        {--simular : Só lista o que entraria, não importa nada}';

    protected $description = 'Importa as vendas aprovadas da Magalu que ainda não estão no admin';

    public function handle(MagaluClient $magalu, OrderImportService $importer): int
    {
        $account = MarketplaceAccount::query()->where('channel', MarketplaceAccount::CHANNEL_MAGALU)->first();

        if (! $account?->isConnected()) {
            $this->error('Magalu não está conectada.');

            return self::FAILURE;
        }

        $from = $this->option('desde')
            ? Carbon::parse($this->option('desde'))->startOfDay()
            : now()->subDays(max(1, (int) $this->option('dias')))->startOfDay();
        $to = $this->option('ate') ? Carbon::parse($this->option('ate'))->endOfDay() : now();
        $janela = $from->toDateString().' a '.$to->toDateString();

        try {
            $entregas = $this->entregas($magalu, $from, $to);
        } catch (Throwable $exception) {
            $this->error('Falha ao listar entregas da Magalu: '.$exception->getMessage());
            $this->avisar([['sn' => 'listagem de pedidos', 'message' => $exception->getMessage()]], [], $janela);

            return self::FAILURE;
        }

        $this->info(count($entregas).' entrega(s) de '.$janela.'.');

        $importadas = [];
        $falhas = [];

        foreach ($entregas as $e) {
            $codigo = (string) ($e['order']['code'] ?? '');
            $status = (string) ($e['status'] ?? '');

            if ($codigo === '') {
                continue;
            }

            $local = Order::query()->where('origin', MarketplaceAccount::CHANNEL_MAGALU)->where('external_order_id', $codigo)->first();

            // Regra do Lira 22/12: cancelou na Magalu, cancela no KZ e a nota
            // (o import cai no syncStatus, que dispara CancelarNotaDoPedidoCanceladoJob;
            // passada a janela de 24h, devolucoes:vendas-canceladas emite a devolução).
            if (in_array($status, self::STATUS_CANCELADA, true)) {
                if ($local && $local->status !== Order::STATUS_CANCELLED) {
                    $this->cancelar($importer, $e, $local, $falhas);
                }

                continue;
            }

            if (! in_array($status, self::STATUS_IMPORTAR, true)) {
                continue;
            }

            if ($local) {
                $importadas[] = $codigo;

                continue;
            }

            if ($this->option('simular')) {
                $this->line("[simular] entraria: LU-{$codigo} ({$status}, entrega {$e['id']})");

                continue;
            }

            try {
                $order = $importer->import(MarketplaceAccount::CHANNEL_MAGALU, (string) $e['id'], viaVarredura: true);
                $importadas[] = $codigo;
                $this->info("LU-{$codigo} importado".($order ? " (pedido #{$order->id})" : '').'.');
            } catch (Throwable $exception) {
                $falhas[] = ['sn' => 'LU-'.$codigo, 'message' => $exception->getMessage()];
                $this->warn("LU-{$codigo}: {$exception->getMessage()}");
            }
        }

        if (! $this->option('simular')) {
            $this->avisar($falhas, array_map(fn ($c) => 'LU-'.$c, $importadas), $janela);
        }

        $this->info('Concluído: '.count($falhas).' com erro.');

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $e
     * @param  list<array{sn: string, message: string}>  $falhas
     */
    private function cancelar(OrderImportService $importer, array $e, Order $local, array &$falhas): void
    {
        $codigo = (string) $e['order']['code'];

        if ($this->option('simular')) {
            $this->line("[simular] cancelaria: LU-{$codigo} (pedido #{$local->id})");

            return;
        }

        try {
            $importer->import(MarketplaceAccount::CHANNEL_MAGALU, (string) $e['id'], viaVarredura: true);
            $this->info("LU-{$codigo} cancelado na Magalu: pedido #{$local->id} cancelado.");
        } catch (Throwable $exception) {
            $falhas[] = ['sn' => 'LU-'.$codigo, 'message' => 'cancelamento: '.$exception->getMessage()];
            $this->warn("LU-{$codigo} (cancelamento): {$exception->getMessage()}");
        }
    }

    /**
     * Entregas compradas na janela, da mais nova para a mais velha.
     *
     * @return list<array<string, mixed>>
     */
    private function entregas(MagaluClient $magalu, Carbon $from, Carbon $to): array
    {
        $todas = [];

        for ($p = 0; $p < self::MAX_PAGINAS; $p++) {
            $lote = $magalu->get('/seller/v1/deliveries', [
                '_limit' => self::POR_PAGINA,
                '_offset' => $p * self::POR_PAGINA,
                '_sort' => 'purchased_at:desc',
            ])['results'] ?? [];

            $passouDaJanela = false;

            foreach ($lote as $e) {
                $comprado = isset($e['purchased_at']) ? Carbon::parse($e['purchased_at']) : null;

                if ($comprado && $comprado->lt($from)) {
                    $passouDaJanela = true;

                    continue;
                }

                if ($comprado && $comprado->gt($to)) {
                    continue;
                }

                $todas[] = $e;
            }

            if ($passouDaJanela || count($lote) < self::POR_PAGINA) {
                break;
            }
        }

        return $todas;
    }

    /**
     * @param  list<array{sn: string, message: string}>  $falhas
     * @param  list<string>  $importadas
     */
    private function avisar(array $falhas, array $importadas, string $janela): void
    {
        $presas = AlertaVendaNaoImportada::filtrar('Magalu', $falhas, $importadas);

        if ($falhas === []) {
            return;
        }

        Log::error('magalu.sync.import_failed', ['janela' => $janela, 'quantidade' => count($falhas), 'vendas' => $falhas]);

        if ($presas === []) {
            return;
        }

        $aviso = new OrderImportFailedNotification('Magalu', $presas, $janela);

        if ($destino = config('services.alerts.email')) {
            Notification::route('mail', $destino)->notify($aviso);
        }

        $admins = User::query()->where('role', User::ROLE_ADMIN)->get();

        if ($admins->isNotEmpty()) {
            Notification::send($admins, $aviso);
        }
    }
}
