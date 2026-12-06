<?php

namespace Tests\Feature\WhatsApp;

use App\Models\User;
use App\Modules\Admin\Models\AlertaAdmin;
use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Jobs\SendOrderApprovedWhatsAppJob;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\EscolhaDoCliente;
use App\Modules\Fiscal\Jobs\GenerateInvoiceJob;
use App\Modules\WhatsApp\Jobs\FaturarPedidoSemResposta;
use App\Modules\WhatsApp\Jobs\ReplyWithManuela;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Notifications\CorrecaoPedidoWhatsAppNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/**
 * Escolha do conector do Mini Power Bank pelo WhatsApp (pedido do Lira
 * 06/12/2026): depois do pagamento o cliente escolhe iPhone (Lightning) ou
 * Tipo C e confere o endereço; a resposta vai para o pedido e a expedição vê
 * a escolha ou "AGUARDANDO CLIENTE".
 */
class EscolhaPedidoTest extends TestCase
{
    use RefreshDatabase;

    private Product $pai;

    private Product $rosa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pai = Product::factory()->create(['sku' => 'CAR-CAR-SEM-POW-PRE-0001', 'color' => 'Preto']);
        $this->rosa = Product::factory()->create(['sku' => 'CAR-CAR-SEM-POW-ROS-0001', 'color' => 'Rosa', 'parent_product_id' => $this->pai->id]);

