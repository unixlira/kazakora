<?php

namespace App\Notifications;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Notifications\Notification;

class InvoiceIssuanceFailedNotification extends Notification
{
    /**
     * Mesmo aviso repetido dentro desta janela não volta para o sino, mesmo
     * que o admin já tenha lido o anterior.
     */
    public const JANELA_DE_REPETICAO_HORAS = 24;

    public function __construct(
        private readonly Order $order,
        private readonly string $reason,
    ) {
    }

    /**
     * Chave de agrupamento: mesmo pedido + mesmo motivo = um aviso só.
     */
    public static function grupo(int|string|null $orderId, ?string $reason): string
    {
        return 'nfe-falhou:'.$orderId.':'.md5(trim((string) $reason));
    }

    /**
     * Manda o aviso para os admins sem repetir (pedido #6111, 2026-12-19:
     * 126 avisos iguais num dia só). Para cada admin:
     * - já tem o mesmo aviso (pedido + motivo) não lido, ou lido há menos de
     *   24h: não manda de novo;
     * - tem aviso NÃO lido do mesmo pedido com outro motivo: troca pelo novo
     *   (o motivo mudou, o antigo não vale mais).
     */
    public static function avisarAdmins(Order $order, string $reason): void
    {
        $grupo = self::grupo($order->id, $reason);

        User::query()->where('role', User::ROLE_ADMIN)->get()->each(function (User $admin) use ($order, $reason, $grupo) {
            $doPedido = $admin->notifications()
                ->where('type', self::class)
                ->where(fn ($q) => $q->whereNull('read_at')->orWhere('created_at', '>=', now()->subHours(self::JANELA_DE_REPETICAO_HORAS)))
                ->get()
                ->filter(fn (DatabaseNotification $n) => (int) ($n->data['order_id'] ?? 0) === (int) $order->id);

            if ($doPedido->contains(fn (DatabaseNotification $n) => self::grupo($n->data['order_id'] ?? null, $n->data['reason'] ?? null) === $grupo)) {
                return;
            }

            $doPedido->whereNull('read_at')->each->delete();

            $admin->notify(new self($order, $reason));
        });
    }

    /**
     * Avisos NÃO lidos deste tipo agrupados por pedido + motivo, para o sino
     * mostrar um só por grupo (inclui os repetidos antigos, de antes da
     * deduplicação no envio).
     *
     * ocultas = ids que não aparecem (repetições); repeticoes = id mostrado
     * => total do grupo.
     *
     * @return array{ocultas: list<string>, repeticoes: array<string, int>}
     */
    public static function agrupamentoNaoLidas($notifications): array
    {
        $grupos = $notifications
            ->where('type', self::class)
            ->whereNull('read_at')
            ->latest()
            ->get(['id', 'data', 'created_at'])
            ->groupBy(fn (DatabaseNotification $n) => self::grupo($n->data['order_id'] ?? null, $n->data['reason'] ?? null));

        $ocultas = [];
        $repeticoes = [];

        foreach ($grupos as $grupo) {
            $repeticoes[$grupo->first()->id] = $grupo->count();

            foreach ($grupo->slice(1) as $repetida) {
                $ocultas[] = $repetida->id;
            }
        }

        return ['ocultas' => $ocultas, 'repeticoes' => $repeticoes];
    }

    /**
     * Ler ou apagar um aviso agrupado vale para o grupo inteiro (senão a
     * próxima repetição aparece no lugar).
     */
    public static function irmasNaoLidas(DatabaseNotification $notificacao)
    {
        $grupo = self::grupo($notificacao->data['order_id'] ?? null, $notificacao->data['reason'] ?? null);

        return DatabaseNotification::query()
            ->where('notifiable_type', $notificacao->notifiable_type)
            ->where('notifiable_id', $notificacao->notifiable_id)
            ->where('type', self::class)
            ->whereNull('read_at')
            ->whereKeyNot($notificacao->id)
            ->get()
            ->filter(fn (DatabaseNotification $n) => self::grupo($n->data['order_id'] ?? null, $n->data['reason'] ?? null) === $grupo);
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'order_id' => $this->order->id,
            'reason' => $this->reason,
            'grupo' => self::grupo($this->order->id, $this->reason),
            'message' => "Falha ao emitir a NF-e do pedido #{$this->order->id}: {$this->reason}",
            'link' => "/admin/pedidos/{$this->order->id}",
        ];
    }
}
