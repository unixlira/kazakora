<?php
namespace Tests\Feature\WhatsApp;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KoraZapPrefixTest extends TestCase
{
    use RefreshDatabase;

    // MakesHttpRequests::prepareUrlForRequest trims trailing slashes (including call()).
    // Dispatch the real URI through the HTTP kernel instead of changing canonicalization.
    private function getRawUri(string $uri)
    {
        $request = \Illuminate\Http\Request::create($uri, 'GET');
        $this->assertSame(parse_url($uri, PHP_URL_PATH), $request->server('REQUEST_URI'));
        $kernel = app(\Illuminate\Contracts\Http\Kernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);
        return $this->createTestResponse($response, $request);
    }

    public function test_spec_manifest_canonical_e_query(): void
    {
        $m = $this->get('/kora-zap/manifest.webmanifest')->assertOk()->json();
        $this->assertStringStartsWith($m['scope'], $m['start_url']);
        $this->get('https://app.kazakora.com/kora-zap?c=17')->assertStatus(308)->assertRedirect('https://app.kazakora.com/kora-zap/?c=17');
    }

    public function test_spec_login_html_assets_isolados(): void
    {
        $html = $this->get('/kora-zap/entrar')->assertOk()->getContent();
        $this->assertStringNotContainsString('/images/marca/', $html);
        $this->assertStringNotContainsString('/build/assets/', str_replace('/kora-zap/build/assets/', '', $html));
        $this->get('/kora-zap/icons/icon-192.png')->assertOk();
    }

    public function test_spec_expiracao_inertia_e_legado(): void
    {
        foreach (['/kora-zap/conversas/atualizacoes' => '/kora-zap/entrar', '/admin' => '/entrar'] as $path => $login) {
            $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
            $version = (string) app(\App\Http\Middleware\HandleInertiaRequests::class)->version(\Illuminate\Http\Request::create($path));
            $this->withSession(['login_at' => now()->subHours(9)->timestamp])
                ->get($path, ['X-Inertia' => 'true', 'X-Inertia-Version' => $version])->assertStatus(409)->assertHeader('X-Inertia-Location', url($login));
            $this->assertGuest();
            $this->assertFalse(session()->has('login_at'));
        }
    }

    public function test_spec_expiracao_sem_versao_recarrega_e_entao_exige_login(): void
    {
        $path = '/kora-zap/conversas/atualizacoes';
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->withSession(['login_at' => now()->subHours(9)->timestamp])
            ->get($path, ['X-Inertia' => 'true'])
            ->assertStatus(409)->assertHeader('X-Inertia-Location', url($path));
        $this->assertGuest();
        // Browser full reload after version mismatch must land on contextual login.
        $this->get($path)->assertRedirect(url('/kora-zap/entrar'));
    }

    public function test_spec_middleware_expira_diretamente_sem_inertia_outer(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $request = \Illuminate\Http\Request::create(url('/kora-zap/conversas/atualizacoes'));
        $request->headers->set('X-Inertia', 'true');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('login_at', now()->subHours(9)->timestamp);
        $request->session()->put('spec_private_marker', 'must-be-cleared');
        $request->session()->regenerateToken();
        $oldToken = $request->session()->token();
        $oldSessionId = $request->session()->getId();
        $previousRequest = app('request');
        app()->instance('request', $request);
        try {
            $response = app(\App\Http\Middleware\KoraZapContext::class)->handle($request,
                fn ($r) => app(\App\Http\Middleware\ExpireStaleSession::class)->handle($r,
                    function () { $this->fail('Expired session reached protected handler'); }));
        } finally {
            app()->instance('request', $previousRequest);
        }
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame(url('/kora-zap/entrar'), $response->headers->get('X-Inertia-Location'));
        $this->assertGuest();
        $this->assertFalse($request->session()->has('login_at'));
        $this->assertFalse($request->session()->has('spec_private_marker'));
        $this->assertNotSame($oldSessionId, $request->session()->getId());
        $this->assertNotSame($oldToken, $request->session()->token());
    }

