<?php

namespace Tests\Feature\Marketplace;

use App\Models\User;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\MarketplaceChatConversa;
use App\Modules\Marketplace\Models\ShopeeChatConversa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * "Marcar como vista" das mensagens dos marketplaces (pedido do Lira
 * 09/12/2026): abrir a conversa ou clicar no botão tira o alerta; mensagem
 * nova faz voltar. Nada vai para a API do marketplace.
 */
class MensagensMarketplaceVistaTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENTE = 5259128304;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Qualquer chamada a marketplace aqui seria erro: "vista" é só interno.
        Http::fake();
        $this->admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function shopee(string $id = 'c1', int $naoLidas = 2): ShopeeChatConversa
    {
        return ShopeeChatConversa::create([
            'conversation_id' => $id, 'comprador_id' => self::CLIENTE, 'comprador_nome' => 'Maria '.$id,
            'nao_lidas' => $naoLidas, 'ultima_mensagem_id' => 'm-'.$id, 'mensagens_sync_id' => 'm-'.$id,
            'ultima_mensagem_em' => now()->subHour(),
        ]);
    }

    private function chat(string $canal, string $id, int $naoLidas = 1): MarketplaceChatConversa
    {
        return MarketplaceChatConversa::create([
            'canal' => $canal, 'externo_id' => $id, 'comprador_nome' => 'Cliente '.$id,
            'nao_lidas' => $naoLidas, 'ultima_mensagem_em' => now()->subHour(),
        ]);
    }

    public function test_abrir_conversa_da_shopee_zera_o_contador_dela_e_o_do_menu(): void
    {
        $aberta = $this->shopee('c1', 2);
        $this->shopee('c2', 1);

        $this->actingAs($this->admin)->get("/admin/perguntas-marketplace?aba=chat-shopee&conversa={$aberta->id}")
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->where('chat.selecionada.id', $aberta->id)
                ->where('chat.selecionada.nao_lidas', 0)
                ->where('chat.contagem.nao_lidas', 1)
                ->where('abas.chat-shopee', 1)
                ->where('sidebarBadges.shopeeChatNaoLidas', 1)
                ->where('sidebarBadges.atendimentoMkplace', 1));

        $this->assertTrue($aberta->fresh()->vistaPelaEquipe());
        $this->assertSame($this->admin->id, $aberta->fresh()->visto_por_user_id);
        Http::assertNothingSent();
    }

    public function test_abrir_conversa_do_tiktok_zera_o_contador_dela(): void
    {
        $aberta = $this->chat('tiktok_shop', 't1', 3);
        $this->chat('amazon', 'a1', 1);

        $this->actingAs($this->admin)->get("/admin/perguntas-marketplace?aba=chat-tiktok&conversa={$aberta->id}")
            ->assertOk()
            ->assertInertia(fn ($p) => $p
                ->where('chatMarketplace.selecionada.nao_lidas', 0)
                ->where('abas.chat-tiktok', 0)
                ->where('abas.chat-amazon', 1)
                ->where('sidebarBadges.atendimentoMkplace', 1));

        Http::assertNothingSent();
    }

    public function test_recarregar_parcial_da_aba_nao_marca_como_vista(): void
    {
        $c = $this->shopee('c1', 2);

        $this->actingAs($this->admin)
            ->withHeaders(['X-Inertia' => 'true', 'X-Inertia-Partial-Component' => 'Admin/PerguntasMarketplace/Index', 'X-Inertia-Partial-Data' => 'chat,abas,sidebarBadges'])
            ->get("/admin/perguntas-marketplace?aba=chat-shopee&conversa={$c->id}");

        $this->assertFalse($c->fresh()->vistaPelaEquipe());
        $this->assertSame(1, ShopeeChatConversa::query()->comNaoLidas()->count());
    }

    public function test_botao_marcar_como_vista_nao_chama_a_api(): void
    {
        $shopee = $this->shopee('c1', 2);
        $amazon = $this->chat('amazon', 'a1', 1);

        $this->actingAs($this->admin)->postJson("/admin/chat-shopee/{$shopee->id}/vista")->assertOk();
        $this->actingAs($this->admin)->postJson("/admin/chat-marketplace/amazon/{$amazon->id}/vista")->assertOk();
        $this->actingAs($this->admin)->postJson("/admin/chat-marketplace/tiktok_shop/{$amazon->id}/vista")->assertNotFound();

        $this->assertSame(0, ShopeeChatConversa::query()->comNaoLidas()->count());
        $this->assertSame(0, MarketplaceChatConversa::query()->comNaoLidas()->count());
        Http::assertNothingSent();
    }

    public function test_marcar_todas_como_vistas_zera_tudo(): void
    {
        $this->shopee('c1', 2);
        $this->shopee('c2', 5);
        $this->chat('amazon', 'a1', 1);
        $this->chat('tiktok_shop', 't1', 4);

        $this->actingAs($this->admin)->postJson('/admin/chat-marketplace/vistas')
            ->assertOk()->assertJson(['marcadas' => 4]);

        $this->actingAs($this->admin)->get('/admin/perguntas-marketplace')
            ->assertInertia(fn ($p) => $p
                ->where('abas.chat-shopee', 0)->where('abas.chat-amazon', 0)->where('abas.chat-tiktok', 0)
                ->where('sidebarBadges.chatsMkplaceNaoVistas', 0)
                ->where('sidebarBadges.atendimentoMkplace', 0));
        Http::assertNothingSent();
    }

    public function test_marcar_todas_de_uma_aba_so_mexe_nela(): void
    {
        $this->shopee('c1', 2);
        $this->chat('amazon', 'a1', 1);
        $this->chat('tiktok_shop', 't1', 4);

        $this->actingAs($this->admin)->postJson('/admin/chat-marketplace/vistas', ['canal' => 'tiktok_shop'])->assertOk()->assertJson(['marcadas' => 1]);
        $this->actingAs($this->admin)->postJson('/admin/chat-marketplace/vistas', ['canal' => 'mercado_livre'])->assertUnprocessable();

        $this->assertSame(1, ShopeeChatConversa::query()->comNaoLidas()->count());
        $this->assertSame(['amazon'], MarketplaceChatConversa::query()->comNaoLidas()->pluck('canal')->all());
    }

    public function test_sync_da_shopee_nao_reacende_conversa_vista_mas_mensagem_nova_volta_a_contar(): void
    {
        config(['services.shopee.api_base_url' => 'https://shopee.test', 'services.shopee.partner_id' => 1, 'services.shopee.partner_key' => 'k']);
        MarketplaceAccount::create([
            'channel' => MarketplaceAccount::CHANNEL_SHOPEE, 'status' => MarketplaceAccount::STATUS_CONNECTED,
            'seller_id' => '123', 'access_token' => 'fake', 'refresh_token' => 'fake',
            'token_expires_at' => now()->addHours(4), 'connected_at' => now(),
        ]);

        $conversa = fn (int $ts, string $ultima) => [
            'conversation_id' => 'c1', 'to_id' => self::CLIENTE, 'to_name' => 'maria', 'to_avatar' => '',
            'unread_count' => 2, 'latest_message_id' => $ultima, 'latest_message_type' => 'text',
            'latest_message_content' => ['text' => 'Cadê meu pedido?'], 'latest_message_from_id' => self::CLIENTE,
            'last_message_timestamp' => $ts,
        ];
        // Troca os fakes a cada passo (o Http::fake() do setUp responderia tudo vazio).
        $fake = function (array $c) {
            Http::swap(new HttpFactory);
            Http::fake([
                '*get_conversation_list*' => Http::response(['error' => '', 'response' => ['conversations' => [$c], 'page_result' => ['more' => false]]]),
                '*get_message*' => Http::response(['error' => '', 'response' => ['messages' => [], 'page_result' => ['page_size' => 50]]]),
            ]);
        };

        // 1) Chega, a equipe vê.
        $antes = now()->subHour()->timestamp;
        $fake($conversa($antes, 'm1'));
        $this->artisan('shopee:chat-sync')->assertSuccessful();
        $c = ShopeeChatConversa::firstOrFail();
        $this->assertSame(1, ShopeeChatConversa::query()->comNaoLidas()->count());

        $this->actingAs($this->admin)->postJson("/admin/chat-shopee/{$c->id}/vista")->assertOk();
        $this->assertSame(0, ShopeeChatConversa::query()->comNaoLidas()->count());

        // 2) Sync de novo: a Shopee ainda diz 2 não lidas, mas é a mesma mensagem.
        $this->artisan('shopee:chat-sync')->assertSuccessful();
        $this->assertSame(2, $c->fresh()->nao_lidas);
        $this->assertSame(0, ShopeeChatConversa::query()->comNaoLidas()->count());

        // 3) Mensagem nova do cliente: volta a contar.
        $fake($conversa($antes + 600, 'm2'));
        $this->artisan('shopee:chat-sync')->assertSuccessful();
        $this->assertSame(1, ShopeeChatConversa::query()->comNaoLidas()->count());
        $this->assertSame(2, $c->fresh()->naoVistas());

        $this->actingAs($this->admin)->get('/admin/perguntas-marketplace')
            ->assertInertia(fn ($p) => $p->where('sidebarBadges.atendimentoMkplace', 1));
    }

    public function test_sem_login_nao_marca(): void
    {
        $c = $this->shopee();
        $this->post("/admin/chat-shopee/{$c->id}/vista")->assertRedirect();
        $this->post('/admin/chat-marketplace/vistas')->assertRedirect();
        $this->assertFalse($c->fresh()->vistaPelaEquipe());
    }
}
