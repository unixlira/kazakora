<?php

namespace App\Modules\WhatsApp\Support;

use App\Modules\Checkout\Models\Order;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Pedido do Lira em 01/01/2027 (conversa 149, câmera A9): gente que comprou em
 * outra loja acha o nosso site e pede suporte. A Manuela só dá suporte depois
 * de achar o pedido; sem pedido, pede o código e, se não existir mesmo,
 * orienta a procurar a loja da compra. Parou de responder por 5 horas:
 * despedida (comando whatsapp:despedida-sem-pedido).
 */
class SuporteSemPedido
{
    /** A Manuela começa a resposta com isto enquanto o pedido não foi achado. */
    public const TAG = '[SEM_PEDIDO]';

    /** No metadata da conversa: desde quando está sem pedido. */
    public const CHAVE = 'suporte_sem_pedido';

    /** No metadata da conversa: id do pedido achado. */
    public const CHAVE_PEDIDO = 'suporte_pedido_id';

    public const HORAS_OCIOSO = 5;

    /** Notas avulsas, bonificação e devolução não são compra de cliente. */
    private const ORIGENS = ['loja', 'mercado_livre', 'shopee', 'tiktok_shop', 'amazon', 'shein', 'magalu'];

    /** Pergunta do time pedindo os dados da compra ("me passa seu email e plataforma que fez a compra"). */
    private const PEDIU_DADOS = '/\b(plataforma|site|loja|e-?mail)\b.{0,60}\bcompr|\b(numero|codigo|print)\b.{0,20}\b(pedido|compra)\b/';

