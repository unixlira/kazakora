<?php

use App\Modules\Admin\Http\Controllers\WhatsAppAppController;
use App\Modules\Admin\Http\Controllers\WhatsAppInboxController;
use App\Modules\Auth\Http\Controllers\AuthenticatedSessionController;
use App\Modules\Auth\Http\Controllers\CodigoLoginController;
use Illuminate\Support\Facades\Route;

// Same web guard, account provider, CSRF and staff/permissions as the legacy inbox.
Route::prefix('kora-zap')->name('kora-zap.')->group(function () {
    Route::get('manifest.webmanifest', [WhatsAppAppController::class, 'manifesto']);
    Route::get('sw.js', [WhatsAppAppController::class, 'serviceWorker']);
    Route::get('icons/{file}', function (string $file) {
        abort_unless(in_array($file, ['icon-192.png', 'icon-512.png', 'icon-maskable-192.png', 'icon-maskable-512.png', 'apple-touch-icon.png', 'badge-96.png', 'kora-zap-master.svg'], true), 404);
        return response()->file(public_path('kora-zap/icons/'.$file));
    });
    Route::middleware('guest')->group(function () {
        Route::get('entrar', [AuthenticatedSessionController::class, 'create'])->name('entrar');
        Route::post('entrar', [AuthenticatedSessionController::class, 'store']);
        Route::get('entrar/codigo', [CodigoLoginController::class, 'create'])->name('entrar.codigo');
        Route::post('entrar/codigo', [CodigoLoginController::class, 'store'])->middleware('throttle:10,1,admin-2fa-codigo');
        Route::post('entrar/codigo/reenviar', [CodigoLoginController::class, 'reenviar'])->middleware('throttle:3,10,admin-2fa-reenviar');
    });
    Route::post('sair', [AuthenticatedSessionController::class, 'destroy'])->middleware('auth');
    Route::middleware(['auth', 'staff'])->group(function () {
        Route::middleware('permission:pedidos.view')->group(function () {
            Route::get('/', [WhatsAppInboxController::class, 'app']);
            Route::post('aviso', [WhatsAppAppController::class, 'inscrever'])->middleware('throttle:20,1');
            Route::delete('aviso', [WhatsAppAppController::class, 'cancelar'])->middleware('throttle:20,1');
            Route::get('conversas/atualizacoes', [WhatsAppInboxController::class, 'updates']);
            Route::get('conversas/chegando', [WhatsAppInboxController::class, 'incoming']);
            Route::get('conversas/nova/buscar', [WhatsAppInboxController::class, 'buscarContato']);
            Route::get('conversas/midia/{message}', [WhatsAppInboxController::class, 'media'])->whereNumber('message');
            Route::get('conversas/{conversation}/mensagens', [WhatsAppInboxController::class, 'messages'])->whereNumber('conversation');
            Route::post('conversas/{conversation}/lida', [WhatsAppInboxController::class, 'markRead'])->whereNumber('conversation');
        });
        Route::middleware('permission:pedidos.edit')->group(function () {
            Route::post('conversas/nova', [WhatsAppInboxController::class, 'iniciar']);
            Route::post('conversas/{conversation}/mensagens', [WhatsAppInboxController::class, 'send'])->whereNumber('conversation');
            Route::post('conversas/{conversation}/mensagens/{message}/reacao', [WhatsAppInboxController::class, 'react'])->whereNumber(['conversation', 'message'])->middleware('throttle:60,1');
            Route::post('conversas/{conversation}/midia', [WhatsAppInboxController::class, 'sendMedia'])->whereNumber('conversation');
            Route::get('conversas/{conversation}/modelos', [WhatsAppInboxController::class, 'modelos'])->whereNumber('conversation');
            Route::post('conversas/{conversation}/modelo', [WhatsAppInboxController::class, 'sendTemplate'])->whereNumber('conversation');
            Route::post('conversas/{conversation}/manuela', [WhatsAppInboxController::class, 'toggleManuela'])->whereNumber('conversation');
            Route::post('conversas/{conversation}/status', [WhatsAppInboxController::class, 'updateStatus'])->whereNumber('conversation');
            Route::delete('conversas/{conversation}', [WhatsAppInboxController::class, 'destroy'])->whereNumber('conversation');
        });
    });
});