    public function test_spec_recaller_prefixado_valido_e_invalido(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'remember_token' => 'token-sintetico']);
        $cookie = \Illuminate\Support\Facades\Auth::guard('web')->getRecallerName();
        $old = now()->subHours(9)->timestamp;
        $this->actingAs($admin)->withSession(['login_at' => $old])->withCookie($cookie, $admin->id.'|token-sintetico|'.$admin->getAuthPassword())
            ->get('/kora-zap/conversas/atualizacoes')->assertOk();
        $this->assertAuthenticatedAs($admin);
        $this->assertSame($old, session('login_at'));
        $this->withCookie($cookie, $admin->id.'|invalido|x')->get('/kora-zap/conversas/atualizacoes')->assertRedirect(url('/kora-zap/entrar'));
        $this->assertGuest();
    }

    public function test_prefixo_exige_login_contextual(): void
    {
        $this->get('https://app.kazakora.com/kora-zap')->assertStatus(308)->assertRedirect('https://app.kazakora.com/kora-zap/');
        $this->getRawUri('https://app.kazakora.com/kora-zap/')->assertRedirect('https://app.kazakora.com/kora-zap/entrar');
    }

    public function test_manifesto_e_worker_contextuais(): void
    {
        $this->get('/kora-zap/manifest.webmanifest')->assertOk()->assertJsonPath('start_url', '/kora-zap/')->assertJsonPath('scope', '/kora-zap/')->assertJsonPath('icons.0.src', '/kora-zap/icons/icon-192.png');
        $this->get('/kora-zap/sw.js')->assertOk()->assertHeader('Service-Worker-Allowed', '/kora-zap/')->assertSee("'/kora-zap'", false);
        $this->get('/kora-zap-outro')->assertNotFound();
    }

    public function test_cliente_nao_abre_caixa_nem_api(): void
    {
        $this->actingAs(User::factory()->create(['role' => User::ROLE_CUSTOMER]));
        $this->getRawUri('https://app.kazakora.com/kora-zap/')->assertForbidden();
        $this->getJson('/kora-zap/conversas/atualizacoes')->assertForbidden();
    }

    public function test_admin_recebe_endpoints_do_prefixo(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->actingAs(User::factory()->create(['role' => User::ROLE_ADMIN]));
        $this->getRawUri('https://app.kazakora.com/kora-zap/')->assertOk()->assertSee('/kora-zap/manifest.webmanifest', false)->assertInertia(fn ($p) => $p->component('Admin/WhatsApp/App')->where('appConfig.escopo', '/kora-zap')->where('appConfig.api', '/kora-zap/conversas'));
    }

    public function test_senha_admin_mantem_2fa_contextual(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        $user = User::factory()->create(['role' => User::ROLE_ADMIN, 'password' => \Illuminate\Support\Facades\Hash::make('senha-sintetica')]);
        $this->post('/kora-zap/entrar', ['email' => $user->email, 'password' => 'senha-sintetica'])->assertRedirect('/kora-zap/entrar/codigo');
        $this->assertGuest();
        $this->get('/kora-zap/entrar/codigo')->assertOk()->assertInertia(fn ($p) => $p->where('authPrefix', '/kora-zap'));
    }

    public function test_cookie_host_only_e_seguro(): void
    {
        $response = $this->get('https://app.kazakora.com/kora-zap/entrar')->assertOk();
        $cookies = array_filter($response->headers->getCookies(), fn ($c) => $c->getName() === config('session.cookie'));
        $this->assertNotEmpty($cookies);
        foreach ($cookies as $cookie) {
            $this->assertNull($cookie->getDomain());
            $this->assertTrue($cookie->isSecure());
            $this->assertTrue($cookie->isHttpOnly());
            $this->assertSame('lax', $cookie->getSameSite());
        }
    }

    public function test_intended_externo_e_rejeitado(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $request = \Illuminate\Http\Request::create('https://app.kazakora.com/kora-zap/entrar/codigo', 'POST');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('url.intended', 'https://evil.test/kora-zap?c=1');
        $response = app(\App\Modules\Auth\Http\Controllers\AuthenticatedSessionController::class)->concluirLogin($request, $user, app(\App\Modules\Inventory\Support\LowStockAlertService::class));
        $this->assertSame(url('/kora-zap/'), $response->getTargetUrl());
    }

    public function test_intended_de_api_volta_para_a_tela_do_app(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);
        foreach (['/kora-zap/conversas/atualizacoes?since=2026-12-05T20:00:00Z', '/kora-zap/sw.js', '/kora-zap/manifest.webmanifest', '/kora-zap/conversas/91/mensagens'] as $intended) {
            $request = \Illuminate\Http\Request::create('https://app.kazakora.com/kora-zap/entrar/codigo', 'POST');
            $request->setLaravelSession(app('session.store'));
            $request->session()->put('url.intended', 'https://app.kazakora.com'.$intended);
            $response = app(\App\Modules\Auth\Http\Controllers\AuthenticatedSessionController::class)->concluirLogin($request, $user, app(\App\Modules\Inventory\Support\LowStockAlertService::class));
            $this->assertSame(url('/kora-zap/'), $response->getTargetUrl(), $intended);
        }
    }

    public function test_intended_da_tela_com_conversa_e_mantido(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $request = \Illuminate\Http\Request::create('https://app.kazakora.com/kora-zap/entrar/codigo', 'POST');
        $request->setLaravelSession(app('session.store'));
        $request->session()->put('url.intended', 'https://app.kazakora.com/kora-zap/?c=91');
        $response = app(\App\Modules\Auth\Http\Controllers\AuthenticatedSessionController::class)->concluirLogin($request, $user, app(\App\Modules\Inventory\Support\LowStockAlertService::class));
        $this->assertSame(url('/kora-zap/?c=91'), $response->getTargetUrl());
    }

    public function test_manifesto_e_worker_nao_viram_pagina_anterior(): void
    {
        $this->get('https://app.kazakora.com/kora-zap/entrar')->assertOk();
        foreach (['/kora-zap/manifest.webmanifest', '/kora-zap/sw.js'] as $arquivo) {
            $this->get('https://app.kazakora.com'.$arquivo)->assertOk();
            $this->assertSame('https://app.kazakora.com/kora-zap/entrar', session()->previousUrl(), $arquivo);
        }
    }

    public function test_csrf_real_recusa_login_sem_token(): void
    {
        $this->app->bind(\Illuminate\Foundation\Http\Middleware\PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends \Illuminate\Foundation\Http\Middleware\PreventRequestForgery {
            protected function runningUnitTests() { return false; }
        });
        $this->post('/kora-zap/entrar', [])->assertStatus(419);
    }

    public function test_codigo_sem_pendencia_volta_ao_login_contextual(): void
    {
        $this->get('/kora-zap/entrar/codigo')->assertRedirect('/kora-zap/entrar');
    }
}
