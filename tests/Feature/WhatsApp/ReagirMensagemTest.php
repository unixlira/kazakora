<?php

namespace Tests\Feature\WhatsApp;

use App\Models\User;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Support\WhatsAppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pedido do Lira 28/12/2026: reagir com emoji na mensagem do cliente (e na
 * nossa) pela tela de Conversas, como no WhatsApp.
 */
class ReagirMensagemTest extends TestCase
{
    use RefreshDatabase;

    private WhatsAppConversation $conversa;

    private WhatsAppMessage $doCliente;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.app_secret' => null,
            'services.whatsapp.access_token' => 'meta-token',
            'services.whatsapp.phone_number_id' => '123',
            'services.whatsapp.manuela_url' => null,
            'services.gemini.api_key' => null,
        ]);
        app(WhatsAppSettings::class)->setMany(['auto_reply_enabled' => false]);

        $this->conversa = WhatsAppConversation::paraNumero('5511999990000', 'kazakora', ['phone' => '5511999990000', 'ai_enabled' => true]);
        $this->doCliente = WhatsAppMessage::query()->create([
            'conversation_id' => $this->conversa->id,
            'wa_message_id' => 'wamid.CLIENTE',
            'direction' => 'inbound',
            'type' => 'text',
            'body' => 'Chegou, amei!',
            'status' => 'received',
            'received_at' => now(),
        ]);
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function reagir(User $user, string $emoji, ?WhatsAppMessage $alvo = null)
    {
        $alvo ??= $this->doCliente;

        return $this->actingAs($user)->postJson("/admin/whatsapp/conversas/{$this->conversa->id}/mensagens/{$alvo->id}/reacao", ['emoji' => $emoji]);
    }

    public function test_envia_reacao_pela_cloud_api_e_mostra_o_selo(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.REACAO']]])]);
        $preview = $this->conversa->fresh()->last_message_preview;

        $this->reagir($this->admin(), '❤️')
            ->assertOk()
            ->assertJsonPath('message.id', $this->doCliente->id)
            ->assertJsonPath('message.myReaction', '❤️')
            ->assertJsonPath('message.reactions', ['❤️']);

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/123/messages')
            && $r['type'] === 'reaction'
            && $r['to'] === '5511999990000'
            && $r['recipient_type'] === 'individual'
            && $r['reaction'] === ['message_id' => 'wamid.CLIENTE', 'emoji' => '❤️']);

        $reacao = WhatsAppMessage::query()->where('type', 'reaction')->sole();
        $this->assertSame(['outbound', 'sent', 'wamid.REACAO'], [$reacao->direction, $reacao->status, $reacao->wa_message_id]);

        // Reação não é resposta: não mexe na prévia da lista nem desliga a Manuela.
        $conversa = $this->conversa->fresh();
        $this->assertSame($preview, $conversa->last_message_preview);
        $this->assertTrue((bool) $conversa->ai_enabled);

        // Selo aparece ao abrir a conversa, e a reação não vira balão solto.
        $mensagens = $this->actingAs($this->admin())->getJson("/admin/whatsapp/conversas/{$this->conversa->id}/mensagens")->assertOk()->json('messages');
        $this->assertCount(1, $mensagens);
        $this->assertSame('❤️', $mensagens[0]['myReaction']);
        $this->assertTrue($mensagens[0]['canReact']);
    }

    public function test_emoji_vazio_remove_a_reacao(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::sequence()
            ->push(['messages' => [['id' => 'wamid.R1']]])
            ->push(['messages' => [['id' => 'wamid.R2']]])]);
        $admin = $this->admin();

        $this->reagir($admin, '👍')->assertOk()->assertJsonPath('message.myReaction', '👍');
        $this->reagir($admin, '')->assertOk()
            ->assertJsonPath('message.myReaction', null)
            ->assertJsonPath('message.reactions', []);

        Http::assertSent(fn (Request $r) => ($r['reaction'] ?? null) === ['message_id' => 'wamid.CLIENTE', 'emoji' => '']);
    }

    public function test_reacao_do_cliente_e_a_nossa_aparecem_juntas(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.NOSSA']]])]);
        $nossa = WhatsAppMessage::query()->create([
            'conversation_id' => $this->conversa->id,
            'wa_message_id' => 'wamid.NOSSA_MSG',
            'direction' => 'outbound',
            'type' => 'text',
            'body' => 'Que bom!',
            'status' => 'delivered',
            'sent_at' => now(),
        ]);

        // Cliente reage à nossa mensagem pelo webhook.
        $this->postJson('/api/webhooks/whatsapp', ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'metadata' => ['phone_number_id' => '123'],
            'contacts' => [['wa_id' => '5511999990000', 'profile' => ['name' => 'Cliente']]],
            'messages' => [['from' => '5511999990000', 'id' => 'wamid.RC', 'timestamp' => (string) now()->timestamp, 'type' => 'reaction', 'reaction' => ['message_id' => 'wamid.NOSSA_MSG', 'emoji' => '😂']]],
        ]]]]]])->assertOk();

        $this->reagir($this->admin(), '🙏', $nossa)
            ->assertOk()
            ->assertJsonPath('message.customerReaction', '😂')
            ->assertJsonPath('message.myReaction', '🙏')
            ->assertJsonPath('message.reactions', ['😂', '🙏']);
    }

    public function test_meta_recusou_devolve_erro_e_nao_marca_selo(): void
    {
        Http::fake(['graph.facebook.com/*' => Http::response(['error' => ['code' => 131047, 'message' => 'Re-engagement message']], 400)]);

        $this->reagir($this->admin(), '👍')->assertStatus(422)->assertJsonPath('message', 'Passou de 24 h da última mensagem do cliente: a Meta não deixa reagir.');

        $this->assertSame('failed', WhatsAppMessage::query()->where('type', 'reaction')->sole()->status);
        $mensagens = $this->actingAs($this->admin())->getJson("/admin/whatsapp/conversas/{$this->conversa->id}/mensagens")->json('messages');
        $this->assertNull($mensagens[0]['myReaction']);
    }

    public function test_recusa_texto_que_nao_e_emoji_e_mensagem_sem_wamid(): void
    {
        Http::fake();
        $admin = $this->admin();

        $this->reagir($admin, 'oi')->assertStatus(422);

        $semWamid = WhatsAppMessage::query()->create([
            'conversation_id' => $this->conversa->id,
            'direction' => 'outbound',
            'type' => 'text',
            'body' => 'rascunho',
            'status' => 'draft_no_token',
            'sent_at' => now(),
        ]);
        $this->reagir($admin, '👍', $semWamid)->assertStatus(422);

        Http::assertNothingSent();
    }

    public function test_mensagem_de_outra_conversa_da_404(): void
    {
        Http::fake();
        $outra = WhatsAppConversation::paraNumero('5511888880000', 'kazakora', ['phone' => '5511888880000']);

        $this->actingAs($this->admin())
            ->postJson("/admin/whatsapp/conversas/{$outra->id}/mensagens/{$this->doCliente->id}/reacao", ['emoji' => '👍'])
            ->assertNotFound();

        Http::assertNothingSent();
    }
}
