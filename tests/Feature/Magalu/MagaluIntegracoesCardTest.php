<?php

namespace Tests\Feature\Magalu;

use App\Models\User;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Card da Magalu em Admin > Integrações (17/12/2026: a integração não aparecia na tela). */
class MagaluIntegracoesCardTest extends TestCase
{
    use RefreshDatabase;

    private const ESCOPOS_PRODUTO = 'open:portfolio-skus-seller:read open:portfolio-skus-seller:write open:portfolio-prices-seller:read open:portfolio-prices-seller:write open:portfolio-stocks-seller:read open:portfolio-stocks-seller:write';

    private function admin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN]);
    }

    private function magaluCard(Assert $page): array
    {
        return collect($page->toArray()['props']['integrations'])->firstWhere('channel', 'magalu');
    }

    public function test_card_da_magalu_aparece_para_o_admin_e_so_para_ele(): void
    {
        $manager = User::factory()->create(['role' => User::ROLE_MANAGER]);
        $this->actingAs($manager)->get('/admin/integracoes')->assertForbidden();

        $this->actingAs($this->admin())->get('/admin/integracoes')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('integrations', fn ($lista) => collect($lista)->contains(fn ($i) => $i['channel'] === 'magalu'
                    && $i['name'] === 'Magalu'
                    && $i['available'] === true
                    && $i['connectHref'] === '/api/magalu/auth')));
    }

    public function test_sem_conta_mostra_desconectado(): void
    {
        $this->actingAs($this->admin())->get('/admin/integracoes')
            ->assertInertia(function (Assert $page) {
                $card = $this->magaluCard($page);
                $this->assertFalse($card['connected']);
                $this->assertNull($card['magalu']['tokenExpiresAt']);
                $this->assertSame([], $card['magalu']['scopes']);
                $this->assertSame([], $card['magalu']['missingProductScopes']);
            });
    }

    public function test_com_conta_e_escopos_de_produto_mostra_conectado_sem_aviso(): void
    {
        MarketplaceAccount::query()->create([
            'channel' => MarketplaceAccount::CHANNEL_MAGALU,
            'status' => MarketplaceAccount::STATUS_CONNECTED,
            'seller_id' => 'kazakora',
            'access_token' => 'acc', 'refresh_token' => 'ref',
            'token_expires_at' => now()->addHour(),
            'connected_at' => now(),
            'metadata' => ['scope' => 'open:order-order-seller:read '.self::ESCOPOS_PRODUTO],
        ]);

        $this->actingAs($this->admin())->get('/admin/integracoes')
            ->assertInertia(function (Assert $page) {
                $card = $this->magaluCard($page);
                $this->assertTrue($card['connected']);
                $this->assertSame('kazakora', $card['accountLabel']);
                $this->assertNotNull($card['magalu']['tokenExpiresAt']);
                $this->assertFalse($card['magalu']['tokenExpired']);
                $this->assertTrue($card['magalu']['hasRefreshToken']);
                $this->assertContains('open:order-order-seller:read', $card['magalu']['scopes']);
                $this->assertSame([], $card['magalu']['missingProductScopes']);
            });
    }

    public function test_conta_sem_escopos_de_produto_lista_o_que_falta(): void
    {
        MarketplaceAccount::query()->create([
            'channel' => MarketplaceAccount::CHANNEL_MAGALU,
            'status' => MarketplaceAccount::STATUS_CONNECTED,
            'access_token' => 'acc', 'refresh_token' => 'ref',
            'token_expires_at' => now()->addHour(),
            'metadata' => ['scope' => 'open:order-order-seller:read services:conversations-seller:write'],
        ]);

        $this->actingAs($this->admin())->get('/admin/integracoes')
            ->assertInertia(function (Assert $page) {
                $card = $this->magaluCard($page);
                $this->assertTrue($card['connected']);
                $this->assertSame(explode(' ', self::ESCOPOS_PRODUTO), $card['magalu']['missingProductScopes']);
            });
    }

    public function test_escopo_padrao_pede_os_de_catalogo_junto_com_os_atuais(): void
    {
        $escopos = explode(' ', (string) config('services.magalu.scopes'));

        foreach ([...explode(' ', self::ESCOPOS_PRODUTO), 'open:order-order-seller:read', 'services:conversations-seller:write'] as $escopo) {
            $this->assertContains($escopo, $escopos);
        }
    }

    public function test_retorno_em_kazakora_com_sem_login_conecta_e_volta_para_o_painel(): void
    {
        config(['services.magalu.client_id' => 'cli-123', 'services.magalu.client_secret' => 'seg-456']);

        // /auth no painel.kazakora.com (sessão do admin lá)...
        $location = $this->actingAs($this->admin())->get('http://painel.kazakora.com/api/magalu/auth')->assertRedirect()->headers->get('Location');
        parse_str(parse_url($location, PHP_URL_QUERY), $q);

        Http::fake(['https://id.magalu.com/oauth/token' => Http::response([
            'access_token' => 'acc-1', 'refresh_token' => 'ref-1', 'expires_in' => 7200, 'scope' => self::ESCOPOS_PRODUTO,
        ])]);

        // ...e a Magalu devolve em kazakora.com, onde ele não está logado.
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $this->get('https://kazakora.com/api/magalu/callback?code=c0d3&state='.$q['state'])
            ->assertRedirect('https://painel.kazakora.com/admin/integracoes?magalu=conectada');

        $this->assertTrue(MarketplaceAccount::query()->where('channel', MarketplaceAccount::CHANNEL_MAGALU)->first()->isConnected());
    }

    public function test_retorno_sem_login_com_state_forjado_nao_conecta(): void
    {
        Http::fake();

        $this->get('https://kazakora.com/api/magalu/callback?code=x&state=forjado')
            ->assertStatus(422)
            ->assertSee('Magalu não conectada');

        Http::assertNothingSent();
        $this->assertFalse(MarketplaceAccount::query()->where('channel', MarketplaceAccount::CHANNEL_MAGALU)->exists());
    }

    public function test_auth_continua_exigindo_admin_logado(): void
    {
        $resposta = $this->get('http://painel.kazakora.com/api/magalu/auth');

        $this->assertContains($resposta->getStatusCode(), [302, 401]);
        $this->assertStringNotContainsString('id.magalu.com', (string) $resposta->headers->get('Location'));
    }
}
