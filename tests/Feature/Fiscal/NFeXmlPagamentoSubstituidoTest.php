<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Services\NFe\NFeXmlBuilderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Rejeição 866 (02/12/2026, pedido #4957): o Pix vencido foi trocado por um
 * novo (pedidos:novo-pix); o antigo ficou cancelado e substituído, mas a nota
 * somava os dois pagamentos (vPag 186,18 numa nota de 93,09) e a SEFAZ recusou.
 */
class NFeXmlPagamentoSubstituidoTest extends TestCase
{
    use RefreshDatabase;

    public function test_pix_substituido_e_cancelado_nao_entra_no_pagamento_da_nota(): void
    {
        config(['nfe.ambiente' => 'producao']);

        Http::fake([
            'servicodados.ibge.gov.br/*' => Http::response([
                ['id' => 3550308, 'nome' => 'São Paulo'],
            ], 200),
        ]);

        Company::create([
            'razao_social' => 'KazaKora Comércio Ltda',
            'cnpj' => '12.345.678/0001-99',
            'inscricao_estadual' => '158.571.233.113',
            'regime_tributario' => Company::REGIME_SIMPLES_NACIONAL,
            'city' => 'São Paulo',
            'state' => 'SP',
            'street' => 'Rua Teste',
            'number' => '100',
            'neighborhood' => 'Centro',
            'zip' => '01000-000',
        ]);


        $order = Order::create([
            'status' => Order::STATUS_PAID,
            'origin' => Order::ORIGIN_STORE,
            'buyer_document' => '52998224725',
            'shipping_name' => 'Regina Teste',
            'shipping_phone' => '11999999999',
            'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X',
            'shipping_number' => '1',
            'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo',
            'shipping_state' => 'SP',
            'subtotal' => 100,
            'shipping_cost' => 0,
            'total' => 100,
        ]);

        $product = Product::factory()->create(['name' => 'Produto Real', 'sku' => 'PROD-1', 'price' => 100]);
        ProductFiscalData::create([
            'product_id' => $product->id,
            'ncm' => '12345678',
            'cfop' => '5102',
            'cfop_outros_estados' => '6108',
            'origem' => 0,
            'unidade_tributavel' => 'UN',
            'icms_situacao_tributaria' => '102',
            'pis_situacao_tributaria' => '07',
            'cofins_situacao_tributaria' => '07',
        ]);

        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => 100,
            'quantity' => 1,
            'subtotal' => 100,
        ]);

        Payment::create(['order_id' => $order->id, 'provider' => 'mercadopago', 'method_type' => 'pix', 'amount' => 100, 'status' => 'canceled', 'substituido_em' => now()]);
        Payment::create(['order_id' => $order->id, 'provider' => 'mercadopago', 'method_type' => 'pix', 'amount' => 100, 'status' => 'captured']);

        $result = app(NFeXmlBuilderService::class)->build($order->fresh(), 1);

        $this->assertSame(1, substr_count($result['xml'], '<detPag>'));
        $this->assertMatchesRegularExpression('#<detPag>.*?<tPag>17</tPag>.*?<vPag>100\.00</vPag>.*?</detPag>#s', $result['xml']);
    }
}
