<?php

namespace App\Console\Commands;

use App\Modules\Catalog\Support\ProdutosNosAnunciosMeta;
use App\Services\Meta\MetaAdsService;
use Illuminate\Console\Command;
use Throwable;

/**
 * Atualiza a lista de produtos dos anúncios ativos da Meta que entram nas
 * Ofertas Relâmpago da home (04/12/2026). Roda de hora em hora; a home só lê
 * o cache que este comando grava.
 */
class OfertasAnunciosMeta extends Command
{
    protected $signature = 'loja:ofertas-anuncios-meta';

    protected $description = 'Lê os anúncios ativos da Meta (KazaKora) e guarda os produtos para as ofertas da home';

    public function handle(ProdutosNosAnunciosMeta $produtos, MetaAdsService $meta): int
    {
        if (! $meta->configurado()) {
            $this->warn('Meta Ads não configurada; a home segue com a última lista.');

            return self::SUCCESS;
        }

        try {
            $lido = $produtos->atualizar();
        } catch (Throwable $e) {
            $this->error('Falha ao ler a Meta: '.$e->getMessage());

            return self::FAILURE;
        }

        $semProduto = collect($lido['anuncios'])->whereNull('product_id');
        $this->info(count($lido['anuncios']).' anúncios ativos, '.count($lido['ids']).' produtos: '.implode(', ', $lido['ids']));
        foreach ($semProduto as $ad) {
            $this->line("Sem produto: {$ad['id']} {$ad['nome']} -> ".($ad['link'] ?? 'sem link'));
        }

        return self::SUCCESS;
    }
}
