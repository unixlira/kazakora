<?php

namespace App\Modules\Marketplace\Jobs;

use App\Modules\Catalog\Models\Product;
use App\Modules\Marketplace\Support\MagaluEstoqueSync;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Estoque do produto mudou no KZ: avisa a Magalu (ver MagaluEstoqueSync). */
class SyncMagaluStockJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(public readonly int $productId, public readonly int $antes, public readonly int $depois) {}

    public function handle(MagaluEstoqueSync $sync): void
    {
        $product = Product::query()->find($this->productId);

        if (! $product || ! MagaluEstoqueSync::configurado()) {
            return;
        }

        // Estoque de agora, não o do momento do disparo: duas mudanças
        // seguidas não mandam um número velho.
        $sync->aoMudarEstoque($product, $this->antes, (int) $product->stock);
    }
}
