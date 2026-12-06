<?php

namespace App\Modules\Checkout\Support;

use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\WhatsApp\Support\WhatsAppNumeros;
use App\Modules\WhatsApp\Support\WhatsAppPhone;
use Illuminate\Support\Str;

/**
 * Escolha que só o cliente pode fazer depois do pagamento (pedido do Lira
 * 06/12/2026): o Mini Power Bank sai com conector iPhone (Lightning) ou Tipo
 * C. Quais produtos perguntam o quê fica em config/escolha_pedido.php.
 *
 * Fluxo: o pagamento marca o pedido como "aguardando escolha"
 * (escolha_pendente_desde); o WhatsApp do pedido aprovado pergunta com o
 * modelo confirmar_opcao_pedido (SendOrderApprovedWhatsAppJob); a resposta
 * (botão ou texto) é gravada aqui; o KoraSync e o admin mostram a escolha ou
 * "AGUARDANDO CLIENTE"; sem resposta em X horas a equipe é avisada
 * (pedidos:escolha-pendente). A etiqueta não espera a resposta.
 *
 * Um grupo por pedido (o primeiro produto da lista que bater).
 */
class EscolhaDoCliente
{
    public const ORIGEM_BOTAO = 'botao';

    public const ORIGEM_TEXTO = 'texto';

    public const ORIGEM_ADMIN = 'admin';

    /** @return array<string, array<string, mixed>> */
    public static function grupos(): array
    {
        return (array) config('escolha_pedido.grupos', []);
    }

    /** Chave do grupo que o item do pedido pergunta (produto ou o pai dele na lista), ou null. */
    public static function grupoDoItem(OrderItem $item): ?string
    {
        $ids = array_filter([(int) $item->product_id, (int) ($item->product?->parent_product_id ?? 0)]);

        foreach (self::grupos() as $chave => $grupo) {
            if (array_intersect($ids, array_map('intval', (array) ($grupo['produtos'] ?? []))) !== []) {
                return (string) $chave;
            }
        }

        return null;
    }

    /** Grupo da escolha gravada no pedido, ou null. */
    public static function grupoDoPedido(Order $order): ?string
    {
        $grupo = $order->escolha_cliente['grupo'] ?? null;

        return is_string($grupo) && isset(self::grupos()[$grupo]) ? $grupo : null;
    }

    /**
     * Pagamento confirmado: pedido do site com produto da lista passa a
     * esperar a escolha. Chamar de novo não muda nada.
     */
    public static function marcar(Order $order): bool
    {
        if ($order->origin !== Order::ORIGIN_STORE || filled($order->escolha_cliente)) {
            return false;
        }

        $order->loadMissing('items.product');
        foreach ($order->items as $item) {
            $chave = self::grupoDoItem($item);
            if ($chave === null) {
                continue;
            }

            $grupo = self::grupos()[$chave];
            $order->forceFill([
                'escolha_cliente' => [
                    'grupo' => $chave,
                    'titulo' => (string) ($grupo['titulo'] ?? Str::headline($chave)),
                    'produto' => (string) ($grupo['produto'] ?? $item->product_name),
                    'opcoes' => self::opcoes($chave),
                    'opcao' => null,
                    'marcada_em' => now()->toIso8601String(),
                ],
                'escolha_pendente_desde' => now(),
                'escolha_alertada_em' => null,
            ])->save();

            return true;
        }

        return false;
    }

    /** @return array<string, string> chave => rótulo, na ordem do modelo (Opção 1, Opção 2) */
    public static function opcoes(string $grupo): array
    {
        return collect((array) (self::grupos()[$grupo]['opcoes'] ?? []))
            ->map(fn ($opcao, $chave) => (string) ($opcao['rotulo'] ?? $chave))
            ->all();
    }

    /** Chave da opção pelo número do botão (1, 2...). */
    public static function opcaoPeloIndice(string $grupo, int $indice): ?string
    {
        return array_keys(self::opcoes($grupo))[$indice - 1] ?? null;
    }

    public static function aguardando(Order $order): bool
    {
        return $order->escolha_pendente_desde !== null && self::grupoDoPedido($order) !== null;
    }

    /** O WhatsApp com a pergunta saiu: a partir daqui o texto do cliente vale como resposta. */
    public static function marcarPerguntada(Order $order): void
    {
        $escolha = (array) $order->escolha_cliente;
        $escolha['perguntada_em'] = now()->toIso8601String();
        $order->forceFill(['escolha_cliente' => $escolha])->save();
    }

    /**
     * Grava a escolha. Pedido já embalado/enviado/cancelado não muda por
     * mensagem (devolve false e quem chamou avisa a equipe); pelo admin muda.
     */
    public static function registrar(Order $order, string $opcao, string $origem, ?string $texto = null, ?string $por = null): bool
    {
        $grupo = self::grupoDoPedido($order);
        $opcoes = $grupo ? self::opcoes($grupo) : [];
        if (! isset($opcoes[$opcao])) {
            return false;
        }

        if ($origem !== self::ORIGEM_ADMIN && ! self::aindaDaParaMudar($order)) {
            return false;
        }

        $escolha = (array) $order->escolha_cliente;
        $escolha['opcao'] = $opcao;
        $escolha['opcao_rotulo'] = $opcoes[$opcao];
        $escolha['origem'] = $origem;
        $escolha['texto'] = $texto !== null ? Str::limit(trim($texto), 300) : null;
        $escolha['por'] = $por;
        $escolha['respondida_em'] = now()->toIso8601String();

        $order->forceFill(['escolha_cliente' => $escolha, 'escolha_pendente_desde' => null])->save();
        rescue(fn () => app(AlertasAdmin::class)->resolver(AlertasAdmin::ESCOLHA_PEDIDO, 'pedido-'.$order->id), report: false);

        return true;
    }

