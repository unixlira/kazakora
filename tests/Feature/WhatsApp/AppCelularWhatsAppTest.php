<?php

namespace Tests\Feature\WhatsApp;

use App\Models\RolePermission;
use App\Models\User;
use App\Modules\WhatsApp\Jobs\AvisarCelularMensagemRecebida;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Models\WhatsAppPushInscricao;
use App\Modules\WhatsApp\Support\AvisoNoCelular;
use App\Modules\WhatsApp\Support\WhatsAppSettings;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Minishlink\WebPush\VAPID;
use RuntimeException;
use Tests\TestCase;

/**
 * App de celular das conversas do WhatsApp (Kora Zap, 29/11/2026): tela
 * própria, inscrição no aviso (Web Push) e o disparo do aviso quando o
 * cliente escreve.
 */
class AppCelularWhatsAppTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $vapid = VAPID::createVapidKeys();
        config([
            'services.whatsapp.app_secret' => null,
            'services.whatsapp.access_token' => 'meta-token',
            'services.whatsapp.phone_number_id' => '123',
            'services.whatsapp.numeros.ferrakora.phone_number_id' => '456',
            'services.whatsapp.numeros.ferrakora.access_token' => 'ferra-token',
            'services.whatsapp.manuela_url' => null,
            'services.gemini.api_key' => null,
            'services.webpush.public_key' => $vapid['publicKey'],
            'services.webpush.private_key' => $vapid['privateKey'],
            'services.webpush.subject' => 'mailto:teste@kazakora.com',
        ]);

        app(WhatsAppSettings::class)->setMany(['auto_reply_enabled' => false]);
        Http::fake(['graph.facebook.com/*' => Http::response(['messages' => [['id' => 'wamid.OUT1']]])]);
    }

    private function inbound(string $id, string $text, string $phoneNumberId = '123', string $type = 'text'): array
    {
        $message = ['from' => '5511999990000', 'id' => $id, 'timestamp' => (string) now()->timestamp, 'type' => $type];
        if ($type === 'reaction') {
            $message['reaction'] = ['message_id' => 'wamid.X', 'emoji' => '👍'];
        } else {
            $message['text'] = ['body' => $text];
        }

        return ['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => [
            'messaging_product' => 'whatsapp',
            'metadata' => ['display_phone_number' => '5511900000000', 'phone_number_id' => $phoneNumberId],
            'contacts' => [['wa_id' => '5511999990000', 'profile' => ['name' => 'Maria Cliente']]],
            'messages' => [$message],
        ]]]]]];
    }

    /** Chaves de um navegador de mentira (P-256), para a criptografia do push funcionar. */
    private function chavesDoNavegador(): array
    {
        $chave = openssl_pkey_new(['curve_name' => 'prime256v1', 'private_key_type' => OPENSSL_KEYTYPE_EC]);
        $ec = openssl_pkey_get_details($chave)['ec'];
        $b64 = fn (string $bin) => rtrim(strtr(base64_encode($bin), '+/', '-_'), '=');

        return ['p256dh' => $b64("\x04".str_pad($ec['x'], 32, "\0", STR_PAD_LEFT).str_pad($ec['y'], 32, "\0", STR_PAD_LEFT)), 'auth' => $b64(random_bytes(16))];
    }

    // ---------- Tela e permissão ----------

    public function test_tela_do_app_exige_login(): void
    {
        $this->get('/admin/app/whatsapp')->assertRedirect(route('entrar'));
    }

    public function test_tela_do_app_exige_acesso_a_caixa(): void
    {
        $cliente = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $this->actingAs($cliente)->get('/admin/app/whatsapp')->assertForbidden();

        // Equipe sem a permissão de pedidos (a mesma da tela de Conversas) também não entra.
        RolePermission::query()->where('role', User::ROLE_SUBSCRIBER)->where('permission', 'pedidos.view')->delete();
        $semPermissao = User::factory()->create(['role' => User::ROLE_SUBSCRIBER]);
        $this->actingAs($semPermissao)->get('/admin/app/whatsapp')->assertForbidden();
        $this->actingAs($semPermissao)->postJson('/admin/app/whatsapp/aviso', [])->assertForbidden();
    }

    public function test_admin_abre_o_app_com_a_chave_publica_do_aviso(): void
    {
        // As telas ficam em resources/js/Modules (não em Pages).
        config(['inertia.testing.ensure_pages_exist' => false]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get('/admin/app/whatsapp')
            ->assertOk()
            ->assertSee('/admin/app/whatsapp/manifest.webmanifest', false)
            ->assertSee('apple-mobile-web-app-capable', false)
            ->assertInertia(fn ($page) => $page
                ->component('Admin/WhatsApp/App')
                ->where('push.chavePublica', config('services.webpush.public_key'))
                ->has('conversations'));
    }

    public function test_sem_chaves_vapid_o_app_abre_sem_aviso(): void
    {
        config(['services.webpush.public_key' => null, 'services.webpush.private_key' => null]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $this->actingAs($admin)->get('/admin/app/whatsapp')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('push.chavePublica', null));

        $this->actingAs($admin)->postJson('/admin/app/whatsapp/aviso', [
            'endpoint' => 'https://fcm.googleapis.com/fcm/send/abc',
            'keys' => $this->chavesDoNavegador(),
        ])->assertStatus(503);
    }

    public function test_manifesto_e_service_worker_sao_publicos_e_presos_ao_escopo_do_app(): void
    {
        $this->get('/admin/app/whatsapp/manifest.webmanifest')
            ->assertOk()
            ->assertJsonPath('start_url', '/admin/app/whatsapp')
            ->assertJsonPath('scope', '/admin/app/whatsapp')
            ->assertJsonPath('display', 'standalone');

        $sw = $this->get('/admin/app/whatsapp/sw.js')->assertOk()
            ->assertHeader('Service-Worker-Allowed', '/admin/app/whatsapp');
        $this->assertStringContainsString('javascript', $sw->headers->get('Content-Type'));
    }

    // ---------- Inscrição do aparelho ----------

    public function test_inscricao_salva_atualiza_e_remove_so_a_do_proprio_usuario(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $outro = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $endpoint = 'https://fcm.googleapis.com/fcm/send/aparelho-1';

        $this->actingAs($admin)->postJson('/admin/app/whatsapp/aviso', ['endpoint' => $endpoint, 'keys' => $this->chavesDoNavegador()])->assertOk();
        $this->actingAs($admin)->postJson('/admin/app/whatsapp/aviso', ['endpoint' => $endpoint, 'keys' => $this->chavesDoNavegador()])->assertOk();
        $this->assertSame(1, WhatsAppPushInscricao::query()->count());
        $this->assertSame($admin->id, WhatsAppPushInscricao::query()->sole()->user_id);

        $this->actingAs($admin)->postJson('/admin/app/whatsapp/aviso', ['endpoint' => 'http://inseguro.test/x', 'keys' => $this->chavesDoNavegador()])->assertStatus(422);

        // Outro usuário não apaga a inscrição de quem não é ele.
        $this->actingAs($outro)->deleteJson('/admin/app/whatsapp/aviso', ['endpoint' => $endpoint])->assertOk()->assertJsonPath('apagadas', 0);
        $this->assertSame(1, WhatsAppPushInscricao::query()->count());

        $this->actingAs($admin)->deleteJson('/admin/app/whatsapp/aviso', ['endpoint' => $endpoint])->assertOk()->assertJsonPath('apagadas', 1);
        $this->assertSame(0, WhatsAppPushInscricao::query()->count());
    }

    // ---------- Disparo do aviso ----------

    public function test_mensagem_do_cliente_dispara_o_aviso_e_mensagem_da_loja_nao(): void
    {
        Bus::fake([AvisarCelularMensagemRecebida::class]);

        $this->postJson('/api/webhooks/whatsapp', $this->inbound('wamid.IN1', 'Oi, tem a furadeira?', '456'))->assertOk();

        $recebida = WhatsAppMessage::query()->where('wa_message_id', 'wamid.IN1')->sole();
        Bus::assertDispatched(AvisarCelularMensagemRecebida::class, fn ($job) => $job->messageId === $recebida->id);
        Bus::assertDispatchedTimes(AvisarCelularMensagemRecebida::class, 1);

        // Reentrega da Meta (mesmo id) não avisa de novo; reação não avisa.
        $this->postJson('/api/webhooks/whatsapp', $this->inbound('wamid.IN1', 'Oi, tem a furadeira?', '456'))->assertOk();
        $this->postJson('/api/webhooks/whatsapp', $this->inbound('wamid.R1', '', '456', 'reaction'))->assertOk();
        Bus::assertDispatchedTimes(AvisarCelularMensagemRecebida::class, 1);

        // Resposta da equipe (outbound) não avisa.
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->actingAs($admin)->postJson("/admin/whatsapp/conversas/{$recebida->conversation_id}/mensagens", ['body' => 'Tem sim!'])->assertOk();
        Bus::assertDispatchedTimes(AvisarCelularMensagemRecebida::class, 1);
    }

    public function test_sem_chaves_vapid_o_webhook_nem_enfileira_aviso(): void
    {
        config(['services.webpush.public_key' => null, 'services.webpush.private_key' => null]);
        Bus::fake([AvisarCelularMensagemRecebida::class]);

        $this->postJson('/api/webhooks/whatsapp', $this->inbound('wamid.IN2', 'Oi'))->assertOk();

        Bus::assertNotDispatched(AvisarCelularMensagemRecebida::class);
    }

    public function test_webhook_responde_200_mesmo_se_o_aviso_falhar(): void
    {
        $this->app->instance(AvisoNoCelular::class, new class extends AvisoNoCelular
        {
            public function enviar(WhatsAppMessage $message): int
            {
                throw new RuntimeException('serviço de push fora do ar');
            }
        });

        $this->postJson('/api/webhooks/whatsapp', $this->inbound('wamid.IN3', 'Oi, chegou?'))
            ->assertOk()
            ->assertJsonPath('status', 'ok');

        $this->assertDatabaseHas('whatsapp_messages', ['wa_message_id' => 'wamid.IN3', 'direction' => 'inbound']);
    }

    public function test_aviso_vai_para_quem_tem_acesso_e_inscricao_vencida_e_apagada(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        RolePermission::query()->where('role', User::ROLE_SUBSCRIBER)->where('permission', 'pedidos.view')->delete();
        $semAcesso = User::factory()->create(['role' => User::ROLE_SUBSCRIBER]);
        $cria = fn (User $u, string $endpoint) => WhatsAppPushInscricao::query()->create(['user_id' => $u->id, 'endpoint' => $endpoint, 'endpoint_hash' => WhatsAppPushInscricao::hashDo($endpoint)] + $this->chavesDoNavegador());
        $ativa = $cria($admin, 'https://fcm.googleapis.com/fcm/send/ativa');
        $vencida = $cria($admin, 'https://fcm.googleapis.com/fcm/send/vencida');
        $cria($semAcesso, 'https://fcm.googleapis.com/fcm/send/sem-acesso');

        $conversa = WhatsAppConversation::query()->create(['wa_id' => '5511999990000', 'phone' => '5511999990000', 'profile_name' => 'Maria Cliente', 'loja' => 'ferrakora', 'status' => 'open']);
        $mensagem = WhatsAppMessage::query()->create(['conversation_id' => $conversa->id, 'wa_message_id' => 'wamid.P1', 'direction' => 'inbound', 'type' => 'text', 'body' => 'Quero a parafusadeira', 'status' => 'received', 'received_at' => now()]);

        $conteudo = AvisoNoCelular::conteudo($mensagem->load('conversation'));
        $this->assertSame('Maria Cliente · FerraKora', $conteudo['title']);
        $this->assertSame('Quero a parafusadeira', $conteudo['body']);
        $this->assertSame('/admin/app/whatsapp?c='.$conversa->id, $conteudo['url']);

        $enviados = [];
        $mock = new MockHandler([
            function ($request) use (&$enviados) {
                $enviados[] = (string) $request->getUri();

                return str_contains((string) $request->getUri(), 'vencida') ? new GuzzleResponse(410) : new GuzzleResponse(201);
            },
            function ($request) use (&$enviados) {
                $enviados[] = (string) $request->getUri();

                return str_contains((string) $request->getUri(), 'vencida') ? new GuzzleResponse(410) : new GuzzleResponse(201);
            },
        ]);
        $aviso = new AvisoNoCelular(['handler' => HandlerStack::create($mock)]);

        $this->assertSame(1, $aviso->enviar($mensagem));
        $this->assertCount(2, $enviados);
        $this->assertNotContains('https://fcm.googleapis.com/fcm/send/sem-acesso', $enviados);
        $this->assertModelMissing($vencida);
        $this->assertNotNull($ativa->fresh()->ultimo_aviso_em);

        // Mensagem da loja nunca avisa.
        $saida = WhatsAppMessage::query()->create(['conversation_id' => $conversa->id, 'direction' => 'outbound', 'type' => 'text', 'body' => 'Oi!', 'status' => 'sent', 'sent_by' => 'manuela']);
        $this->assertSame(0, $aviso->enviar($saida));
    }

    public function test_cabecalho_do_app_nao_renova_sessao_fora_das_rotas_whatsapp(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'remember_token' => 'token-sintetico']);
        $cookie = Auth::guard('web')->getRecallerName();
        $valor = $admin->id.'|token-sintetico|'.$admin->getAuthPassword();
        $this->actingAs($admin)->withSession(['login_at' => now()->subHours(9)->timestamp])
            ->withCookie($cookie, $valor)->withHeader('X-Kora-App', '1')
            ->get('/admin')->assertRedirect(route('entrar'));
    }

    public function test_inscricao_rejeita_endpoint_https_fora_dos_servicos_push(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        foreach (['https://127.0.0.1/push', 'https://localhost/push', 'https://fcm.googleapis.com.evil.test/push'] as $endpoint) {
            $this->actingAs($admin)->postJson('/admin/app/whatsapp/aviso', [
                'endpoint' => $endpoint, 'keys' => $this->chavesDoNavegador(),
            ])->assertStatus(422);
        }
        $this->assertDatabaseCount('whatsapp_push_inscricoes', 0);
    }

    public function test_inscricao_aceita_provedores_android_firefox_e_iphone(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        foreach (['fcm.googleapis.com', 'android.googleapis.com', 'updates.push.services.mozilla.com', 'web.push.apple.com'] as $host) {
            $this->actingAs($admin)->postJson('/admin/app/whatsapp/aviso', [
                'endpoint' => 'https://'.$host.'/fixture', 'keys' => $this->chavesDoNavegador(),
            ])->assertOk();
        }
        $this->assertDatabaseCount('whatsapp_push_inscricoes', 4);
    }

    public function test_app_e_manifesto_permanecem_no_host_do_painel(): void
    {
        $this->get('https://painel.kazakora.com/admin/app/whatsapp/manifest.webmanifest')
            ->assertOk()->assertJsonPath('start_url', '/admin/app/whatsapp');
        $this->get('https://painel.kazakora.com/admin/app/whatsapp')
            ->assertRedirect('https://painel.kazakora.com/entrar');
    }

    public function test_cabecalho_do_app_renova_sessao_nos_endpoints_compartilhados_da_caixa(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'remember_token' => 'token-sintetico']);
        $cookie = Auth::guard('web')->getRecallerName();
        $this->actingAs($admin)->withSession(['login_at' => now()->subHours(9)->timestamp])
            ->withCookie($cookie, $admin->id.'|token-sintetico|'.$admin->getAuthPassword())
            ->withHeader('X-Kora-App', '1')->get('/admin/whatsapp/conversas/atualizacoes')->assertOk();
    }

    public function test_app_nao_renova_o_teto_do_painel_na_mesma_sessao(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'remember_token' => 'token-sintetico']);
        $cookie = Auth::guard('web')->getRecallerName();
        $loginAt = now()->subHours(9)->timestamp;
        $this->actingAs($admin)->withSession(['login_at' => $loginAt])
            ->withCookie($cookie, $admin->id.'|token-sintetico|'.$admin->getAuthPassword())
            ->withHeader('X-Kora-App', '1')->get('/admin/whatsapp/conversas/atualizacoes')
            ->assertOk()->assertSessionHas('login_at', $loginAt);
        $this->withoutHeader('X-Kora-App')->get('/admin')->assertRedirect(route('entrar'));
    }

    public function test_remember_falso_sem_header_ou_de_outro_usuario_nao_libera_app(): void
    {
        foreach ([null, '999|token-sintetico|x', '1|invalido|x'] as $valor) {
            $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'remember_token' => 'token-sintetico']);
            $this->actingAs($admin)->withSession(['login_at' => now()->subHours(9)->timestamp]);
            $cookie = Auth::guard('web')->getRecallerName();
            $this->withCookie($cookie, $valor ?? '')->withHeader('X-Kora-App', '1')
                ->get('/admin/whatsapp/conversas/atualizacoes')->assertRedirect(route('entrar'));
        }
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'remember_token' => 'token-sintetico']);
        $this->actingAs($admin)->withSession(['login_at' => now()->subHours(9)->timestamp])
            ->withCookie(Auth::guard('web')->getRecallerName(), $admin->id.'|token-sintetico|x')
            ->withoutHeader('X-Kora-App')->get('/admin/whatsapp/conversas/atualizacoes')->assertRedirect(route('entrar'));
    }

    // ---------- Sessão no app ----------

    public function test_app_com_lembrar_de_mim_nao_cai_no_teto_de_8h_e_o_resto_do_painel_cai(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'remember_token' => 'token-do-celular-123']);
        $cookie = Auth::guard('web')->getRecallerName();
        $valor = $admin->id.'|token-do-celular-123|'.$admin->getAuthPassword();
        $velha = ['login_at' => now()->subHours(9)->timestamp];

        $this->actingAs($admin)->withSession($velha)->withCookie($cookie, $valor)
            ->get('/admin/app/whatsapp')->assertOk();

        // Cookie com token errado não renova.
        $this->actingAs($admin)->withSession($velha)->withCookie($cookie, $admin->id.'|outro|x')
            ->get('/admin/app/whatsapp')->assertRedirect(route('entrar'));

        // Tela do computador continua com o teto de 8h, mesmo com o cookie.
        $this->actingAs($admin)->withSession($velha)->withCookie($cookie, $valor)
            ->get('/admin/whatsapp/conversas')->assertRedirect(route('entrar'));
    }
}