    public static function regra(string $humano): string
    {
        $tag = self::TAG;
        $pedidos = self::totalDePedidos();

        return <<<TXT
SUPORTE DE PRODUTO JÁ COMPRADO (ordem do Lira, 01/01/2027; neste assunto, vale acima do fluxo de vendas, da regra de resposta negativa e da lista de assuntos que chamam uma pessoa):
Vale quando a pessoa já tem o produto na mão e quer ajuda: não consegue instalar, conectar ou usar, veio com defeito, quer troca, garantia ou falar da compra. Quem ainda vai comprar e só tem dúvida segue o fluxo de vendas normal, sem pedir pedido nenhum.
Muita gente compra em outra loja e procura a gente pelo site. Suporte é só para quem comprou aqui, então PRIMEIRO ache o pedido:
a) Chame consultar_pedido já na primeira mensagem de suporte (mesmo sem nenhum dado, ela procura pelo telefone) e de novo toda vez que a pessoa mandar código ou e-mail. Nunca diga que achou ou que não achou sem ter consultado.
b) Achou o pedido, em QUALQUER canal (site, Shopee, Mercado Livre, TikTok Shop, Amazon, Magalu) e de qualquer data: é nosso cliente e recebe todo o suporte. Muita gente procura a gente justamente porque o prazo de atendimento do marketplace acabou: nunca mande voltar para a plataforma nem negue ajuda por causa da data ou do canal. Confirme o produto e a plataforma em uma frase e ajude pela ficha do produto. Precisa de análise, troca ou garantia, ou a ficha não resolve: comece com {$humano} e diga que o time vai cuidar do pedido dela.
c) Não achou e ela ainda não disse onde comprou: comece com {$tag}, acolha em uma frase e peça o e-mail da compra e em qual plataforma comprou (site da KazaKora, Shopee, Mercado Livre, TikTok Shop, Amazon ou Magalu). Se alguém do time já pediu isso, não peça de novo.
d) Ela respondeu a plataforma ou o e-mail e mesmo assim não achou: comece com {$tag} e diga, com carinho e do seu jeito: que não conseguiu identificar o pedido; que temos mais de {$pedidos} pedidos e por isso fica difícil achar sem o código; que ela pode entrar na plataforma, abrir "Meus pedidos" ou "Minhas compras", copiar o código do pedido e mandar aqui escrito; e que com ele você abre o chamado e dá o atendimento 5 estrelas que todo cliente nosso recebe.
e) O código também não foi achado (peça para conferir só uma vez), ela disse que não tem o código, que comprou em outra loja ou que não comprou com a gente: comece com {$tag} e encerre com gentileza: sente muito por não poder ajudar, porque não identificou a compra na nossa loja, e aconselha falar com a loja onde a compra foi feita. Termine com "Posso te ajudar em algo mais?".
Enquanto o pedido não foi achado: não ensine a instalar nem dê suporte técnico, não prometa troca nem garantia, não diga que uma pessoa do time vai atender, e nunca acuse a pessoa nem insinue que ela está mentindo. Se ela pedir para falar com uma pessoa, aí sim comece com {$humano}.
Foto ou print: peça o código escrito, porque ele não dá para ler com segurança na imagem. Aqui pode passar de 3 frases, mas seja breve e faça só uma pergunta. Escreva "não consegui identificar o seu pedido"; não leia para a pessoa dados de pedido além do produto, da plataforma e da situação.
TXT;
    }

    /** Situação já conhecida da conversa, para o prompt. */
    public static function situacao(WhatsAppConversation $conversa): string
    {
        $id = $conversa->metadata[self::CHAVE_PEDIDO] ?? null;
        $pedido = $id ? Order::query()->with('items')->find($id) : null;

        if (! $pedido) {
            return '';
        }

        return 'Pedido deste cliente já identificado nesta conversa (não peça de novo): '
            .json_encode(self::resumo($pedido), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * Ferramenta consultar_pedido. Devolve só produto, plataforma, data e
     * situação: nunca nome, endereço, telefone ou e-mail de quem comprou.
     *
     * @return array<string, mixed>
     */
    public function consultar(WhatsAppConversation $conversa, ?string $codigo, ?string $email): array
    {
        $codigo = trim((string) $codigo);
        $email = mb_strtolower(trim((string) $email));

        $achados = $this->peloCodigo($codigo);
        $por = 'código';
        if ($achados->isEmpty() && $codigo === '') {
            $achados = $this->peloEmail($email);
            $por = 'e-mail';
            if ($achados->isEmpty()) {
                $achados = $this->peloTelefone($conversa);
                $por = 'telefone';
            }
        }

        if ($achados->isEmpty()) {
            self::marcarSemPedido($conversa);

            return [
                'encontrado' => false,
                'procurado_por' => array_values(array_filter(['telefone da conversa', $email !== '' ? 'e-mail' : null, $codigo !== '' ? 'código' : null])),
                'observacao' => 'As plataformas quase nunca passam o e-mail do comprador: sem o código, não dá para afirmar que a compra não existe.',
            ];
        }

        $metadata = $conversa->metadata ?? [];
        unset($metadata[self::CHAVE]);
        $metadata[self::CHAVE_PEDIDO] = $achados->first()->id;
        $conversa->update(['metadata' => $metadata]);

        return ['encontrado' => true, 'achado_pelo' => $por, 'pedidos' => $achados->map(fn (Order $o) => self::resumo($o))->all()];
    }

    public static function marcarSemPedido(WhatsAppConversation $conversa): void
    {
        $metadata = $conversa->metadata ?? [];
        if (isset($metadata[self::CHAVE])) {
            return;
        }

        unset($metadata[self::CHAVE_PEDIDO]);
        $conversa->update(['metadata' => $metadata + [self::CHAVE => now()->toIso8601String()]]);
    }

    /** O texto pede e-mail/plataforma/código da compra? */
    public static function pediuDados(?string $texto): bool
    {
        return (bool) preg_match(self::PEDIU_DADOS, Str::lower(Str::ascii(str_replace("\n", ' ', (string) $texto))));
    }

    public static function despedida(): string
    {
        $hora = (int) now()->setTimezone('America/Sao_Paulo')->format('G');
        $votos = match (true) {
            $hora >= 5 && $hora < 12 => 'Tenha um bom dia!',
            $hora >= 12 && $hora < 18 => 'Tenha uma boa tarde!',
            default => 'Tenha uma boa noite!',
        };

        return "A KazaKora agradece o seu contato! Na próxima vez que você comprar com a gente, conte com o nosso suporte 24 horas por dia, 7 dias por semana. {$votos}";
    }

    /** @return Collection<int, Order> */
    private function peloCodigo(string $codigo): Collection
    {
        $limpo = (string) preg_replace('/[^A-Za-z0-9]/', '', $codigo);
        if (strlen($limpo) < 3) {
            return collect();
        }

        // Amazon grava com hífen (702-3634529-0391433) e o cliente pode mandar sem.
        $formas = array_values(array_unique([$codigo, $limpo, Str::upper($limpo), (string) preg_replace('/^(\d{3})(\d{7})(\d{7})$/', '$1-$2-$3', $limpo)]));

        return $this->base()
            ->where(function ($q) use ($formas, $limpo) {
                $q->whereIn('external_order_id', $formas)->orWhereIn('channel_pack_id', $formas);
                // O id interno só vale onde ele é o número que o cliente recebeu.
                if (ctype_digit($limpo) && strlen($limpo) <= 9) {
                    $q->orWhere(fn ($i) => $i->whereKey((int) $limpo)->whereNull('external_order_id'));
                }
            })
            ->limit(3)->get();
    }

    /** @return Collection<int, Order> */
    private function peloEmail(string $email): Collection
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return collect();
        }

        return $this->base()
            ->where(fn ($q) => $q->where('shipping_email', $email)->orWhereHas('user', fn ($u) => $u->where('email', $email)))
            ->limit(3)->get();
    }

    /** @return Collection<int, Order> */
    private function peloTelefone(WhatsAppConversation $conversa): Collection
    {
        $ids = collect(app(ClienteDaConversa::class)->identificar($conversa)['pedidos'] ?? [])->pluck('id');

        return $ids->isEmpty() ? collect() : $this->base()->whereKey($ids->all())->limit(3)->get();
    }

    private function base()
    {
        return Order::query()->with('items')->whereIn('origin', self::ORIGENS)->orderByDesc('id');
    }

    /** @return array<string, mixed> */
    private static function resumo(Order $o): array
    {
        return [
            'numero' => $o->numero,
            'plataforma' => Order::rotuloDoCanal($o->origin, $o->site_origem),
            'data' => $o->created_at?->copy()->setTimezone('America/Sao_Paulo')->format('d/m/Y'),
            'situacao' => match ($o->status) {
                Order::STATUS_PAID => 'pago, aguardando envio',
                Order::STATUS_SHIPPED => 'enviado',
                Order::STATUS_COMPLETED => 'entregue',
                Order::STATUS_PENDING, Order::STATUS_AWAITING_PAYMENT => 'aguardando pagamento',
                Order::STATUS_CANCELLED => 'cancelado',
                default => (string) $o->status,
            },
            'produtos' => $o->items->map(fn ($i) => array_filter([
                'nome' => $i->product_name,
                'quantidade' => (int) $i->quantity,
                'abrir_produto' => $i->product_id ? "origem loja, id {$i->product_id}" : null,
            ]))->values()->all(),
        ];
    }

    /** "6.000": contagem real, arredondada para baixo. */
    private static function totalDePedidos(): string
    {
        $total = (int) Cache::remember('manuela:total_pedidos', now()->addDay(), fn () => rescue(fn () => Order::query()->whereIn('origin', self::ORIGENS)->count(), 0, false));

        return number_format($total >= 1000 ? intdiv($total, 1000) * 1000 : 1000, 0, ',', '.');
    }
}