    public static function aindaDaParaMudar(Order $order): bool
    {
        return $order->packed_at === null
            && ! in_array($order->status, [Order::STATUS_SHIPPED, Order::STATUS_COMPLETED, Order::STATUS_CANCELLED], true);
    }

    /**
     * Lê a resposta digitada. Pergunta ("serve no iphone 13?") não é
     * resposta; duas opções citadas ou modelo ambíguo (iPhone 15+) também não.
     *
     * @return array{opcao: ?string, ambigua: bool, endereco: bool, pergunta: bool}
     */
    public static function lerTexto(string $grupo, ?string $texto): array
    {
        $saida = ['opcao' => null, 'ambigua' => false, 'endereco' => false, 'pergunta' => false];
        $bruto = trim((string) $texto);
        if ($bruto === '' || mb_strlen($bruto) > 500) {
            return $saida;
        }

        if (str_contains($bruto, '?')) {
            $saida['pergunta'] = true;

            return $saida;
        }

        $t = self::normalizar($bruto);
        $config = self::grupos()[$grupo] ?? [];

        $saida['endereco'] = (bool) preg_match('/(^| )(endereco|cep|rua|avenida|apto|apartamento|bairro|complemento|mudei de casa|numero da casa)( |$)/', $t)
            && ! preg_match('/(endereco|dados|tudo)( esta| ta| e)? (certo|correto|ok|confirmado|perfeito)/', $t);

        foreach ((array) ($config['ambiguos'] ?? []) as $termo) {
            if (self::contem($t, (string) $termo)) {
                $saida['ambigua'] = true;

                return $saida;
            }
        }

        $achadas = [];
        foreach ((array) ($config['opcoes'] ?? []) as $chave => $opcao) {
            $exatos = array_map(fn ($e) => self::normalizar((string) $e), (array) ($opcao['exatos'] ?? []));
            $bate = in_array($t, $exatos, true);
            foreach ((array) ($opcao['termos'] ?? []) as $termo) {
                $bate = $bate || self::contem($t, (string) $termo);
            }
            if ($bate) {
                $achadas[] = (string) $chave;
            }
        }

        if (count($achadas) === 1) {
            $saida['opcao'] = $achadas[0];
        } elseif (count($achadas) > 1) {
            $saida['ambigua'] = true;
        }

        return $saida;
    }

    /** "Tipo-C!" → "tipo c"; "Opção 1️⃣" → "opcao 1". */
    public static function normalizar(string $texto): string
    {
        $t = mb_strtolower(Str::ascii($texto));
        $t = (string) preg_replace('/[^a-z0-9]+/', ' ', $t);

        return trim((string) preg_replace('/\s+/', ' ', $t));
    }

    private static function contem(string $normalizado, string $termo): bool
    {
        $termo = self::normalizar($termo);

        return $termo !== '' && (bool) preg_match('/(^| )'.preg_quote($termo, '/').'( |$)/', $normalizado);
    }

    /**
     * Pedido do site que espera a escolha e já foi perguntado para este
     * número (na loja do número), o mais recente.
     */
    public static function pedidoPerguntadoDoNumero(?string $waId, string $loja): ?Order
    {
        if (! filled($waId)) {
            return null;
        }

        $dias = max(1, (int) config('escolha_pedido.dias_resposta_texto', 10));

        return Order::query()
            ->with('user')
            ->where('origin', Order::ORIGIN_STORE)
            ->whereNotNull('escolha_pendente_desde')
            ->where('escolha_pendente_desde', '>=', now()->subDays($dias))
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->first(fn (Order $o) => filled($o->escolha_cliente['perguntada_em'] ?? null)
                && self::grupoDoPedido($o) !== null
                && WhatsAppNumeros::lojaDoPedido($o) === $loja
                && WhatsAppPhone::mesmoNumero($waId, [$o->shipping_whatsapp, $o->shipping_phone, $o->user?->phone]));
    }

    /**
     * Para o admin e o KoraSync. Null = o pedido não tem escolha.
     *
     * @return array<string, mixed>|null
     */
    public static function resumo(Order $order): ?array
    {
        $escolha = $order->escolha_cliente;
        if (! is_array($escolha) || ! isset($escolha['grupo'])) {
            return null;
        }

        $titulo = (string) ($escolha['titulo'] ?? 'Opção');
        $pendente = $order->escolha_pendente_desde !== null;

        return [
            'titulo' => $titulo,
            'produto' => $escolha['produto'] ?? null,
            'opcoes' => self::grupoDoPedido($order) ? self::opcoes($escolha['grupo']) : (array) ($escolha['opcoes'] ?? []),
            'opcao' => $escolha['opcao'] ?? null,
            'opcao_rotulo' => $escolha['opcao_rotulo'] ?? null,
            'pendente' => $pendente,
            'origem' => $escolha['origem'] ?? null,
            'texto_cliente' => $escolha['texto'] ?? null,
            'por' => $escolha['por'] ?? null,
            'perguntada' => filled($escolha['perguntada_em'] ?? null),
            'respondida_em' => $escolha['respondida_em'] ?? null,
            // Linha pronta para a separação.
            'texto' => $titulo.': '.($pendente || ! filled($escolha['opcao_rotulo'] ?? null) ? 'AGUARDANDO CLIENTE' : $escolha['opcao_rotulo']),
        ];
    }
}
