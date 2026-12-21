<?php

namespace App\Console\Commands;

use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\CanonicoDeExpedicao;
use App\Modules\Catalog\Support\SkuDeExpedicao;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Carga da auditoria de SKU de 21/12/2026 (planilha
 * auditoria-sku-2026-12-21.xlsx). Três passos, nenhum apaga nem funde
 * cadastro:
 *
 *  1. Grupos de certeza alta: liga cada duplicado ao canônico
 *     (products.expedicao_produto_id). Confere o SKU de cada id antes; se
 *     mudou desde a auditoria, pula e avisa.
 *  2. --sugestoes: anúncios importados sozinhos que a regra automática liga
 *     com certeza (GTIN, nome igual, título de venda igual).
 *  3. SKU legível: canônico que ainda tem SKU automático de anúncio
 *     ("ML-MLB…", pedido #6111) e vendeu nos últimos 60 dias ganha
 *     sku_expedicao no padrão dos produtos antigos. O sku original fica.
 *
 * Grupos duvidosos ficam fora: o Lira confirma na planilha e liga pela tela
 * Produtos › SKU de expedição. Rodar de novo não muda nada (idempotente).
 *
 *   php artisan produtos:unificar-expedicao --seco
 *   php artisan produtos:unificar-expedicao --sugestoes
 */
class UnificarSkuExpedicao extends Command
{
    protected $signature = 'produtos:unificar-expedicao
        {--seco : Só mostra o que faria, não grava}
        {--sugestoes : Também liga os anúncios importados pela regra automática de certeza alta}
        {--sem-sku-legivel : Não gera sku_expedicao para SKU automático}';

    protected $description = 'Liga os cadastros duplicados do mesmo item físico ao canônico e dá SKU legível de expedição';

    /**
     * canônico => [sku do canônico, [duplicado => sku do duplicado], motivo]
     *
     * @var array<int, array{0: string, 1: array<int, string>, 2: string}>
     */
    public const GRUPOS = [
        185 => ['COZ-MAQ-LCK-SOR-0001', [804 => 'ML-MLB5458652675'], 'Máquina de algodão doce: anúncio ML importado sozinho'],
        212 => ['SHOPEE-58268198525', [225 => 'SHOPEE-58268198525-oQMV'], 'Aspirador/soprador 48V: mesmo anúncio Shopee, mesmo custo'],
        34 => ['RING-LIGTH-10-POLEGADAS-SOLO', [141 => 'ML-MLB7581738522', 211 => 'RING-LIGHT-10-ADS-VOLUME-20261004'], 'Ring light 10" com tripé 2,10 m, mesmo custo'],
        206 => ['BIK-ERG-MEC-00001', [791 => 'ML-MLB7718127820'], 'Bicicleta ergométrica mecânica: mesmo GTIN'],
        525 => ['ML-MLB7451221386', [528 => 'ML-MLB7451221386-DIp9', 799 => 'ML-MLB7451221386-j4B0', 809 => 'ML-MLB7451221386-8xKU'], 'Bicicleta magnética: mesmo anúncio ML MLB7451221386'],
        810 => ['SHOPEE-58221385186', [812 => 'SHOPEE-58221385186-hCIZ', 530 => 'SHOPEE-58221385186-wASb', 532 => 'SHOPEE-58221385186-5dgf'], 'Parafusadeira 18V: mesmo anúncio Shopee 58221385186'],
        805 => ['ML-MLB7217644920', [807 => 'ML-MLB7217644920-asdI'], 'Ring light RGB: mesmo anúncio ML MLB7217644920 (pedido #6111)'],
        262 => ['KIC-PF18V-2B-LEVE', [509 => 'KIC-PF18V-2B-FK'], 'Parafusadeira 18V leve: cópia FerraKora, mesmo nome interno e custo'],
        22 => ['MIN-SEM-SOP-PRE-0001', [87 => 'ML-MLB4991913207'], 'Mini soprador turbo: mesmo custo'],
        396 => ['265-KITFERRAMENT-93PCS', [736 => 'ML-MLB5455300843'], 'Kit ferramentas 93 peças com parafusadeira'],
        118 => ['CAM-DIN-TRX-KIC', [218 => 'SHOPEE-58219448684'], 'Caminhão dinossauro 3 em 1: mesmo custo'],
        55 => ['CAR-CAR-SAM-EPT-BRA-0002', [39 => 'CAR-CAR-SAM-EPT-BRA-0001'], 'Carregador Samsung 25W: SKU 0001/0002 do mesmo item'],
        45 => ['ORG-PIA-3EM1-INOX-PT', [37 => 'ORG-DIS-LCK-ABS-INOX-0001'], 'Dispenser inox 3 em 1: mesmo custo e NCM'],
        521 => ['KIT-PF48V-CHAVEHIDR8EM1', [524 => 'KIT-PF48V-CHAVEHIDR8EM1-KZ'], 'Kit parafusadeira 48V + chave de pia: mesma composição'],
        194 => ['KIT-SEM-NAO-VER-0001', [508 => 'FK-KIT-MACACO-ELET-5T'], 'Kit macaco elétrico 4 em 1: cópia FerraKora, mesmo custo'],
    ];

    public function handle(CanonicoDeExpedicao $canonicos, SkuDeExpedicao $skus): int
    {
        $seco = (bool) $this->option('seco');
        $ligados = $this->grupos($seco);

        if ($this->option('sugestoes')) {
            $ligados += $this->sugestoes($canonicos, $seco);
        }

        $legiveis = $this->option('sem-sku-legivel') ? 0 : $this->skusLegiveis($skus, $seco);

        $this->info(sprintf('%d cadastro(s) %s ao canônico, %d SKU(s) legível(is) %s.',
            $ligados, $seco ? 'seriam ligados' : 'ligados', $legiveis, $seco ? 'seriam criados (seco, nada gravado)' : 'criados'));

        return self::SUCCESS;
    }

    private function grupos(bool $seco): int
    {
        $linhas = [];
        $ligados = 0;

        foreach (self::GRUPOS as $canonicoId => [$skuCanonico, $duplicados, $motivo]) {
            $canonico = Product::query()->find($canonicoId);
            if (! $canonico || $canonico->sku !== $skuCanonico) {
                $linhas[] = ["#{$canonicoId}", $skuCanonico, '—', '—', 'PULOU: canônico sumiu ou mudou de SKU'];

                continue;
            }

            foreach ($duplicados as $id => $sku) {
                $produto = Product::query()->find($id);
                $situacao = match (true) {
                    ! $produto => 'PULOU: duplicado não existe',
                    $produto->sku !== $sku => "PULOU: SKU mudou para {$produto->sku}",
                    (int) $produto->expedicao_produto_id === $canonicoId => 'já ligado',
                    $produto->expedicao_produto_id !== null => "PULOU: já ligado ao #{$produto->expedicao_produto_id}",
                    $produto->children()->exists() => 'PULOU: é pai de variações',
                    default => null,
                };

                if ($situacao === null) {
                    if (! $seco) {
                        $produto->forceFill(['expedicao_produto_id' => $canonicoId])->save();
                    }
                    $ligados++;
                    $situacao = $seco ? 'ligaria' : 'LIGADO';
                }

                $linhas[] = ["#{$canonicoId}", $skuCanonico, "#{$id}", $sku, $situacao];
            }
        }

        $this->table(['Canônico', 'SKU do canônico', 'Duplicado', 'SKU do anúncio', 'Situação'], $linhas);

        return $ligados;
    }

    /** Anúncios importados sozinhos (SKU automático) com certeza alta pela regra automática. */
    private function sugestoes(CanonicoDeExpedicao $canonicos, bool $seco): int
    {
        $linhas = [];
        $ligados = 0;
        $importados = Product::query()->whereNull('expedicao_produto_id')->orderBy('id')->get()
            ->filter(fn (Product $p) => SkuDeExpedicao::automatico($p->sku));

        foreach ($importados as $produto) {
            $achado = $canonicos->certeza($produto);
            if (! $achado) {
                continue;
            }
            if (! $seco) {
                $produto->forceFill(['expedicao_produto_id' => $achado['produto']->id])->save();
            }
            $ligados++;
            $linhas[] = ["#{$produto->id}", $produto->sku, "#{$achado['produto']->id}", $achado['produto']->sku, $achado['motivo']];
        }

        $this->table(['Anúncio', 'SKU do anúncio', 'Canônico', 'SKU do canônico', 'Por quê'], $linhas);

        return $ligados;
    }

    /** Canônico com SKU automático que vendeu em 60 dias ganha um SKU legível. */
    private function skusLegiveis(SkuDeExpedicao $skus, bool $seco): int
    {
        $vendidos = DB::table('order_items')->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('orders.created_at', '>=', now()->subDays(60))
            ->whereNotNull('order_items.product_id')
            ->distinct()->pluck('order_items.product_id');

        $candidatos = Product::query()
            ->with('produtoExpedicao')
            ->whereNull('sku_expedicao')
            ->where(fn ($q) => $q->whereIn('id', $vendidos)->orWhere('is_active', true))
            // No seco os grupos acima não foram gravados: os duplicados deles
            // não ganham SKU próprio (vão usar o do canônico).
            ->whereNotIn('id', collect(self::GRUPOS)->flatMap(fn ($g) => array_keys($g[1]))->all())
            ->orderBy('id')
            ->get()
            ->map(fn (Product $p) => $p->paraExpedicao())
            ->unique('id')
            ->filter(fn (Product $c) => $c->sku_expedicao === null && SkuDeExpedicao::automatico($c->sku));

        $linhas = [];
        $reservados = [];
        foreach ($candidatos as $canonico) {
            $novo = $skus->propor($canonico, $reservados);
            $reservados[] = $novo;
            if (! $seco) {
                $canonico->forceFill(['sku_expedicao' => $novo])->save();
            }
            $linhas[] = ["#{$canonico->id}", $canonico->sku, $novo, mb_substr((string) ($canonico->nome_interno ?: $canonico->name), 0, 60)];
        }

        $this->table(['Produto', 'SKU automático', 'SKU de expedição', 'Nome'], $linhas);

        return count($linhas);
    }
}
