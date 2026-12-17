<?php

namespace App\Modules\Inventory\Support;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Marketplace\Jobs\SyncMagaluStockJob;
use App\Modules\Marketplace\Support\MagaluEstoqueSync;
use App\Notifications\OversellDetectedNotification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class StockManager
{
    /**
     * Adjust a product's stock and record the movement in the same transaction.
     *
     * @param  int  $delta  Positive to increase stock, negative to decrease.
     */
    public function adjust(
        Product $product,
        int $delta,
        string $type,
        ?string $reason = null,
        ?Model $reference = null,
    ): StockMovement {
        $oversold = false;
        $availableBefore = 0;

        $movement = DB::transaction(function () use ($product, $delta, $type, $reason, $reference, &$oversold, &$availableBefore) {
            $locked = Product::query()->whereKey($product->id)->lockForUpdate()->firstOrFail();

            $availableBefore = $locked->stock;
            $newStock = max(0, $locked->stock + $delta);
            $oversold = $delta < 0 && $locked->stock < abs($delta);
            $locked->update(['stock' => $newStock]);
            $product->setAttribute('stock', $newStock);

            // BUG REAL 2026-09-29: o movimento gravava o $delta PEDIDO, não
            // o que de fato mexeu no estoque. Com o clamp em 0 acima (venda
            // de 3 com estoque 1), o movimento dizia -3 quando só 1 unidade
            // saiu — e a devolução do cancelamento (restoreStockIfNeeded,
            // que agora soma estes movimentos) criava estoque fantasma.
            // O aviso de oversell abaixo continua usando o $delta pedido.
            $movement = $locked->stockMovements()->create([
                'type' => $type,
                'quantity' => $newStock - $availableBefore,
                'stock_after' => $newStock,
                'reason' => $reason,
                'user_id' => Auth::id(),
            ]);

            if ($reference) {
                $movement->reference()->associate($reference)->save();
            }

            return $movement;
        });

        // Achado real 2026-08-16, pedido explícito do usuário: o estoque
        // dos anúncios nos marketplaces é MANTIDO ALTO DE PROPÓSITO (número
        // fake, maior que o real) pra ajudar no algoritmo de cada canal —
        // um dispatch de SyncProductStockToChannels rodava aqui em TODO
        // adjust() (venda, ajuste manual, devolução, qualquer coisa que
        // mexesse no estoque, não só venda) e sobrescrevia esse número fake
        // pelo estoque real, na hora. Removido de propósito — o estoque
        // LOCAL continua sendo debitado normalmente (é isso que este método
        // faz acima), só não empurra mais pra fora pra nenhum canal.

        // Exceção, 17/12/2026: a Magalu recebe estoque, mas só o que protege
        // (zerou no KZ zera lá; voltou do zero manda de novo) enquanto
        // services.magalu.sync_estoque_real estiver desligado — ver
        // MagaluEstoqueSync. Nunca derruba o ajuste local.
        try {
            if (MagaluEstoqueSync::deveAvisar($availableBefore, (int) $product->stock) && MagaluEstoqueSync::configurado()) {
                SyncMagaluStockJob::dispatch($product->id, (int) $availableBefore, (int) $product->stock)->afterCommit();
            }
        } catch (\Throwable $exception) {
            Log::warning('magalu.estoque_disparo_falhou', ['product_id' => $product->id, 'message' => $exception->getMessage()]);
        }

        // Concorrência entre canais (duas vendas quase simultâneas em canais
        // diferentes pro mesmo produto) pode pedir mais do que existe —
        // adjust() já clampa em 0 acima, isso só avisa o admin pra tratar
        // manualmente o pedido que ficou sem estoque de verdade.
        if ($oversold) {
            $admins = User::query()->where('role', User::ROLE_ADMIN)->get();

            if ($admins->isNotEmpty()) {
                Notification::send($admins, new OversellDetectedNotification($product, abs($delta), $availableBefore, $reason ?? $type));
            }
        }

        return $movement;
    }
}
