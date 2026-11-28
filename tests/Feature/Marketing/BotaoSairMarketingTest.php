<?php

namespace Tests\Feature\Marketing;

use App\Models\User;
use App\Modules\Cart\Models\CarrinhoAbandonadoSequencia as Registro;
use App\Modules\Checkout\Jobs\SendOrderShippedWhatsAppJob;
use App\Modules\Checkout\Models\LeadCheckout;
use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Jobs\GenerateInvoiceJob;
use App\Modules\Marketing\Models\MarketingSaida;
use App\Modules\Marketing\Support\ForaDoMarketing;
use App\Modules\Newsletter\Jobs\EnviarLoteDoBlog;
use App\Modules\Newsletter\Models\NewsletterInscrito;
use App\Modules\Catalog\Models\Product;
use App\Modules\WhatsApp\Jobs\FaturarPedidoSemResposta;
use App\Modules\WhatsApp\Jobs\ReplyWithManuela;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Support\WhatsAppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/**
 * Botão "Sair" (pedido do Lira 28/11/2026): quem toca não recebe mais nada de
 * marketing (carrinho, Caderno, cupons, campanhas), recebe UMA confirmação, a
 * Manuela não responde em cima, e os avisos do pedido continuam saindo.
 */
class BotaoSairMarketingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo(Carbon::parse('2026-11-18 11:00', 'America/Sao_Paulo'));
        config([
            'loja.carrinho_sequencia_ativa' => true,
            'services.gemini.api_key' => null,
            'services.whatsapp.app_secret' => null,
            'services.whatsapp.manuela_url' => null,
            'services.whatsapp.access_token' => 'token-teste',
            'services.whatsapp.phone_number_id' => '123456',
            'services.whatsapp.templates.carrinho_lembrete' => 'carrinho_lembrete_kazakora_v2',
            'services.whatsapp.templates.carrinho_novidade' => 'carrinho_novidade_kazakora_v2',
            'services.whatsapp.templates.pedido_enviado' => 'pedido_enviado_kazakora',
        ]);
        app(WhatsAppSettings::class)->setMany(['auto_reply_enabled' => true]);
        Notification::fake();
        Mail::fake();
        Bus::fake([ReplyWithManuela::class, GenerateInvoiceJob::class, FaturarPedidoSemResposta::class]);
        $this->fakeMeta();
    }

    private function fakeMeta(): void
    {
        $n = 0;
        Http::fake(['graph.facebook.com/*' => function () use (&$n) {
            return Http::response(['messages' => [['id' => 'wamid.out'.(++$n)]]]);
        }]);
    }

    private function lead(array $extra = []): LeadCheckout
    {
        $produto = Product::factory()->create(['price' => 100, 'stock' => 10, 'is_active' => true]);
        $lead = LeadCheckout::create([
            'site' => 'kazakora',
            'nome' => 'MARIA DA SILVA',
            'email' => 'maria@exemplo.com',
            'telefone' => '11999990000',
            'itens' => [['product_id' => $produto->id, 'nome' => $produto->name, 'quantidade' => 1, 'preco_unitario' => 100, 'subtotal' => 100]],
            'subtotal' => 100,
            'status' => LeadCheckout::STATUS_ABERTO,
            'etapa' => LeadCheckout::ETAPA_ENTREGA,
            ...$extra,
        ]);
        $lead->forceFill(['updated_at' => now()->subDays(3), 'created_at' => now()->subDays(3)])->saveQuietly();

        return $lead;
    }

    private function mensagem(array $mensagem, string $de = '551199990000'): void
    {
        $this->postJson('/api/webhooks/whatsapp', [
            'object' => 'whatsapp_business_account',
            'entry' => [['changes' => [['value' => [
                'contacts' => [['wa_id' => $de, 'profile' => ['name' => 'Maria']]],
                'messages' => [['from' => $de, 'timestamp' => (string) now()->timestamp, ...$mensagem]],
            ]]]]],
        ])->assertOk();
    }

    private function tocarSair(string $id = 'wamid.sair'): void
    {
        $this->mensagem(['id' => $id, 'type' => 'button', 'button' => ['payload' => 'Sair', 'text' => 'Sair']]);
    }

    /** Mensagens que foram para a Meta. */
    private function enviados(): \Illuminate\Support\Collection
    {
        return Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), '/messages'))->map(fn ($par) => $par[0]->data());
    }

    public function test_botao_sair_para_tudo_confirma_uma_vez_e_a_manuela_nao_responde(): void
    {
        $cliente = User::factory()->create(['email' => 'maria@exemplo.com']);
        NewsletterInscrito::query()->create(['email' => 'maria@exemplo.com', 'status' => NewsletterInscrito::ATIVO]);
        $this->lead();
        $this->artisan('loja:carrinho-abandonado-sequencia');
        $this->assertSame(1, Registro::sole()->disparos_enviados);

        // A Meta manda o número sem o nono dígito.
        $this->tocarSair();
        $this->tocarSair('wamid.sair2');

        $registro = Registro::sole();
        $this->assertTrue($registro->parado);
        $this->assertSame(Registro::PAROU_PEDIU, $registro->motivo_parada);
        $this->assertFalse($cliente->fresh()->recebe_promocoes);
        $this->assertSame(NewsletterInscrito::DESCADASTRADO, NewsletterInscrito::sole()->status);
        $this->assertTrue(MarketingSaida::query()->where('tipo', 'email')->where('valor', 'maria@exemplo.com')->exists());
        $this->assertTrue(MarketingSaida::query()->where('tipo', 'telefone')->where('valor', '551199990000')->exists());

        $confirmacoes = WhatsAppMessage::query()->where('direction', 'outbound')->where('body', ForaDoMarketing::CONFIRMACAO)->count();
        $this->assertSame(1, $confirmacoes, 'Toque duplo não manda duas confirmações.');
        // O lembrete D+1 e a confirmação.
        $this->assertSame(2, $this->enviados()->count());
        Bus::assertNotDispatched(ReplyWithManuela::class);

        // A sequência não manda mais nada, nem dias depois, nem carrinho novo.
        $this->travel(3)->days();
        $this->lead(['email' => 'maria@exemplo.com']);
        $this->artisan('loja:carrinho-abandonado-sequencia');
        $this->assertSame(2, $this->enviados()->count());
        Mail::assertNothingSent();
    }

    public function test_resposta_de_botao_interativo_e_sair_digitado_tambem_valem(): void
    {
        $this->mensagem(['id' => 'wamid.i', 'type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'sair_marketing', 'title' => 'Sair']]]);
        $this->assertTrue(app(ForaDoMarketing::class)->saiu(null, '5511999990000'));

        $this->mensagem(['id' => 'wamid.t', 'type' => 'text', 'text' => ['body' => 'SAIR']], '5521977776666');
        $this->assertTrue(app(ForaDoMarketing::class)->saiu(null, '21977776666'));
        Bus::assertNotDispatched(ReplyWithManuela::class);
    }

    public function test_cancelar_sozinho_nao_tira_do_marketing_e_a_manuela_responde(): void
    {
        $this->mensagem(['id' => 'wamid.c', 'type' => 'text', 'text' => ['body' => 'cancelar']]);

        $this->assertSame(0, MarketingSaida::query()->count());
        Bus::assertDispatched(ReplyWithManuela::class);
    }

    public function test_manuela_nao_responde_mensagem_de_saida_mesmo_pela_chave_da_tela(): void
    {
        $this->tocarSair();
        $saida = WhatsAppMessage::query()->where('direction', 'inbound')->sole();

        app()->call([new ReplyWithManuela($saida->conversation_id, $saida->id), 'handle']);

        $this->assertSame(1, WhatsAppMessage::query()->where('direction', 'outbound')->count());
    }

    public function test_aviso_do_pedido_continua_saindo_depois_do_sair(): void
    {
        $this->tocarSair();
        $order = Order::create([
            'origin' => Order::ORIGIN_STORE,
            'status' => Order::STATUS_SHIPPED,
            'shipping_name' => 'Maria da Silva', 'shipping_phone' => '(11) 99999-0000', 'shipping_zip' => '03187040',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Mooca',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 100, 'shipping_cost' => 0, 'total' => 100,
        ]);

        app()->call([new SendOrderShippedWhatsAppJob($order->id), 'handle']);

        $this->assertTrue($this->enviados()->contains(fn ($m) => ($m['template']['name'] ?? null) === 'pedido_enviado_kazakora'));
    }

    public function test_link_sair_do_email_do_carrinho_vale_para_tudo(): void
    {
        config(['services.whatsapp.templates.carrinho_lembrete' => null, 'services.whatsapp.templates.carrinho_lembrete_imagem' => null]);
        $this->lead();
        $this->artisan('loja:carrinho-abandonado-sequencia');
        $registro = Registro::sole();

        $this->get(URL::signedRoute('carrinho.sequencia.parar', ['registro' => $registro->id]))->assertRedirect('/');

        $fora = app(ForaDoMarketing::class);
        $this->assertTrue($fora->saiu('maria@exemplo.com'));
        $this->assertTrue($fora->saiu(null, '5511999990000'));
        $this->assertSame(Registro::PAROU_PEDIU, $registro->fresh()->motivo_parada);
    }

    public function test_caderno_pula_quem_saiu_e_o_sair_do_caderno_vale_para_tudo(): void
    {
        $maria = NewsletterInscrito::query()->create(['email' => 'maria@exemplo.com', 'status' => NewsletterInscrito::ATIVO]);
        $joao = NewsletterInscrito::query()->create(['email' => 'joao@exemplo.com', 'status' => NewsletterInscrito::ATIVO]);
        app(ForaDoMarketing::class)->sair('maria@exemplo.com', null, ForaDoMarketing::ORIGEM_WHATSAPP_BOTAO);
        $maria->forceFill(['status' => NewsletterInscrito::ATIVO])->save();

        (new EnviarLoteDoBlog('blog:teste', 'Assunto', [], [$maria->id, $joao->id]))->handle();

        Mail::assertSentCount(1);
        $this->assertSame(NewsletterInscrito::DESCADASTRADO, $maria->fresh()->status);

        $this->get(route('newsletter.sair', $joao->token));
        $this->assertTrue(app(ForaDoMarketing::class)->saiu('joao@exemplo.com'));
    }

    public function test_campanha_de_whatsapp_pula_quem_saiu(): void
    {
        app(ForaDoMarketing::class)->sair(null, '5511999990000', ForaDoMarketing::ORIGEM_WHATSAPP_BOTAO);
        $this->assertFalse(app(ForaDoMarketing::class)->saiu(null, '11 99999-0001'));

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->post(route('admin.whatsapp.disparos.enviar'), [
            'name' => 'Matéria do Caderno',
            'mode' => 'template',
            'numbers_text' => "5511999990000\n5511999990001",
            'template_name' => 'blog_materia_sair',
            'template_language' => 'pt_BR',
            'dry_run' => true,
        ])->assertSessionHas('success');

        $this->assertSame(['5511999990001'], \App\Modules\WhatsApp\Models\WhatsAppCampaignRecipient::query()->pluck('phone')->all());
    }
}
