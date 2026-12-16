<?php

namespace App\Console\Commands;

use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Checkout\Mail\CompletarDadosDeEntregaMail;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\CompletarDadosDeEntrega;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Services\WhatsAppCloudApiClient;
use App\Modules\WhatsApp\Support\WhatsAppNumeros;
use App\Modules\WhatsApp\Support\WhatsAppPhone;
use App\Modules\WhatsApp\Support\WhatsAppSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checkout "pagamento primeiro" (V2, pedido do Lira 15/12/2026): pedido pago
 * que ainda não tem nome, WhatsApp e endereço recebe lembrete por e-mail e
 * WhatsApp aos 15 min, 2 h e 24 h do pagamento, com o link assinado para
 * completar e o WhatsApp do suporte. Já no 1º lembrete abre o alerta no
 * painel (sino) para a equipe ligar. Sem cancelamento automático: quem não
 * completa é atendido pelo suporte humano.
 *
 * Roda de 5 em 5 minutos. Cada lembrete sai uma vez (trava na contagem).
 */
class LembrarDadosDeEntrega extends Command
{
    protected $signature = 'checkout:lembrar-dados-entrega {--simular : só lista, não envia}';

    protected $description = 'Lembra (e-mail, WhatsApp e alerta no painel) quem pagou no checkout V2 e não informou os dados de entrega';

    public function handle(WhatsAppCloudApiClient $whatsapp, WhatsAppSettings $settings, AlertasAdmin $alertas): int
    {
        $prazos = array_values((array) config('loja.checkout_pagamento_primeiro.lembretes_minutos', [15, 120, 1440]));

        $pedidos = Order::query()
            ->with(['user', 'items'])
            ->where('status', Order::STATUS_PAID)
            ->whereNotNull('aguardando_dados_entrega_desde')
            ->where('lembretes_dados_entrega', '<', count($prazos))
            ->orderBy('id')
            ->get();

        $enviados = 0;
        foreach ($pedidos as $order) {
            $n = (int) $order->lembretes_dados_entrega;
            $base = $order->pago_em ?? $order->aguardando_dados_entrega_desde;
            if ($base->copy()->addMinutes((int) $prazos[$n])->isFuture()) {
                continue;
            }

            if ($this->option('simular')) {
                $this->line("#{$order->id} ({$order->numero}): lembrete ".($n + 1));

                continue;
            }

            // Trava: só quem passa a contagem de n para n+1 envia.
            $travou = Order::query()->whereKey($order->id)->where('lembretes_dados_entrega', $n)->whereNotNull('aguardando_dados_entrega_desde')
                ->update(['lembretes_dados_entrega' => $n + 1, 'ultimo_lembrete_dados_em' => now()]);
            if ($travou !== 1) {
                continue;
            }

            $link = CompletarDadosDeEntrega::linkAssinado($order);
            $suporte = CompletarDadosDeEntrega::linkDoSuporte($order);
            $email = $order->shipping_email ?: $order->user?->email;
            $telefone = $order->shipping_phone ?: $order->user?->phone;

            $canais = [];
            if ($email) {
                $ok = rescue(fn () => (bool) Mail::to($email)->send(new CompletarDadosDeEntregaMail($order, $link, $suporte, $n + 1)), false, report: true);
                $canais[] = $ok ? 'e-mail' : 'e-mail falhou';
            }
            $canais[] = $this->whatsapp($whatsapp, $settings, $order, $telefone, $link);

            $minutos = (int) $base->diffInMinutes(now());
            rescue(fn () => $alertas->disparar(
                AlertasAdmin::PEDIDO_SEM_DADOS_ENTREGA,
                CompletarDadosDeEntrega::chaveDoAlerta($order),
                "Pedido {$order->numero} pago sem endereço",
                sprintf('Pagou R$ %s há %s no checkout pagamento primeiro e ainda não informou nome, WhatsApp e endereço. Lembrete %d de %d enviado (%s). Contato: %s%s. Sem os dados não sai nota, etiqueta nem separação: ligue ou chame no WhatsApp.',
                    number_format((float) $order->total, 2, ',', '.'),
                    $minutos >= 120 ? intdiv($minutos, 60).' h' : $minutos.' min',
                    $n + 1, count($prazos), implode(', ', array_filter($canais)),
                    $email ?: 'sem e-mail', $telefone ? ", {$telefone}" : ', sem telefone'),
                '/admin/pedidos/'.$order->id,
            ), report: false);

            Log::info('checkout.pagamento_primeiro.lembrete', ['order_id' => $order->id, 'lembrete' => $n + 1, 'canais' => $canais]);
            $enviados++;
        }

        $this->info("Lembretes enviados: {$enviados}");

        return self::SUCCESS;
    }

    /**
     * Modelo da Meta (WHATSAPP_TEMPLATE_COMPLETAR_ENTREGA): {{1}} primeiro
     * nome, {{2}} número do pedido, botão URL com o resto do link assinado.
     * Sem modelo, sem telefone ou fora do ar: só o e-mail (o alerta continua).
     */
    private function whatsapp(WhatsAppCloudApiClient $client, WhatsAppSettings $settings, Order $order, ?string $telefone, string $link): string
    {
        $loja = WhatsAppNumeros::lojaDoPedido($order);
        $modelo = WhatsAppNumeros::template($loja, 'completar_entrega');
        $numero = WhatsAppPhone::normalize($telefone);

        if (! filled($modelo) || ! $numero || ! $settings->isReadyToSend($loja)) {
            return $numero ? 'WhatsApp sem modelo' : 'sem WhatsApp';
        }

        $nome = (string) Str::of(trim((string) ($order->shipping_name ?: $order->user?->name)))->explode(' ')->first();
        if ($nome === '' || $nome === 'Cliente') {
            $nome = 'tudo bem';
        }
        // Botão URL dinâmico: o modelo traz "https://<loja>/finalizacao/v2/{{1}}".
        $sufixo = Str::after($link, '/finalizacao/v2/');
        $idioma = (string) WhatsAppNumeros::template($loja, 'completar_entrega_idioma', 'pt_BR');

        try {
            $resposta = $client->paraLoja($loja)->sendTemplate($numero, $modelo, $idioma, bodyParams: [$nome, $order->numero], urlButtonParams: [0 => $sufixo]);
        } catch (Throwable $e) {
            Log::warning('checkout.pagamento_primeiro.whatsapp_falhou', ['order_id' => $order->id, 'erro' => $e->getMessage()]);

            return 'WhatsApp falhou';
        }

        rescue(function () use ($numero, $loja, $order, $resposta, $modelo, $nome) {
            $conversa = WhatsAppConversation::paraNumero($numero, $loja, [
                'phone' => $numero,
                'profile_name' => $order->shipping_name ?: $order->user?->name,
                'last_message_at' => now(),
                'unread_count' => 0,
            ]);
            $mensagem = WhatsAppMessage::query()->create([
                'conversation_id' => $conversa->id,
                'wa_message_id' => $resposta['messages'][0]['id'] ?? null,
                'direction' => 'outbound',
                'type' => 'template',
                'body' => "Lembrete: pedido {$order->numero} pago, falta informar os dados de entrega ({$modelo}, {$nome}).",
                'status' => 'sent',
                'sent_by' => 'system',
                'payload' => ['template' => $modelo, 'order_id' => $order->id],
                'sent_at' => now(),
            ]);
            $conversa->registerMessage($mensagem);
        }, report: false);

        return 'WhatsApp';
    }
}
