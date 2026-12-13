<?php

namespace Tests\Feature\Checkout;

use App\Models\MelhorEnvioToken;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\TabelaFreteLocalidades;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Operacional\Models\ShippingMethod;
use App\Services\MercadoPago\MercadoPagoPaymentService;
use App\Support\FreteProvedor;
use App\Support\PaymentGateway;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * TURBO pelo preço de verdade (pedido #5543, 11/12/2026): o Power Bank (preço
 * fixo, frete grátis pago pela loja) foi para Fortaleza com TURBO a R$ 7,84,
 * a conta da frete_tabela de 09/11 (LATAM R$ 27,03 − Jadlog R$ 19,19). A LATAM
 * não se compra mais desde 29/11 e a etiqueta saiu pelo Correios SEDEX a
 * R$ 52,37; o grátis mais barato para o pacote real era a Jadlog a R$ 17,56.
 *
 * Regra: o cliente paga o serviço da etiqueta do TURBO menos o frete grátis
 * que a loja pagaria; tabela velha cota de novo, ao vivo; API fora do ar nunca
 * cobra menos que o SEDEX de segurança.
 */
class TurboPrecoRealTest extends TestCase
{
    use RefreshDatabase;

    private const ME = 'https://me.test/api/v2';

    private const CEP = '60120-021';

    private bool $meFora = false;

    private ShippingMethod $frete;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Mail::fake();
        PaymentGateway::setActive(PaymentGateway::MERCADOPAGO);
        $this->frete = ShippingMethod::factory()->create(['price' => 0, 'is_active' => true]);

        config([
            'frete_embutido.ativo' => true,
            'frete_embutido.fixo_na_navegacao' => false,
            'services.melhorenvio.api_base_url' => self::ME,
            'services.melhorenvio.token_url' => 'https://me.test/oauth/token',
        ]);
        Company::create([
            'razao_social' => 'Kazakora Comércio Ltda', 'nome_fantasia' => 'KazaKora', 'cnpj' => '65604590000107',
            'regime_tributario' => Company::REGIME_SIMPLES_NACIONAL, 'phone' => '(11) 91234-5678', 'email' => 'contato@kazakora.com',
            'zip' => '03187-040', 'street' => 'Rua da Loja', 'number' => '100', 'neighborhood' => 'Mooca', 'city' => 'São Paulo', 'state' => 'SP',
        ]);
        MelhorEnvioToken::create([
            'account_label' => 'KazaKora ME', 'access_token' => 'acesso', 'refresh_token' => 'r1',
            'token_expires_at' => now()->addDays(20), 'scopes' => [],
        ]);
        FreteProvedor::ativar(FreteProvedor::MELHOR_ENVIO);

