<?php

namespace Tests\Feature\Fiscal;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Fiscal\Models\NfeContingencia;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Fiscal\Services\InvoiceService;
use App\Services\NFe\NFeCertificateService;
use App\Services\NFe\NFeContingenciaService;
use App\Services\NFe\NFeDanfeService;
use App\Services\NFe\NFeStatusServico;
use App\Services\NFe\NFeToolsFactory;
use App\Services\NFe\NFeWebserviceService;
use App\Services\NFe\NFeXmlBuilderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use NFePHP\Common\Certificate;
use NFePHP\Common\Exception\SoapException;
use NFePHP\Common\Keys;
use NFePHP\NFe\Factories\Contingency;
use NFePHP\NFe\Tools;
use Tests\TestCase;

/**
 * Contingência SVC-AN (11/12/2026: SEFAZ-SP fora do ar desde 01:05, ~10
 * notas presas em `signed`). Toda a comunicação com a SEFAZ é falsa aqui.
 */
class NfeContingenciaSvcTest extends TestCase
{
    use RefreshDatabase;

    /** Nota 2-3154 montada normal (tpEmis 1, posição 35 da chave). */
    private const CHAVE_NORMAL = '35261065604590000107550020000031541965208610';

    /** A mesma série/número remontada em SVC-AN (tpEmis 6). */
    private const CHAVE_SVC = '35261265604590000107550020000031546965208614';

    private const MOTIVO = 'SEFAZ-SP fora do ar desde 01:05 de 11/12/2026';

    private function fakeStatus(?array $sp = null, ?array $svc = null): void
    {
        $status = Mockery::mock(NFeStatusServico::class);
        $sp ? $status->shouldReceive('sp')->andReturn($sp) : $status->shouldNotReceive('sp');
        $svc ? $status->shouldReceive('svcAn')->andReturn($svc) : $status->shouldNotReceive('svcAn');
        $this->app->instance(NFeStatusServico::class, $status);
    }

    private function contingencia(): NFeContingenciaService
    {
        return app(NFeContingenciaService::class);
    }

    private function ativarSemConsultar(): void
    {
        $this->fakeStatus();
        $this->contingencia()->ativar(self::MOTIVO, 'teste', false);
    }

    // ── Ativação automática ─────────────────────────────────────────────

    public function test_ativa_sozinha_depois_de_falhas_seguidas_por_10_min_com_a_svc_em_operacao(): void
    {
        config(['app.url' => 'https://kazakora.com']);
        $this->fakeStatus(svc: ['cStat' => '107', 'xMotivo' => 'Servico em Operacao']);
        $contingencia = $this->contingencia();

        $contingencia->registrarFalhaSp('Connection reset by peer');
        $contingencia->registrarFalhaSp('Connection reset by peer');
        $this->assertFalse($contingencia->ativa());
        $contingencia->verificar();
        $this->assertFalse($contingencia->ativa(), 'duas falhas não bastam');

        $contingencia->registrarFalhaSp('Servico indisponivel');
        $contingencia->verificar();
        $this->assertFalse($contingencia->ativa(), 'três falhas em menos de 10 min ainda não bastam');

        $this->travel(11)->minutes();
        $contingencia->verificar();

        $atual = $contingencia->atual();
        $this->assertNotNull($atual);
        $this->assertSame('SVCAN', $atual->tipo);
        $this->assertSame(6, $atual->tp_emis);
        $this->assertSame('automatico', $atual->ativada_por);
        $this->assertGreaterThanOrEqual(15, mb_strlen($atual->motivo));
        $this->assertDatabaseHas('admin_alertas', ['tipo' => 'nfe_contingencia', 'chave' => 'ativa']);
    }

    public function test_nao_ativa_sozinha_se_a_svc_nao_estiver_em_operacao(): void
    {
        config(['app.url' => 'https://kazakora.com']);
        $this->fakeStatus(svc: ['cStat' => '108', 'xMotivo' => 'Servico Paralisado Momentaneamente']);
        $contingencia = $this->contingencia();

        foreach (range(1, 3) as $i) {
            $contingencia->registrarFalhaSp('timeout');
        }
        $this->travel(11)->minutes();
        $contingencia->verificar();

        $this->assertFalse($contingencia->ativa());
    }

    public function test_sucesso_com_a_sefaz_sp_zera_as_falhas(): void
    {
        $this->fakeStatus();
        $contingencia = $this->contingencia();
        $contingencia->registrarFalhaSp('timeout');
        $contingencia->registrarFalhaSp('timeout');
        $contingencia->registrarSucessoSp();

        $this->assertNull($contingencia->falhasSp());
    }

