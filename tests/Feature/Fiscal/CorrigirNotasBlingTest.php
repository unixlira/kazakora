<?php

namespace Tests\Feature\Fiscal;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\ProductChannelListing;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** bling:corrigir-notas (2026-10-11): CFOP 6108 → 6102 e NCM do cadastro. */
class CorrigirNotasBlingTest extends TestCase
{
    use RefreshDatabase;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        config(['services.bling.api_base_url' => 'https://api.bling.test/Api/v3', 'services.bling.auto_send_nfe' => true]);
        MarketplaceAccount::create([
            'channel' => MarketplaceAccount::CHANNEL_BLING, 'status' => MarketplaceAccount::STATUS_CONNECTED,
            'access_token' => 't', 'refresh_token' => 'r', 'token_expires_at' => now()->addHour(),
            'metadata' => ['tiktok_loja_id' => 206277670],
        ]);
        Company::create(['razao_social' => 'Kazakora', 'cnpj' => '65604590000107', 'regime_tributario' => 'simples_nacional',
            'zip' => '01000-000', 'street' => 'Rua X', 'number' => '1', 'neighborhood' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP']);
        $produto = Product::factory()->create(['sku' => 'NIV-1']);
        ProductFiscalData::create(['product_id' => $produto->id, 'ncm' => '90153000', 'cfop' => '5102', 'cfop_outros_estados' => '6102', 'origem' => 2]);
        ProductChannelListing::create(['product_id' => $produto->id, 'channel' => Order::ORIGIN_TIKTOK_SHOP, 'is_enabled' => true,
            'status' => ProductChannelListing::STATUS_PUBLISHED, 'external_id' => 'NIV-1']);
        $this->order = Order::create([
            'user_id' => User::factory()->create()->id, 'status' => Order::STATUS_PAID, 'origin' => Order::ORIGIN_TIKTOK_SHOP,
            'external_order_id' => 'TK9', 'shipping_name' => 'C', 'shipping_phone' => '1', 'shipping_zip' => '59000000',
            'shipping_street' => 'R', 'shipping_number' => '1', 'shipping_neighborhood' => 'B', 'shipping_city' => 'Natal',
            'shipping_state' => 'RN', 'subtotal' => 97, 'total' => 97,
        ]);
        Invoice::create(['order_id' => $this->order->id, 'serie' => 3, 'numero' => 468, 'status' => Invoice::STATUS_PENDING,
            'origem' => Invoice::ORIGEM_PEDIDO, 'ambiente' => Invoice::AMBIENTE_PRODUCAO]);
    }

    private function fake(): void
    {
        Http::fake([
            '*/pedidos/vendas/9' => Http::response(['data' => ['id' => 9, 'numeroLoja' => 'TK9', 'notaFiscal' => ['id' => 468]]]),
            '*/pedidos/vendas?*' => Http::response(['data' => [['id' => 9, 'numeroLoja' => 'TK9']]]),
            '*/nfe/468/enviar' => Http::response(['data' => []]),
            '*/nfe/468' => function (Request $r) {
                if ($r->method() === 'PUT') {
                    return Http::response(['data' => ['id' => 468]]);
                }

                return Http::response(['data' => ['id' => 468, 'serie' => '3', 'numero' => '000468', 'situacao' => 1, 'chaveAcesso' => '',
                    'itens' => [['codigo' => 'NIV-1', 'cfop' => '6108', 'classificacaoFiscal' => '', 'origem' => 0]]]]);
            },
        ]);
    }

    public function test_simulacao_nao_escreve_no_bling(): void
    {
        $this->fake();

        $this->artisan('bling:corrigir-notas')->expectsOutputToContain('cfop: 6108 → 6102')->assertSuccessful();

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT' || str_contains($r->url(), '/enviar'));
    }

    public function test_aplicar_corrige_cfop_ncm_origem_sem_enviar(): void
    {
        $this->fake();

        $this->artisan('bling:corrigir-notas', ['--aplicar' => true])->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
            && $r['itens'][0]['cfop'] === '6102' && $r['itens'][0]['classificacaoFiscal'] === '9015.30.00' && $r['itens'][0]['origem'] === 2
            && $r['numero'] === '000468' && $r['serie'] === '3' && ! isset($r['situacao'])
            && $r['naturezaOperacao']['id'] === 15110696182);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/enviar'));
    }

