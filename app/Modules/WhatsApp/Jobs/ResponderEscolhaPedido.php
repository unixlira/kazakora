<?php

namespace App\Modules\WhatsApp\Jobs;

use App\Models\User;
use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\EscolhaDoCliente;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Services\WhatsAppOutbox;
use App\Modules\WhatsApp\Support\WhatsAppPhone;
use App\Notifications\CorrecaoPedidoWhatsAppNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

/**
 * Resposta do cliente à pergunta da escolha do pedido (modelo
 * confirmar_opcao_pedido, 06/12/2026): botão "Opção 1"/"Opção 2"/"Alterar
 * endereço" ou texto livre já lido por EscolhaDoCliente::lerTexto() no
 * webhook. Resposta fixa, sem passar pela Manuela.
 *
 * - Opção: grava no pedido (KoraSync e admin mostram) e vale como "dados
 *   certos" para a NF-e, igual ao "Tudo Certo".
 * - Alterar endereço (botão ou endereço citado no texto): NÃO altera nada;
 *   conversa vai para humano e os admins recebem o aviso no sino (mesmo do
 *   "Corrigir Informações"), e a NF-e fica segura.
 * - Resposta ambígua (as duas opções, iPhone 15+): pergunta de novo com a
 *   dica; na segunda vez chama a equipe.
 * - Trocar depois de embalado/enviado: não muda; chama a equipe.
 */