    // ── Desativação ─────────────────────────────────────────────────────

    public function test_desativa_sozinha_quando_a_sefaz_sp_volta_a_responder_107(): void
    {
        $this->ativarSemConsultar();
        $this->fakeStatus(sp: ['cStat' => '107', 'xMotivo' => 'Servico em Operacao']);

        $this->contingencia()->verificar();

        $this->assertFalse($this->contingencia()->ativa());
        $this->assertSame('automatico', NfeContingencia::query()->first()->desativada_por);
        $this->assertDatabaseHas('admin_alertas', ['tipo' => 'nfe_contingencia', 'chave' => 'desativada']);
    }

    public function test_continua_ativa_enquanto_a_sefaz_sp_nao_responde(): void
    {
        $this->ativarSemConsultar();
        $status = Mockery::mock(NFeStatusServico::class);
        $status->shouldReceive('sp')->andThrow(new SoapException('Connection reset by peer'));
        $this->app->instance(NFeStatusServico::class, $status);

        $this->contingencia()->verificar();

        $this->assertTrue($this->contingencia()->ativa());
    }

    // ── Comando manual ──────────────────────────────────────────────────

    public function test_comando_manual_ativa_mostra_e_desativa(): void
    {
        $this->fakeStatus(svc: ['cStat' => '107', 'xMotivo' => 'Servico em Operacao']);

        $this->artisan('nfe:contingencia', ['acao' => 'ativar', '--motivo' => 'curto'])->assertFailed();
        $this->assertFalse($this->contingencia()->ativa());

        $this->artisan('nfe:contingencia', ['acao' => 'ativar', '--motivo' => self::MOTIVO])
            ->expectsOutputToContain('ATIVADA')
            ->assertSuccessful();
        $this->assertSame(self::MOTIVO, $this->contingencia()->atual()->motivo);
        $this->assertSame('manual', $this->contingencia()->atual()->ativada_por);

        $this->artisan('nfe:contingencia', ['acao' => 'status', '--sem-consultar' => true])
            ->expectsOutputToContain('CONTINGÊNCIA ATIVA: SVCAN (tpEmis 6)')
            ->assertSuccessful();

        $this->artisan('nfe:contingencia', ['acao' => 'desativar'])->assertSuccessful();
        $this->assertFalse($this->contingencia()->ativa());
    }

    public function test_comando_manual_nao_ativa_se_a_svc_nao_responder_107(): void
    {
        $this->fakeStatus(svc: ['cStat' => '109', 'xMotivo' => 'Servico Paralisado sem Previsao']);

        $this->artisan('nfe:contingencia', ['acao' => 'ativar', '--motivo' => self::MOTIVO])->assertFailed();

        $this->assertFalse($this->contingencia()->ativa());
    }

    // ── XML em contingência ─────────────────────────────────────────────

    private function pedidoComProduto(): Order
    {
        Http::fake(['servicodados.ibge.gov.br/*' => Http::response([['id' => 3550308, 'nome' => 'São Paulo']], 200)]);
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
        $product = Product::factory()->create(['name' => 'Produto Real', 'sku' => 'PROD-1', 'price' => 50]);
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
        $order = Order::create([
            'status' => Order::STATUS_COMPLETED,
            'origin' => Order::ORIGIN_MANUAL_INVOICE,
            'buyer_document' => '123.456.789-09',
            'shipping_name' => 'Cliente Teste',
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
        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => 50,
            'quantity' => 2,
            'subtotal' => 100,
        ]);

        return $order->fresh();
    }

    public function test_com_a_contingencia_ativa_o_xml_sai_com_tpemis_6_dhcont_xjust_e_a_chave_nova(): void
    {
        $order = $this->pedidoComProduto();

        $normal = app(NFeXmlBuilderService::class)->build($order, 3154, 2);
        $this->assertStringContainsString('<tpEmis>1</tpEmis>', $normal['xml']);
        $this->assertStringNotContainsString('<dhCont>', $normal['xml']);
        $this->assertSame('1', $normal['chave'][34]);

        $this->ativarSemConsultar();
        $desde = $this->contingencia()->atual()->desde->copy()->timezone('America/Sao_Paulo')->format('Y-m-d\TH:i:sP');

        $svc = app(NFeXmlBuilderService::class)->build($order->fresh(), 3154, 2);

        $this->assertStringContainsString('<tpEmis>6</tpEmis>', $svc['xml']);
        $this->assertStringContainsString("<dhCont>{$desde}</dhCont>", $svc['xml']);
        $this->assertStringContainsString('<xJust>'.self::MOTIVO.'</xJust>', $svc['xml']);
        $this->assertSame('6', $svc['chave'][34], 'tpEmis entra na chave de acesso');
        $this->assertSame('002', substr($svc['chave'], 22, 3));
        $this->assertSame('000003154', substr($svc['chave'], 25, 9));
        $this->assertStringContainsString('Id="NFe'.$svc['chave'].'"', $svc['xml']);
        $this->assertTrue(Keys::isValid($svc['chave']), 'dígito verificador recalculado');

        // Ordem do ide no XSD: dhCont/xJust logo depois de verProc.
        $this->assertMatchesRegularExpression('/<verProc>[^<]*<\/verProc><dhCont>[^<]+<\/dhCont><xJust>/', $svc['xml']);
    }

