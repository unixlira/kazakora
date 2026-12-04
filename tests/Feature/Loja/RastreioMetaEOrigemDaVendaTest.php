<?php

namespace Tests\Feature\Loja;

use App\Models\User;
use App\Modules\Analytics\Support\UtmDoVisitante;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Jobs\EnviarEventoMetaJob;
use App\Modules\Checkout\Models\Order;
use App\Services\Meta\ConversoesMeta;
use App\Support\Privacidade\Cookies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * T0.1 (ViewContent e AddPaymentInfo do servidor com o event_id do Pixel,
 * num_items no AddToCart) e T0.3 (UTMs e fbclid no pedido e no admin),
 * 04/12/2026.
 */
class RastreioMetaEOrigemDaVendaTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT_ID = '9b1d2c3e-4f5a-4b6c-8d7e-0f1a2b3c4d5e';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.meta_ads.pixel_id' => '2186107885537817',
            'services.meta_capi.enabled' => true,
            'services.meta_capi.access_token' => 'token-de-teste',
        ]);
    }

    // ---------- T0.1: POST /meta/evento ----------

    public function test_view_content_com_ok_vai_para_a_fila_com_o_event_id_e_o_preco_pix(): void
    {
        Queue::fake();
        $product = Product::factory()->create(['stock' => 5, 'is_active' => true]);

        $this->withCredentials()->withCookie(Cookies::COOKIE_OK, Cookies::VERSAO)
            ->withHeader('User-Agent', 'Mozilla/5.0 Teste')
            ->from('/produtos/'.$product->slug)
            ->postJson('/meta/evento', ['evento' => 'ViewContent', 'event_id' => self::EVENT_ID, 'product_id' => $product->id])
            ->assertNoContent();

        $esperado = ConversoesMeta::precoPixDoProduto($product->fresh());

        Queue::assertPushed(EnviarEventoMetaJob::class, fn (EnviarEventoMetaJob $job) => $job->evento['event_name'] === 'ViewContent'
            && $job->evento['event_id'] === self::EVENT_ID
            && $job->evento['custom_data']['content_ids'] === [(string) $product->id]
            && $job->evento['custom_data']['content_type'] === 'product'
            && $job->evento['custom_data']['content_name'] === $product->name
            && $job->evento['custom_data']['currency'] === 'BRL'
            && abs($job->evento['custom_data']['value'] - $esperado) < 0.01
            && $job->evento['user_data']['client_user_agent'] === 'Mozilla/5.0 Teste');
    }

    public function test_sem_ok_de_cookies_o_servidor_nao_manda(): void
    {
        Queue::fake();
        $product = Product::factory()->create(['stock' => 5, 'is_active' => true]);

        $this->withCredentials()->withHeader('User-Agent', 'Mozilla/5.0 Teste')
            ->postJson('/meta/evento', ['evento' => 'ViewContent', 'event_id' => self::EVENT_ID, 'product_id' => $product->id])
            ->assertNoContent();

        Queue::assertNotPushed(EnviarEventoMetaJob::class);
    }

    public function test_evento_fora_da_lista_ou_event_id_invalido_e_recusado(): void
    {
        Queue::fake();

        $this->withCredentials()->withCookie(Cookies::COOKIE_OK, Cookies::VERSAO)->withHeader('User-Agent', 'Mozilla/5.0 Teste')
            ->postJson('/meta/evento', ['evento' => 'Purchase', 'event_id' => self::EVENT_ID])
            ->assertStatus(422);
        $this->withCredentials()->withCookie(Cookies::COOKIE_OK, Cookies::VERSAO)->withHeader('User-Agent', 'Mozilla/5.0 Teste')
            ->postJson('/meta/evento', ['evento' => 'ViewContent', 'event_id' => '<script>'])
            ->assertStatus(422);

        Queue::assertNotPushed(EnviarEventoMetaJob::class);
    }

    public function test_add_payment_info_vai_com_valor_e_produtos_da_tela(): void
    {
        Queue::fake();

        $this->withCredentials()->withCookie(Cookies::COOKIE_OK, Cookies::VERSAO)
            ->withHeader('User-Agent', 'Mozilla/5.0 Teste')
            ->postJson('/meta/evento', ['evento' => 'AddPaymentInfo', 'event_id' => self::EVENT_ID, 'metodo' => 'pix', 'valor' => 189.9, 'content_ids' => ['12', '12', 'x<1>']])
            ->assertNoContent();

        Queue::assertPushed(EnviarEventoMetaJob::class, fn (EnviarEventoMetaJob $job) => $job->evento['event_name'] === 'AddPaymentInfo'
            && $job->evento['event_id'] === self::EVENT_ID
            && $job->evento['custom_data']['value'] === 189.9
            && $job->evento['custom_data']['currency'] === 'BRL'
            && $job->evento['custom_data']['content_ids'] === ['12']);
    }

    public function test_add_payment_info_com_valor_invalido_nao_sai(): void
    {
        Queue::fake();

        $this->withCredentials()->withCookie(Cookies::COOKIE_OK, Cookies::VERSAO)->withHeader('User-Agent', 'Mozilla/5.0 Teste')
            ->postJson('/meta/evento', ['evento' => 'AddPaymentInfo', 'event_id' => self::EVENT_ID, 'valor' => 'abc'])
            ->assertNoContent();

        Queue::assertNotPushed(EnviarEventoMetaJob::class);
    }

    public function test_add_to_cart_do_servidor_leva_num_items(): void
    {
        Queue::fake();
        $product = Product::factory()->create(['stock' => 5, 'is_active' => true]);

        $this->withCredentials()->withCookie(Cookies::COOKIE_OK, Cookies::VERSAO)
            ->post('/comprar-agora', ['product_id' => $product->id, 'quantity' => 2, 'meta_event_id' => self::EVENT_ID]);

        Queue::assertPushed(EnviarEventoMetaJob::class, fn (EnviarEventoMetaJob $job) => $job->evento['event_name'] === 'AddToCart'
            && $job->evento['custom_data']['num_items'] === 2);
    }

    // ---------- T0.3: UTMs ----------

    public function test_utm_da_url_vira_origem_com_fbclid(): void
    {
        $origem = UtmDoVisitante::daUrl([
            'utm_source' => 'facebook', 'utm_medium' => 'paid', 'utm_campaign' => 'CBO Compressor <b>4 em 1</b>',
            'utm_content' => 'VID06', 'utm_term' => 'CJ02', 'fbclid' => 'IwAR0abcdefghij', 'outro' => 'x',
        ]);

        $this->assertSame('facebook', $origem['utm_source']);
        $this->assertSame('CBO Compressor 4 em 1', $origem['utm_campaign']);
        $this->assertSame('VID06', $origem['utm_content']);
        $this->assertSame('IwAR0abcdefghij', $origem['fbclid']);
        $this->assertArrayNotHasKey('outro', $origem);
        $this->assertNull(UtmDoVisitante::daUrl(['q' => 'travesseiro', 'fbclid' => 'curto']));
    }

    public function test_pagina_com_utm_grava_o_cookie_de_30_dias(): void
    {
        $resposta = $this->withHeader('User-Agent', 'Mozilla/5.0 (Linux; Android 14) Teste')
            ->get('/?utm_source=facebook&utm_campaign=Compressor&utm_content=VID06&fbclid=IwAR0abcdefghij');

        $cookie = collect($resposta->headers->getCookies())->first(fn ($c) => $c->getName() === UtmDoVisitante::COOKIE);
        $this->assertNotNull($cookie, 'cookie kazakora_utm não foi criado');
        $this->assertEqualsWithDelta(now()->addDays(30)->getTimestamp(), $cookie->getExpiresTime(), 120);
    }

    public function test_pedido_recebe_a_origem_do_cookie_ou_o_fbclid_da_sessao(): void
    {
        $request = Request::create('/finalizacao/pagamento', 'POST');
        $request->cookies->set(UtmDoVisitante::COOKIE, json_encode([
            'utm_source' => 'facebook', 'utm_medium' => 'paid', 'utm_campaign' => 'Compressor', 'utm_content' => 'VID06', 'fbclid' => 'IwAR0abcdefghij', 'em' => '2026-12-04T10:00:00-03:00',
        ]));

        $colunas = UtmDoVisitante::paraPedido($request);
        $this->assertSame('Compressor', $colunas['utm_campaign']);
        $this->assertSame('VID06', $colunas['utm_content']);
        $this->assertNull($colunas['utm_term']);
        $this->assertSame('IwAR0abcdefghij', $colunas['fbclid']);
        $this->assertNotNull($colunas['utm_capturado_em']);

        $semCookie = Request::create('/finalizacao/pagamento', 'POST');
        $semCookie->setLaravelSession($sessao = app('session')->driver());
        $sessao->put(\App\Http\Middleware\TrackSiteVisit::SESSAO_FBCLID, ['valor' => 'IwARsessao12345', 'em' => 1]);
        $this->assertSame('IwARsessao12345', UtmDoVisitante::paraPedido($semCookie)['fbclid']);
        $this->assertNull(UtmDoVisitante::paraPedido($semCookie)['utm_campaign']);
    }

    public function test_admin_ve_a_origem_e_o_cliente_nao_recebe_as_utms(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $order = Order::create([
            'status' => Order::STATUS_PAID, 'origin' => Order::ORIGIN_STORE,
            'shipping_name' => 'Maria', 'shipping_phone' => '11999999999', 'shipping_zip' => '13010-000', 'shipping_street' => 'Rua A', 'shipping_number' => '1',
            'shipping_neighborhood' => 'Centro', 'shipping_city' => 'Campinas', 'shipping_state' => 'SP',
            'subtotal' => 100, 'shipping_cost' => 0, 'total' => 100,
            'utm_source' => 'facebook', 'utm_medium' => 'paid', 'utm_campaign' => 'Compressor', 'utm_content' => 'VID06',
            'fbclid' => 'IwAR0abcdefghij', 'utm_capturado_em' => now(),
        ]);

        $this->assertArrayNotHasKey('utm_campaign', $order->toArray());

        $this->actingAs($admin)->get("/admin/pedidos/{$order->id}")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('origemDaVenda.campanha', 'Compressor')
                ->where('origemDaVenda.anuncio', 'VID06')
                ->where('origemDaVenda.fonte', 'facebook')
                ->where('origemDaVenda.fbclid', 'IwAR0abcdefghij')
                ->etc());
    }
}
