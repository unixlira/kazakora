<?php

namespace App\Console\Commands;

use App\Modules\Catalog\Http\Controllers\CatalogController;
use App\Modules\Catalog\Http\Controllers\GoogleMerchantFeedController;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\ProductSlugAntigo;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Troca o endereço (slug) de produtos sem quebrar link (pedido do Lira 06/12/2026, Power Bank sem
 * "5000mah" e "pdf-gratis"). O slug velho vai para product_slugs_antigos pelo Product::booted(), e a
 * rota /produtos/{slug} responde 301 para o novo mantendo UTMs e fbclid. Sem --aplicar só mostra.
 *
 *   php artisan loja:trocar-slug 18=mini-power-bank-10000mah-de-bolso-iphone-ou-tipo-c 17=...-rosa
 *   php artisan loja:trocar-slug 18=... --aplicar
 *
 * Antes de mudar, grava os slugs atuais em storage/app/backups/trocar-slug-*.json. Para desfazer,
 * rode de novo com os slugs antigos (o 301 inverte sozinho).
 */
class TrocarSlugProduto extends Command
{
    protected $signature = 'loja:trocar-slug
        {trocas* : pares id=slug-novo}
        {--aplicar : grava; sem esta opção só mostra o que mudaria}';

    protected $description = 'Troca o slug de produtos com 301 do endereço antigo';

    public function handle(): int
    {
        $trocas = [];
        foreach ((array) $this->argument('trocas') as $par) {
            [$id, $slug] = array_pad(explode('=', (string) $par, 2), 2, '');
            $slug = trim($slug);
            if (! ctype_digit(trim($id)) || $slug === '' || $slug !== strtolower($slug) || trim($slug, '-') !== $slug
                || strspn($slug, 'abcdefghijklmnopqrstuvwxyz0123456789-') !== strlen($slug) || str_contains($slug, '--')) {
                $this->error("Par inválido: {$par} (use id=slug-em-minusculas-com-hifens).");

                return self::FAILURE;
            }
            $trocas[(int) $id] = $slug;
        }

        if (count(array_unique($trocas)) !== count($trocas)) {
            $this->error('Dois produtos com o mesmo slug novo.');

            return self::FAILURE;
        }

        $produtos = Product::query()->whereIn('id', array_keys($trocas))->get()->keyBy('id');
        foreach ($trocas as $id => $slug) {
            if (! $produtos->has($id)) {
                $this->error("Produto {$id} não existe.");

                return self::FAILURE;
            }
            $dono = Product::query()->where('slug', $slug)->where('id', '!=', $id)->value('id');
            if ($dono && ! isset($trocas[$dono])) {
                $this->error("O slug {$slug} já é do produto {$dono}.");

                return self::FAILURE;
            }
            $antigoDe = ProductSlugAntigo::query()->where('slug', $slug)->value('product_id');
            if ($antigoDe && (int) $antigoDe !== $id) {
                $this->warn("{$slug} hoje redireciona para o produto {$antigoDe}; vai passar a ser do {$id}.");
            }
        }

        $this->table(['id', 'slug atual (vira 301)', 'slug novo'], collect($trocas)->map(fn ($slug, $id) => [$id, $produtos[$id]->slug, $slug])->values()->all());

        if (! $this->option('aplicar')) {
            $this->info('Nada gravado. Rode de novo com --aplicar.');

            return self::SUCCESS;
        }

        $arquivo = 'backups/trocar-slug-'.now()->format('Ymd-His').'.json';
        Storage::disk('local')->put($arquivo, json_encode($produtos->map(fn (Product $p) => ['id' => $p->id, 'slug' => $p->slug])->values()->all(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->line("Backup: storage/app/{$arquivo}");

        DB::transaction(function () use ($trocas, $produtos) {
            // Slug provisório primeiro: permite trocar slugs entre produtos da mesma lista sem bater no unique.
            foreach ($trocas as $id => $slug) {
                if ($produtos[$id]->slug !== $slug && Product::query()->where('slug', $slug)->exists()) {
                    Product::query()->where('slug', $slug)->first()->forceFill(['slug' => $slug.'-troca-'.$id])->saveQuietly();
                }
            }
            foreach ($trocas as $id => $slug) {
                $produto = $produtos[$id];
                if ($produto->slug === $slug) {
                    continue;
                }
                // save() com evento: Product::booted() grava o slug antigo em product_slugs_antigos.
                $produto->forceFill(['slug' => $slug])->save();
            }
        });

        foreach (array_keys($trocas) as $id) {
            Cache::forget(CatalogController::chaveCacheDoProduto($id));
        }
        Cache::forget('sitemap.xml');
        Cache::forget(GoogleMerchantFeedController::CACHE);

        $this->info('Slugs trocados. Endereços antigos respondem 301:');
        foreach ($trocas as $id => $slug) {
            $this->line("  /produtos/{$slug}  <=  ".ProductSlugAntigo::query()->where('product_id', $id)->pluck('slug')->implode(', '));
        }

        return self::SUCCESS;
    }
}