class ResponderEscolhaPedido implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public const PREFIXO = 'escolha_pedido:';

    public const ENDERECO = 'endereco';

    public function __construct(
        public readonly int $conversationId,
        public readonly int $orderId,
        public readonly ?string $opcao,
        public readonly bool $endereco = false,
        public readonly bool $ambigua = false,
        public readonly string $origem = EscolhaDoCliente::ORIGEM_BOTAO,
        public readonly ?string $texto = null,
    ) {
    }

    /** "escolha_pedido:4321:1", "escolha_pedido:4321:endereco". */
    public static function payload(int $orderId, string $resposta): string
    {
        return self::PREFIXO.$orderId.':'.$resposta;
    }

    /** Payload de botão desta pergunta? Devolve [id do pedido, '1'|'2'|'endereco']. */
    public static function interpretar(?string $payload): ?array
    {
        if (! preg_match('/^escolha_pedido:(\d+):([1-9]|endereco)$/', (string) $payload, $m)) {
            return null;
        }

        return [(int) $m[1], $m[2]];
    }

    /** Monta o job a partir do botão tocado (null = payload que não é desta pergunta). */
    public static function doBotao(int $conversationId, ?string $payload, ?string $textoDoBotao = null): ?self
    {
        $botao = self::interpretar($payload);
        if (! $botao) {
            return null;
        }

        [$orderId, $resposta] = $botao;
        if ($resposta === self::ENDERECO) {
            return new self($conversationId, $orderId, null, endereco: true, texto: $textoDoBotao);
        }

        $order = Order::query()->find($orderId);
        $grupo = $order ? EscolhaDoCliente::grupoDoPedido($order) : null;
        $opcao = $grupo ? EscolhaDoCliente::opcaoPeloIndice($grupo, (int) $resposta) : null;

        return new self($conversationId, $orderId, $opcao, texto: $textoDoBotao);
    }

    public function handle(WhatsAppOutbox $outbox): void
    {
        $conversation = WhatsAppConversation::query()->find($this->conversationId);
        $order = Order::query()->with('user')->find($this->orderId);
        if (! $conversation || ! $order || ! ($grupo = EscolhaDoCliente::grupoDoPedido($order))) {
            return;
        }

        // Só vale para o número que recebeu a pergunta do pedido.
        if (! WhatsAppPhone::mesmoNumero($conversation->wa_id, [$order->shipping_whatsapp, $order->shipping_phone, $order->user?->phone])) {
            Log::warning('whatsapp_escolha_pedido_numero_diferente', ['conversation_id' => $conversation->id, 'order_id' => $order->id]);

            return;
        }

        $nome = Str::of((string) ($order->shipping_name ?: $order->user?->name))->trim()->explode(' ')->first() ?: '';
        $saudacao = $nome !== '' ? ", {$nome}" : '';
        $escolha = (array) $order->escolha_cliente;
        $produto = (string) ($escolha['produto'] ?? 'produto');
        $titulo = mb_strtolower((string) ($escolha['titulo'] ?? 'opção'));
        $opcoes = array_values(EscolhaDoCliente::opcoes($grupo));
        $meta = ['escolha_pedido' => true, 'order_id' => $order->id];
        $partes = [];

        if ($this->opcao !== null) {
            $anterior = $escolha['opcao'] ?? null;

            if (EscolhaDoCliente::registrar($order, $this->opcao, $this->origem, $this->texto)) {
                $order->refresh();
                $rotulo = $order->escolha_cliente['opcao_rotulo'] ?? $this->opcao;
                $partes[] = "Anotado{$saudacao}! No pedido #{$order->numero}, o {$produto} vai com {$titulo} {$rotulo}. Já passei para a separação; se quiser trocar, é só me avisar aqui antes do envio.";

                // Escolher a opção é confirmar os dados (a mensagem diz isso), igual ao "Tudo Certo".
                if (! $this->endereco) {
                    $confirmou = Order::query()->whereKey($order->id)->whereNull('whatsapp_confirmacao')
                        ->update(['whatsapp_confirmacao' => 'ok', 'whatsapp_confirmacao_em' => now()]);
                    if ($confirmou === 1) {
                        FaturarPedidoSemResposta::emitir($order->id);
                    }
                }
            } elseif ($anterior !== $this->opcao) {
                // Embalado ou enviado: não troca sozinho.
                $rotulo = EscolhaDoCliente::opcoes($grupo)[$this->opcao] ?? $this->opcao;
                $partes[] = "Recebi{$saudacao}! O pedido #{$order->numero} já foi separado, então vou passar para a nossa equipe ver se ainda dá para trocar para {$rotulo}. Já te respondem por aqui.";
                $this->chamarEquipe($conversation, $order, "Pedido #{$order->numero}: cliente quer trocar depois de separado", "O cliente pediu {$titulo} {$rotulo} no WhatsApp, mas o pedido já foi embalado ou enviado (estava: ".($escolha['opcao_rotulo'] ?? 'sem escolha').'). Veja se ainda dá para trocar.');
            } else {
                $partes[] = "Já está anotado{$saudacao}: o {$produto} do pedido #{$order->numero} vai com {$titulo} ".($escolha['opcao_rotulo'] ?? $this->opcao).'.';
            }
        } elseif ($this->ambigua && EscolhaDoCliente::aguardando($order)) {
            $duvidas = (int) ($escolha['duvidas'] ?? 0) + 1;
            $escolha['duvidas'] = $duvidas;
            $order->forceFill(['escolha_cliente' => $escolha])->save();

            if ($duvidas >= 2) {
                $partes[] = "Obrigada{$saudacao}! Vou chamar alguém da nossa equipe para confirmar com você o {$titulo} do {$produto}, para não ter erro. Já te respondem por aqui.";
                $this->chamarEquipe($conversation, $order, "Pedido #{$order->numero}: escolha do cliente não entendida", 'Resposta do cliente no WhatsApp: "'.Str::limit((string) $this->texto, 200).'". Confirme com ele e grave a escolha no pedido.');
            } else {
                $dica = trim((string) config("escolha_pedido.grupos.{$grupo}.dica"));
                $partes[] = "Para não errar no pedido #{$order->numero}{$saudacao}: o {$produto} vai com {$opcoes[0]} ou {$opcoes[1]}? Responda 1 para {$opcoes[0]} ou 2 para {$opcoes[1]}.".($dica !== '' ? " {$dica}" : '');
            }
        }

        if ($this->endereco) {
            $mudou = Order::query()->whereKey($order->id)
                ->where(fn ($q) => $q->whereNull('whatsapp_confirmacao')->orWhere('whatsapp_confirmacao', '!=', 'corrigir'))
                ->update(['whatsapp_confirmacao' => 'corrigir', 'whatsapp_confirmacao_em' => now()]);

            // Toque repetido (ou reentrega) não pede o endereço de novo.
            $faltaOpcao = EscolhaDoCliente::aguardando($order->fresh());
            if ($mudou === 1) {
                $partes[] = "Claro{$saudacao}! Me manda aqui o endereço completo (rua, número, complemento, bairro, cidade e CEP) que o nosso time ajusta o pedido #{$order->numero} antes do envio."
                    .($faltaOpcao && $this->opcao === null ? " E me diz também: o {$produto} vai com {$opcoes[0]} ou {$opcoes[1]}?" : '');
            }

            $conversation->update(['needs_human' => true, 'status' => 'needs_human']);
            if ($mudou === 1) {
                $admins = User::query()->where('role', User::ROLE_ADMIN)->get();
                if ($admins->isNotEmpty()) {
                    Notification::send($admins, new CorrecaoPedidoWhatsAppNotification($order));
                }
            }
        }

        if ($partes !== []) {
            $outbox->sendText($conversation, implode("\n\n", $partes), 'manuela', null, $meta);
        }
    }

    private function chamarEquipe(WhatsAppConversation $conversation, Order $order, string $titulo, string $mensagem): void
    {
        $conversation->update(['needs_human' => true, 'status' => 'needs_human']);
        rescue(fn () => app(AlertasAdmin::class)->disparar(AlertasAdmin::ESCOLHA_PEDIDO, 'pedido-'.$order->id, $titulo, $mensagem, "/admin/pedidos/{$order->id}"), report: true);
    }
}
