<?php

namespace App\Console\Commands;

use App\Modules\Marketplace\Support\ShopeeRecuperacaoPagamentoService;
use Illuminate\Console\Command;

/**
 * Mensagem única de recuperação para pedido da Shopee aguardando pagamento
 * (regras em ShopeeRecuperacaoPagamentoService). --simular só mostra o que
 * faria: não envia e não grava nada.
 */
class RecuperarPagamentoShopee extends Command
{
    protected $signature = 'shopee:recuperar-pagamento {--simular : Mostra a decisão de cada pedido sem enviar nem gravar.}';

    protected $description = 'Manda pelo chat da Shopee a mensagem de pagamento pendente (1 por pedido, 1 por cliente em 24 h).';

    public function handle(ShopeeRecuperacaoPagamentoService $servico): int
    {
        $r = $servico->executar((bool) $this->option('simular'));

        foreach ($r['decisoes'] as $d) {
            $this->line(sprintf('%s  cliente %s  %s%s', $d['order_sn'], $d['buyer'] ?? '-', $d['decisao'], isset($d['detalhe']) ? '  ('.$d['detalhe'].')' : ''));
        }
        $this->info(count($r['decisoes']).' pedido(s) avaliados.');

        return $r['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
