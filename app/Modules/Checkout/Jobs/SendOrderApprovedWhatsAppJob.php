<?php

namespace App\Modules\Checkout\Jobs;

use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\EscolhaDoCliente;
use App\Modules\WhatsApp\Jobs\ResponderEscolhaPedido;
use App\Modules\WhatsApp\Jobs\FaturarPedidoSemResposta;
use App\Modules\WhatsApp\Jobs\ResponderConfirmacaoPedido;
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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * WhatsApp de pedido aprovado: a Manuela confirma o pedido e mostra nome,
 * e-mail e endereço para o cliente conferir, com os botões "Tudo Certo" e
 * "Corrigir Informações" (2026-10-17, modelo Always Fit). Só pedidos da loja.
 * Mensagem iniciada pela loja exige template aprovado na Meta — sem o nome
 * do template no .env (WHATSAPP_TEMPLATE_PEDIDO_APROVADO) não envia nada.
 * A resposta dos botões chega pelo webhook (ResponderConfirmacaoPedido).
 *
 * Com a confirmação ligada, a NF-e do pedido fica com este job: sai no
 * "Tudo Certo" ou 30 min depois da mensagem (FaturarPedidoSemResposta).
 * Se a mensagem não sai (sem telefone, falha esgotada), a nota sai na hora.
 *
 * Pedido que espera uma escolha do cliente (conector do Power Bank,
 * 06/12/2026, EscolhaDoCliente) e com o modelo confirmar_opcao no .env: sai
 * ESSE modelo no lugar da confirmação (pergunta + endereço, botões "Opção 1",
 * "Opção 2" e "Alterar endereço"); a resposta volta por ResponderEscolhaPedido.
 * A NF-e segue a mesma regra (escolher a opção = dados certos).
 */
class SendOrderApprovedWhatsAppJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public readonly int $orderId)
    {
    }

    public function backoff(): array
    {
        return [30, 120, 300];
    }

    /** Pedido do site com a confirmação ligada: a NF-e espera a resposta do cliente. */
    public static function seguraNota(Order $order): bool
    {
        $loja = WhatsAppNumeros::lojaDoPedido($order);

        return $order->origin === Order::ORIGIN_STORE
            && (filled(WhatsAppNumeros::template($loja, 'pedido_aprovado')) || self::perguntaEscolha($order, $loja))
            && app(WhatsAppSettings::class)->isReadyToSend($loja);
    }

    /** Pedido esperando a escolha do cliente, com o modelo da pergunta configurado e 2 opções (os 2 botões). */
    public static function perguntaEscolha(Order $order, string $loja): bool
    {
        $grupo = EscolhaDoCliente::grupoDoPedido($order);

        return EscolhaDoCliente::aguardando($order)
            && filled(WhatsAppNumeros::template($loja, 'confirmar_opcao'))
            && $grupo !== null
            && count(EscolhaDoCliente::opcoes($grupo)) === 2;
    }

    public function handle(WhatsAppCloudApiClient $client, WhatsAppSettings $settings): void
    {
        $order = Order::query()->with('user')->find($this->orderId);

        if (! $order || $order->origin !== Order::ORIGIN_STORE) {
            return;
        }

        // Pagamento que não passou pelo OrderPaymentFinalizer também pergunta.
        EscolhaDoCliente::marcar($order);

        // Pedido do site da FerraKora sai pelo número dela, se estiver ligado.
        $loja = WhatsAppNumeros::lojaDoPedido($order);
        $escolha = self::perguntaEscolha($order, $loja);
        $template = WhatsAppNumeros::template($loja, $escolha ? 'confirmar_opcao' : 'pedido_aprovado');
        $idioma = (string) WhatsAppNumeros::template($loja, $escolha ? 'confirmar_opcao_idioma' : 'pedido_aprovado_idioma', 'pt_BR');

        if (! filled($template) || ! $settings->isReadyToSend($loja)) {
            FaturarPedidoSemResposta::emitir($order->id);

            return;
        }

        $phone = WhatsAppPhone::normalize($order->shipping_whatsapp ?: $order->shipping_phone ?: $order->user?->phone);
        if ($phone === null) {
            Log::info('whatsapp_pedido_aprovado_sem_telefone', ['order_id' => $order->id]);
            FaturarPedidoSemResposta::emitir($order->id);

            return;
        }

        // Trava: só quem preenche a marca envia (webhook repetido não duplica).
        $claimed = Order::query()->whereKey($order->id)->whereNull('whatsapp_aprovado_enviado_em')
            ->update(['whatsapp_aprovado_enviado_em' => now()]);
        if ($claimed !== 1) {
            return;
        }

        $nomeCompleto = trim((string) ($order->shipping_name ?: $order->user?->name)) ?: 'cliente';
        $nome = Str::of($nomeCompleto)->explode(' ')->first();
        $email = $order->shipping_email ?: $order->user?->email ?: 'não informado';
        // FerraKora tem banner próprio; desde 14/11/2026 o da marca nova (índigo e verde-limão, logo novo), pedido do Lira.
        $imagem = WhatsAppNumeros::template($loja, 'pedido_aprovado_imagem') ?: asset($loja === WhatsAppNumeros::FERRAKORA
            ? 'images/whatsapp/confirmacao-pedido-ferrakora-v3.jpg'
            : 'images/whatsapp/confirmacao-pedido.jpg');

        try {
            $response = $escolha ? $this->enviarEscolha($client, $loja, $phone, $template, $idioma, $order, $nome) : $client->paraLoja($loja)->sendTemplate(
                $phone,
                $template,
                $idioma,
                headerMediaType: 'image',
                bodyParams: [$nome, $order->numero, $nomeCompleto, $email, self::endereco($order)],
                quickReplyPayloads: [
                    0 => ResponderConfirmacaoPedido::PAYLOAD_OK.$order->id,
                    1 => ResponderConfirmacaoPedido::PAYLOAD_CORRIGIR.$order->id,
                ],
                headerMediaLink: $imagem,
            );
        } catch (Throwable $exception) {
            // Libera a marca pra próxima tentativa da fila.
            Order::query()->whereKey($order->id)->update(['whatsapp_aprovado_enviado_em' => null]);
            Log::warning('whatsapp_pedido_aprovado_falhou', ['order_id' => $order->id, 'error' => $exception->getMessage()]);

            // Achado real 17/10 (#3210): template ainda em análise na Meta
            // (#132001) falhou igual nas 3 tentativas e segurou a NF-e e a
            // etiqueta por 2,5 min. Erro que não muda tentando de novo
            // desiste na hora e a nota sai (failed()).
            if (self::erroDefinitivo($exception)) {
                $this->fail($exception);

                return;
            }

            throw $exception;
        }

        FaturarPedidoSemResposta::agendar($order->id);

        if ($escolha) {
            EscolhaDoCliente::marcarPerguntada($order);
            $variaveis = self::variaveisDaEscolha($order, $nome);
            $this->registrarNaConversa($loja, $phone, $order, $response,
                "Pedido #{$order->numero} confirmado. Pergunta sobre o {$variaveis['produto']}: {$variaveis['pergunta']} [Opção 1: {$variaveis['opcao_1']}] [Opção 2: {$variaveis['opcao_2']}] [Alterar endereço] Endereço: {$variaveis['endereco']}",
                WhatsAppModelos::payloadDoEnvio($template, $idioma, $variaveis) + ['order_id' => $order->id, 'escolha_pedido' => true],
            );

            return;
        }

        // Aparece no histórico da conversa no painel do WhatsApp.
        $this->registrarNaConversa($loja, $phone, $order, $response,
            "Pedido #{$order->numero} confirmado. Conferência de dados enviada: {$nomeCompleto}, {$email}, ".self::endereco($order).' [Tudo Certo] [Corrigir Informações]',
            // Dados do envio: a tela de Conversas redesenha o balão igual ao WhatsApp.
            WhatsAppModelos::payloadDoEnvio(
                $template,
                $idioma,
                [$nome, $order->numero, $nomeCompleto, $email, self::endereco($order)],
                $imagem,
            ) + ['order_id' => $order->id],
        );
    }

    /** Pergunta da escolha (modelo confirmar_opcao): variáveis nomeadas e os 3 botões. */
    private function enviarEscolha(WhatsAppCloudApiClient $client, string $loja, string $phone, string $template, string $idioma, Order $order, string $nome): array
    {
        return $client->paraLoja($loja)->sendTemplate(
            $phone,
            $template,
            $idioma,
            bodyParams: self::variaveisDaEscolha($order, $nome),
            quickReplyPayloads: [
                0 => ResponderEscolhaPedido::payload($order->id, '1'),
                1 => ResponderEscolhaPedido::payload($order->id, '2'),
                2 => ResponderEscolhaPedido::payload($order->id, ResponderEscolhaPedido::ENDERECO),
            ],
        );
    }

    /**
     * Variáveis nomeadas do modelo confirmar_opcao_pedido (sem quebra de linha:
     * a Meta recusa).
     *
     * @return array{nome: string, pedido: string, produto: string, pergunta: string, opcao_1: string, opcao_2: string, endereco: string}
     */
    public static function variaveisDaEscolha(Order $order, string $nome): array
    {
        $escolha = (array) $order->escolha_cliente;
        $grupo = EscolhaDoCliente::grupoDoPedido($order);
        $config = $grupo ? (array) config("escolha_pedido.grupos.{$grupo}") : [];
        $opcoes = array_values($grupo ? EscolhaDoCliente::opcoes($grupo) : []);
        $limpa = fn ($v) => trim((string) preg_replace('/\s+/', ' ', (string) $v));

        return [
            'nome' => $limpa($nome),
            'pedido' => (string) $order->numero,
            'produto' => $limpa($escolha['produto'] ?? ($config['produto'] ?? 'produto')),
            'pergunta' => $limpa($config['pergunta'] ?? 'qual opção você prefere?'),
            'opcao_1' => $limpa($opcoes[0] ?? ''),
            'opcao_2' => $limpa($opcoes[1] ?? ''),
            'endereco' => self::endereco($order),
        ];
    }

    /** @param  array<string, mixed>  $payload */
    private function registrarNaConversa(string $loja, string $phone, Order $order, array $response, string $texto, array $payload): void
    {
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
            'body' => $texto,
            'status' => 'sent',
            'sent_by' => 'system',
            'payload' => $payload,
            'sent_at' => now(),
        ]);
        $conversation->registerMessage($message);
    }

    /** Mensagem não saiu depois das tentativas: a nota não fica esperando resposta que não vem. */
    public function failed(?Throwable $exception): void
    {
        FaturarPedidoSemResposta::emitir($this->orderId);
    }

    /**
     * Erros da Meta que não passam com nova tentativa: template inexistente
     * ou não aprovado no idioma (132001), parâmetros que não batem com o
     * template (132000, 132012), template pausado/desativado (132015, 132016)
     * e número que não recebe WhatsApp (131026).
     */
    public static function erroDefinitivo(Throwable $exception): bool
    {
        return (bool) preg_match('/"code":\s*(132000|132001|132012|132015|132016|131026)\b/', $exception->getMessage());
    }

    /** "Rua X, 20 - Apto 3 - Mooca - 03187-040 - São Paulo/SP", sem pedaço vazio. */
    public static function endereco(Order $order): string
    {
        $rua = trim(implode(', ', array_filter([trim((string) $order->shipping_street), trim((string) $order->shipping_number)])));
        $cep = preg_replace('/\D/', '', (string) $order->shipping_zip);
        $cep = strlen($cep) === 8 ? substr($cep, 0, 5).'-'.substr($cep, 5) : $cep;
        $cidade = trim(implode('/', array_filter([trim((string) $order->shipping_city), trim((string) $order->shipping_state)])));

        // Variável de template da Meta não aceita quebra de linha nem tab.
        return (string) preg_replace('/\s+/', ' ', implode(' - ', array_filter([$rua, trim((string) $order->shipping_complement), trim((string) $order->shipping_neighborhood), $cep, $cidade])) ?: 'não informado');
    }
}
