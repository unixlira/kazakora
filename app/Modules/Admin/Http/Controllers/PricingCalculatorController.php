<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Models\Product;
use App\Modules\Fiscal\Models\ProductFiscalData;
use Inertia\Inertia;
use Inertia\Response;

class PricingCalculatorController extends Controller
{
    /**
     * Calculadora de precificação por marketplace — tela sem persistência
     * própria (as taxas por canal vivem em `resources/js/Shared/marketplaceFees.js`
     * e as da Magalu em `resources/js/Shared/magaluPricing.js`, já que mudam
     * com frequência e a fonte de verdade é a documentação de cada
     * marketplace, não o banco). Entrega a lista de produtos reais para
     * preencher custo, peso (frete da Magalu) e categoria (tarifa da Magalu)
     * a partir de um produto existente, e a alíquota do DAS da loja.
     */
    public function index(): Response
    {
        $produtos = Product::query()
            ->with(['category:id,name', 'fiscalData:id,product_id,peso_bruto,altura_cm,largura_cm,profundidade_cm'])
            ->orderBy('name')
            ->get(['id', 'name', 'sku', 'price', 'cost_price', 'category_id']);

        return Inertia::render('Admin/PricingCalculator/Index', [
            'products' => $produtos->map(fn (Product $p) => [
                'id' => $p->id,
                'name' => $p->name,
                'sku' => $p->sku,
                'price' => $p->price,
                'cost_price' => $p->cost_price,
                'category' => $p->category?->name,
                'peso_kg' => self::pesoParaFrete($p->fiscalData),
            ])->values(),
            // DAS do Simples (LOJA_SIMPLES_ALIQUOTA, 4% desde 03/12/2026).
            'aliquotaImposto' => (float) config('loja.simples.aliquota'),
        ]);
    }

    /**
     * Peso que a Magalu usa na coparticipação: o maior entre o real e o
     * cubado (C x L x A / 6000, em cm). Null quando o produto não tem medida.
     */
    public static function pesoParaFrete(?ProductFiscalData $fiscal): ?float
    {
        if (! $fiscal) {
            return null;
        }

        $real = (float) $fiscal->peso_bruto;
        $cubado = ((float) $fiscal->altura_cm) * ((float) $fiscal->largura_cm) * ((float) $fiscal->profundidade_cm) / 6000;
        $peso = max($real, $cubado);

        return $peso > 0 ? round($peso, 3) : null;
    }
}