    public function test_uf_da_nota_manda_no_cfop(): void
    {
        // Pedido diz RN, mas a nota vai para SP (mesma UF da empresa): 5102.
        Http::fake([
            '*/pedidos/vendas/9' => Http::response(['data' => ['id' => 9, 'numeroLoja' => 'TK9', 'notaFiscal' => ['id' => 468]]]),
            '*/pedidos/vendas?*' => Http::response(['data' => [['id' => 9, 'numeroLoja' => 'TK9']]]),
            '*/nfe/468' => fn (Request $r) => $r->method() === 'PUT'
                ? Http::response(['data' => ['id' => 468]])
                : Http::response(['data' => ['id' => 468, 'serie' => '3', 'numero' => '000468', 'situacao' => 4,
                    'contato' => ['endereco' => ['uf' => 'SP']],
                    'itens' => [['codigo' => 'NIV-1', 'cfop' => '6108', 'classificacaoFiscal' => '9015.30.00', 'origem' => 2]]]]),
        ]);

        $this->artisan('bling:corrigir-notas', ['--aplicar' => true])->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['itens'][0]['cfop'] === '5102');
    }

    public function test_pula_serie_2_e_pedido_zerado(): void
    {
        $this->fake();
        $this->order->invoice->update(['serie' => 2]);
        $this->artisan('bling:corrigir-notas', [$this->order->id, '--aplicar' => true, '--enviar' => true])->assertSuccessful();

        $this->order->invoice->update(['serie' => 3]);
        $this->order->update(['total' => 0]);
        $this->artisan('bling:corrigir-notas', [$this->order->id, '--aplicar' => true, '--enviar' => true])->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_nota_sai_pelo_valor_pago(): void
    {
        // Item R$ 85 cheio, cliente pagou R$ 47,90 (cupom do TikTok).
        Http::fake([
            '*/pedidos/vendas/9' => Http::response(['data' => ['id' => 9, 'numeroLoja' => 'TK9', 'notaFiscal' => ['id' => 468]]]),
            '*/pedidos/vendas?*' => Http::response(['data' => [['id' => 9, 'numeroLoja' => 'TK9']]]),
            '*/nfe/468' => fn (Request $r) => $r->method() === 'PUT'
                ? Http::response(['data' => ['id' => 468]])
                : Http::response(['data' => ['id' => 468, 'serie' => '3', 'numero' => '000468', 'situacao' => 1, 'valorFrete' => 0,
                    'parcelas' => [['valor' => 47.9]],
                    'itens' => [['codigo' => 'NIV-1', 'quantidade' => 2, 'valor' => 42.5, 'valorTotal' => 85, 'cfop' => '6102', 'classificacaoFiscal' => '9015.30.00', 'origem' => 2]]]]),
        ]);

        $this->artisan('bling:corrigir-notas', ['--aplicar' => true])->assertSuccessful();

        Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
            && $r['itens'][0]['valorTotal'] == 47.9 && $r['itens'][0]['valor'] == 23.95);
    }

    /** 2026-10-11: o registro dizia série 3, mas o XML série 2 autorizado estava guardado — 35 notas em dobro. */
    public function test_xml_serie_2_autorizado_bloqueia_mesmo_com_registro_sobrescrito(): void
    {
        $this->fake();
        Storage::disk('local')->put("invoices/{$this->order->id}/nfe-35260965604590000107550020000021701030900286.xml", '<nfeProc><cStat>100</cStat></nfeProc>');

        $this->artisan('bling:corrigir-notas', [$this->order->id, '--aplicar' => true, '--enviar' => true])->assertSuccessful();
        app(\App\Services\Bling\BlingInvoiceImporter::class)->syncForOrder($this->order->fresh());

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT' || str_contains($r->url(), '/enviar'));
        $this->assertSame(3, (int) $this->order->invoice->fresh()->serie, 'o registro não é sobrescrito de novo');
    }

    public function test_nao_mexe_em_pedido_com_nota_autorizada(): void
    {
        $this->fake();
        $this->order->invoice->update(['status' => Invoice::STATUS_AUTHORIZED, 'serie' => 2]);

        $this->artisan('bling:corrigir-notas', [$this->order->id, '--aplicar' => true, '--enviar' => true])->assertSuccessful();

        Http::assertNothingSent();
    }

    /** 2026-12-31: a máquina de algodão doce sai do TikTok com um código por voltagem, que não está no cadastro. */
    public function test_codigo_de_variacao_fora_do_cadastro_usa_o_produto_do_pedido(): void
    {
        $this->fake();
        $produto = Product::query()->where('sku', 'NIV-1')->firstOrFail();
        ProductChannelListing::query()->update(['external_id' => 'OUTRO']);
        $produto->update(['sku' => 'OUTRO']);
        $item = $this->order->items()->create(['product_id' => $produto->id, 'external_item_id' => 'NIV-1', 'product_name' => 'Nível a laser', 'product_price' => 97, 'quantity' => 1, 'subtotal' => 97]);
        $this->artisan('bling:corrigir-notas')->expectsOutputToContain('9015.30.00')->assertSuccessful();

        // Item solto: vale o produto das outras vendas do mesmo anúncio.
        $outro = $this->order->replicate()->fill(['external_order_id' => 'TK8']);
        $outro->save();
        $outro->items()->create(['product_id' => $produto->id, 'external_item_id' => 'NIV-2', 'product_name' => 'Nível a laser', 'product_price' => 97, 'quantity' => 1, 'subtotal' => 97]);
        $item->update(['product_id' => null]);
        $this->artisan('bling:corrigir-notas')->expectsOutputToContain('9015.30.00')->assertSuccessful();

        // Dois produtos com o mesmo nome: não adivinha.
        $outro->items()->create(['product_id' => Product::factory()->create()->id, 'external_item_id' => 'NIV-3', 'product_name' => 'Nível a laser', 'product_price' => 97, 'quantity' => 1, 'subtotal' => 97]);
        $this->artisan('bling:corrigir-notas')->expectsOutputToContain('sem NCM no nosso cadastro')->assertSuccessful();
    }

    /** 2026-12-31, #6521: etiqueta do TikTok já baixada = nota série 6 já existe. */
    public function test_etiqueta_ja_baixada_nao_transmite_a_nota_do_bling(): void
    {
        $this->fake();
        \App\Modules\Marketplace\Models\ChannelShipment::forceCreate(['order_id' => $this->order->id, 'channel' => Order::ORIGIN_TIKTOK_SHOP, 'status' => 'label_ready', 'label_path' => 'labels/1/etiqueta.pdf']);

        app(\App\Services\Bling\BlingInvoiceImporter::class)->syncForOrder($this->order->fresh());

        Http::assertNotSent(fn (Request $r) => $r->method() === 'PUT' || str_contains($r->url(), '/enviar'));
    }

    /** O vínculo feito no KoraSync vale para os próximos pedidos, mesmo com outro código do canal já no produto. */
    public function test_vinculo_no_korasync_guarda_o_codigo_extra(): void
    {
        config(['services.print_agent.token' => 'tk']);
        $produto = Product::query()->where('sku', 'NIV-1')->firstOrFail();
        $item = $this->order->items()->create(['external_item_id' => 'NIV-220V', 'product_name' => 'Nível', 'product_price' => 97, 'quantity' => 1, 'subtotal' => 97]);

        $this->withToken('tk')->postJson("/api/print-agent/dashboard/queue/{$this->order->id}/itens/{$item->id}/vincular", ['product_id' => $produto->id])->assertOk();

        $this->assertSame($produto->id, \App\Modules\Marketplace\Models\MarketplaceSkuAlias::produto(Order::ORIGIN_TIKTOK_SHOP, 'NIV-220V')?->id);
    }
}
