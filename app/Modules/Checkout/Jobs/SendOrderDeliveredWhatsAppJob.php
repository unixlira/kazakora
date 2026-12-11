<?php

namespace App\Modules\Checkout\Jobs;

use App\Modules\Checkout\Models\Order;
use App\Modules\WhatsApp\Jobs\ChamarAtendentePedido;
use App\Modules\WhatsApp\Jobs\ResponderNaoRecebi;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Services\WhatsAppCloudApiClient;
use App\Modules\WhatsApp\Services\WhatsAppModelos;
use App\Modules\WhatsApp\Support\WhatsAppNumeros;
use App\Modules\WhatsApp\Support\WhatsAppPhone;
use App\Modules\WhatsApp\Support\WhatsAppSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * WhatsApp "Seu pedido foi entregue" (2026-10-17, modelo Always Fit): a
 * Manuela avisa quando os Correios registram a entrega, com número do pedido,
 * quem recebeu e quando (os Correios não informam o nome hoje) e os botões
 * "Comprovante Entrega" (URL do rastreio), "Não Recebi" e "Falar com
 * Atendente" (respostas rápidas). Só pedidos da loja e só com o template
 * aprovado na Meta no .env (WHATSAPP_TEMPLATE_PEDIDO_ENTREGUE).
 * Disparado por loja:acompanhar-rastreio.
 */
class SendOrderDeliveredWhatsAppJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public readonly int $orderId,
        public readonly ?string $entregueEm = null,
        public readonly ?string $recebedor = null,
    ) {
    }

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    public function handle(WhatsAppCloudApiClient $client, WhatsAppSettings $settings): void
    {
        $order = Order::query()->with('user')->find($this->orderId);

        if (! $order || $order->origin !== Order::ORIGIN_STORE) {
            return;
        }

        // Pedido do site da FerraKora sai pelo número dela, se estiver ligado.
        $loja = WhatsAppNumeros::lojaDoPedido($order);
        $template = WhatsAppNumeros::template($loja, 'pedido_entregue');

        if (! filled($template) || ! $settings->isReadyToSend($loja)) {
            return;
        }

        $phone = WhatsAppPhone::normalize($order->shipping_whatsapp ?: $order->shipping_phone ?: $order->user?->phone);
        if ($phone === null) {
            Log::info('whatsapp_pedido_entregue_sem_telefone', ['order_id' => $order->id]);

            return;
        }

        // Trava: só quem preenche a marca envia (rotina repetida não duplica).
        $claimed = Order::query()->whereKey($order->id)->whereNull('whatsapp_entregue_em')
            ->update(['whatsapp_entregue_em' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $nome = Str::of(trim((string) ($order->shipping_name ?: $order->user?->name)))->explode(' ')->first() ?: 'cliente';
        $recebidoPor = self::recebidoPor($this->recebedor, $this->entregueEm, self::transportadora($order));
        // FerraKora sai com o banner dela (marca nova, 14/11/2026); antes, sem imagem configurada, ia o da KazaKora.
        $imagem = WhatsAppNumeros::template($loja, 'pedido_entregue_imagem') ?: asset($loja === WhatsAppNumeros::FERRAKORA
            ? 'images/whatsapp/pedido-entregue-ferrakora-v3.jpg'
            : 'images/whatsapp/pedido-entregue.jpg');

        try {
            $response = $client->paraLoja($loja)->sendTemplate(
                $phone,
                $template,
                (string) WhatsAppNumeros::template($loja, 'pedido_entregue_idioma', 'pt_BR'),
                headerMediaType: 'image',
                bodyParams: [$nome, $order->numero, $recebidoPor],
                // Botão 0: https://kazakora.com/rastreio/{{1}} no template.
                urlButtonParams: [0 => $order->trackingRef()],
                quickReplyPayloads: [
                    1 => ResponderNaoRecebi::PAYLOAD.$order->id,
                    2 => ChamarAtendentePedido::PAYLOAD.$order->id,
                ],
                headerMediaLink: $imagem,
            );
        } catch (Throwable $exception) {
            Order::query()->whereKey($order->id)->update(['whatsapp_entregue_em' => null]);
            Log::warning('whatsapp_pedido_entregue_falhou', ['order_id' => $order->id, 'error' => $exception->getMessage()]);

            throw $exception;
        }

        $conversation = WhatsAppConversation::paraNumero($phone, $loja, [
            'phone' => $phone,
            'profile_name' => $order->shipping_name,
            'last_message_at' => now(),
            'unread_count' => 0,
        ]);
        $message = WhatsAppMessage::query()->create([
            'conversation_id' => $conversation->id,
            'wa_message_id' => $response['messages'][0]['id'] ?? null,
            'direction' => 'outbound',
            'type' => 'template',
            'body' => "Pedido #{$order->numero} foi entregue. Quem recebeu: {$recebidoPor}. [Comprovante Entrega] [Não Recebi] [Falar com Atendente]",
            'status' => 'sent',
            'sent_by' => 'system',
            // Dados do envio: a tela de Conversas redesenha o balão igual ao WhatsApp.
            'payload' => WhatsAppModelos::payloadDoEnvio(
                $template,
                (string) WhatsAppNumeros::template($loja, 'pedido_entregue_idioma', 'pt_BR'),
                [$nome, $order->numero, $recebidoPor],
                $imagem,
                [0 => $order->trackingRef()],
            ) + ['order_id' => $order->id],
            'sent_at' => now(),
        ]);
        $conversation->registerMessage($message);
    }

    /**
     * Linha "Quem recebeu": "José, em 09/10 às 12:54". Sem o nome de quem
     * recebeu, diz quem entregou: "não informado pela J3, em 11/12 às 18:34"
     * ou "não informado pelos Correios, em 09/10 às 12:54" (11/12/2026: o
     * #5556 saiu pela J3 e a mensagem falava em Correios).
     */
    public static function recebidoPor(?string $recebedor, ?string $data, ?string $transportadora = null): string
    {
        $quem = filled($recebedor) ? Str::title(trim($recebedor)) : 'não informado '.match ($transportadora) {
            null, '' => 'pela transportadora',
            'Correios' => 'pelos Correios',
            default => "pela {$transportadora}",
        };

        return filled($data)
            ? $quem.', em '.Carbon::parse($data)->setTimezone('America/Sao_Paulo')->format('d/m \à\s H:i')
            : $quem;
    }

    /**
     * Quem entregou o pedido do site: J3 (envio com o método da J3), a
     * transportadora do Melhor Envio pelo serviço contratado, ou Correios
     * (etiqueta própria dos Correios, o padrão da loja).
     */
    public static function transportadora(Order $order): string
    {
        $envio = $order->channelShipment()->first();
        if ($envio && ($envio->j3_tracking_number || $envio->shipping_method === \App\Modules\Marketplace\Drivers\LojaShippingDriver::METODO_J3)) {
            return 'J3';
        }

        $servico = (string) $order->melhorEnvioEnvio()->value('servico');
        if ($servico === '') {
            return 'Correios';
        }

        return match (true) {
            (bool) preg_match('/jadlog|^\.(package|com)/i', $servico) => 'Jadlog',
            (bool) preg_match('/j&t|jet/i', $servico) => 'J&T Express',
            (bool) preg_match('/sedex|\bpac\b|mini envios|correios/i', $servico) => 'Correios',
            (bool) preg_match('/loggi/i', $servico) => 'Loggi',
            (bool) preg_match('/azul/i', $servico) => 'Azul Cargo',
            (bool) preg_match('/latam/i', $servico) => 'Latam Cargo',
            (bool) preg_match('/buslog/i', $servico) => 'Buslog',
            default => 'transportadora',
        };
    }
}
