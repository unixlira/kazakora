<?php

namespace Tests\Feature\Magalu;

use App\Models\User;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Services\Magalu\MagaluClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MagaluOAuthTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.magalu.client_id' => 'cli-123',
            'services.magalu.client_secret' => 'seg-456',
            'services.magalu.redirect_uri' => 'https://kazakora.com/api/magalu/callback',
        ]);
    }

    public function test_conectar_manda_para_o_login_do_id_magalu_com_escopos_e_tenant(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);

        $location = $this->actingAs($admin)->get('/api/magalu/auth')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://id.magalu.com/login?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $q);
        $this->assertSame('cli-123', $q['client_id']);
        $this->assertSame('https://kazakora.com/api/magalu/callback', $q['redirect_uri']);
        $this->assertSame('code', $q['response_type']);
        $this->assertSame('true', $q['choose_tenants']);
        $this->assertStringContainsString('open:order-order-seller:read', $q['scope']);
        $this->assertStringContainsString('services:conversations-seller:write', $q['scope']);
        $this->assertNotEmpty($q['state']);
    }

    public function test_retorno_troca_o_code_por_token_e_salva_a_conta(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $location = $this->actingAs($admin)->get('/api/magalu/auth')->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);

        Http::fake(['https://id.magalu.com/oauth/token' => Http::response([
            'access_token' => 'acc-1', 'refresh_token' => 'ref-1', 'token_type' => 'Bearer', 'expires_in' => 7200, 'scope' => 'open:order-order-seller:read',
        ])]);

        $this->actingAs($admin)->get('/api/magalu/callback?code=c0d3&state='.$q['state'])
            ->assertRedirect('/admin/integracoes')->assertSessionHas('success');

        Http::assertSent(fn (Request $r) => $r->url() === 'https://id.magalu.com/oauth/token'
            && $r['grant_type'] === 'authorization_code' && $r['code'] === 'c0d3'
            && $r['client_secret'] === 'seg-456' && $r['redirect_uri'] === 'https://kazakora.com/api/magalu/callback');

        $conta = MarketplaceAccount::query()->where('channel', MarketplaceAccount::CHANNEL_MAGALU)->first();
        $this->assertTrue($conta->isConnected());
        $this->assertSame('acc-1', $conta->access_token);
        $this->assertSame('ref-1', $conta->refresh_token);
    }

    public function test_state_invalido_nao_conecta(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        Http::fake();

        $this->actingAs($admin)->get('/api/magalu/callback?code=x&state=forjado')
            ->assertRedirect('/admin/integracoes')->assertSessionHas('error');

        Http::assertNothingSent();
        $this->assertFalse(MarketplaceAccount::query()->where('channel', MarketplaceAccount::CHANNEL_MAGALU)->exists());
    }

    public function test_token_vencido_e_renovado_antes_de_chamar_a_api(): void
    {
        MarketplaceAccount::query()->create([
            'channel' => MarketplaceAccount::CHANNEL_MAGALU, 'status' => MarketplaceAccount::STATUS_CONNECTED,
            'access_token' => 'velho', 'refresh_token' => 'ref-velho', 'token_expires_at' => now()->subMinute(),
        ]);

        Http::fake([
            'https://id.magalu.com/oauth/token' => Http::response(['access_token' => 'novo', 'refresh_token' => 'ref-novo', 'expires_in' => 7200]),
            'https://api.magalu.com/seller/v1/deliveries*' => Http::response(['results' => []]),
        ]);

        app(MagaluClient::class)->get('/seller/v1/deliveries', ['_limit' => 1]);

        Http::assertSent(fn (Request $r) => str_starts_with($r->url(), 'https://api.magalu.com/seller/v1/deliveries') && $r->hasHeader('Authorization', 'Bearer novo'));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://id.magalu.com/oauth/token' && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'ref-velho');
    }
}
