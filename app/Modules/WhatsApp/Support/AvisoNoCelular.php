<?php

namespace App\Modules\WhatsApp\Support;

use App\Models\User;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Models\WhatsAppPushInscricao;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Aviso no celular quando o cliente escreve em qualquer um dos WhatsApps
 * (KazaKora ou FerraKora), pedido do Lira 29/11/2026. Web Push com VAPID para
 * os aparelhos inscritos no app de conversas (/admin/app/whatsapp).
 *
 * Só mensagem do cliente (inbound) avisa; o que a Manuela ou a equipe manda
 * nunca. Só recebe quem ainda tem acesso à caixa (permissão pedidos.view,
 * a mesma da tela de Conversas). Inscrição que o serviço de push dá como
 * vencida (404/410) é apagada.
 */
class AvisoNoCelular
{
    public const PERMISSAO = 'pedidos.view';

    public const URL_APP = '/admin/app/whatsapp';

    /** @param  array<string, mixed>  $opcoesHttp  Opções extras do Guzzle (os testes passam um handler falso). */
    public function __construct(private array $opcoesHttp = []) {}

    public static function ativo(): bool
    {
        return filled(config('services.webpush.public_key')) && filled(config('services.webpush.private_key'));
    }

    public static function chavePublica(): ?string
    {
        return self::ativo() ? (string) config('services.webpush.public_key') : null;
    }

    public static function podeReceber(?User $user): bool
    {
        return $user !== null && $user->isStaff() && Permissions::has($user, self::PERMISSAO);
    }

    /**
     * @return array{title: string, body: string, tag: string, url: string, loja: string, lojaNome: string, conversaId: int, icon: string, badge: string}
     */
    public static function conteudo(WhatsAppMessage $message): array
    {
        $conversa = $message->conversation;
        $loja = WhatsAppNumeros::normalizar($conversa?->loja);
        $nome = trim((string) ($conversa?->profile_name ?: ($conversa->metadata['cliente_nome'] ?? '')));
        if ($nome === '') {
            $nome = '+'.($conversa?->phone ?? $conversa?->wa_id ?? '');
        }

        return [
            'title' => mb_strimwidth($nome, 0, 60, '…').' · '.WhatsAppNumeros::nome($loja),
            'body' => mb_strimwidth($message->preview(), 0, 160, '…'),
            'tag' => 'conversa-'.$message->conversation_id,
            'url' => self::URL_APP.'?c='.$message->conversation_id,
            'loja' => $loja,
            'lojaNome' => WhatsAppNumeros::nome($loja),
            'conversaId' => (int) $message->conversation_id,
            'icon' => '/images/app-whatsapp/icon-192.png',
            'badge' => '/images/app-whatsapp/badge-96.png',
        ];
    }

    /** Manda o aviso da mensagem para todos os aparelhos inscritos. Devolve quantos receberam. */
    public function enviar(WhatsAppMessage $message): int
    {
        if (! self::ativo() || $message->direction !== 'inbound' || $message->type === 'reaction') {
            return 0;
        }

        $inscricoes = WhatsAppPushInscricao::query()->with('user')->get()
            ->filter(fn (WhatsAppPushInscricao $i) => self::podeReceber($i->user));
        if ($inscricoes->isEmpty()) {
            return 0;
        }

        $conteudo = json_encode(self::conteudo($message), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $webPush = $this->webPush();
        $porEndpoint = [];
        foreach ($inscricoes as $inscricao) {
            $porEndpoint[$inscricao->endpoint] = $inscricao;
            $webPush->queueNotification(Subscription::create([
                'endpoint' => $inscricao->endpoint,
                'publicKey' => $inscricao->p256dh,
                'authToken' => $inscricao->auth,
                'contentEncoding' => 'aes128gcm',
            ]), $conteudo, ['topic' => 'conversa-'.$message->conversation_id]);
        }

        $entregues = 0;
        foreach ($webPush->flush() as $relatorio) {
            $inscricao = $porEndpoint[$relatorio->getEndpoint()] ?? null;
            if ($relatorio->isSuccess()) {
                $entregues++;
                $inscricao?->forceFill(['ultimo_aviso_em' => now()])->saveQuietly();
            } elseif ($relatorio->isSubscriptionExpired()) {
                $inscricao?->delete();
            } else {
                Log::warning('whatsapp_push_falhou', [
                    'inscricao_id' => $inscricao?->id,
                    'status' => $relatorio->getResponse()?->getStatusCode(),
                    'motivo' => mb_substr($relatorio->getReason(), 0, 200),
                ]);
            }
        }

        return $entregues;
    }

    private function webPush(): WebPush
    {
        // Sem GMP/BCMath a biblioteca dá um E_USER_NOTICE (só desempenho) que o
        // Laravel transformaria em exceção: ignora só esse aviso.
        set_error_handler(fn () => true, E_USER_NOTICE);
        try {
            $webPush = new WebPush([
                'VAPID' => [
                    'subject' => (string) config('services.webpush.subject'),
                    'publicKey' => (string) config('services.webpush.public_key'),
                    'privateKey' => (string) config('services.webpush.private_key'),
                ],
            ], ['TTL' => 6 * 3600, 'urgency' => 'high'], 10, $this->opcoesHttp);
        } finally {
            restore_error_handler();
        }
        $webPush->setReuseVAPIDHeaders(true);

        return $webPush;
    }
}
