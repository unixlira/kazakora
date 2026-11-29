<?php

namespace Tests\Feature\MelhorEnvio;

use App\Models\MelhorEnvioToken;
use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderFulfillmentEvent;
use App\Modules\Checkout\Support\CancelamentoDoPedido;
use App\Modules\Fiscal\Models\Company;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Marketplace\Models\MelhorEnvioEnvio;
use App\Modules\Marketplace\Support\MelhorEnvioAutoShipping;
use App\Modules\Marketplace\Support\PontoDePostagemMelhorEnvio;
use App\Services\MelhorEnvio\CotacaoMelhorEnvio;
use App\Services\MelhorEnvio\Exceptions\MelhorEnvioException;
use App\Services\MelhorEnvio\MelhorEnvioAuthService;
use App\Services\MelhorEnvio\MelhorEnvioClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * 29/11/2026: #4731 (TURBO) ficou 31 tentativas sem etiqueta porque a
 * cotação escolheu a LATAM Cargo (exige agência no me/cart) e o motivo do
 * 422 não aparecia; #4466 foi cancelado com a etiqueta da Jadlog paga.
 */
class EtiquetaAgenciaECancelamentoTest extends TestCase
{
    use RefreshDatabase;

    private const ME = 'https://me.test/api/v2';

    private const ME_ID = '9d3c6a51-1111-4222-8333-944455556666';