        config([
            'services.whatsapp.access_token' => 'meta-token',
            'services.whatsapp.phone_number_id' => '123',
            'services.whatsapp.app_secret' => null,
            'services.whatsapp.templates.pedido_aprovado' => 'pedido_aprovado',
            'services.whatsapp.templates.confirmar_opcao' => 'confirmar_opcao_pedido_kazakora',
            'escolha_pedido.grupos.conector.produtos' => [$this->pai->id],
        ]);
        // Um id por mensagem: o histórico da conversa não aceita id repetido.
        Http::fake(['graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.uniqid('', true)]]])]);
    }

    private function pedido(?Product $produto = null, array $extra = []): Order
    {
        $order = Order::create(array_merge([
            'origin' => Order::ORIGIN_STORE,
            'status' => Order::STATUS_PAID,
            'shipping_name' => 'Maria da Silva', 'shipping_phone' => '(11) 98888-7777', 'shipping_zip' => '03187040',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Mooca',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 100, 'shipping_cost' => 0, 'total' => 100,
        ], $extra));
        $produto ??= $this->rosa;
        $order->items()->create(['product_id' => $produto->id, 'product_name' => 'Power Bank 10000mAh de Bolso Rosa', 'product_price' => 100, 'quantity' => 1, 'subtotal' => 100]);

        return $order;
    }

    /** Pedido pago e já perguntado pelo WhatsApp. */
    private function perguntado(): Order
    {
        Bus::fake([GenerateInvoiceJob::class, FaturarPedidoSemResposta::class, ReplyWithManuela::class]);
        $order = $this->pedido();
        SendOrderApprovedWhatsAppJob::dispatchSync($order->id);

        return $order->fresh();
    }

    private function recebe(array $mensagem, string $id): void
    {
        $this->postJson('/api/webhooks/whatsapp', ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['value' => [
            'contacts' => [['wa_id' => '5511988887777', 'profile' => ['name' => 'Maria']]],
            'messages' => [array_merge(['from' => '5511988887777', 'id' => $id, 'timestamp' => (string) now()->timestamp], $mensagem)],
        ]]]]]])->assertOk();
    }

    private function texto(string $texto, string $id): void
    {
        $this->recebe(['type' => 'text', 'text' => ['body' => $texto]], $id);
    }

    private function botao(string $payload, string $texto, string $id): void
    {
        $this->recebe(['type' => 'button', 'button' => ['payload' => $payload, 'text' => $texto]], $id);
    }

    public function test_le_a_resposta_digitada_de_forma_robusta(): void
    {
        $l = fn (string $t) => EscolhaDoCliente::lerTexto('conector', $t);

        foreach (['iPhone', 'quero o de iphone por favor', 'LIGHTNING', 'é pra Apple', '1', 'opção 1', 'iphone 13'] as $t) {
            $this->assertSame('lightning', $l($t)['opcao'], $t);
        }
        foreach (['Tipo C', 'tipo-c', 'USB-C', 'type c', 'c', '2', 'Opção 2', 'meu celular é samsung', 'android'] as $t) {
            $this->assertSame('tipo_c', $l($t)['opcao'], $t);
        }

        $this->assertTrue($l('iphone 15')['ambigua']);
        $this->assertTrue($l('iphone ou tipo c tanto faz')['ambigua']);
        $this->assertNull($l('serve no iphone 13?')['opcao']);
        $this->assertTrue($l('serve no iphone 13?')['pergunta']);
        $this->assertNull($l('obrigada')['opcao']);
        $this->assertNull($l('cabo')['opcao']);
        $this->assertTrue($l('tipo c, mas o endereço mudou, rua nova 20')['endereco']);
        $this->assertFalse($l('tipo c, endereço está certo')['endereco']);
    }

    public function test_pagamento_pergunta_com_o_modelo_generico_no_lugar_da_confirmacao(): void
    {
        $order = $this->perguntado();

        Http::assertSentCount(1);
        Http::assertSent(function (HttpRequest $request) use ($order) {
            $t = $request['template'];
            $c = $t['components'];
            $vars = collect($c[0]['parameters'])->pluck('text', 'parameter_name')->all();

            return $t['name'] === 'confirmar_opcao_pedido_kazakora'
                && $c[0]['type'] === 'body'
                && $vars === [
                    'nome' => 'Maria', 'pedido' => $order->numero, 'produto' => 'Mini Power Bank 10000mAh',
                    'pergunta' => 'qual conector você quer no seu carregador?', 'opcao_1' => 'iPhone (Lightning)', 'opcao_2' => 'Tipo C',
                    'endereco' => 'Rua X, 1 - Mooca - 03187-040 - São Paulo/SP',
                ]
                && $c[1]['parameters'][0]['payload'] === "escolha_pedido:{$order->id}:1"
                && $c[2]['parameters'][0]['payload'] === "escolha_pedido:{$order->id}:2"
                && $c[3]['parameters'][0]['payload'] === "escolha_pedido:{$order->id}:endereco";
        });

        $this->assertTrue(EscolhaDoCliente::aguardando($order));
        $this->assertTrue(EscolhaDoCliente::resumo($order)['perguntada']);
        $this->assertSame('Conector: AGUARDANDO CLIENTE', EscolhaDoCliente::resumo($order)['texto']);
        Bus::assertDispatched(FaturarPedidoSemResposta::class);
        Bus::assertNotDispatched(GenerateInvoiceJob::class);
    }

    public function test_sem_o_modelo_sai_a_confirmacao_de_sempre_e_a_escolha_fica_aguardando(): void
    {
        Bus::fake([GenerateInvoiceJob::class, FaturarPedidoSemResposta::class]);
        config(['services.whatsapp.templates.confirmar_opcao' => null]);
        $order = $this->pedido();

        SendOrderApprovedWhatsAppJob::dispatchSync($order->id);

        Http::assertSent(fn (HttpRequest $r) => $r['template']['name'] === 'pedido_aprovado');
        $this->assertTrue(EscolhaDoCliente::aguardando($order->fresh()));
        $this->assertFalse(EscolhaDoCliente::resumo($order->fresh())['perguntada']);
    }

    public function test_produto_sem_escolha_nao_muda_nada(): void
    {
        Bus::fake([GenerateInvoiceJob::class, FaturarPedidoSemResposta::class]);
        $order = $this->pedido(Product::factory()->create());

        SendOrderApprovedWhatsAppJob::dispatchSync($order->id);

        Http::assertSent(fn (HttpRequest $r) => $r['template']['name'] === 'pedido_aprovado');
        $this->assertNull($order->fresh()->escolha_cliente);
        $this->assertNull(EscolhaDoCliente::resumo($order->fresh()));
    }

    public function test_botao_grava_a_opcao_confirma_os_dados_e_nao_chama_a_ia(): void
    {
        $order = $this->perguntado();

        $this->botao("escolha_pedido:{$order->id}:2", 'Opção 2', 'wamid.B1');

        $order->refresh();
        $this->assertFalse(EscolhaDoCliente::aguardando($order));
        $this->assertSame('tipo_c', $order->escolha_cliente['opcao']);
        $this->assertSame('Conector: Tipo C', EscolhaDoCliente::resumo($order)['texto']);
        $this->assertSame('ok', $order->whatsapp_confirmacao);
        Bus::assertDispatched(GenerateInvoiceJob::class);
        Bus::assertNotDispatched(ReplyWithManuela::class);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r['text']['body'] ?? '', 'vai com conector Tipo C'));
    }

    public function test_texto_livre_entendido_vai_para_o_pedido_sem_a_ia(): void
    {
        $order = $this->perguntado();

        $this->texto('Quero o de iPhone por favor', 'wamid.T1');

        $this->assertSame('lightning', $order->fresh()->escolha_cliente['opcao']);
        $this->assertSame('texto', $order->fresh()->escolha_cliente['origem']);
        Bus::assertNotDispatched(ReplyWithManuela::class);
    }

    public function test_pergunta_segue_para_a_ia_e_nao_grava(): void
    {
        $order = $this->perguntado();
        WhatsAppConversation::query()->update(['ai_enabled' => true]);

        $this->texto('serve no iphone 13?', 'wamid.T2');

        $this->assertTrue(EscolhaDoCliente::aguardando($order->fresh()));
        Bus::assertDispatched(ReplyWithManuela::class);
    }

    public function test_resposta_ambigua_pergunta_de_novo_e_depois_chama_a_equipe(): void
    {
        $order = $this->perguntado();

        $this->texto('é pra iphone 15', 'wamid.A1');
        Http::assertSent(fn (HttpRequest $r) => str_contains($r['text']['body'] ?? '', 'Responda 1 para iPhone (Lightning) ou 2 para Tipo C'));
        $this->assertTrue(EscolhaDoCliente::aguardando($order->fresh()));
        $this->assertSame(0, AlertaAdmin::query()->count());

        $this->texto('iphone 16', 'wamid.A2');
        $this->assertSame(1, AlertaAdmin::query()->where('tipo', AlertasAdmin::ESCOLHA_PEDIDO)->count());
        $this->assertTrue((bool) WhatsAppConversation::query()->first()->needs_human);
        Bus::assertNotDispatched(ReplyWithManuela::class);
    }

    public function test_alterar_endereco_avisa_a_equipe_sem_mudar_nada(): void
    {
        Notification::fake();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $order = $this->perguntado();

        $this->botao("escolha_pedido:{$order->id}:endereco", 'Alterar endereço', 'wamid.E1');

        $order->refresh();
        $this->assertSame('corrigir', $order->whatsapp_confirmacao);
        $this->assertSame('Rua X', $order->shipping_street);
        $this->assertTrue(EscolhaDoCliente::aguardando($order));
        Notification::assertSentTo($admin, CorrecaoPedidoWhatsAppNotification::class);
        $this->assertTrue((bool) WhatsAppConversation::query()->first()->needs_human);
        Http::assertSent(fn (HttpRequest $r) => str_contains($r['text']['body'] ?? '', 'endereço completo'));
        Bus::assertNotDispatched(GenerateInvoiceJob::class);

        // O endereço novo digitado depois é com a equipe: não pergunta de novo.
        $pedidosDeEndereco = fn () => collect(Http::recorded())->filter(fn ($par) => str_contains($par[0]['text']['body'] ?? '', 'endereço completo'))->count();
        $this->texto('Rua Nova, 20, CEP 01000-000', 'wamid.E2');
        $this->assertSame(1, $pedidosDeEndereco());
        $this->assertSame('corrigir', $order->fresh()->whatsapp_confirmacao);
    }

    public function test_botao_de_outro_numero_e_ignorado(): void
    {
        $order = $this->perguntado();

        $this->recebe(['from' => '5521977776666', 'type' => 'button', 'button' => ['payload' => "escolha_pedido:{$order->id}:1", 'text' => 'Opção 1']], 'wamid.O1');

        $this->assertTrue(EscolhaDoCliente::aguardando($order->fresh()));
    }

    public function test_sem_resposta_no_prazo_avisa_a_equipe_uma_vez_e_some_quando_grava(): void
    {
        $order = $this->perguntado();

        $this->artisan('pedidos:escolha-pendente')->assertSuccessful();
        $this->assertSame(0, AlertaAdmin::query()->count());

        $this->travel(13)->hours();
        $this->artisan('pedidos:escolha-pendente')->assertSuccessful();
        $this->artisan('pedidos:escolha-pendente')->assertSuccessful();

        $alerta = AlertaAdmin::query()->where('tipo', AlertasAdmin::ESCOLHA_PEDIDO)->sole();
        $this->assertStringContainsString('conector', $alerta->titulo);
        $this->assertNull($alerta->resolvido_em);

        EscolhaDoCliente::registrar($order->fresh(), 'lightning', EscolhaDoCliente::ORIGEM_ADMIN);
        $this->assertNotNull($alerta->fresh()->resolvido_em);
    }

    public function test_korasync_mostra_a_escolha_na_linha_do_produto(): void
    {
        $order = $this->perguntado();

        $card = fn () => collect(($r = $this->withHeaders(['Authorization' => 'Bearer test-print-agent-token'])->getJson('/api/print-agent/dashboard/queue')->assertOk())->json('queue'))
            ->merge($r->json('out_of_stock'))->firstWhere('id', $order->id);

        $this->assertSame('Rosa · Conector: AGUARDANDO CLIENTE', $card()['products'][0]['variation_name']);
        $this->assertTrue($card()['escolha_cliente']['pendente']);

        EscolhaDoCliente::registrar($order->fresh(), 'tipo_c', EscolhaDoCliente::ORIGEM_BOTAO);
        $this->assertSame('Rosa · Conector: Tipo C', $card()['products'][0]['variation_name']);
        $this->assertSame('Tipo C', $card()['escolha_cliente']['opcao_rotulo']);
    }

    public function test_admin_grava_a_escolha_a_mao(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $order = $this->perguntado();

        $this->actingAs($admin)->patch("/admin/pedidos/{$order->id}/escolha-cliente", ['opcao' => 'lightning'])->assertRedirect();
        $this->assertSame('lightning', $order->fresh()->escolha_cliente['opcao']);
        $this->assertSame('admin', $order->fresh()->escolha_cliente['origem']);

        $this->actingAs($admin)->patch("/admin/pedidos/{$order->id}/escolha-cliente", ['opcao' => 'outra'])->assertSessionHasErrors('opcao');
    }
}
