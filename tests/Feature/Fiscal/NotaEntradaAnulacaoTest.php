<?php

namespace Tests\Feature\Fiscal;

use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Fiscal\Models\Company;
use App\Services\NFe\NFeXmlBuilderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Nota de entrada para anular NF-e emitida indevidamente (orientação do
 * contador em 07/12/2026: amostras do TikTok que saíram como venda). Entrada
 * (tpNF 0) referenciando a chave original, finalidade normal e CFOP 1949/2949
 * do item, sem ser trocado pelo 1202/2202 da devolução.
 */
class NotaEntradaAnulacaoTest extends TestCase
{
    use RefreshDatabase;

    private const CHAVE = '35261165604590000107550030000007821234567890';

    private function pedido(string $cfopItem, string $uf): Order
    {
        Http::fake(['servicodados.ibge.gov.br/*' => Http::response([['id' => 3550308, 'nome' => 'São Paulo'], ['id' => 3106200, 'nome' => 'Belo Horizonte']], 200)]);
        Company::create([
            'razao_social' => 'KazaKora Comércio Ltda', 'cnpj' => '12.345.678/0001-99', 'inscricao_estadual' => '158.571.233.113',
            'regime_tributario' => Company::REGIME_SIMPLES_NACIONAL, 'city' => 'São Paulo', 'state' => 'SP',
            'street' => 'Rua Teste', 'number' => '100', 'neighborhood' => 'Centro', 'zip' => '01000-000',
        ]);

        $order = Order::create([
            'status' => Order::STATUS_COMPLETED, 'origin' => Order::ORIGIN_MANUAL_INVOICE,
            'fiscal_operation_type' => 'sales_return', 'fiscal_finality' => 1,
            'fiscal_nature_operation' => 'Anulação de NF-e emitida indevidamente',
            'fiscal_referenced_nfe_key' => self::CHAVE,
            'buyer_document' => '123.456.789-09', 'shipping_name' => 'Criadora Teste', 'shipping_phone' => '',
            'shipping_zip' => '30000-000', 'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => $uf === 'SP' ? 'São Paulo' : 'Belo Horizonte', 'shipping_state' => $uf,
            'subtotal' => 52.90, 'shipping_cost' => 0, 'total' => 52.90,
        ]);
        $order->items()->create([
            'product_id' => null, 'product_name' => 'Ring Light 10 com Tripé', 'product_price' => 52.90, 'quantity' => 1, 'subtotal' => 52.90,
            'item_type' => OrderItem::TYPE_PRODUCT, 'ncm' => '94054200', 'cfop' => $cfopItem === '5102' ? '5102' : '1949',
            'cfop_outros_estados' => $cfopItem === '5102' ? '6102' : '2949',
            'icms_situacao_tributaria' => '102', 'pis_situacao_tributaria' => '08', 'cofins_situacao_tributaria' => '08',
        ]);

        return $order->fresh();
    }

    public function test_anulacao_mantem_o_cfop_de_entrada_do_item_e_referencia_a_chave(): void
    {
        $xml = app(NFeXmlBuilderService::class)->build($this->pedido('1949', 'MG'), 1)['xml'];

        $this->assertStringContainsString('<CFOP>2949</CFOP>', $xml);
        $this->assertStringContainsString('<tpNF>0</tpNF>', $xml);
        $this->assertStringContainsString('<finNFe>1</finNFe>', $xml);
        $this->assertStringContainsString('<refNFe>'.self::CHAVE.'</refNFe>', $xml);
        $this->assertStringContainsString('Anulação de NF-e emitida indevidamente', $xml);
    }

    public function test_devolucao_com_cfop_de_saida_continua_virando_1202_2202(): void
    {
        $xml = app(NFeXmlBuilderService::class)->build($this->pedido('5102', 'MG'), 1)['xml'];

        $this->assertStringContainsString('<CFOP>2202</CFOP>', $xml);
    }
}