    private const ERRO_LATAM = 'Envios sem solicitação de coleta requerem uma unidade LATAM Cargo válida selecionada';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.melhorenvio.api_base_url' => self::ME, 'melhorenvio.retry.times' => 1]);
        MelhorEnvioToken::create([
            'account_label' => 'KazaKora ME', 'access_token' => 'acesso', 'refresh_token' => 'r1',
            'token_expires_at' => now()->addDays(20), 'scopes' => [],
        ]);
        Company::create([
            'razao_social' => 'Kazakora Comércio Ltda', 'nome_fantasia' => 'KazaKora', 'cnpj' => '65604590000107', 'inscricao_estadual' => '123456789',
            'regime_tributario' => Company::REGIME_SIMPLES_NACIONAL, 'phone' => '(11) 91234-5678', 'email' => 'contato@kazakora.com',
            'zip' => '03187-040', 'street' => 'Rua da Loja', 'number' => '100', 'neighborhood' => 'Mooca', 'city' => 'São Paulo', 'state' => 'SP',
        ]);
        // Onde levar o pacote não é assunto deste teste.
        $this->mock(PontoDePostagemMelhorEnvio::class, fn ($m) => $m->shouldReceive('gravar'));
    }

    /** Cotação do caso #4731: LATAM 2 dias (a mais barata dentro da folga do TURBO), SEDEX 2 dias, J&T 3 dias, PAC 8 dias. */
    private function cotacao(): array
    {
        return [
            ['id' => 12, 'name' => 'éFácil', 'price' => '41.00', 'delivery_time' => 2, 'company' => ['name' => 'LATAM Cargo']],
            ['id' => 2, 'name' => 'SEDEX', 'price' => '62.00', 'delivery_time' => 2, 'company' => ['name' => 'Correios']],
            ['id' => 33, 'name' => 'Standard', 'price' => '48.00', 'delivery_time' => 3, 'company' => ['name' => 'JeT']],
            ['id' => 1, 'name' => 'PAC', 'price' => '30.00', 'delivery_time' => 8, 'company' => ['name' => 'Correios']],
            ['id' => 15, 'name' => 'Expresso', 'price' => '20.00', 'delivery_time' => 1, 'company' => ['name' => 'Azul Cargo Express']],
        ];
    }

    /** @param  list<int>  $recusados  serviços que o me/cart recusa com 422 */
    private function fakeMelhorEnvio(array $recusados = []): void
    {
        Http::fake(function (Request $r) use ($recusados) {
            $url = $r->url();
            if (str_contains($url, '/me/shipment/calculate')) {
                return Http::response($this->cotacao());
            }
            if (str_contains($url, '/me/cart')) {
                return in_array((int) $r['service'], $recusados, true)
                    ? Http::response(['error' => 'Serviço recusado no carrinho'], 422)
                    : Http::response(['id' => self::ME_ID, 'protocol' => 'ORD-1', 'price' => 48.0], 201);
            }
            if (str_contains($url, '/me/shipment/checkout')) {
                return Http::response(['purchase' => ['total' => 48.0]]);
            }
            if (str_contains($url, '/me/shipment/generate')) {
                return Http::response([self::ME_ID => ['status' => true]]);
            }
            if (str_contains($url, '/me/shipment/tracking')) {
                return Http::response([self::ME_ID => ['tracking' => null]]);
            }

            return Http::response([], 404);
        });
    }

    private function pedido(bool $turbo = true): Order
    {
        $cliente = User::factory()->create(['cpf' => '123.456.789-09', 'email' => 'cliente@example.com']);
        $produto = Product::factory()->create(['sku' => 'KZ-1']);
        ProductFiscalData::create(['product_id' => $produto->id, 'peso_bruto' => 0.45, 'altura_cm' => 10, 'largura_cm' => 12, 'profundidade_cm' => 9]);

        $order = Order::create([
            'user_id' => $cliente->id, 'status' => Order::STATUS_PAID, 'origin' => Order::ORIGIN_STORE,
            'external_order_id' => '261129ME1', 'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999',
            'shipping_zip' => '29823-000', 'shipping_street' => 'Rua X', 'shipping_number' => '10',
            'shipping_neighborhood' => 'Centro', 'shipping_city' => 'Água Doce do Norte', 'shipping_state' => 'ES',
            'shipping_cost' => 0, 'subtotal' => 129.90, 'total' => 129.90,
            'shipping_carrier_name' => $turbo ? 'Frete TURBO' : 'Frete grátis',
        ]);
        $order->items()->create(['product_id' => $produto->id, 'product_name' => 'Produto teste', 'product_price' => 129.90, 'quantity' => 1, 'subtotal' => 129.90]);
        Invoice::create([
            'order_id' => $order->id, 'origem' => Invoice::ORIGEM_PEDIDO, 'status' => Invoice::STATUS_AUTHORIZED,
            'ambiente' => Invoice::AMBIENTE_PRODUCAO, 'serie' => 2, 'numero' => 3118, 'valor_total' => 129.90,
            'chave_acesso' => '35261065604590000107550020000031181569237956',
        ]);

        return $order;
    }

    public function test_servicos_que_exigem_agencia_saem_da_cotacao_e_do_turbo(): void
    {
        config(['melhorenvio.servicos' => '1,2,3,12,15,16,22,33']);
        $this->fakeMelhorEnvio();

        $opcoes = app(CotacaoMelhorEnvio::class)->cotarUm([
            'origem' => '03187040', 'cep' => '29823000', 'peso_g' => 450, 'altura' => 10, 'largura' => 12, 'comprimento' => 16, 'valor' => 129.9,
        ]);

        // Nem pedimos ao Melhor Envio, nem aceitamos se ele devolver.
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'me/shipment/calculate') && $r['services'] === '1,2,3,33');
        $ids = array_column($opcoes, 'servico_id');
        $this->assertNotContains(12, $ids);
        $this->assertNotContains(15, $ids);
        // TURBO: sem a LATAM, a mais barata até 1 dia da mais rápida (SEDEX 2 dias) é a J&T de 3 dias.
        $this->assertSame(33, CotacaoMelhorEnvio::turbo($opcoes)['servico_id']);
    }

    public function test_etiqueta_turbo_nunca_vai_para_a_latam(): void
    {
        $this->fakeMelhorEnvio();
        $order = $this->pedido();
        // Pedido antigo com a LATAM já escolhida (caso #4731).
        MelhorEnvioEnvio::create(['order_id' => $order->id, 'status' => MelhorEnvioEnvio::STATUS_COTADA, 'servico_id' => 12, 'servico' => 'LATAM Cargo éFácil']);

        $envio = app(MelhorEnvioAutoShipping::class)->confirm($order);

        $this->assertSame(MelhorEnvioEnvio::STATUS_GERADA, $envio->status);
        $this->assertSame(33, (int) $envio->servico_id);
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/me/cart') && (int) $r['service'] === 12);
    }

    public function test_422_no_carrinho_tenta_a_proxima_opcao(): void
    {
        // J&T (a do TURBO) recusada: vai o SEDEX, a próxima pela regra do TURBO.
        $this->fakeMelhorEnvio(recusados: [33]);
        $order = $this->pedido();

        $envio = app(MelhorEnvioAutoShipping::class)->confirm($order);

        $this->assertSame(MelhorEnvioEnvio::STATUS_GERADA, $envio->status);
        $this->assertSame(2, (int) $envio->servico_id);
        $carrinhos = collect(Http::recorded())->filter(fn ($p) => str_contains($p[0]->url(), '/me/cart'))->map(fn ($p) => (int) $p[0]['service'])->values()->all();
        $this->assertSame([33, 2], $carrinhos);
    }

    public function test_422_no_carrinho_sem_turbo_vai_para_a_proxima_mais_barata(): void
    {
        $this->fakeMelhorEnvio(recusados: [1]);
        $envio = app(MelhorEnvioAutoShipping::class)->confirm($this->pedido(turbo: false));

        $this->assertSame(33, (int) $envio->servico_id);
    }

    public function test_todas_recusadas_mostra_o_motivo_de_cada_uma(): void
    {
        $this->fakeMelhorEnvio(recusados: [1, 2, 33]);
        $order = $this->pedido();

        try {
            app(MelhorEnvioAutoShipping::class)->confirm($order);
            $this->fail('Deveria falhar.');
        } catch (MelhorEnvioException $e) {
            $this->assertStringContainsString('recusou todas', $e->getMessage());
            $this->assertStringContainsString('Serviço recusado no carrinho', $e->getMessage());
        }
        $this->assertStringContainsString('Serviço recusado no carrinho', (string) MelhorEnvioEnvio::query()->where('order_id', $order->id)->value('erro'));
    }

    public function test_mensagem_de_erro_usa_o_campo_error_e_o_http(): void
    {
        Http::fake(['me.test/*' => Http::response(['error' => self::ERRO_LATAM], 422)]);

        try {
            app(MelhorEnvioClient::class)->post('me/cart', ['service' => 12]);
            $this->fail('Deveria falhar.');
        } catch (MelhorEnvioException $e) {
            $this->assertSame('Melhor Envio HTTP 422: '.self::ERRO_LATAM, $e->getMessage());
            $this->assertSame(422, $e->statusCode());
        }
    }

    public function test_mensagem_de_erro_usa_errors_por_campo(): void
    {
        Http::fake(['me.test/*' => Http::response(['message' => 'The given data was invalid.', 'errors' => ['to.document' => ['O CPF do destinatário é inválido.']]], 422)]);

        $this->expectExceptionMessage('Melhor Envio HTTP 422: O CPF do destinatário é inválido.');
        app(MelhorEnvioClient::class)->post('me/cart', []);
    }

    /** Etiqueta paga e gerada de um pedido pronto para cancelar. */
    private function pedidoComEtiqueta(): Order
    {
        $order = $this->pedido();
        MelhorEnvioEnvio::create([
            'order_id' => $order->id, 'status' => MelhorEnvioEnvio::STATUS_GERADA, 'me_order_id' => self::ME_ID,
            'servico_id' => 3, 'servico' => 'Jadlog .Package', 'paga_em' => now(), 'gerada_em' => now(),
        ]);

        return $order;
    }

    public function test_cancelar_o_pedido_cancela_a_etiqueta_no_melhor_envio(): void
    {
        Http::fake([
            'me.test/api/v2/me/shipment/cancellable' => Http::response([self::ME_ID => ['cancellable' => true, 'time' => 0]]),
            'me.test/api/v2/me/shipment/cancel' => Http::response([self::ME_ID => ['canceled' => true]]),
            '*' => Http::response([], 404),
        ]);
        $order = $this->pedidoComEtiqueta();

        $resultado = app(CancelamentoDoPedido::class)->cancelar($order, 'Teste', null);

        $this->assertTrue($resultado['ok']);
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/me/shipment/cancel')
            && $r['order']['id'] === self::ME_ID && $r['order']['reason_id'] === '2'
            && $r['order']['description'] === "Pedido #{$order->id} cancelado");
        $envio = MelhorEnvioEnvio::query()->where('order_id', $order->id)->first();
        $this->assertSame(MelhorEnvioEnvio::STATUS_CANCELADA, $envio->status);
        $this->assertNotNull($envio->cancelada_em);
        $this->assertTrue(OrderFulfillmentEvent::query()->where('order_id', $order->id)
            ->where('step', OrderFulfillmentEvent::STEP_LABEL_CANCELLED)->where('status', OrderFulfillmentEvent::STATUS_SUCCESS)->exists());
    }

    public function test_pedido_cancela_mesmo_se_o_melhor_envio_recusar(): void
    {
        Http::fake([
            'me.test/api/v2/me/shipment/cancellable' => Http::response(['message' => 'This action is unauthorized.'], 403),
            'me.test/api/v2/me/shipment/cancel' => Http::response(['message' => 'This action is unauthorized.'], 403),
            '*' => Http::response([], 404),
        ]);
        $order = $this->pedidoComEtiqueta();

        $resultado = app(CancelamentoDoPedido::class)->cancelar($order, 'Teste', null);

        $this->assertTrue($resultado['ok']);
        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(MelhorEnvioEnvio::STATUS_GERADA, MelhorEnvioEnvio::query()->where('order_id', $order->id)->value('status'));
        $falha = OrderFulfillmentEvent::query()->where('order_id', $order->id)
            ->where('step', OrderFulfillmentEvent::STEP_LABEL_CANCELLED)->where('status', OrderFulfillmentEvent::STATUS_FAILED)->first();
        $this->assertNotNull($falha);
        $this->assertStringContainsString('This action is unauthorized', $falha->message);
        $this->assertStringContainsString('Reconecte o Melhor Envio', $falha->message);
    }

    public function test_pedido_cancela_mesmo_com_o_melhor_envio_fora_do_ar(): void
    {
        Http::fake(fn () => throw new ConnectionException('timeout'));
        $order = $this->pedidoComEtiqueta();

        $order->update(['status' => Order::STATUS_CANCELLED, 'cancelado_em' => now()]);

        $this->assertSame(Order::STATUS_CANCELLED, $order->fresh()->status);
        $this->assertSame(MelhorEnvioEnvio::STATUS_GERADA, MelhorEnvioEnvio::query()->where('order_id', $order->id)->value('status'));
    }

    public function test_etiqueta_postada_nao_e_cancelada(): void
    {
        Http::fake();
        $order = $this->pedidoComEtiqueta();
        MelhorEnvioEnvio::query()->where('order_id', $order->id)->update(['postada_em' => now()]);

        $order->update(['status' => Order::STATUS_CANCELLED]);

        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), '/me/shipment/cancel'));
    }

    public function test_reconexao_pede_o_escopo_de_cancelamento(): void
    {
        config(['services.melhorenvio.auth_url' => 'https://me.test/oauth/authorize', 'services.melhorenvio.client_id' => '1']);
        $url = app(MelhorEnvioAuthService::class)->getAuthorizationUrl();
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $this->assertContains('shipping-cancel', explode(' ', $query['scope']));
    }
}
