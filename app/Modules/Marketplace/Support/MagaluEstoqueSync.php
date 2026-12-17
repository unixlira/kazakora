<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\MarketplaceSkuAlias;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Services\Magalu\Exceptions\MagaluException;
use App\Services\Magalu\MagaluClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Estoque KZ -> Magalu (17/12/2026). Antes a Magalu só baixava estoque com
 * venda dela: zerou no KZ, seguia vendendo lá.
 *
 * Os outros canais NÃO recebem estoque automático desde 16/08/2026 (pedido
 * do Lira: o número anunciado nos marketplaces fica alto de propósito, ver
 * StockManager). Por isso dois modos, em services.magalu.sync_estoque_real:
 *
 * - desligado (padrão), "proteção": zerou no KZ -> zera na Magalu; voltou do
 *   zero no KZ -> manda o estoque de novo. O resto (ex.: os 32 anunciados
 *   de 17/12) fica como está.
 * - ligado: todo SKU recebe o estoque real do KZ.
 *
 * SKU da Magalu -> produto KZ: listing do canal, MarketplaceSkuAlias
 * (variações, ex.: TUYA-INTER-B-3 -> #200) ou SKU igual ao do catálogo.
 * Só mexe em SKU que existe no portfólio da Magalu.
 */
class MagaluEstoqueSync
{
    private const CACHE_PORTFOLIO = 'magalu.portfolio.skus';

    public function __construct(private readonly MagaluClient $client) {}

    public static function modoReal(): bool
    {
        return (bool) config('services.magalu.sync_estoque_real', false);
    }

    public static function configurado(): bool
    {
        return MarketplaceAccount::query()
            ->where('channel', MarketplaceAccount::CHANNEL_MAGALU)
            ->first()?->isConnected() ?? false;
    }

    /**
     * Quanto mandar para a Magalu, ou null para não mexer.
     */
    public static function alvo(int $estoqueKz, ?int $naMagalu, bool $real): ?int
    {
        $estoqueKz = max(0, $estoqueKz);

        if ($real) {
            return $naMagalu === $estoqueKz ? null : $estoqueKz;
        }

        return $estoqueKz === 0 && $naMagalu !== 0 ? 0 : null;
    }

    /**
     * Portfólio da Magalu: SKU => ativo. Cache de 6h.
     *
     * @return array<string, bool>
     */
    public function portfolio(bool $fresco = false): array
    {
        if ($fresco) {
            Cache::forget(self::CACHE_PORTFOLIO);
        }

        return Cache::remember(self::CACHE_PORTFOLIO, now()->addHours(6), function () {
            $skus = [];

            for ($offset = 0; $offset < 5000; $offset += 100) {
                $pagina = $this->chamar(fn () => $this->client->get('/seller/v1/portfolios/skus', ['_limit' => 100, '_offset' => $offset]))['results'] ?? [];

                foreach ($pagina as $item) {
                    if (($item['sku'] ?? '') !== '') {
                        $skus[(string) $item['sku']] = (bool) ($item['active'] ?? true);
                    }
                }

                if (count($pagina) < 100) {
                    break;
                }
            }

            return $skus;
        });
    }

    public function produtoDoSku(string $sku): ?Product
    {
        $canal = MarketplaceAccount::CHANNEL_MAGALU;

        return ProductChannelListing::query()->where('channel', $canal)->where('external_id', $sku)->first()?->product
            ?? MarketplaceSkuAlias::produto($canal, $sku)
            ?? Product::query()->whereRaw('UPPER(TRIM(sku)) = ?', [mb_strtoupper(trim($sku))])->first();
    }

    /**
     * SKUs da Magalu que apontam para o produto (só os que existem lá).
     *
     * @return array<int, string>
     */
    public function skusDoProduto(Product $product): array
    {
        $canal = MarketplaceAccount::CHANNEL_MAGALU;
        $candidatos = collect([$product->sku])
            ->merge(ProductChannelListing::query()->where('channel', $canal)->where('product_id', $product->id)->pluck('external_id'))
            ->merge(MarketplaceSkuAlias::query()->where('channel', $canal)->where('product_id', $product->id)->pluck('external_sku'))
            ->filter()
            ->map(fn ($sku) => mb_strtoupper(trim((string) $sku)))
            ->unique();

        return collect(array_keys($this->portfolio()))
            ->filter(fn (string $sku) => $candidatos->contains(mb_strtoupper(trim($sku))))
            ->values()
            ->all();
    }

    public function quantidadeNaMagalu(string $sku): ?int
    {
        $r = $this->chamar(fn () => $this->client->get('/seller/v1/portfolios/stocks/'.rawurlencode($sku)));
        $linha = collect($r['results'] ?? [])->firstWhere('type', 'AVAILABLE') ?? ($r['results'][0] ?? null);

        return $linha !== null ? (int) ($linha['quantity'] ?? 0) : null;
    }

    public function enviar(string $sku, int $quantidade): void
    {
        $caminho = '/seller/v1/portfolios/stocks/'.rawurlencode($sku);
        $corpo = [
            'channel' => ['id' => config('services.magalu.portfolio_channel_id')],
            'type' => 'AVAILABLE',
            'quantity' => max(0, $quantidade),
        ];

        // Mesmo caminho dos ajustes de 17/12: POST cria, PATCH atualiza.
        try {
            $this->chamar(fn () => $this->client->post($caminho, $corpo));
        } catch (MagaluException $e) {
            if ($e->getCode() < 400 || $e->getCode() >= 500) {
                throw $e;
            }

            try {
                $this->chamar(fn () => $this->client->patch($caminho, $corpo));
            } catch (MagaluException $e) {
                // Conferido em produção 17/12: PATCH com a MESMA quantidade
                // que já está lá volta 409 ("already exists"). Nada a fazer.
                if ($e->getCode() !== 409 || $this->quantidadeNaMagalu($sku) !== max(0, $quantidade)) {
                    throw $e;
                }

                return;
            }
        }

        Log::info('magalu.estoque_enviado', ['sku' => $sku, 'quantidade' => $quantidade]);
    }

    /**
     * Gatilho do StockManager: estoque do produto mudou de $antes para
     * $depois no KZ.
     *
     * @return array<string, int> SKU => quantidade enviada
     */
    public function aoMudarEstoque(Product $product, int $antes, int $depois): array
    {
        $antes = max(0, $antes);
        $depois = max(0, $depois);

        if (! self::deveAvisar($antes, $depois)) {
            return [];
        }

        $enviados = [];

        foreach ($this->skusDoProduto($product) as $sku) {
            $this->enviar($sku, $depois);
            $enviados[$sku] = $depois;
        }

        return $enviados;
    }

    public static function deveAvisar(int $antes, int $depois): bool
    {
        $antes = max(0, $antes);
        $depois = max(0, $depois);

        if ($antes === $depois) {
            return false;
        }

        return self::modoReal() || $depois === 0 || $antes === 0;
    }

    /**
     * Pausa entre chamadas (rate limit) e uma nova tentativa no 429.
     */
    private function chamar(callable $fn): array
    {
        $pausa = (int) config('services.magalu.pausa_ms', 250);

        try {
            $r = $fn();
        } catch (MagaluException $e) {
            if ($e->getCode() !== 429) {
                throw $e;
            }

            usleep(max($pausa, 1) * 8000);
            $r = $fn();
        }

        if ($pausa > 0) {
            usleep($pausa * 1000);
        }

        return $r;
    }
}