        // Fortaleza: localidade com a faixa de CEP do município.
        $id = DB::table('frete_localidades')->insertGetId([
            'numero_correios' => 6001, 'uf' => 'CE', 'nome' => 'Fortaleza', 'nome_normalizado' => 'fortaleza', 'tipo' => 'M',
            'cep' => null, 'cep_cotacao' => '60000001', 'cep_herdado' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('frete_localidade_faixas')->insert(['frete_localidade_id' => $id, 'cep_inicial' => '60000001', 'cep_final' => '61999999']);

        // Cotação de hoje (11/12) no Melhor Envio para o pacote real de 80 g, 16 x 11 x 8.
        Http::fake(function (Request $request) {
            // Só o Melhor Envio: o resto (ViaCEP) segue a resposta padrão do fake.
            if (! str_contains($request->url(), '/me/shipment/calculate')) {
                return null;
            }
            if ($this->meFora) {
                return Http::response(['message' => 'Server Error'], 500);
            }

            return Http::response([
                ['id' => 1, 'name' => 'PAC', 'price' => '23.44', 'delivery_time' => 8, 'company' => ['name' => 'Correios']],
                ['id' => 2, 'name' => 'SEDEX', 'price' => '52.37', 'delivery_time' => 3, 'company' => ['name' => 'Correios']],
                // Exige agência: não se compra pela API, fica fora (CotacaoMelhorEnvio::SERVICOS_EXIGEM_AGENCIA).
                ['id' => 12, 'name' => 'éFácil', 'price' => '27.71', 'delivery_time' => 4, 'company' => ['name' => 'LATAM Cargo']],
                ['id' => 27, 'name' => '.Package Centralizado', 'price' => '17.56', 'delivery_time' => 9, 'company' => ['name' => 'Jadlog']],
                ['id' => 33, 'name' => 'Standard', 'price' => '19.38', 'delivery_time' => 8, 'company' => ['name' => 'JeT']],
            ]);
        });
    }

    /** Linha da tabela de Fortaleza (categoria pequena) com a cotação de 09/11 do pedido #5543. */
    private function tabela(\DateTimeInterface $cotadoEm, float $pac = 19.19, float $sedex = 27.03, array $categorias = ['pequena']): void
    {
        foreach ($categorias as $categoria) {
            DB::table('frete_tabela')->insert([
                'cep_destino' => '60000001', 'categoria' => $categoria,
                'categoria_versao' => (int) DB::table('frete_categorias_pacote')->where('chave', $categoria)->value('versao'),
                'cep_origem' => '03187040', 'provedor' => FreteProvedor::MELHOR_ENVIO,
                'pac_preco' => $pac, 'pac_prazo' => 8, 'pac_servico' => 'Jadlog Package Centralizado',
                'sedex_preco' => $sedex, 'sedex_prazo' => 2, 'sedex_servico' => 'LATAM Cargo éFácil',
                'erro' => null, 'cotado_em' => $cotadoEm, 'created_at' => $cotadoEm, 'updated_at' => $cotadoEm,
            ]);
        }
    }

    private function powerBank(bool $precoFixo = true): Product
    {
        $produto = Product::factory()->create(['price' => 69.90, 'stock' => 10, 'is_active' => true, 'categoria_frete' => 'pequena']);
        ProductFiscalData::create([
            'product_id' => $produto->id, 'ncm' => '85076000', 'cfop' => '5102', 'cfop_outros_estados' => '6102', 'origem' => 2,
            'peso_bruto' => 0.080, 'peso_liquido' => 0.080, 'altura_cm' => 8, 'largura_cm' => 5, 'profundidade_cm' => 2.5, 'formato_embalagem' => 'caixa',
        ]);
        if ($precoFixo) {
            config(['frete_embutido.produtos_sem_frete' => [$produto->id]]);
        }

        return $produto;
    }

    private function cotacoesNoMelhorEnvio(): int
    {
        return Http::recorded(fn (Request $r) => str_contains($r->url(), '/me/shipment/calculate'))->count();
    }

    private function fecharPedidoComTurbo(): Order
    {
        $this->mock(MercadoPagoPaymentService::class, function ($mock) {
            $mock->shouldReceive('isConfigured')->andReturn(true);
            $mock->shouldReceive('createPixPayment')->once()->andReturn([
                'id' => 5543, 'status' => 'pending',
                'point_of_interaction' => ['transaction_data' => ['qr_code' => 'pix', 'qr_code_base64' => 'abc']],
            ]);
        });

        $this->postJson('/finalizacao/entrega', [
            'shipping_method_id' => $this->frete->id,
            'turbo' => true,
            'guest' => ['name' => 'Maria Cliente', 'email' => 'maria@exemplo.com', 'cpf' => '123.456.789-09', 'phone' => '(85) 99999-0000'],
            'new_address' => [
                'recipient_name' => 'Maria Cliente', 'phone' => '(85) 99999-0000', 'zip' => self::CEP,
                'street' => 'Rua A', 'number' => '20', 'neighborhood' => 'Centro', 'city' => 'Fortaleza', 'state' => 'CE',
            ],
        ])->assertOk();
        $this->post('/finalizacao/pagamento', ['payment_method' => 'pix', 'split' => false, 'terms_accepted' => true])->assertOk();

        return Order::with('items')->firstOrFail();
    }

    public function test_preco_fixo_com_tabela_velha_cobra_o_sedex_real_menos_o_gratis_que_a_loja_pagaria(): void
    {
        $this->tabela(now()->subDays(32));
        $produto = $this->powerBank();
        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]);

        // Antes: 27,03 − 19,19 = 7,84. Agora: Correios SEDEX 52,37 − Jadlog 17,56 (LATAM fora).
        $this->getJson('/finalizacao/entrega-gratis?cep=60120021')
            ->assertOk()
            ->assertJsonPath('subtotal', 69.9)
            ->assertJsonPath('turbo.preco', 34.81)
            ->assertJsonPath('turbo.prazo', 3)
            ->assertJsonPath('turbo.dias_a_menos', 6);