    // ── Reemissão das notas presas e a trava ────────────────────────────

    private function xmlSvc(): string
    {
        return '<NFe xmlns="http://www.portalfiscal.inf.br/nfe"><infNFe Id="NFe'.self::CHAVE_SVC.'" versao="4.00"><ide><nNF>3154</nNF><tpEmis>6</tpEmis>'
            .'<dhCont>2026-12-11T01:10:00-03:00</dhCont><xJust>'.self::MOTIVO.'</xJust></ide></infNFe>'
            .'<Signature xmlns="http://www.w3.org/2000/09/xmldsig#"><SignedInfo><Reference><DigestValue>Svc0RleIhvSw1BYDjgYRF8Hg7x0=</DigestValue></Reference></SignedInfo></Signature></NFe>';
    }

    private function autorizadaNaSvc(): string
    {
        return '<retEnviNFe xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00"><cStat>104</cStat><xMotivo>Lote processado</xMotivo>'
            .'<protNFe versao="4.00"><infProt><tpAmb>1</tpAmb><chNFe>'.self::CHAVE_SVC.'</chNFe><dhRecbto>2026-12-11T11:30:00-03:00</dhRecbto>'
            .'<nProt>891260000012345</nProt><digVal>Svc0RleIhvSw1BYDjgYRF8Hg7x0=</digVal><cStat>100</cStat><xMotivo>Autorizado o uso da NF-e</xMotivo></infProt></protNFe></retEnviNFe>';
    }

    /** Nota presa como as de 11/12: assinada, envio caiu no TLS, nada da SEFAZ-SP. */
    private function notaPresa(string $status = Invoice::STATUS_SIGNED, ?string $motivo = null, string $xmlGuardado = '<NFe><infNFe Id="NFe'.self::CHAVE_NORMAL.'"><ide><tpEmis>1</tpEmis></ide></infNFe></NFe>'): array
    {
        Storage::fake('local');
        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $order = Order::create([
            'user_id' => $user->id,
            'status' => Order::STATUS_PAID,
            'origin' => Order::ORIGIN_SHOPEE,
            'shipping_name' => 'Cliente',
            'shipping_phone' => '11999999999',
            'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X',
            'shipping_number' => '1',
            'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo',
            'shipping_state' => 'SP',
            'subtotal' => 100,
            'total' => 100,
        ]);

        $invoice = Invoice::create([
            'order_id' => $order->id,
            'status' => $status,
            'serie' => 2,
            'numero' => 3154,
            'ambiente' => config('nfe.ambiente'),
            'chave_acesso' => self::CHAVE_NORMAL,
            'xml_path' => "invoices/{$order->id}/nfe-".self::CHAVE_NORMAL.'.xml',
            'motivo_rejeicao' => $motivo,
        ]);
        Storage::disk('local')->put($invoice->xml_path, $xmlGuardado);
        Invoice::query()->whereKey($invoice->id)->update(['updated_at' => now()->subHour()]);

        $certificateService = Mockery::mock(NFeCertificateService::class);
        $certificateService->shouldReceive('isConfigured')->andReturn(true);
        $certificateService->shouldReceive('load')->andReturn(Mockery::mock(Certificate::class));
        $this->app->instance(NFeCertificateService::class, $certificateService);

        $danfe = Mockery::mock(NFeDanfeService::class);
        $danfe->shouldReceive('generate')->andReturn('%PDF');
        $this->app->instance(NFeDanfeService::class, $danfe);

        return [$order, $invoice->fresh()];
    }

