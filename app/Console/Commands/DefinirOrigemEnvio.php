<?php

namespace App\Console\Commands;

use App\Modules\Catalog\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Marca quais produtos são dropshipping (pedido do Lira 04/12/2026): os ids
 * passados e as variações deles ficam 'dropshipping'; todo o resto fica
 * 'estoque_local'. Pode rodar de novo quantas vezes quiser (o resultado é
 * sempre a lista passada). Não mexe em fornecedor, link nem prazo.
 *
 * Depois do deploy: php artisan loja:origem-envio --dropshipping=653,654,655,656,732,733
 */
class DefinirOrigemEnvio extends Command
{
    protected $signature = 'loja:origem-envio
        {--dropshipping= : Ids separados por vírgula (as variações deles entram junto)}
        {--seco : Só mostra o que mudaria}';

    protected $description = 'Define a origem do envio: os ids passados viram dropshipping, o resto estoque local';

    public function handle(): int
    {
        $ids = collect(explode(',', (string) $this->option('dropshipping')))
            ->map(fn ($id) => trim($id))
            ->filter(fn ($id) => ctype_digit($id))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            $this->error('Passe os ids: --dropshipping=653,654,655,656,732,733');

            return self::FAILURE;
        }

        $existentes = Product::query()->withTrashed()->whereIn('id', $ids)->pluck('id');
        $faltando = $ids->diff($existentes);
        if ($faltando->isNotEmpty()) {
            $this->warn('Ids que não existem (ignorados): '.$faltando->implode(', '));
        }

        $variacoes = Product::query()->withTrashed()->whereIn('parent_product_id', $existentes)->pluck('id');
        $drop = $existentes->concat($variacoes)->unique()->sort()->values();

        $viramDrop = Product::query()->withTrashed()->whereIn('id', $drop)
            ->where('origem_envio', '!=', Product::ORIGEM_DROPSHIPPING)->get(['id', 'name']);
        $viramLocal = Product::query()->withTrashed()->whereNotIn('id', $drop)
            ->where('origem_envio', '!=', Product::ORIGEM_ESTOQUE_LOCAL)->get(['id', 'name']);

        foreach ($viramDrop as $p) {
            $this->line("#{$p->id} → dropshipping · {$p->name}");
        }
        foreach ($viramLocal as $p) {
            $this->line("#{$p->id} → estoque local · {$p->name}");
        }

        if ($this->option('seco')) {
            $this->info("Seco: {$viramDrop->count()} virariam dropshipping, {$viramLocal->count()} estoque local. Nada gravado.");

            return self::SUCCESS;
        }

        // Update direto (sem eventos): só a coluna nova, nada de updated_at nem auditoria em massa.
        DB::transaction(function () use ($drop) {
            Product::query()->withTrashed()->whereIn('id', $drop)->toBase()->update(['origem_envio' => Product::ORIGEM_DROPSHIPPING]);
            Product::query()->withTrashed()->whereNotIn('id', $drop)->toBase()->update(['origem_envio' => Product::ORIGEM_ESTOQUE_LOCAL]);
        });

        $this->info("Dropshipping: {$drop->implode(', ')}. Mudaram: {$viramDrop->count()} para dropshipping, {$viramLocal->count()} para estoque local.");

        return self::SUCCESS;
    }
}
