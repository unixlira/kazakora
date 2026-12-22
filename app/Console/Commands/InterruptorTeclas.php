<?php

namespace App\Console\Commands;

use App\Modules\BeautyKora\Services\CatalogoBeautyKora;
use App\Modules\Catalog\Http\Controllers\CatalogController;
use App\Modules\Catalog\Http\Controllers\GoogleMerchantFeedController;
use App\Modules\Catalog\Models\Product;
use App\Modules\FerraKora\Services\CatalogoFerraKora;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Support\StockManager;
use App\Modules\Marketplace\Models\MarketplaceSkuAlias;
use App\Modules\Marketplace\Models\ProductChannelListing;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Interruptor Inteligente Wi-Fi com número de teclas e cor (pedido do Lira 22/12/2026: "tem que ter
 * número de teclas também como variação além da cor"). Até aqui o produto 200 era um só (Preto), e
 * a separação não sabia quantas teclas mandar: o pedido Magalu TUYA-INTER-P-4 entrava só como
 * "COR: PRETO".
 *
 * - O 200 continua sendo o produto principal e vira a combinação "4 Teclas · Preto" (a do anúncio do
 *   Mercado Livre ligado a ele e a do pedido Magalu já importado).
 * - Ganha 7 variações: 1, 2 e 3 Teclas Preto e 1 a 4 Teclas Branco. Cópia do 200: preço e desconto
 *   (o site não tinha preço por tecla), custo, dados fiscais, desconto por quantidade, a foto
 *   principal e o estoque (número do 200: é disponibilidade do fornecedor; o Lira confere).
 * - Canais: os SKUs da Magalu (TUYA-INTER-{P|B}-{1..4}) e as variações da Shopee (model_id do item
 *   58218939457) passam a apontar para a combinação certa; os anúncios pausados do Mercado Livre de
 *   1, 2 e 3 teclas (família do 200) ficam ligados às variações Preto, para um pedido futuro não
 *   criar produto duplicado.
 *
 * Pode rodar de novo: o que já está feito é pulado. --dry-run só mostra. Antes de gravar, guarda o
 * grupo em storage/app/backups/interruptor-teclas-*.json.
 *
 *   php artisan loja:interruptor-teclas --dry-run
 *   php artisan loja:interruptor-teclas
 */
class InterruptorTeclas extends Command
{
    public const PAI = 200;

    public const COR_DO_PAI = 'Preto';

    public const TECLAS_DO_PAI = 4;

    /** cor => [sigla do SKU do site, letra do SKU dos canais] */
    public const CORES = ['Preto' => ['PRE', 'P'], 'Branco' => ['BRA', 'B']];

    /** Variações da Shopee no item 58218939457 (get_model_list, 22/12/2026). */
    public const SHOPEE_ITEM = '58218939457';

    public const SHOPEE_MODELOS = [
        'TUYA-INTER-P-1' => '401846700556', 'TUYA-INTER-P-2' => '401846700558', 'TUYA-INTER-P-3' => '401846700560', 'TUYA-INTER-P-4' => '401846700562',
        'TUYA-INTER-B-1' => '401846700555', 'TUYA-INTER-B-2' => '401846700557', 'TUYA-INTER-B-3' => '401846700559', 'TUYA-INTER-B-4' => '401846700561',
    ];

    /** Anúncios do Mercado Livre na família do 200 (pausados em 22/12/2026), por número de teclas, cor Preto. */
    public const ML_PRETO = [1 => 'MLB5568814477', 2 => 'MLB8004977876', 3 => 'MLB5568826549'];

    /** Campos do pai que não vão para uma variação (página, vídeo, SEO, vitrine). */
    private const SO_DO_PAI = [
        'id', 'sku', 'sku_anterior', 'slug', 'parent_product_id', 'variation', 'stock', 'created_at', 'updated_at', 'deleted_at',
        'layout_pagina', 'avaliacoes_de', 'pagina_brinquedo', 'escada_kits', 'cartoes_opcoes', 'grupo_modelos', 'rotulo_modelo',
        'video_path', 'video_duration_seconds', 'seo_title', 'seo_description', 'cta_compra', 'fora_da_vitrine_kz',
        'vitrine_kz_redireciona_para', 'is_featured', 'is_new_release', 'expedicao_produto_id', 'sku_expedicao',
    ];

    protected $signature = 'loja:interruptor-teclas
        {--dry-run : só mostra o que mudaria, sem gravar}';

    protected $description = 'Interruptor Wi-Fi (200): variações 1 a 4 teclas × Preto/Branco e SKUs dos canais em cada uma';

    public static function teclas(int $n): string
    {
        return $n === 1 ? '1 Tecla' : "{$n} Teclas";
    }

    public static function skuDoCanal(string $cor, int $n): string
    {
        return 'TUYA-INTER-'.self::CORES[$cor][1].'-'.$n;
    }

    public function handle(StockManager $estoque): int
    {
        $pai = Product::query()->find(self::PAI);
        if (! $pai || $pai->parent_product_id !== null) {
            $this->error('Produto '.self::PAI.' não existe ou não é o produto principal.');

            return self::FAILURE;
        }
        if (Product::query()->where('parent_product_id', $pai->id)->whereNotIn('variation', $this->todasAsTeclas())->exists()) {
            $this->error('O produto '.self::PAI.' já tem variações que não são de teclas: confira à mão.');

            return self::FAILURE;
        }

        $grupo = Product::query()->where('id', $pai->id)->orWhere('parent_product_id', $pai->id)->orderBy('id')->get();

        $linhas = [[$pai->id, self::COR_DO_PAI, ($pai->variation ?? '-').' -> '.self::teclas(self::TECLAS_DO_PAI), $this->paiPronto($pai) ? 'já está' : 'troca variation e nome interno']];
        foreach ($this->combinacoes() as [$cor, $n]) {
            $existente = $this->daCombinacao($grupo, $cor, $n);
            $linhas[] = [$existente?->id ?? 'novo', $cor, self::teclas($n), $existente ? 'já existe' : 'cria (cópia do '.$pai->id.', estoque '.$pai->stock.', SKU '.$this->skuDaVariacao($pai, $cor, $n).')'];
        }
        $this->table(['id', 'cor', 'teclas', 'ação'], $linhas);

        if ($this->option('dry-run')) {
            $this->info('Dry-run: nada gravado.');

            return self::SUCCESS;
        }

        $arquivo = 'backups/interruptor-teclas-'.now()->format('Ymd-His').'.json';
        Storage::disk('local')->put($arquivo, json_encode($this->backup($grupo), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->line("Backup: storage/app/{$arquivo}");

        $criados = [];
        DB::transaction(function () use ($pai, $estoque, &$criados) {
            if (! $this->paiPronto($pai)) {
                foreach ([CatalogoFerraKora::class, CatalogoBeautyKora::class] as $catalogo) {
                    app($catalogo)->fixarTituloAtual($pai);
                }
                $pai->forceFill([
                    'variation' => self::teclas(self::TECLAS_DO_PAI),
                    'color' => self::COR_DO_PAI,
                    'nome_interno' => $this->nomeInterno(self::COR_DO_PAI, self::TECLAS_DO_PAI),
                ])->save();
            }

            $grupo = Product::query()->where('parent_product_id', $pai->id)->get();
            foreach ($this->combinacoes() as [$cor, $n]) {
                if (! $this->daCombinacao($grupo, $cor, $n)) {
                    $criados[] = $this->criar($pai, $cor, $n, $estoque);
                }
            }

            $this->ligarCanais($pai);
        });

        foreach (Product::query()->where('id', $pai->id)->orWhere('parent_product_id', $pai->id)->pluck('id') as $id) {
            Cache::forget(CatalogController::chaveCacheDoProduto((int) $id));
        }
        Cache::forget('sitemap.xml');
        Cache::forget(GoogleMerchantFeedController::CACHE);

        foreach ($criados as $novo) {
            $this->info("Criado {$novo->id} {$novo->variation} · {$novo->color} (SKU {$novo->sku}, estoque {$novo->stock}).");
        }
        $this->warn('Confira o estoque real de cada variação: o número foi copiado do '.$pai->id.'.');

        return self::SUCCESS;
    }

    /** @return list<array{0: string, 1: int}> todas as combinações menos a do pai */
    private function combinacoes(): array
    {
        $lista = [];
        foreach (array_keys(self::CORES) as $cor) {
            foreach ([1, 2, 3, 4] as $n) {
                if (! ($cor === self::COR_DO_PAI && $n === self::TECLAS_DO_PAI)) {
                    $lista[] = [$cor, $n];
                }
            }
        }

        return $lista;
    }

    /** @return list<string> */
    private function todasAsTeclas(): array
    {
        return array_map(fn (int $n) => self::teclas($n), [1, 2, 3, 4]);
    }

    private function paiPronto(Product $pai): bool
    {
        return $pai->variation === self::teclas(self::TECLAS_DO_PAI) && $pai->color === self::COR_DO_PAI;
    }

    private function daCombinacao(Collection $grupo, string $cor, int $n): ?Product
    {
        return $grupo->first(fn (Product $p) => $p->parent_product_id !== null && $p->color === $cor && $p->variation === self::teclas($n));
    }

    private function nomeInterno(string $cor, int $n): string
    {
        return 'Interruptor Inteligente Wi-Fi Tuya Alexa '.self::teclas($n).' '.$cor;
    }

    /** "UTE-INT-SEM-TOU-PRE-0001" vira "UTE-INT-SEM-TOU-BRA-2T01" (2T02... se já existir). */
    private function skuDaVariacao(Product $pai, string $cor, int $n): string
    {
        $partes = explode('-', (string) $pai->sku);
        if (count($partes) >= 3) {
            array_pop($partes);
            $partes[count($partes) - 1] = self::CORES[$cor][0];
            $base = implode('-', $partes);
        } else {
            $base = 'UTE-INT-SEM-TOU-'.self::CORES[$cor][0];
        }
        for ($i = 1; ; $i++) {
            $sku = sprintf('%s-%dT%02d', $base, $n, $i);
            if (! Product::withTrashed()->where('sku', $sku)->exists()) {
                return $sku;
            }
        }
    }

    private function slugDaVariacao(Product $pai, string $cor, int $n): string
    {
        $base = mb_substr((string) $pai->slug, 0, 220).'-'.$n.'-tecla'.($n > 1 ? 's' : '').'-'.mb_strtolower($cor);
        $slug = $base;
        for ($i = 2; Product::withTrashed()->where('slug', $slug)->exists(); $i++) {
            $slug = "{$base}-{$i}";
        }

        return $slug;
    }

    private function criar(Product $pai, string $cor, int $n, StockManager $estoque): Product
    {
        $novo = $pai->replicate(self::SO_DO_PAI);
        $novo->forceFill([
            'parent_product_id' => $pai->id,
            'name' => trim((string) preg_replace('/\s+de\s+1\s+a\s+4\s+Teclas\s*$/iu', '', (string) $pai->name)).' '.self::teclas($n).' '.$cor,
            'nome_interno' => $this->nomeInterno($cor, $n),
            'variation' => self::teclas($n),
            'color' => $cor,
            'sku' => $this->skuDaVariacao($pai, $cor, $n),
            'slug' => $this->slugDaVariacao($pai, $cor, $n),
            'stock' => 0,
            'is_active' => true,
            'fora_da_vitrine_kz' => false,
            'vitrine_kz_redireciona_para' => null,
        ])->save();

        if ($fiscal = $pai->fiscalData()->first()) {
            $copia = $fiscal->replicate(['id', 'product_id', 'created_at', 'updated_at']);
            // GTIN é do código de barras do 200: a variação não herda um código que não é dela.
            if (filled($copia->gtin) && ctype_digit((string) $copia->gtin)) {
                $copia->gtin = null;
            }
            $copia->product_id = $novo->id;
            $copia->save();
        }

        foreach ($pai->quantityDiscounts()->get() as $faixa) {
            $novo->quantityDiscounts()->create(['min_quantity' => $faixa->min_quantity, 'discount_percentage' => $faixa->discount_percentage]);
        }

        // Foto principal do 200 (mesmo arquivo, mesma URL): a galeria não repete a foto e o carrinho
        // tem imagem. Foto própria por cor/tecla o Lira troca no admin.
        $imagens = $pai->images()->get();
        $principal = $imagens->firstWhere('is_primary', true) ?? $imagens->first();
        if ($principal) {
            $novo->images()->create([
                'path' => $principal->path,
                'thumb_path' => $principal->thumb_path,
                'medium_path' => $principal->medium_path,
                'mini_path' => $principal->mini_path,
                'position' => 0,
                'is_primary' => true,
                'is_variant' => true,
            ]);
        }

        if ((int) $pai->stock > 0) {
            $estoque->adjust($novo, (int) $pai->stock, StockMovement::TYPE_ADJUSTMENT, 'Interruptor '.self::teclas($n)." {$cor}: estoque inicial copiado do {$pai->id}, conferir");
        }

        return $novo->fresh();
    }

    /**
     * Magalu: cada SKU TUYA-INTER-* (apelido e o vínculo do anúncio) na combinação certa.
     * Shopee: uma linha por variação (external_model_id) do item; o vínculo sem variação fica no 200.
     * Mercado Livre: anúncios de 1, 2 e 3 teclas (Preto) nas variações Preto, se ninguém os usa.
     */
    private function ligarCanais(Product $pai): void
    {
        $grupo = Product::query()->where('parent_product_id', $pai->id)->get();
        $produtoDe = function (string $cor, int $n) use ($pai, $grupo): Product {
            return $cor === self::COR_DO_PAI && $n === self::TECLAS_DO_PAI ? $pai : $this->daCombinacao($grupo, $cor, $n);
        };

        foreach (array_keys(self::CORES) as $cor) {
            foreach ([1, 2, 3, 4] as $n) {
                $produto = $produtoDe($cor, $n);
                $sku = self::skuDoCanal($cor, $n);

                MarketplaceSkuAlias::query()->updateOrCreate(
                    ['channel' => 'magalu', 'external_sku' => $sku],
                    ['product_id' => $produto->id, 'obs' => "Interruptor {$cor} ".self::teclas($n).' - grupo Magalu 03b76e4e (variação no site 22/12)'],
                );

                $magalu = ProductChannelListing::query()->where('channel', 'magalu')->where('external_id', $sku)->first();
                if ($magalu && $magalu->product_id !== $produto->id
                    && ! ProductChannelListing::query()->where('channel', 'magalu')->where('product_id', $produto->id)->exists()) {
                    $magalu->forceFill(['product_id' => $produto->id])->save();
                }

                if ($produto->id !== $pai->id) {
                    $this->vincular($produto, 'shopee', self::SHOPEE_ITEM, self::SHOPEE_MODELOS[$sku], "Variação {$sku} do item ".self::SHOPEE_ITEM);
                }
                if ($cor === 'Preto' && isset(self::ML_PRETO[$n]) && $produto->id !== $pai->id) {
                    $this->vincular($produto, 'mercado_livre', self::ML_PRETO[$n], null, 'Família do 200 ('.self::teclas($n).' Preto), pausado em 22/12');
                }
            }
        }
    }

    private function vincular(Product $produto, string $canal, string $externalId, ?string $modelo, string $obs): void
    {
        if (ProductChannelListing::query()->where('channel', $canal)->where('product_id', $produto->id)->exists()) {
            return;
        }
        $ocupado = ProductChannelListing::query()->where('channel', $canal)->where('external_id', $externalId)
            ->when($modelo !== null, fn ($q) => $q->where('external_model_id', $modelo), fn ($q) => $q->whereNull('external_model_id'))
            ->exists();
        if ($ocupado) {
            $this->warn("{$canal} {$externalId}".($modelo ? "/{$modelo}" : '').' já está ligado a outro produto: não mexi.');

            return;
        }

        ProductChannelListing::query()->create([
            'product_id' => $produto->id,
            'channel' => $canal,
            'is_enabled' => true,
            'status' => ProductChannelListing::STATUS_PUBLISHED,
            'external_id' => $externalId,
            'external_model_id' => $modelo,
            'attributes' => ['obs' => $obs],
        ]);
    }

    private function backup(Collection $grupo): array
    {
        return [
            'produtos' => $grupo->map(fn (Product $p) => [
                'produto' => $p->getAttributes(),
                'fiscal' => $p->fiscalData()->first()?->getAttributes(),
                'imagens' => $p->images()->get()->map->getAttributes()->all(),
                'desconto_quantidade' => $p->quantityDiscounts()->get()->map->getAttributes()->all(),
            ])->values()->all(),
            'listings' => ProductChannelListing::query()->whereIn('product_id', $grupo->pluck('id'))->get()->map->getAttributes()->all(),
            'apelidos' => MarketplaceSkuAlias::query()->whereIn('product_id', $grupo->pluck('id'))->get()->map->getAttributes()->all(),
        ];
    }
}
