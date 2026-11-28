<?php

namespace App\Modules\Marketing\Support;

use App\Models\User;
use App\Modules\Cart\Models\CarrinhoAbandonadoSequencia as Registro;
use App\Modules\Cart\Support\Sequencia\ParadasSequencia;
use App\Modules\Marketing\Models\MarketingSaida;
use App\Modules\Newsletter\Models\NewsletterInscrito;
use App\Modules\WhatsApp\Support\WhatsAppPhone;
use Throwable;

/**
 * "Sair" do marketing (pedido do Lira 28/11/2026, depois de uma cliente que já
 * tinha comprado receber carrinho abandonado). Quem toca no botão "Sair" do
 * WhatsApp, digita "sair"/"parar" ou clica no "não quero mais receber" de
 * qualquer e-mail de marketing não recebe mais NADA de marketing, em nenhuma
 * loja: carrinho abandonado, Caderno/blog, cupons e campanhas de WhatsApp.
 *
 * O que sair() faz:
 * - grava o e-mail e o telefone em marketing_saidas (vale para quem não tem conta);
 * - junta os outros contatos da mesma pessoa (carrinhos da sequência e contas
 *   com o mesmo e-mail ou celular) e grava também;
 * - para a sequência de carrinho abandonado de todos esses contatos;
 * - recebe_promocoes = false nas contas;
 * - descadastra do Caderno (newsletter).
 *
 * Mensagens do pedido (pagamento, envio, entrega) NÃO consultam esta classe e
 * continuam saindo.
 */
class ForaDoMarketing
{
    public const ORIGEM_WHATSAPP_BOTAO = 'whatsapp_botao';

    public const ORIGEM_WHATSAPP_TEXTO = 'whatsapp_texto';

    public const ORIGEM_EMAIL_CARRINHO = 'email_carrinho';

    public const ORIGEM_NEWSLETTER = 'newsletter';

    /** Resposta única para quem pediu para sair pelo WhatsApp. */
    public const CONFIRMACAO = 'Pronto, você não vai mais receber nossas mensagens de ofertas. Se precisar de algo do seu pedido, é só chamar aqui.';

    public function __construct(private readonly ParadasSequencia $paradas)
    {
    }

    /**
     * Tira a pessoa de todo o marketing.
     *
     * @return array{emails: list<string>, telefones: list<string>}
     */
    public function sair(?string $email, ?string $telefone, string $origem): array
    {
        [$emails, $telefones, $usuarios] = $this->contatos($email, $telefone);

        foreach ($emails as $e) {
            MarketingSaida::query()->firstOrCreate(['tipo' => MarketingSaida::EMAIL, 'valor' => $e], ['origem' => $origem]);
        }
        foreach ($telefones as $t) {
            MarketingSaida::query()->firstOrCreate(['tipo' => MarketingSaida::TELEFONE, 'valor' => self::chaveTelefone($t)], ['origem' => $origem]);
        }

        foreach ($emails as $e) {
            $this->paradas->pediuParar($e);
        }
        foreach ($telefones as $t) {
            $this->paradas->pediuParar(null, $t);
        }

        User::query()->whereIn('id', $usuarios)->where('recebe_promocoes', true)->update(['recebe_promocoes' => false]);

        if ($emails) {
            NewsletterInscrito::query()->whereIn('email', $emails)->get()->each->descadastrar();
        }

        return ['emails' => $emails, 'telefones' => array_values(array_unique(array_map(self::chaveTelefone(...), $telefones)))];
    }

    /** A pessoa (e-mail ou telefone) saiu do marketing? Na dúvida por erro de banco, trata como saiu. */
    public function saiu(?string $email = null, ?string $telefone = null): bool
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
     * Texto digitado que pede para sair de tudo: a mensagem inteira é "sair",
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

    /**
     * E-mails, telefones e contas da mesma pessoa.
     *
     * @return array{0: list<string>, 1: list<string>, 2: list<int>}
     */
    private function contatos(?string $email, ?string $telefone): array
    {
        $emails = filled($email) ? [mb_strtolower(trim((string) $email))] : [];
        $telefones = filled($telefone) ? [(string) $telefone] : [];
        $usuarios = [];

        // Carrinhos da sequência com o mesmo celular trazem o e-mail (e vice-versa).
        $final = substr((string) preg_replace('/\D/', '', (string) $telefone), -8);
        $registros = Registro::query()
            ->where(fn ($q) => $q
                ->when($emails, fn ($q) => $q->orWhereIn('email', $emails))
                ->when(strlen($final) === 8, fn ($q) => $q->orWhere('telefone', 'like', '%'.$final)))
            ->when(! $emails && strlen($final) !== 8, fn ($q) => $q->whereRaw('1 = 0'))
            ->limit(50)
            ->get(['email', 'telefone', 'user_id'])
            ->filter(fn (Registro $r) => ($r->email && in_array(mb_strtolower($r->email), $emails, true))
                || ($telefone && WhatsAppPhone::mesmoNumero($telefone, [$r->telefone])));

        foreach ($registros as $r) {
            if ($r->email) {
                $emails[] = mb_strtolower($r->email);
            }
            if ($r->telefone) {
                $telefones[] = $r->telefone;
            }
            if ($r->user_id) {
                $usuarios[] = (int) $r->user_id;
            }
        }

        $contas = User::query()
            ->where(fn ($q) => $q
                ->when($emails, fn ($q) => $q->orWhereIn('email', array_values(array_unique($emails))))
                ->when($usuarios, fn ($q) => $q->orWhereIn('id', $usuarios))
                ->when(strlen($final) === 8, fn ($q) => $q->orWhere('phone', 'like', '%'.substr($final, 0, 4).'%'.substr($final, 4))))
            ->when(! $emails && ! $usuarios && strlen($final) !== 8, fn ($q) => $q->whereRaw('1 = 0'))
            ->limit(20)
            ->get(['id', 'email', 'phone'])
            ->filter(fn (User $u) => in_array((int) $u->id, $usuarios, true)
                || ($u->email && in_array(mb_strtolower($u->email), $emails, true))
                || ($telefone && WhatsAppPhone::mesmoNumero($telefone, [$u->phone])));

        foreach ($contas as $u) {
            $usuarios[] = (int) $u->id;
            if ($u->email) {
                $emails[] = mb_strtolower($u->email);
            }
            if ($u->phone && WhatsAppPhone::normalize($u->phone)) {
                $telefones[] = $u->phone;
            }
        }

        return [
            array_values(array_unique(array_filter($emails))),
            array_values(array_unique(array_filter($telefones))),
            array_values(array_unique($usuarios)),
        ];
    }
}
