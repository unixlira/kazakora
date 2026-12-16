<?php

namespace App\Console\Commands;

use App\Services\Magalu\MagaluClient;
use Illuminate\Console\Command;

/**
 * Lista pedidos e entregas da Magalu pela API direta (só leitura). Serve
 * para conferir a conexão e achar o id da entrega (deliveries), que é o que
 * a NF-e e a etiqueta usam.
 */
class MagaluPedidos extends Command
{
    protected $signature = 'magalu:pedidos {--codigo= : código do pedido (LU-...)} {--json : imprime o JSON cru}';

    protected $description = 'Lista pedidos e entregas da Magalu pela API direta (leitura)';

    public function handle(MagaluClient $magalu): int
    {
        if ($codigo = $this->option('codigo')) {
            $pedido = $magalu->get('/seller/v1/orders', ['code' => $codigo, '_limit' => 1]);
            $this->line(json_encode($pedido, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $entregas = $magalu->get('/seller/v1/deliveries', ['_limit' => 50, '_sort' => 'purchased_at:desc']);

        if ($this->option('json')) {
            $this->line(json_encode($entregas, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        foreach ($entregas['results'] ?? $entregas['data'] ?? [] as $e) {
            $this->line(implode(' | ', [
                $e['id'] ?? '-',
                $e['order']['code'] ?? $e['code'] ?? '-',
                $e['status'] ?? '-',
                $e['purchased_at'] ?? '-',
                $e['customer']['name'] ?? '-',
            ]));
        }

        return self::SUCCESS;
    }
}
