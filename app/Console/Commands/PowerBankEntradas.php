<?php

namespace App\Console\Commands;

use App\Modules\BeautyKora\Services\CatalogoBeautyKora;
use App\Modules\Catalog\Http\Controllers\CatalogController;
use App\Modules\Catalog\Http\Controllers\GoogleMerchantFeedController;
use App\Modules\Catalog\Models\Product;
use App\Modules\FerraKora\Services\CatalogoFerraKora;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Support\StockManager;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Power Bank 10000mAh com entrada e cor (pedido do Lira 11/12/2026): a caixa de compra mostra
 * "iPhone" e "Tipo-C" e, dentro de cada entrada, as 4 cores (Preto, Rosa, Branco, Verde).
 *
 * - O pai (18) e as cores que já existem (17, 19, 734) passam a ter variation = "iPhone"; a cor fica.
 * - Cada cor ganha uma variação "Tipo-C", cópia da irmã da mesma cor: preço e desconto (mesmo preço
 *   final), custo, dados fiscais (peso e medidas), desconto por quantidade, foto da cor (mesmo
 *   arquivo), kit_itens e o estoque (número da irmã; o Lira confere o real). SKU novo: ...-PRE-TC01.
 * - O "Sortido" (136) sai da página. Ligado a anúncio de marketplace (product_channel_listings) ou a
 *   outra tabela de vínculo, fica ativo e só sai da vitrine (fora_da_vitrine_kz, 301 para o pai);
 *   sem vínculo, is_active = 0.
 *
 * Pode rodar de novo: o que já está feito é pulado. --dry-run só mostra. Antes de gravar, guarda o
 * grupo inteiro em storage/app/backups/power-bank-entradas-*.json.
 *
 *   php artisan loja:power-bank-entradas --dry-run
 *   php artisan loja:power-bank-entradas
 */
class PowerBankEntradas extends Command
{
    public const PAI = 18;

    public const SORTIDO = 136;

    public const IPHONE = 'iPhone';

    public const TIPO_C = 'Tipo-C';

    public const CORES = ['Preto', 'Rosa', 'Branco', 'Verde'];

    /** Tabelas que ligam um produto a anúncio/canal: com linha do Sortido, ele não é desativado. */
    private const VINCULOS = ['product_channel_listings', 'zaio_anuncios', 'shopee_relampago_itens', 'ferrakora_produtos', 'beautykora_produtos'];

    /** Campos do pai que não vão para uma variação (página, vídeo, SEO, vitrine). */
    private const SO_DO_PAI = [
        'id', 'sku', 'sku_anterior', 'slug', 'parent_product_id', 'variation', 'stock', 'created_at', 'updated_at', 'deleted_at',
        'layout_pagina', 'avaliacoes_de', 'pagina_brinquedo', 'escada_kits', 'cartoes_opcoes', 'grupo_modelos', 'rotulo_modelo',
        'video_path', 'video_duration_seconds', 'seo_title', 'seo_description', 'cta_compra', 'fora_da_vitrine_kz',
        'vitrine_kz_redireciona_para', 'is_featured', 'is_new_release',
    ];

    protected $signature = 'loja:power-bank-entradas
        {--dry-run : só mostra o que mudaria, sem gravar}';

    protected $description = 'Power Bank: variações iPhone e Tipo-C com as 4 cores; Sortido sai da página';