        // Cotou o pacote real, do jeito da etiqueta: 80 g, caixa mínima 16 x 11 com os 8 cm de altura.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/me/shipment/calculate')
            && $r['to']['postal_code'] === '60120021'
            && (float) $r['package']['weight'] === 0.08
            && (float) $r['package']['height'] === 8.0 && (float) $r['package']['width'] === 11.0 && (float) $r['package']['length'] === 16.0);

        // O pedido cobra o mesmo valor (cache curto: não cota de novo).
        $cotacoes = $this->cotacoesNoMelhorEnvio();
        $order = $this->fecharPedidoComTurbo();
        $this->assertSame('SEDEX (TURBO)', $order->shipping_carrier_name);
        $this->assertEquals(34.81, (float) $order->shipping_cost);
        $this->assertEquals(69.90, (float) $order->items->first()->product_price);
        $this->assertSame($cotacoes, $this->cotacoesNoMelhorEnvio());
    }

    public function test_tabela_em_dia_fica_com_a_conta_da_tabela_sem_chamar_a_api(): void
    {
        $this->tabela(now()->subDay(), pac: 17.56, sedex: 52.37);
        $produto = $this->powerBank();
        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]);

        $this->getJson('/finalizacao/entrega-gratis?cep=60120021')
            ->assertOk()
            ->assertJsonPath('turbo.preco', 34.81);

        $this->assertSame(0, $this->cotacoesNoMelhorEnvio());
    }

    public function test_tabela_mais_velha_que_a_validade_configurada_cota_de_novo(): void
    {
        config(['frete_embutido.turbo_validade_dias' => 1]);
        $this->tabela(now()->subDays(2));
        $produto = $this->powerBank();
        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]);

        $this->getJson('/finalizacao/entrega-gratis?cep=60120021')
            ->assertOk()
            ->assertJsonPath('turbo.preco', 34.81);

        $this->assertSame(1, $this->cotacoesNoMelhorEnvio());
    }

    public function test_api_fora_do_ar_nunca_cobra_menos_que_o_sedex_de_seguranca(): void
    {
        $this->meFora = true;
        $this->tabela(now()->subDays(32));
        $produto = $this->powerBank();
        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]);

        // Sem cotação: o maior entre fallback_sedex (60) e o SEDEX salvo (27,03), menos o
        // frete no preço (0, preço fixo). Nunca os 7,84 da tabela velha.
        $this->getJson('/finalizacao/entrega-gratis?cep=60120021')
            ->assertOk()
            ->assertJsonPath('turbo.preco', 60);

        $order = $this->fecharPedidoComTurbo();
        $this->assertEquals(60.0, (float) $order->shipping_cost);
    }

    public function test_api_fora_do_ar_e_seguranca_acima_do_teto_esconde_o_turbo(): void
    {
        $this->meFora = true;
        config(['frete_embutido.turbo_max' => 50]);
        $this->tabela(now()->subDays(32));
        $produto = $this->powerBank();
        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]);

        $this->getJson('/finalizacao/entrega-gratis?cep=60120021')
            ->assertOk()
            ->assertJsonPath('turbo', null);
    }

    public function test_produto_com_frete_no_preco_continua_como_antes(): void
    {
        // Tabela em dia: PAC 20 no preço, TURBO = SEDEX 30 − PAC 20, sem chamar a API.
        $this->tabela(now(), pac: 20.0, sedex: 30.0);
        $produto = $this->powerBank(precoFixo: false);
        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]);

        $this->getJson('/finalizacao/entrega-gratis?cep=60120021')
            ->assertOk()
            ->assertJsonPath('subtotal', 89.9)
            ->assertJsonPath('turbo.preco', 10)
            ->assertJsonPath('turbo.prazo', 2)
            ->assertJsonPath('turbo.dias_a_menos', 6);

        $this->assertSame(0, $this->cotacoesNoMelhorEnvio());
    }

    public function test_produto_com_frete_no_preco_e_tabela_velha_segue_a_mesma_regra(): void
    {
        // Mesma regra dos dois lados: SEDEX da etiqueta − o grátis mais barato, ao vivo.
        $this->tabela(now()->subDays(32));
        $produto = $this->powerBank(precoFixo: false);
        $this->post('/carrinho', ['product_id' => $produto->id, 'quantity' => 1]);

        $this->getJson('/finalizacao/entrega-gratis?cep=60120021')
            ->assertOk()
            ->assertJsonPath('subtotal', 89.09)
            ->assertJsonPath('turbo.preco', 34.81);
    }

    public function test_tabela_velha_volta_para_a_cotacao_semanal(): void
    {
        $categorias = DB::table('frete_categorias_pacote')->whereNotNull('ref_peso_g')->pluck('chave')->all();
        $tabela = app(TabelaFreteLocalidades::class);

        // Cotada há 2 dias: em dia (validade de 6 dias).
        $this->tabela(now()->subDays(2), categorias: $categorias);
        $this->assertSame([], $tabela->cepsPendentes(10, FreteProvedor::MELHOR_ENVIO));

        // A tabela de 09/11 (22 dias no dia 1º/12) passava pela validade antiga de 25 dias.
        DB::table('frete_tabela')->update(['cotado_em' => now()->subDays(22)]);
        $this->assertSame(['60000001'], $tabela->cepsPendentes(10, FreteProvedor::MELHOR_ENVIO));

        // Toda segunda a fila cota de novo o que venceu, sem baixar as localidades.
        $agendados = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command)->filter()->implode("\n");
        $this->assertStringContainsString('frete:tabela-localidades --sem-importar', $agendados);
    }
}
