<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\WhatsApp\Jobs\AvisarCelularMensagemRecebida;
use App\Modules\WhatsApp\Jobs\ChamarAtendentePedido;
use App\Modules\Cart\Support\Sequencia\ParadasSequencia;
use App\Modules\Marketing\Support\ForaDoMarketing;
use App\Modules\WhatsApp\Jobs\ReplyWithManuela;
use App\Modules\WhatsApp\Jobs\ResponderNaoRecebi;
use App\Modules\WhatsApp\Jobs\ResponderConfirmacaoPedido;
use App\Modules\WhatsApp\Jobs\ResponderEscolhaPedido;
use App\Modules\Checkout\Support\EscolhaDoCliente;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Services\WhatsAppOutbox;
use App\Modules\WhatsApp\Support\AvisoNoCelular;
use App\Modules\WhatsApp\Support\WhatsAppNumeros;
use App\Modules\WhatsApp\Support\WhatsAppSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

class WhatsAppWebhookController extends Controller
{
    public const UNSUPPORTED_REPLY = 'Não consigo ver sua mensagem, nosso chat possui restrição para esse tipo. Pode enviar de outra forma para eu entender?';

    public function verify(Request $request, WhatsAppSettings $settings): Response
    {
        $mode = $request->query('hub_mode', $request->query('hub.mode'));
        $token = $request->query('hub_verify_token', $request->query('hub.verify_token'));
        $challenge = $request->query('hub_challenge', $request->query('hub.challenge'));

        if ($mode === 'subscribe' && hash_equals($settings->ensureVerifyToken(), (string) $token)) {
            return response((string) $challenge, 200)->header('Content-Type', 'text/plain');
        }

        return response('Invalid verify token', 403)->header('Content-Type', 'text/plain');
    }

