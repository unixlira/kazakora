<?php

namespace App\Console\Commands;

use App\Modules\Marketplace\Support\MagaluEstoqueSync;
use Illuminate\Console\Command;
use Throwable;

/**
 * Confere o estoque de todos os SKUs da Magalu contra o KZ e corrige (ver
 * MagaluEstoqueSync). Sem --real (e com MAGALU_SYNC_ESTOQUE_REAL desligado)
 * só zera na Magalu o que está zerado no KZ; com --real todo SKU recebe o
 * estoque real do KZ. --simular só mostra.
 */
class MagaluSyncEstoque extends Command
{
    protected $signature = 'magalu:sync-estoque
        {--simular : só mostra o que mudaria}
        {--real : manda o estoque real do KZ para todos (senão, só zera o que está zerado no KZ)}
        {--sku=* : só estes SKUs da Magalu}';

    protected $description = 'Sincroniza o estoque KZ -> Magalu (portfólio)';

    public function handle(MagaluEstoqueSync $sync): int
    {
        if (! MagaluEstoqueSync::configurado()) {
            $this->error('Magalu não conectada.');

            return self::FAILURE;
        }

        $simular = (bool) $this->option('simular');
        $real = (bool) $this->option('real') || MagaluEstoqueSync::modoReal();
        $filtro = collect($this->option('sku'))->map(fn ($s) => mb_strtoupper(trim($s)))->filter();

        $this->info(($simular ? '[SIMULAÇÃO] ' : '').'Modo: '.($real ? 'estoque real do KZ em todos' : 'proteção (só zera o que está zerado no KZ)'));

        $portfolio = $sync->portfolio(fresco: true);
        $linhas = [];
        $mudou = 0;
        $falhas = 0;
        $semProduto = [];

        foreach ($portfolio as $sku => $ativo) {
            if ($filtro->isNotEmpty() && ! $filtro->contains(mb_strtoupper($sku))) {
                continue;
            }

            if (! $ativo) {
                continue;
            }

            $product = $sync->produtoDoSku($sku);

            if (! $product) {
                $semProduto[] = $sku;

                continue;
            }

            try {
                $naMagalu = $sync->quantidadeNaMagalu($sku);
                $alvo = MagaluEstoqueSync::alvo((int) $product->stock, $naMagalu, $real);

                if ($alvo === null) {
                    continue;
                }

                if (! $simular) {
                    $sync->enviar($sku, $alvo);
                }

                $mudou++;
                $linhas[] = [$sku, '#'.$product->id, (int) $product->stock, $naMagalu ?? '-', $alvo, $simular ? 'simulado' : 'enviado'];
            } catch (Throwable $e) {
                $falhas++;
                $linhas[] = [$sku, '#'.$product->id, (int) $product->stock, '?', '?', 'ERRO: '.mb_substr($e->getMessage(), 0, 120)];
            }
        }

        if ($linhas) {
            $this->table(['SKU Magalu', 'Produto', 'Estoque KZ', 'Na Magalu', 'Vai para', 'Resultado'], $linhas);
        }

        $this->line(sprintf('SKUs no portfólio: %d | mudanças: %d | falhas: %d | sem produto KZ: %d', count($portfolio), $mudou, $falhas, count($semProduto)));

        if ($semProduto) {
            $this->warn('Sem produto KZ: '.implode(', ', $semProduto));
        }

        return $falhas ? self::FAILURE : self::SUCCESS;
    }
}
