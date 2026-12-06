<?php

namespace App\Console\Commands;

use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\EscolhaDoCliente;
use Illuminate\Console\Command;

/**
 * A cada 30 minutos (pedido do Lira 06/12/2026): pedido do site que espera a
 * escolha do cliente (conector do Power Bank, EscolhaDoCliente) há mais de
 * escolha_pedido.horas_sem_resposta horas vira alerta no sino do admin, uma
 * vez por pedido (orders.escolha_alertada_em). O alerta some sozinho quando a
 * escolha é gravada.
 */
class AvisarEscolhaPendente extends Command
{
    protected $signature = 'pedidos:escolha-pendente {--simular : Só lista, não avisa}';

    protected $description = 'Avisa a equipe dos pedidos que esperam a escolha do cliente (ex.: conector) além do prazo';

    public function handle(AlertasAdmin $alertas): int
    {
        $horas = max(1, (int) config('escolha_pedido.horas_sem_resposta', 12));

        $pedidos = Order::query()
            ->where('origin', Order::ORIGIN_STORE)
            ->whereNotNull('escolha_pendente_desde')
            ->where('escolha_pendente_desde', '<=', now()->subHours($horas))
            ->whereNull('escolha_alertada_em')
            ->whereNotIn('status', [Order::STATUS_CANCELLED, Order::STATUS_SHIPPED, Order::STATUS_COMPLETED])
            ->orderBy('id')
            ->limit(200)
            ->get();

        $avisados = 0;
        foreach ($pedidos as $order) {
            $resumo = EscolhaDoCliente::resumo($order);
            if ($resumo === null) {
                continue;
            }

            $titulo = mb_strtolower($resumo['titulo']);
            $this->line("#{$order->id} ({$order->numero}): {$resumo['texto']}");
            if ($this->option('simular')) {
                continue;
            }

            $alertas->disparar(
                AlertasAdmin::ESCOLHA_PEDIDO,
                'pedido-'.$order->id,
                "Pedido #{$order->numero}: cliente ainda não escolheu o {$titulo}",
                ($resumo['perguntada']
                    ? "Perguntamos pelo WhatsApp e o cliente não respondeu em {$horas}h."
                    : 'A pergunta não saiu pelo WhatsApp (modelo da Meta não configurado ou sem telefone).')
                    .' Opções: '.implode(' ou ', $resumo['opcoes']).'. Fale com o cliente e grave a escolha no pedido antes de separar.',
                "/admin/pedidos/{$order->id}",
            );
            $order->forceFill(['escolha_alertada_em' => now()])->save();
            $avisados++;
        }

        $this->info("{$avisados} pedido(s) avisado(s).");

        return self::SUCCESS;
    }
}