    public function test_nota_presa_sem_resposta_da_sp_e_remontada_em_svc_com_o_mesmo_numero_e_autorizada(): void
    {
        [$order, $invoice] = $this->notaPresa();
        $xmlAntigo = Storage::disk('local')->get($invoice->xml_path);
        $this->ativarSemConsultar();

        $xmlBuilder = Mockery::mock(NFeXmlBuilderService::class);
        $xmlBuilder->shouldReceive('build')->once()->with(Mockery::any(), 3154, 2)->andReturn(['xml' => $this->xmlSvc(), 'chave' => self::CHAVE_SVC]);
        $this->app->instance(NFeXmlBuilderService::class, $xmlBuilder);

        $sefaz = Mockery::mock(NFeWebserviceService::class);
        $sefaz->shouldNotReceive('consultarChave'); // a SEFAZ-SP está fora
        $sefaz->shouldNotReceive('enviarESincronizar'); // nada vai para a SP
        $sefaz->shouldReceive('sign')->once()->andReturnUsing(fn ($xml) => $xml);
        $sefaz->shouldReceive('enviar')->once()->andReturn(['response' => $this->autorizadaNaSvc(), 'xml' => $this->xmlSvc()]);
        $this->app->instance(NFeWebserviceService::class, $sefaz);

        $result = app(InvoiceService::class)->issue($order->fresh());

        $this->assertSame(Invoice::STATUS_AUTHORIZED, $result->status);
        $this->assertSame(3154, (int) $result->numero);
        $this->assertSame(2, (int) $result->serie);
        $this->assertSame(self::CHAVE_SVC, $result->chave_acesso);
        $this->assertSame('891260000012345', $result->protocolo_autorizacao);
        $this->assertNotNull($result->danfe_path);
        $this->assertStringContainsString('<nProt>891260000012345</nProt>', Storage::disk('local')->get($result->xml_path));

        // XML antigo guardado para auditoria; o arquivo da chave antiga sai.
        $auditoria = Storage::disk('local')->files("invoices/{$order->id}/auditoria");
        $this->assertCount(1, $auditoria);
        $this->assertStringContainsString(self::CHAVE_NORMAL, $auditoria[0]);
        $this->assertSame($xmlAntigo, Storage::disk('local')->get($auditoria[0]));
        $this->assertFalse(Storage::disk('local')->exists($invoice->xml_path));
        $this->assertDatabaseCount('nfe_numeracao_ocorrencias', 0);
    }

    /** @return array<string, array{0: string, 1: ?string, 2: ?string}> */
    public static function notasComRespostaDaSp(): array
    {
        return [
            'enviada com resposta (sent)' => [Invoice::STATUS_SENT, null, null],
            'rejeitada pela SP' => [Invoice::STATUS_REJECTED, '778 - Rejeição: NCM inexistente', null],
            'pendente com resposta de lote da SP' => [Invoice::STATUS_PENDING, '656 - Rejeição: Consumo Indevido', null],
            'assinada com recibo no XML' => [Invoice::STATUS_SIGNED, null, '<retEnviNFe><nRec>351000123456789</nRec></retEnviNFe>'],
        ];
    }

    #[DataProvider('notasComRespostaDaSp')]
    public function test_trava_nao_reemite_nota_com_recibo_protocolo_ou_resposta_da_sp(string $status, ?string $motivo, ?string $xml): void
    {
        [$order, $invoice] = $xml !== null ? $this->notaPresa($status, $motivo, $xml) : $this->notaPresa($status, $motivo);
        $this->ativarSemConsultar();

        $xmlBuilder = Mockery::mock(NFeXmlBuilderService::class);
        $xmlBuilder->shouldNotReceive('build');
        $this->app->instance(NFeXmlBuilderService::class, $xmlBuilder);

        $sefaz = Mockery::mock(NFeWebserviceService::class);
        $sefaz->shouldNotReceive('sign', 'enviar', 'enviarESincronizar', 'consultarChave');
        $this->app->instance(NFeWebserviceService::class, $sefaz);

        $result = app(InvoiceService::class)->issue($order->fresh());

        $this->assertSame($status, $result->status);
        $this->assertSame(self::CHAVE_NORMAL, $result->chave_acesso);
        $this->assertSame([], Storage::disk('local')->allFiles("invoices/{$order->id}/auditoria"));
    }

    public function test_trava_tambem_segura_nota_com_protocolo(): void
    {
        [, $invoice] = $this->notaPresa();
        $invoice->update(['protocolo_autorizacao' => '135260000000001']);
        $this->ativarSemConsultar();

        $this->assertSame('já tem protocolo de autorização', app(InvoiceService::class)->motivoParaNaoReemitirEmContingencia($invoice->fresh()));
    }