    public function handle(Request $request, WhatsAppSettings $settings): JsonResponse
    {
        // Fail-closed (auditoria 2026-11-25): com WHATSAPP_APP_SECRET
        // configurado, sem X-Hub-Signature-256 ou com assinatura errada = 403.
        if (! $this->signatureIsValid($request)) {
            Log::warning('whatsapp.webhook.invalid_signature', [
                'tem_assinatura' => $request->headers->has('X-Hub-Signature-256'),
                'ip' => $request->ip(),
            ]);

            return response()->json(['error' => 'invalid_signature'], 403);
        }

        $payload = $request->all();
        $handled = 0;

        foreach ($payload['entry'] ?? [] as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                $value = $change['value'] ?? [];

                // Vários números no mesmo webhook: a loja sai do número que
                // recebeu. Número que não é nosso: registra e ignora (200).
                $phoneNumberId = $value['metadata']['phone_number_id'] ?? null;
                $loja = WhatsAppNumeros::lojaDoPhoneNumberId($phoneNumberId);
                if ($loja === null) {
                    Log::warning('whatsapp_webhook_numero_desconhecido', ['phone_number_id' => $phoneNumberId]);

                    continue;
                }

                foreach ($value['statuses'] ?? [] as $status) {
                    $this->storeStatus($status, $payload, $loja);
                    $handled++;
                }

                foreach ($value['messages'] ?? [] as $message) {
                    $contact = collect($value['contacts'] ?? [])->firstWhere('wa_id', $message['from'] ?? null) ?? [];

                    // Tipo que a Cloud API não entrega (ex.: código de
                    // verificação enviado por API de outro sistema). Pedido
                    // 2026-10-09: sem conversa, nem abre chat; com conversa,
                    // avisa o cliente pra mandar de outro jeito.
                    if (($message['type'] ?? null) === 'unsupported') {
                        $this->handleUnsupported($message, $contact, $payload, $settings, $loja);
                        $handled++;

                        continue;
                    }

                    [$conversation, $stored] = $this->storeInboundMessage($message, $contact, $payload, $settings, $loja);
                    $handled++;

                    // Reação (👍 ❤️ 🙏) não é mensagem: vira um selo na mensagem
                    // reagida e não chama a Manuela.
                    if ($stored->type === 'reaction') {
                        continue;
                    }

                    // Botão "Sair" dos modelos de marketing ou "sair"/"parar"
                    // digitado (28/11/2026): sai de TODO o marketing, recebe uma
                    // confirmação só e a Manuela não responde em cima.
                    if (ForaDoMarketing::tocouSair($message) || ForaDoMarketing::textoDeSaida($message['text']['body'] ?? null)) {
                        if ($stored->wasRecentlyCreated) {
                            $this->sairDoMarketing($conversation, $stored, $message);
                        }

                        continue;
                    }

                    // "Cancelar"/"para" (2026-11-21): só tira da sequência de
                    // carrinho abandonado. A conversa segue normal (a Manuela responde).
                    if ($stored->wasRecentlyCreated && ParadasSequencia::pedidoDeParada($message['text']['body'] ?? $message['button']['text'] ?? null)) {
                        rescue(fn () => app(ParadasSequencia::class)->pediuParar(null, $message['from'] ?? null), report: true);
                    }

                    // Botão "Falar com Atendente" do aviso de pedido enviado.
                    if (ChamarAtendentePedido::interpretar($message['button']['payload'] ?? null)) {
                        if ($stored->wasRecentlyCreated) {
                            ChamarAtendentePedido::dispatch($conversation->id, $message['button']['payload'])->afterResponse();
                        }

                        continue;
                    }

                    // Botão "Não Recebi" do aviso de pedido entregue.
                    if (ResponderNaoRecebi::interpretar($message['button']['payload'] ?? null)) {
                        if ($stored->wasRecentlyCreated) {
                            ResponderNaoRecebi::dispatch($conversation->id, $message['button']['payload'])->afterResponse();
                        }

                        continue;
                    }

                    // Botão "Tudo Certo"/"Corrigir Informações" da confirmação
                    // do pedido: resposta fixa, sem passar pela IA.
                    if (ResponderConfirmacaoPedido::interpretar($message['button']['payload'] ?? null)) {
                        if ($stored->wasRecentlyCreated) {
                            ResponderConfirmacaoPedido::dispatch($conversation->id, $message['button']['payload'])->afterResponse();
                        }

                        continue;
                    }

                    // Botões "Opção 1"/"Opção 2"/"Alterar endereço" da escolha do
                    // pedido (conector do Power Bank, 06/12/2026): sem a IA.
                    if (ResponderEscolhaPedido::interpretar($message['button']['payload'] ?? null)) {
                        if ($stored->wasRecentlyCreated && ($job = ResponderEscolhaPedido::doBotao($conversation->id, $message['button']['payload'], $message['button']['text'] ?? null))) {
                            dispatch($job)->afterResponse();
                        }

                        continue;
                    }

                    // Mesma pergunta respondida por texto ("tipo c", "é pra iphone",
                    // "2"): a resposta entendida vai para o pedido sem a Manuela.
                    // Pergunta ou texto que não fala da escolha segue para ela.
                    if ($stored->wasRecentlyCreated && ($job = $this->respostaDeEscolhaPorTexto($conversation, $message, $loja))) {
                        dispatch($job)->afterResponse();

                        continue;
                    }

                    // A chave da conversa é quem manda (pedido 2026-10-08: "a Manu
                    // não está respondendo depois de ticar a chave"). Reentrega
                    // da Meta (mesmo wa_message_id) não responde de novo.
                    if ($stored->wasRecentlyCreated && $conversation->ai_enabled) {
                        ReplyWithManuela::dispatch($conversation->id, $stored->id)->afterResponse();
                    }
                }
            }
        }

