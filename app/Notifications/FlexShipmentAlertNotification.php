<?php

namespace App\Notifications;

use App\Modules\Checkout\Models\Order;
use Illuminate\Notifications\Notification;

/**
 * Alerta novo num envio Flex (FlexControlService::reavaliar()). Desde
 * 21/12 só o "Atrasado hoje" vai pro sino (pedido do Lira); os outros
 * alertas ficam só na tela Envios Flex. Uma notificação por envio, uma vez
 * só — o controle de "já avisei" fica em channel_shipments.flex_alerts_notified.
 */
class FlexShipmentAlertNotification extends Notification
{
    public function __construct(
        private readonly Order $order,
        private readonly string $titulo,
        private readonly string $detalhe,
        private readonly ?string $codigo = null,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'order_id' => $this->order->id,
            'message' => "Envio Flex #{$this->order->id}: {$this->titulo}",
            'body' => $this->detalhe,
            'link' => '/admin/envios-flex?busca='.$this->order->id,
            // Qual alerta gerou o aviso. Desde 21/12 só sai 'atrasado_hoje';
            // o flex:limpar-sino apaga do sino os avisos sem esse código.
            'codigo' => $this->codigo,
        ];
    }
}
