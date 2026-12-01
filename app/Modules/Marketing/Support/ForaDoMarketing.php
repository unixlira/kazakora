<?php

namespace App\Modules\Marketing\Support;

use App\Modules\Marketing\Models\MarketingSaida;
use App\Modules\Newsletter\Models\NewsletterInscrito;
use App\Modules\WhatsApp\Support\WhatsAppPhone;
use Throwable;

/**
 * "Sair" do marketing POR CANAL (regra do Lira, 28/11/2026):
 * - "Sair" no WhatsApp (botão do template, ou "sair"/"parar" digitado) tira o
 *   NÚMERO só do marketing de WhatsApp. Os e-mails continuam chegando.
 * - O link "não quero mais receber" do e-mail tira o E-MAIL só do marketing por
 *   e-mail (carrinho abandonado, Caderno/blog, cupons). O WhatsApp continua.
 * - Quem saiu dos dois canais sai da sequência de carrinho abandonado.
 *
 * Mensagens do pedido (pagamento, envio, entrega) NÃO consultam esta classe e
 * continuam saindo nos dois canais.
 */
class ForaDoMarketing
{
    public const ORIGEM_WHATSAPP_BOTAO = 'whatsapp_botao';

    public const ORIGEM_WHATSAPP_TEXTO = 'whatsapp_texto';

    public const ORIGEM_EMAIL_CARRINHO = 'email_carrinho';

    public const ORIGEM_NEWSLETTER = 'newsletter';

    /** Resposta única para quem pediu para sair pelo WhatsApp. */
    public const CONFIRMACAO = 'Pronto, você não vai mais receber nossas mensagens de ofertas aqui no WhatsApp. Se precisar de algo do seu pedido, é só chamar aqui.';

    /** Tira o número só do marketing de WhatsApp. */
    public function sairDoWhatsApp(?string $telefone, string $origem): ?string
    {
        if (! filled($telefone)) {
            return null;
        }
        $chave = self::chaveTelefone((string) $telefone);
        MarketingSaida::query()->firstOrCreate(['tipo' => MarketingSaida::TELEFONE, 'valor' => $chave], ['origem' => $origem]);

        return $chave;
    }

    /** Tira o e-mail só do marketing por e-mail (inclui o Caderno/newsletter). */
    public function sairDoEmail(?string $email, string $origem): ?string
    {
        if (! filled($email)) {
            return null;
        }
        $email = mb_strtolower(trim((string) $email));
        MarketingSaida::query()->firstOrCreate(['tipo' => MarketingSaida::EMAIL, 'valor' => $email], ['origem' => $origem]);
        NewsletterInscrito::query()->where('email', $email)->get()->each->descadastrar();

        return $email;
    }

    public function saiuDoWhatsApp(?string $telefone): bool
    {
        return filled($telefone) && $this->saiu(null, $telefone);
    }

    public function saiuDoEmail(?string $email): bool
    {
        return filled($email) && $this->saiu($email, null);
    }

    /** Não sobrou canal de marketing: cada contato que existe já saiu. */
    public function saiuDeTodosOsCanais(?string $email, ?string $telefone): bool
    {
        if (! filled($email) && ! filled($telefone)) {
            return false;
        }

        return (! filled($email) || $this->saiuDoEmail($email))
            && (! filled($telefone) || $this->saiuDoWhatsApp($telefone));
    }

    /** Base: algum dos contatos dados saiu. Use saiuDoEmail/saiuDoWhatsApp. Na dúvida por erro de banco, trata como saiu. */
    private function saiu(?string $email = null, ?string $telefone = null): bool
    {
        $email = filled($email) ? mb_strtolower(trim((string) $email)) : null;
        $chave = filled($telefone) ? self::chaveTelefone((string) $telefone) : null;
        if (! $email && ! $chave) {
            return false;
        }

        try {
            return MarketingSaida::query()
                ->where(fn ($q) => $q
                    ->when($email, fn ($q) => $q->orWhere(fn ($q) => $q->where('tipo', MarketingSaida::EMAIL)->where('valor', $email)))
                    ->when($chave, fn ($q) => $q->orWhere(fn ($q) => $q->where('tipo', MarketingSaida::TELEFONE)->where('valor', $chave))))
                ->exists();
        } catch (Throwable $e) {
            report($e);

            return true;
        }
    }

    /**
     * Mensagem do WhatsApp que é o toque no botão "Sair" (resposta rápida de
     * template chega como type "button"; de mensagem interativa, como
     * interactive.button_reply).
     */
    public static function tocouSair(array $message): bool
    {
        $candidatos = match ($message['type'] ?? null) {
            'button' => [$message['button']['payload'] ?? null, $message['button']['text'] ?? null],
            'interactive' => [$message['interactive']['button_reply']['id'] ?? null, $message['interactive']['button_reply']['title'] ?? null],
            default => [],
        };

        foreach ($candidatos as $valor) {
            if (in_array(mb_strtolower(trim((string) $valor)), ['sair', 'sair_marketing'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Texto digitado que pede para sair do WhatsApp: a mensagem inteira é "sair",
     * "parar", "pare", "stop", "descadastrar" ou "não quero mais receber".
     * "Cancelar" e "para" sozinhos NÃO entram (podem ser sobre o pedido): esses
     * só param a sequência de carrinho (ParadasSequencia::pedidoDeParada) e a
     * Manuela responde normalmente.
     */
    public static function textoDeSaida(?string $texto): bool
    {
        $texto = mb_strtolower(trim((string) $texto));

        return (bool) preg_match('/^(sair|parar|pare|stop|descadastrar|n[aã]o quero mais( receber)?( mensage(m|ns))?)[\s.!]*$/u', $texto);
    }

    /** Telefone como fica gravado: 55 + DDD + número, sem o nono dígito. */
    public static function chaveTelefone(string $telefone): string
    {
        return (string) WhatsAppPhone::chave(WhatsAppPhone::normalize($telefone) ?? preg_replace('/\D+/', '', $telefone));
    }
}
