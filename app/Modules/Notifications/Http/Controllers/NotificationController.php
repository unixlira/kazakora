<?php

namespace App\Modules\Notifications\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Notifications\InvoiceIssuanceFailedNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class NotificationController extends Controller
{
    /**
     * Tela "ver todas" (pedido explícito 2026-08-16) — lida + não lida
     * juntas, mais recente primeiro. A sineta do topo (HandleInertiaRequests
     * ::notificationsFor()) só mostra as não lidas; esta tela é o histórico
     * completo.
     */
    public function index(Request $request): Response
    {
        $notifications = $request->user()->notifications()
            ->latest()
            ->paginate(30)
            ->through(fn ($notification) => [
                'id' => $notification->id,
                'message' => $notification->data['message'] ?? '',
                'body' => $notification->data['body'] ?? null,
                'link' => $notification->data['link'] ?? null,
                'read' => $notification->read_at !== null,
                'createdAt' => $notification->created_at->diffForHumans(),
            ]);

        return Inertia::render('Notifications/Index', [
            'notifications' => $notifications,
        ]);
    }

    /**
     * Tela da notificação (2026-10-11): o clique no sino abre aqui, marca
     * como lida e mostra o texto inteiro com o botão para onde ela leva.
     */
    public function show(Request $request, string $notification): Response
    {
        $item = $request->user()->notifications()->findOrFail($notification);
        $this->marcarGrupoComoLido($item);
        $item->markAsRead();

        return Inertia::render('Notifications/Show', [
            'notificacao' => [
                'id' => $item->id,
                'titulo' => $item->data['message'] ?? '',
                'texto' => $item->data['body'] ?? null,
                'link' => $item->data['link'] ?? null,
                'acao' => $item->data['acao'] ?? ($item->data['link'] ?? null ? 'Abrir' : null),
                'icone' => $item->data['icone'] ?? 'fa-bell',
                'quando' => $item->created_at->translatedFormat('d \\d\\e F').' às '.$item->created_at->format('H:i'),
            ],
        ]);
    }

    public function markRead(Request $request, string $notification): RedirectResponse
    {
        /** @var Model|null $record */
        $record = $request->user()->notifications()->whereKey($notification)->first();

        if ($record instanceof DatabaseNotification) {
            $this->marcarGrupoComoLido($record);
        }

        $record?->markAsRead();

        return back();
    }

    public function markAllRead(Request $request): RedirectResponse
    {
        $request->user()->unreadNotifications->markAsRead();

        return back();
    }

    /**
     * Botão de excluir aviso (pedido explícito 2026-08-16) — some de vez,
     * não é só "marcar como lida" (isso já existia via markRead). Usado
     * tanto no dropdown da sineta quanto na tela /notificacoes.
     */
    public function destroy(Request $request, string $notification): RedirectResponse
    {
        $record = $request->user()->notifications()->whereKey($notification)->first();

        if ($record?->type === InvoiceIssuanceFailedNotification::class) {
            InvoiceIssuanceFailedNotification::irmasNaoLidas($record)->each->delete();
        }

        $record?->delete();

        return back();
    }

    /**
     * Aviso de NF-e agrupado no sino (mesmo pedido + motivo): ler um lê as
     * repetições também, senão a próxima aparece no lugar.
     */
    private function marcarGrupoComoLido(DatabaseNotification $notificacao): void
    {
        if ($notificacao->type !== InvoiceIssuanceFailedNotification::class) {
            return;
        }

        InvoiceIssuanceFailedNotification::irmasNaoLidas($notificacao)->each->markAsRead();
    }

    /**
     * Botão "Excluir todas" (pedido do Lira 2026-12-16, para limpar a base):
     * apaga de vez do banco todas as notificações do usuário logado, lidas e
     * não lidas. A tabela notifications não tem soft delete, o DELETE é real.
     */
    public function destroyAll(Request $request): RedirectResponse
    {
        $apagadas = $request->user()->notifications()->delete();

        return back()->with('success', $apagadas === 1
            ? '1 notificação excluída.'
            : "{$apagadas} notificações excluídas.");
    }
}