    public function test_sem_contingencia_a_nota_presa_segue_o_fluxo_normal_de_consulta(): void
    {
        [$order] = $this->notaPresa();
        $this->fakeStatus();

        $sefaz = Mockery::mock(NFeWebserviceService::class);
        $sefaz->shouldReceive('consultarChave')->once()->andThrow(new SoapException('Connection reset by peer'));
        $sefaz->shouldNotReceive('enviar');
        $this->app->instance(NFeWebserviceService::class, $sefaz);

        $this->expectException(SoapException::class);
        app(InvoiceService::class)->issue($order->fresh());
    }

    public function test_retry_stuck_simular_mostra_o_que_seria_remontado_e_o_que_a_trava_segura(): void
    {
        [$order] = $this->notaPresa();
        $outro = $this->outroPedidoComNotaEnviada();
        $this->ativarSemConsultar();

        $sefaz = Mockery::mock(NFeWebserviceService::class);
        $sefaz->shouldNotReceive('sign', 'enviar', 'enviarESincronizar', 'consultarChave');
        $this->app->instance(NFeWebserviceService::class, $sefaz);

        $this->artisan('nfe:retry-stuck', ['--simular' => true])
            ->expectsOutputToContain("#{$order->id} (shopee) série 2 nº 3154 signed -> REMONTA em SVC-AN")
            ->expectsOutputToContain("#{$outro->id} (shopee) série 2 nº 3155 sent -> NÃO reemite")
            ->assertSuccessful();

        $this->assertSame(Invoice::STATUS_SIGNED, $order->fresh()->invoice->status);
    }

    private function outroPedidoComNotaEnviada(): Order
    {
        $order = Order::create([
            'user_id' => User::factory()->create(['role' => User::ROLE_CUSTOMER])->id,
            'status' => Order::STATUS_PAID,
            'origin' => Order::ORIGIN_SHOPEE,
            'shipping_name' => 'Cliente 2',
            'shipping_phone' => '11999999999',
            'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X',
            'shipping_number' => '1',
            'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo',
            'shipping_state' => 'SP',
            'subtotal' => 100,
            'total' => 100,
        ]);
        Invoice::create([
            'order_id' => $order->id,
            'status' => Invoice::STATUS_SENT,
            'serie' => 2,
            'numero' => 3155,
            'ambiente' => config('nfe.ambiente'),
            'chave_acesso' => '35261065604590000107550020000031551965208610',
        ]);

        return $order;
    }

    // ── Roteamento na sped-nfe ──────────────────────────────────────────

    public function test_nota_com_tpemis_6_vai_para_a_svc_an_e_falha_na_sp_conta_para_a_ativacao(): void
    {
        $this->fakeStatus();
        $certificado = Mockery::mock(Certificate::class);

        $toolsSvc = Mockery::mock(Tools::class);
        $toolsSvc->shouldReceive('sefazEnviaLote')->once()->andReturn($this->autorizadaNaSvc());
        $toolsSp = Mockery::mock(Tools::class);
        $toolsSp->shouldReceive('sefazEnviaLote')->once()->andThrow(new SoapException('Connection reset by peer'));
        $toolsConsulta = Mockery::mock(Tools::class);
        $toolsConsulta->shouldReceive('sefazConsultaChave')->once()->with(self::CHAVE_SVC)->andReturn('<ok/>');

        $factory = Mockery::mock(NFeToolsFactory::class);
        $factory->shouldReceive('make')->once()
            ->with($certificado, Mockery::on(fn ($c) => $c instanceof Contingency && $c->type === 'SVCAN' && (int) $c->tpEmis === 6
                && $c->motive === self::MOTIVO && $c->timestamp === strtotime('2026-12-11T01:10:00-03:00')))
            ->andReturn($toolsSvc);
        $factory->shouldReceive('make')->once()->with($certificado, null)->andReturn($toolsSp);
        $factory->shouldReceive('make')->once()->with($certificado, Mockery::on(fn ($c) => $c instanceof Contingency && $c->type === 'SVCAN'))->andReturn($toolsConsulta);
        $this->app->instance(NFeToolsFactory::class, $factory);

        $ws = app(NFeWebserviceService::class);

        $this->assertSame($this->autorizadaNaSvc(), $ws->enviar($this->xmlSvc(), 1, $certificado)['response']);
        $this->assertNull($this->contingencia()->falhasSp(), 'envio pela SVC não mexe no contador da SP');

        try {
            $ws->enviarESincronizar('<NFe><infNFe><ide><tpEmis>1</tpEmis></ide></infNFe></NFe>', 2, $certificado);
            $this->fail('Esperava a falha de comunicação.');
        } catch (SoapException) {
        }
        $this->assertSame(1, $this->contingencia()->falhasSp()['n']);

        $this->assertSame('<ok/>', $ws->consultarChave(self::CHAVE_SVC, $certificado));
    }
}