    public function handle(StockManager $estoque): int
    {
        $pai = Product::query()->find(self::PAI);
        if (! $pai || $pai->parent_product_id !== null) {
            $this->error('Produto '.self::PAI.' não existe ou não é o produto principal.');

            return self::FAILURE;
        }

        $grupo = Product::query()->where('id', $pai->id)->orWhere('parent_product_id', $pai->id)->orderBy('id')->get();
        $plano = [];
        foreach (self::CORES as $cor) {
            $iphone = $this->irmaDaCor($grupo, $cor);
            if (! $iphone) {
                $this->error("Não achei a variação {$cor} (iPhone) do Power Bank.");

                return self::FAILURE;
            }
            $plano[$cor] = ['iphone' => $iphone, 'tipo_c' => $this->tipoCDaCor($grupo, $cor)];
        }

        $sortido = $grupo->firstWhere('id', self::SORTIDO);
        $vinculos = $sortido ? $this->vinculos($sortido->id) : [];

        $linhas = [];
        foreach ($plano as $cor => ['iphone' => $iphone, 'tipo_c' => $tipoC]) {
            $linhas[] = [$iphone->id, $cor, ($iphone->variation ?? '-').' -> '.self::IPHONE, $iphone->variation === self::IPHONE ? 'já está' : 'troca variation'];
            $linhas[] = [$tipoC?->id ?? 'novo', $cor, self::TIPO_C, $tipoC ? 'já existe' : "cria (cópia do {$iphone->id}, estoque {$iphone->stock}, SKU ".$this->skuTipoC($iphone).')'];
        }
        if ($sortido) {
            $linhas[] = [$sortido->id, $sortido->color, $sortido->variation, $this->acaoDoSortido($sortido, $vinculos)];
        }
        $this->table(['id', 'cor', 'variation', 'ação'], $linhas);
        if ($vinculos !== []) {
            $this->line('Vínculos do Sortido: '.collect($vinculos)->map(fn ($n, $t) => "{$t}={$n}")->implode(', '));
        }

        if ($this->option('dry-run')) {
            $this->info('Dry-run: nada gravado.');

            return self::SUCCESS;
        }

        $arquivo = 'backups/power-bank-entradas-'.now()->format('Ymd-His').'.json';
        Storage::disk('local')->put($arquivo, json_encode($this->backup($grupo), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->line("Backup: storage/app/{$arquivo}");

        $criados = [];
        DB::transaction(function () use ($pai, $plano, $sortido, $vinculos, $estoque, &$criados) {
            foreach ($plano as $cor => ['iphone' => $iphone, 'tipo_c' => $tipoC]) {
                if ($iphone->variation !== self::IPHONE) {
                    if ($iphone->id === $pai->id) {
                        $this->manterTituloNosSites($iphone);
                    }
                    // save() com evento: auditoria e aoRenomearProduto (que não faz nada nas variações e,
                    // no pai, encontra o título já fixado acima).
                    $iphone->forceFill(['variation' => self::IPHONE])->save();
                }
                if (! $tipoC) {
                    $criados[] = $this->criarTipoC($iphone, $pai, $cor, $estoque);
                }
            }

            if ($sortido) {
                $this->tirarSortido($sortido, $vinculos, $pai);
            }
        });

        foreach (Product::query()->where('id', $pai->id)->orWhere('parent_product_id', $pai->id)->pluck('id') as $id) {
            Cache::forget(CatalogController::chaveCacheDoProduto((int) $id));
        }
        Cache::forget('sitemap.xml');
        Cache::forget(GoogleMerchantFeedController::CACHE);

        foreach ($criados as $novo) {
            $this->info("Criado {$novo->id} {$novo->variation} · {$novo->color} (SKU {$novo->sku}, estoque {$novo->stock}).");
        }
        $this->warn('Confira o estoque real das variações Tipo-C: o número foi copiado da cor iPhone.');

        return self::SUCCESS;
    }

    /** A variação iPhone da cor: o pai ou a filha com a cor, que não seja Tipo-C nem o Sortido. */
    private function irmaDaCor(Collection $grupo, string $cor): ?Product
    {
        return $grupo->first(fn (Product $p) => $this->mesmaCor($p->color, $cor)
            && $p->variation !== self::TIPO_C && $p->id !== self::SORTIDO);
    }

    private function tipoCDaCor(Collection $grupo, string $cor): ?Product
    {
        return $grupo->first(fn (Product $p) => $this->mesmaCor($p->color, $cor) && $p->variation === self::TIPO_C);
    }

    private function mesmaCor(?string $a, string $b): bool
    {
        return Str::lower(Str::ascii(trim((string) $a))) === Str::lower(Str::ascii($b));
    }

    /** "CAR-CAR-SEM-POW-PRE-0001" vira "CAR-CAR-SEM-POW-PRE-TC01" (TC02... se já existir). */
    private function skuTipoC(Product $irma): string
    {
        $base = preg_replace('/-[^-]*$/', '', (string) $irma->sku);
        $base = $base === '' || $base === $irma->sku ? (string) $irma->sku : $base;
        for ($n = 1; ; $n++) {
            $sku = sprintf('%s-TC%02d', $base, $n);
            if (! Product::withTrashed()->where('sku', $sku)->exists()) {
                return $sku;
            }
        }
    }

    private function slugTipoC(Product $irma): string
    {
        $base = Str::limit((string) $irma->slug, 230, '').'-tipo-c';
        $slug = $base;
        for ($n = 2; Product::withTrashed()->where('slug', $slug)->exists(); $n++) {
            $slug = "{$base}-{$n}";
        }

        return $slug;
    }

    private function criarTipoC(Product $irma, Product $pai, string $cor, StockManager $estoque): Product
    {
        $novo = $irma->replicate(self::SO_DO_PAI);
        $novo->forceFill([
            'parent_product_id' => $pai->id,
            'variation' => self::TIPO_C,
            'color' => $cor,
            'sku' => $this->skuTipoC($irma),
            'slug' => $this->slugTipoC($irma),
            'stock' => 0,
            'is_active' => true,
            'fora_da_vitrine_kz' => false,
            'vitrine_kz_redireciona_para' => null,
        ])->save();

        if ($fiscal = $irma->fiscalData()->first()) {
            $copia = $fiscal->replicate(['id', 'product_id', 'created_at', 'updated_at']);
            // GTIN é do código de barras da irmã: a Tipo-C não herda um código que não é dela.
            if (filled($copia->gtin) && ctype_digit((string) $copia->gtin)) {
                $copia->gtin = null;
            }
            $copia->product_id = $novo->id;
            $copia->save();
        }

        foreach ($irma->quantityDiscounts()->get() as $faixa) {
            $novo->quantityDiscounts()->create(['min_quantity' => $faixa->min_quantity, 'discount_percentage' => $faixa->discount_percentage]);
        }

        // Fotos da cor: os mesmos arquivos (mesma URL), para a galeria não repetir a foto e a foto da cor
        // trocar ao escolher. Do pai vem só a foto da cor dele, não a galeria inteira.
        $imagens = $irma->images()->get();
        if ($irma->id === $pai->id) {
            $daCor = $imagens->firstWhere('is_variant', true) ?? $imagens->firstWhere('is_primary', true) ?? $imagens->first();
            $imagens = $daCor ? collect([$daCor]) : collect();
        }
        foreach ($imagens->values() as $i => $imagem) {
            $novo->images()->create([
                'path' => $imagem->path,
                'thumb_path' => $imagem->thumb_path,
                'medium_path' => $imagem->medium_path,
                'mini_path' => $imagem->mini_path,
                'position' => $irma->id === $pai->id ? 0 : $imagem->position,
                'is_primary' => $irma->id === $pai->id ? true : $imagem->is_primary,
                'is_variant' => $irma->id === $pai->id ? true : $imagem->is_variant,
            ]);
        }

        if ((int) $irma->stock > 0) {
            $estoque->adjust($novo, (int) $irma->stock, StockMovement::TYPE_ADJUSTMENT, "Power Bank Tipo-C: estoque inicial copiado do {$irma->id} ({$cor}), conferir");
        }

        return $novo->fresh();
    }

    /**
     * Título do pai no FerraKora e no Beauty Kora: se ele sai do nome sem a variação ("... Preto"
     * com variação "Preto"), trocar a variação para "iPhone" mudaria o título e o endereço do site.
     * Grava o título de hoje no registro do site (fixarTituloAtual) antes de trocar.
     */
    private function manterTituloNosSites(Product $pai): void
    {
        $variacao = trim((string) $pai->variation);
        if ($variacao === '' || ! Str::endsWith(Str::lower(trim((string) $pai->name)), Str::lower($variacao))) {
            return;
        }
        foreach ([CatalogoFerraKora::class, CatalogoBeautyKora::class] as $catalogo) {
            app($catalogo)->fixarTituloAtual($pai);
        }
    }

    /** @return array<string, int> tabela => linhas que apontam para o produto */
    private function vinculos(int $id): array
    {
        $achados = [];
        foreach (self::VINCULOS as $tabela) {
            if (Schema::hasTable($tabela) && Schema::hasColumn($tabela, 'product_id')) {
                $n = DB::table($tabela)->where('product_id', $id)->count();
                if ($n > 0) {
                    $achados[$tabela] = $n;
                }
            }
        }

        return $achados;
    }

    private function acaoDoSortido(Product $sortido, array $vinculos): string
    {
        if ($vinculos !== []) {
            return $sortido->fora_da_vitrine_kz && (int) $sortido->vitrine_kz_redireciona_para === self::PAI
                ? 'já fora da página'
                : 'tem vínculo: fica ativo, sai da página (fora_da_vitrine_kz, 301 para o '.self::PAI.')';
        }

        return $sortido->is_active ? 'sem vínculo: is_active = 0' : 'já inativo';
    }

    private function tirarSortido(Product $sortido, array $vinculos, Product $pai): void
    {
        if ($vinculos !== []) {
            if (! $sortido->fora_da_vitrine_kz || (int) $sortido->vitrine_kz_redireciona_para !== $pai->id) {
                $sortido->forceFill(['fora_da_vitrine_kz' => true, 'vitrine_kz_redireciona_para' => $pai->id])->save();
            }

            return;
        }
        if ($sortido->is_active) {
            $sortido->forceFill(['is_active' => false])->save();
        }
    }

    private function backup(Collection $grupo): array
    {
        return $grupo->map(fn (Product $p) => [
            'produto' => $p->getAttributes(),
            'fiscal' => $p->fiscalData()->first()?->getAttributes(),
            'imagens' => $p->images()->get()->map->getAttributes()->all(),
            'desconto_quantidade' => $p->quantityDiscounts()->get()->map->getAttributes()->all(),
            'vinculos' => $this->vinculos($p->id),
        ])->values()->all();
    }
}
