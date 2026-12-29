<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\CancelamentoDoPedido;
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
 *
 * 29/12/2026 (Lira, bravo: "se estão cancelados na Magalu, por que ainda
 * aparecem no KoraSync?"): os 5 pedidos abertos (#5919, #6349–#6352) foram
 * cancelados pela Magalu e seguiram "pagos" na fila de separação. Três falhas:
 *  1. A janela de 7 dias pela data da COMPRA não enxergava o cancelamento de
 *     pedido comprado antes disso (a Magalu cancela por atraso de despacho
 *     dias depois). Agora a janela recua até o pedido Magalu aberto mais
 *     antigo do admin (no máximo JANELA_MAX_DIAS).
 *  2. O cancelamento relia a entrega pela API; com a API fora (403 Akamai na
 *     VPS desde 28/12 19h50) nada era cancelado. Agora, se a releitura falhar
 *     ou não cancelar, o pedido é cancelado pelo mesmo fluxo do botão
 *     "Cancelar pedido" do admin (CancelamentoDoPedido: estoque, nota < 24h).
 *  3. Com a VPS bloqueada, a lista pode vir de fora: --entregas=arquivo.json
 *     (a varredura de casa, homer/ferramentas/magalu-token/pedidos.py, lê a
 *     API da Magalu e manda a lista para cá a cada 10 min).
 */
class SyncMagaluOrders extends Command
{
    /** Status da entrega que viram venda paga (ver MagaluDriver::mapOrderStatus). */
    public const STATUS_IMPORTAR = ['approved', 'invoiced'];

    public const STATUS_CANCELADA = ['cancelled', 'canceled'];

    private const POR_PAGINA = 50;

    private const MAX_PAGINAS = 20;

    /** Até onde a janela recua para achar cancelamento de pedido aberto. */
    public const JANELA_MAX_DIAS = 60;

    protected $signature = 'orders:sync-magalu
        {--dias=7 : Janela em dias pela data da compra}
        {--desde= : Data inicial (Y-m-d); tem prioridade sobre --dias}
        {--ate= : Data final (Y-m-d), padrão: agora}
        {--entregas= : Arquivo JSON com a lista de entregas já lida da API (varredura de casa, quando a VPS está bloqueada)}
        {--simular : Só lista o que entraria, não importa nada}';

    protected $description = 'Importa as vendas aprovadas da Magalu que ainda não estão no admin';

    public function handle(MagaluClient $magalu, OrderImportService $importer, CancelamentoDoPedido $cancelamento): int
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
        $desdeCancelamento = $this->inicioParaCancelamentos($from);

        try {
            $entregas = $this->option('entregas')
                ? $this->entregasDoArquivo((string) $this->option('entregas'), $desdeCancelamento, $to)
                : $this->entregas($magalu, $desdeCancelamento, $to);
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

            // A janela recuou só para achar cancelamento: venda nova continua
            // entrando só pela janela pedida (--dias/--desde).
            $comprado = isset($e['purchased_at']) ? Carbon::parse($e['purchased_at']) : null;
            $dentroDaJanela = ! $comprado || $comprado->gte($from);

            $local = Order::query()->where('origin', MarketplaceAccount::CHANNEL_MAGALU)->where('external_order_id', $codigo)->first();

            // Regra do Lira 22/12: cancelou na Magalu, cancela no KZ e a nota
            // (o import cai no syncStatus, que dispara CancelarNotaDoPedidoCanceladoJob;
            // passada a janela de 24h, devolucoes:vendas-canceladas emite a devolução).
            if (in_array($status, self::STATUS_CANCELADA, true)) {
                if ($local && $local->status !== Order::STATUS_CANCELLED) {
                    $this->cancelar($importer, $cancelamento, $e, $local, $falhas);
                }

                continue;
            }

            if (! $dentroDaJanela || ! in_array($status, self::STATUS_IMPORTAR, true)) {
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
    private function cancelar(OrderImportService $importer, CancelamentoDoPedido $cancelamento, array $e, Order $local, array &$falhas): void
    {
        $codigo = (string) $e['order']['code'];

        if ($this->option('simular')) {
            $this->line("[simular] cancelaria: LU-{$codigo} (pedido #{$local->id})");

            return;
        }

        // 1º caminho: reler a entrega (cai no syncStatus, que também dispara o
        // CancelarNotaDoPedidoCanceladoJob). Precisa da API da Magalu.
        $erroDaReleitura = null;
        try {
            $importer->import(MarketplaceAccount::CHANNEL_MAGALU, (string) $e['id'], viaVarredura: true);
        } catch (Throwable $exception) {
            $erroDaReleitura = $exception->getMessage();
        }

        if ($local->fresh()?->status === Order::STATUS_CANCELLED) {
            $this->info("LU-{$codigo} cancelado na Magalu: pedido #{$local->id} cancelado.");

            return;
        }

        // 2º caminho (29/12): a lista já diz "cancelled"; cancela pelo fluxo do
        // botão do admin, sem depender da API (estoque volta, nota < 24h é
        // cancelada; passada a janela, devolucoes:vendas-canceladas cuida).
        try {
            $resultado = $cancelamento->cancelar($local->fresh(), 'Cancelado pela Magalu (varredura orders:sync-magalu)', null);
            $this->info("LU-{$codigo} cancelado na Magalu: pedido #{$local->id} cancelado pelo fluxo do admin"
                .($erroDaReleitura ? ' (releitura falhou: '.mb_substr($erroDaReleitura, 0, 80).')' : '').'.');
            Log::warning('magalu.sync.cancelado_sem_releitura', ['pedido' => $local->id, 'codigo' => $codigo, 'erro_releitura' => $erroDaReleitura ? mb_substr($erroDaReleitura, 0, 300) : null, 'avisos' => $resultado['avisos'] ?? []]);
        } catch (Throwable $exception) {
            $falhas[] = ['sn' => 'LU-'.$codigo, 'message' => 'cancelamento: '.$exception->getMessage()];
            $this->warn("LU-{$codigo} (cancelamento): {$exception->getMessage()}");
        }
    }

    /**
     * Início da leitura: recua até o pedido Magalu aberto mais antigo do
     * admin (cancelamento chega dias depois da compra), limitado a
     * JANELA_MAX_DIAS.
     */
    private function inicioParaCancelamentos(Carbon $from): Carbon
    {
        $limite = now()->subDays(self::JANELA_MAX_DIAS)->startOfDay();

        $maisAntigo = Order::query()
            ->where('origin', MarketplaceAccount::CHANNEL_MAGALU)
            ->whereIn('status', [Order::STATUS_PENDING, Order::STATUS_AWAITING_PAYMENT, Order::STATUS_PAID])
            ->where('created_at', '>=', $limite)
            ->min('created_at');

        if (! $maisAntigo) {
            return $from;
        }

        $desde = Carbon::parse($maisAntigo)->subDay()->startOfDay();

        return $desde->lt($from) ? $desde : $from;
    }

    /**
     * Lista de entregas lida fora da VPS (mesmo formato de /seller/v1/deliveries).
     *
     * @return list<array<string, mixed>>
     */
    private function entregasDoArquivo(string $arquivo, Carbon $from, Carbon $to): array
    {
        if (! is_file($arquivo)) {
            throw new \RuntimeException("arquivo de entregas não encontrado: {$arquivo}");
        }

        $dados = json_decode((string) file_get_contents($arquivo), true);
        $lista = is_array($dados) ? ($dados['results'] ?? $dados) : null;

        if (! is_array($lista)) {
            throw new \RuntimeException('arquivo de entregas inválido');
        }

        return array_values(array_filter($lista, function ($e) use ($to) {
            if (! is_array($e)) {
                return false;
            }
            $comprado = isset($e['purchased_at']) ? Carbon::parse($e['purchased_at']) : null;

            return ! $comprado || $comprado->lte($to);
        }));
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
        // 29/12/2026 (Lira, bravo): o e-mail "Venda NÃO importada (Magalu):
        // listagem de pedidos" saía de hora em hora porque a VPS leva 403
        // (Akamai) da Magalu. Bloqueio da VPS nunca vira e-mail (só aviso
        // no log) e o e-mail da Magalu só sai com MAGALU_ALERTA_EMAIL=true.
        if ($this->listagemBloqueada($falhas)) {
            Log::warning('magalu.sync.listagem_bloqueada', ['janela' => $janela, 'erro' => mb_substr($falhas[0]['message'], 0, 200)]);

            return;
        }

        if (! config('services.magalu.alerta_email')) {
            if ($falhas !== []) {
                Log::error('magalu.sync.import_failed', ['janela' => $janela, 'quantidade' => count($falhas), 'vendas' => $falhas, 'email' => 'desligado (MAGALU_ALERTA_EMAIL)']);
            }

            return;
        }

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

    /**
     * Falha só da listagem com HTTP 403: é o bloqueio da Magalu ao IP da VPS
     * (a varredura de casa, com --entregas, é quem lê a lista).
     *
     * @param  list<array{sn: string, message: string}>  $falhas
     */
    private function listagemBloqueada(array $falhas): bool
    {
        return count($falhas) === 1
            && $falhas[0]['sn'] === 'listagem de pedidos'
            && str_contains($falhas[0]['message'], 'HTTP 403');
    }
}
