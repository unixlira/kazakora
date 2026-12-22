<?php

namespace Tests\Feature\Magalu;

use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Marketplace\Drivers\MagaluDriver;
use App\Modules\Marketplace\Drivers\MarketplaceDriverManager;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MagaluDriverTest extends TestCase
{
    use RefreshDatabase;

    private function entrega(): array
    {
        $v = fn (int $c) => ['currency' => 'BRL', 'normalizer' => 100, 'total' => $c];

        return [
            'code' => 'LU-1592070115318988-1', 'id' => '72923cd6-c1e2-4fe6-a9b2-60c48fd03acc', 'status' => 'approved',
            'amounts' => $v(5597) + ['freight' => $v(0), 'discount' => $v(0)],
            'items' => [['quantity' => 1, 'unit_price' => ['normalizer' => 100, 'value' => 5597], 'info' => ['sku' => 'ELE-WEB-WEB-HD-PRE-0001', 'name' => 'Webcam Full HD']]],
            'shipping' => ['recipient' => ['document_number' => '12345678909', 'name' => 'Cliente Teste', 'address' => [
                'zipcode' => '40491585', 'street' => 'RUA A', 'number' => '658', 'district' => 'CENTRO', 'city' => 'SALVADOR', 'state' => 'BA', 'complement' => '1º andar', 'reference' => 'Perto da farmácia',
            ]]],
            'order' => ['code' => '1592070115318988', 'channel' => ['id' => 'Magalu-Mktplace']],
            'purchased_at' => '2026-12-04T09:32:29Z',
        ];
    }

    public function test_canal_magalu_registrado(): void
    {
        $this->assertInstanceOf(MagaluDriver::class, app(MarketplaceDriverManager::class)->driver(MarketplaceAccount::CHANNEL_MAGALU));
    }

    public function test_entrega_vira_pedido_pago_com_valores_em_reais(): void
    {
        $p = MagaluDriver::normalizar($this->entrega());

        $this->assertSame('1592070115318988', $p['external_order_id']);
        $this->assertSame('72923cd6-c1e2-4fe6-a9b2-60c48fd03acc', $p['external_shipment_id']);
        $this->assertSame(Order::STATUS_PAID, $p['status']);
        $this->assertSame(55.97, $p['total']);
        $this->assertSame(55.97, $p['items'][0]['unit_price']);
        $this->assertSame('ELE-WEB-WEB-HD-PRE-0001', $p['items'][0]['external_id']);
        $this->assertSame('12345678909', $p['buyer_document']);
        $this->assertSame('40491585', $p['shipping_zip']);
        $this->assertSame('1º andar - Ref: Perto da farmácia', $p['shipping_complement']);
        $this->assertSame('2026-12-04 06:32:29', $p['placed_at']->format('Y-m-d H:i:s'));
    }

    public function test_nota_autorizada_vai_para_a_entrega_na_magalu(): void
    {
        config(['services.magalu.client_id' => 'c', 'services.magalu.client_secret' => 's']);
        MarketplaceAccount::query()->create(['channel' => 'magalu', 'status' => 'connected', 'access_token' => 'tok', 'refresh_token' => 'r', 'token_expires_at' => now()->addHour()]);
        Storage::fake('local');
        Storage::disk('local')->put('nfe/x.xml', '<nfeProc><NFe><infNFe><emit><CNPJ>65604590000107</CNPJ></emit><total><ICMSTot><vNF>55.97</vNF></ICMSTot></total></infNFe></NFe></nfeProc>');

        Http::preventStrayRequests();
        Http::fake([
            'https://api.magalu.com/seller/v1/deliveries/72923cd6-c1e2-4fe6-a9b2-60c48fd03acc/invoices' => Http::response(['key' => 'K', 'status' => 'validating'], 201),
            'https://api.magalu.com/seller/v1/deliveries/*' => Http::response($this->entrega()),
            'https://api.magalu.com/seller/v1/deliveries?*' => Http::response(['results' => [$this->entrega()]]),
        ]);

        $order = new Order(['external_order_id' => '1592070115318988', 'total' => 55.97]);
        $invoice = new Invoice(['chave_acesso' => '3526'.str_repeat('1', 40), 'xml_path' => 'nfe/x.xml']);

        $r = app(MagaluDriver::class)->submitInvoice($order, $invoice);

        $this->assertSame('sent', $r['status']);
        Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/invoices') && $q['amount'] === 5597 && $q['issuer'] === '65604590000107'
            && $q['channel']['id'] === 'Magalu-Mktplace' && $q['key'] === '3526'.str_repeat('1', 40) && str_contains($q['xml'], '<vNF>55.97</vNF>'));
    }

    public function test_etiqueta_usa_o_uuid_do_canal_da_entrega(): void
    {
        MarketplaceAccount::query()->create(['channel' => 'magalu', 'status' => 'connected', 'access_token' => 'tok', 'refresh_token' => 'r', 'token_expires_at' => now()->addHour()]);
        $entrega = $this->entrega();
        $entrega['order']['channel']['id'] = '9fe0d853-732b-4e4a-a0b0-cff988ed043d';

        Http::preventStrayRequests();
        Http::fake([
            'https://api.magalu.com/seller/v1/logistics/shipping-labels' => Http::response(['label' => ['signed_url' => 'https://etq.magalu/x.pdf'], 'deliveries' => [['id' => $entrega['id'], 'tracking' => ['code' => 'SZ1BR']]]]),
            'https://api.magalu.com/seller/v1/deliveries?*' => Http::response(['results' => [$this->entrega()]]),
            'https://api.magalu.com/seller/v1/deliveries/*' => Http::response($entrega),
            'https://etq.magalu/x.pdf' => Http::response('%PDF-1.4', 200, ['Content-Type' => 'application/pdf']),
        ]);

        $order = new Order(['external_order_id' => '1592070115318988']);
        $r = app(MagaluDriver::class)->fetchLabel($order);

        $this->assertTrue($r['ready']);
        $this->assertSame('%PDF-1.4', $r['contents']);
        Http::assertSent(fn (Request $q) => str_ends_with($q->url(), '/shipping-labels') && $q['channel']['id'] === '9fe0d853-732b-4e4a-a0b0-cff988ed043d' && $q['deliveries'][0]['id'] === $entrega['id'] && $q['label']['format'] === 'pdf');
    }

    public function test_comissao_e_tarifa_fixa_vao_para_a_auditoria(): void
    {
        $v = fn (int $c) => ['currency' => 'BRL', 'normalizer' => 100, 'total' => $c];
        $entrega = $this->entrega();
        $entrega['amounts']['commission'] = $v(1007);
        $pedido = ['code' => '1592070115318988', 'deliveries' => [['id' => $entrega['id']]], 'amounts' => ['commission' => $v(1507)]];

        $n = MagaluDriver::normalizar($entrega, $pedido);

        $this->assertSame(15.07, $n['marketplace_fee']);
        $this->assertSame(10.07, $n['marketplace_fee_breakdown']['commission_fee']);
        $this->assertSame(5.0, $n['marketplace_fee_breakdown']['service_fee']);
        $this->assertNull($n['marketplace_fee_breakdown']['payout_amount']);

        $semPedido = MagaluDriver::normalizar($entrega);
        $this->assertSame(10.07, $semPedido['marketplace_fee']);
    }

    public function test_uf_vem_em_maiusculas_mesmo_que_a_magalu_mande_rs_minusculo(): void
    {
        $e = $this->entrega();
        $e['shipping']['recipient']['address']['state'] = ' Rs ';

        $this->assertSame('RS', MagaluDriver::normalizar($e)['shipping_state']);
    }
}
