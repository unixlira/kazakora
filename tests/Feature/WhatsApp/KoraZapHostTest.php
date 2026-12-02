<?php

namespace Tests\Feature\WhatsApp;

use App\Models\User;
use App\Modules\Auth\Mail\CodigoLoginMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Caracterização do candidato v4 na nova origem; sem senha ou SSO próprios. */
class KoraZapHostTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://zap.kazakora.com';

    public function test_manifest_login_assets_cookie_e_canonical_preservam_origem_zap(): void
    {
        $this->get(self::HOST.'/kora-zap?c=17')->assertStatus(308)
            ->assertRedirect(self::HOST.'/kora-zap/?c=17');
        $this->get(self::HOST.'/kora-zap/manifest.webmanifest')->assertOk()
            ->assertJsonPath('start_url', '/kora-zap/')->assertJsonPath('scope', '/kora-zap/');
        $response = $this->get(self::HOST.'/kora-zap/entrar')->assertOk()
            ->assertSee('/kora-zap/build/assets/', false);
        $this->assertStringNotContainsString('painel.kazakora.com/entrar', $response->getContent());
        $cookies = array_filter($response->headers->getCookies(), fn ($cookie) => $cookie->getName() === config('session.cookie'));
        $this->assertNotEmpty($cookies);
        foreach ($cookies as $cookie) {
            $this->assertNull($cookie->getDomain());
            $this->assertTrue($cookie->isSecure());
            $this->assertTrue($cookie->isHttpOnly());
        }
        $this->get(self::HOST.'/kora-zap/conversas/atualizacoes')
            ->assertRedirect(self::HOST.'/kora-zap/entrar');
    }

    public function test_senha_e_codigo_admin_abrem_apenas_destino_local_e_sair_permanece_no_zap(): void
    {
        config(['auth.admin_2fa.ativo' => true]);
        Mail::fake();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $this->withSession(['url.intended' => self::HOST.'/kora-zap/?c=17'])
            ->post(self::HOST.'/kora-zap/entrar', ['email' => $admin->email, 'password' => 'password'])
            ->assertRedirect(self::HOST.'/kora-zap/entrar/codigo');
        $this->assertGuest();
        $codigo = null;
        Mail::assertSent(CodigoLoginMail::class, function ($mail) use (&$codigo) {
            $codigo = $mail->codigo;
            return true;
        });
        // Laravel UrlGenerator removes the slash; KoraZapContext canonicalizes the following GET.
        $this->post(self::HOST.'/kora-zap/entrar/codigo', ['codigo' => $codigo])
            ->assertRedirect(self::HOST.'/kora-zap?c=17');
        $this->assertAuthenticatedAs($admin);
        $this->post(self::HOST.'/kora-zap/sair')->assertRedirect(self::HOST.'/kora-zap/entrar');
        $this->assertGuest();
    }

    public function test_worker_servido_rebaseia_push_legado_na_mesma_origem_sem_painel(): void
    {
        $this->get(self::HOST.'/kora-zap/sw.js')->assertOk()
            ->assertHeader('Service-Worker-Allowed', '/kora-zap/')
            ->assertSee("const APP_SCOPE = '/kora-zap'", false)
            ->assertSee("dados.url.replace(", false)
            ->assertSee("dados.icon = '/kora-zap/icons/icon-192.png'", false)
            ->assertDontSee('https://painel.kazakora.com', false);
    }
}