        return response()->json(['status' => 'ok', 'handled' => $handled]);
    }

    /** Texto do cliente que responde a escolha pendente de um pedido dele (ou null). */
    private function respostaDeEscolhaPorTexto(WhatsAppConversation $conversation, array $message, string $loja): ?ResponderEscolhaPedido
    {
        $texto = $message['text']['body'] ?? null;
        if (($message['type'] ?? null) !== 'text' || ! filled($texto)) {
            return null;
        }

        $pedido = rescue(fn () => EscolhaDoCliente::pedidoPerguntadoDoNumero($message['from'] ?? $conversation->wa_id, $loja), null, report: true);
        $grupo = $pedido ? EscolhaDoCliente::grupoDoPedido($pedido) : null;
        if (! $grupo) {
            return null;
        }

        $leitura = EscolhaDoCliente::lerTexto($grupo, $texto);
        // Depois do "Alterar endereço" o cliente manda o endereço novo: isso é com a equipe.
        $endereco = $leitura['endereco'] && $pedido->whatsapp_confirmacao !== 'corrigir';

        if ($leitura['opcao'] === null && ! $leitura['ambigua'] && ! $endereco) {
            return null;
        }

        return new ResponderEscolhaPedido($conversation->id, $pedido->id, $leitura['opcao'], $endereco, $leitura['ambigua'], EscolhaDoCliente::ORIGEM_TEXTO, $texto);
    }

    /**
     * Grava a saída na hora (antes de qualquer outro disparo ler o banco) e
     * responde UMA confirmação depois da resposta ao webhook. Toque duplo no
     * botão não manda duas confirmações.
     */
    private function sairDoMarketing(WhatsAppConversation $conversation, WhatsAppMessage $stored, array $message): void
    {
        $origem = ForaDoMarketing::tocouSair($message) ? ForaDoMarketing::ORIGEM_WHATSAPP_BOTAO : ForaDoMarketing::ORIGEM_WHATSAPP_TEXTO;
        $stored->forceFill(['payload' => array_merge($stored->payload ?? [], ['saida_marketing' => $origem])])->saveQuietly();

        rescue(fn () => app(ForaDoMarketing::class)->sairDoWhatsApp($message['from'] ?? $conversation->wa_id, $origem), report: true);

        if (! Cache::add("whatsapp:saida-marketing:{$conversation->id}", true, now()->addHour())) {
            return;
        }

        $conversationId = $conversation->id;
        dispatch(static function () use ($conversationId) {
            $conversation = WhatsAppConversation::query()->find($conversationId);
            $jaConfirmou = WhatsAppMessage::query()
                ->where('conversation_id', $conversationId)
                ->where('direction', 'outbound')
                ->where('body', ForaDoMarketing::CONFIRMACAO)
                ->where('created_at', '>=', now()->subHour())
                ->exists();

            if ($conversation && ! $jaConfirmou) {
                app(WhatsAppOutbox::class)->sendText($conversation, ForaDoMarketing::CONFIRMACAO, 'system', null, ['aviso' => 'saida_marketing']);
            }
        })->afterResponse();
    }

    private function handleUnsupported(array $message, array $contact, array $payload, WhatsAppSettings $settings, string $loja): void
    {
        if (! WhatsAppConversation::doNumero($message['from'] ?? null, $loja)) {
            return;
        }

        [$conversation, $stored] = $this->storeInboundMessage($message, $contact, $payload, $settings, $loja);

        // Reentrega da Meta não responde de novo, e no máximo um aviso a
        // cada 30 min (trava atômica, vale mesmo com duas chegando juntas):
        // quem manda isso costuma ser sistema automático, e responder toda
        // vez viraria pingue-pongue.
        if (! $stored->wasRecentlyCreated || ! Cache::add("whatsapp:aviso-unsupported:{$conversation->id}", true, now()->addMinutes(30))) {
            return;
        }

        $conversationId = $conversation->id;
        dispatch(static function () use ($conversationId) {
            $conversation = WhatsAppConversation::query()->find($conversationId);
            $jaAvisou = WhatsAppMessage::query()
                ->where('conversation_id', $conversationId)
                ->where('direction', 'outbound')
                ->where('body', self::UNSUPPORTED_REPLY)
                ->where('created_at', '>=', now()->subMinutes(30))
                ->exists();

            if ($conversation && ! $jaAvisou) {
                app(WhatsAppOutbox::class)->sendText($conversation, self::UNSUPPORTED_REPLY, 'manuela', null, ['aviso' => 'unsupported']);
            }
        })->afterResponse();
    }

    /** @return array{0: WhatsAppConversation, 1: WhatsAppMessage} */
    private function storeInboundMessage(array $message, array $contact, array $payload, WhatsAppSettings $settings, string $loja): array
    {
        $type = $message['type'] ?? 'unknown';
        $body = $message['text']['body']
            ?? $message['button']['text']
            ?? $message['interactive']['button_reply']['title']
            ?? $message['interactive']['list_reply']['title']
            ?? $message[$type]['caption']
            ?? $message['document']['filename']
            ?? $message['reaction']['emoji']
            ?? (isset($message['location']) ? trim(($message['location']['name'] ?? '').' '.($message['location']['address'] ?? '')) ?: null : null);
        $receivedAt = isset($message['timestamp']) ? Carbon::createFromTimestamp((int) $message['timestamp'], config('app.timezone')) : now();
        $waId = $message['from'];

        // Mesmo cliente nos dois números = duas conversas (uma por loja). Conversa
        // nova já nasce com a chave da Manuela no padrão escolhido em
        // Configurações > "Resposta automática".
        $conversation = WhatsAppConversation::paraNumero($waId, $loja, ['ai_enabled' => $settings->bool('auto_reply_enabled')]);
        $conversation->fill([
            // O número que a Meta manda é o que vale para responder.
            'wa_id' => $waId,
            'phone' => $waId,
            'profile_name' => $contact['profile']['name'] ?? $conversation->profile_name,
            'last_customer_message_at' => $receivedAt,
            // Mescla: o metadata também guarda o produto que a Manuela abriu.
            'metadata' => array_merge($conversation->metadata ?? [], ['last_payload_object' => $payload['object'] ?? null]),
        ]);
        // Conversa encerrada volta pra fila quando o cliente escreve de novo.
        // Reação (👍 no "obrigada" da Manuela) não reabre (2026-11-18).
        if ($conversation->status === 'resolved' && $type !== 'reaction') {
            $conversation->status = 'open';
        }
        $conversation->save();

        $stored = WhatsAppMessage::query()->firstOrCreate(
            ['wa_message_id' => $message['id'] ?? null],
            [
                'conversation_id' => $conversation->id,
                'direction' => 'inbound',
                'type' => $type,
                'body' => $body,
                'status' => 'received',
                'payload' => $message,
                'received_at' => $receivedAt,
            ],
        );

        if ($stored->wasRecentlyCreated) {
            $conversation->registerMessage($stored);
            // Quem responde ou reage já viu o que mandamos antes: tique azul,
            // mesmo que a Meta não mande o "read" de cada uma.
            $this->marcarLidasAte($conversation->id, $stored->id);
            if ($type === 'reaction') {
                // Atualiza a mensagem reagida pra tela buscar o selo no próximo poll.
                WhatsAppMessage::query()
                    ->where('conversation_id', $conversation->id)
                    ->where('wa_message_id', $message['reaction']['message_id'] ?? null)
                    ->update(['updated_at' => now()]);
            } elseif (AvisoNoCelular::ativo()) {
                // Aviso no celular (app de conversas, 29/11/2026): na fila, depois do
                // commit. Qualquer falha aqui só vai pro log; o webhook segue com 200.
                rescue(fn () => Bus::dispatch(new AvisarCelularMensagemRecebida($stored->id)), report: true);
            }
        }

        return [$conversation->fresh(), $stored];
    }

    private function storeStatus(array $status, array $payload, string $loja): void
    {
        $message = WhatsAppMessage::query()->where('wa_message_id', $status['id'] ?? null)->first();

        if ($message) {
            $novo = $status['status'] ?? $message->status;
            // A Meta não garante a ordem: um "delivered" atrasado não pode
            // apagar o azul de quem já leu.
            if ($this->rank($novo) < $this->rank($message->status)) {
                return;
            }

            $message->update([
                'status' => $novo,
                'payload' => array_merge($message->payload ?? [], ['status_payload' => $status]),
            ]);

            // Leu esta = leu as anteriores (a Meta costuma avisar só a última).
            if (in_array($novo, ['read', 'played'], true)) {
                $this->marcarLidasAte($message->conversation_id, $message->id);
            }

            // A lista de Conversas só busca o que mudou (updated_at): mexer na
            // conversa faz o tique da prévia virar ✓✓ / azul sem recarregar.
            WhatsAppConversation::query()->whereKey($message->conversation_id)->update(['updated_at' => now()]);

            return;
        }

        $conversation = WhatsAppConversation::paraNumero($status['recipient_id'] ?? 'unknown', $loja, [
            'phone' => $status['recipient_id'] ?? null,
            'last_message_at' => now(),
        ]);

        WhatsAppMessage::query()->create([
            'conversation_id' => $conversation->id,
            'wa_message_id' => $status['id'] ?? null,
            'direction' => 'status',
            'type' => 'status',
            'status' => $status['status'] ?? 'unknown',
            'payload' => ['status' => $status, 'webhook' => $payload['object'] ?? null],
            'received_at' => now(),
        ]);
    }

    /** Ordem do tique: enviando < ✓ < ✓✓ < azul. "failed" só vale antes de entregar. */
    private function rank(?string $status): int
    {
        return match ($status) {
            'sent' => 1,
            'failed' => 1,
            'delivered' => 2,
            'read' => 3,
            'played' => 4,
            default => 0,
        };
    }

    /** Mensagens nossas com ✓ ou ✓✓ até esta (inclusive anteriores) viram lidas. */
    private function marcarLidasAte(int $conversationId, int $ateId): void
    {
        WhatsAppMessage::query()
            ->where('conversation_id', $conversationId)
            ->where('direction', 'outbound')
            ->where('id', '<', $ateId)
            ->whereIn('status', ['sent', 'delivered'])
            ->update(['status' => 'read', 'updated_at' => now()]);
    }

    private function signatureIsValid(Request $request): bool
    {
        $secret = config('services.whatsapp.app_secret');

        if (! filled($secret)) {
            // Sem o segredo não há o que conferir; fica registrado para
            // ninguém achar que o webhook está protegido.
            Log::warning('whatsapp.webhook.no_secret_configured');

            return true;
        }

        $signature = (string) $request->header('X-Hub-Signature-256');
        if ($signature === '') {
            return false;
        }
        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);

        return hash_equals($expected, $signature);
    }
}
