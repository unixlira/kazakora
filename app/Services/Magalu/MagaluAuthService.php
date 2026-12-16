<?php

namespace App\Services\Magalu;

use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Services\Magalu\Exceptions\MagaluException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * API direta da Magalu (16/12/2026, pedido do Lira: os pedidos da Magalu não
 * chegavam pelo Bling). OAuth 2.0 Authorization Code do ID Magalu:
 * https://developers.magalu.com/docs/first-steps/create-an-application/authentication-authorization
 *
 * - Consentimento: https://id.magalu.com/login?client_id=..&redirect_uri=..
 *   &scope=..&response_type=code&choose_tenants=true (o seller entra com o
 *   login da LOJA e escolhe a organização "kazakora").
 * - Token: POST https://id.magalu.com/oauth/token (JSON no authorization_code,
 *   form no refresh_token). access_token dura até 2h; o code, 10 minutos.
 *
 * O client (client_id/secret) é criado fora daqui, com o IDM (ID Magalu CLI):
 * `idm login` e `idm client create`, ver MAGALU_* em config/services.php.
 */
class MagaluAuthService
{
    private const STATE_CACHE_PREFIX = 'magalu.oauth_state.';

    public function currentAccount(): ?MarketplaceAccount
    {
        return MarketplaceAccount::query()->where('channel', MarketplaceAccount::CHANNEL_MAGALU)->first();
    }

    public function getAuthorizationUrl(): string
    {
        if (! config('services.magalu.client_id')) {
            throw new MagaluException('MAGALU_CLIENT_ID não configurado: crie o client com o IDM e preencha o .env.');
        }

        $state = Str::random(40);
        Cache::put(self::STATE_CACHE_PREFIX.$state, true, now()->addMinutes(15));

        return rtrim(config('services.magalu.id_base_url'), '/').'/login?'.http_build_query([
            'client_id' => config('services.magalu.client_id'),
            'redirect_uri' => config('services.magalu.redirect_uri'),
            'scope' => config('services.magalu.scopes'),
            'response_type' => 'code',
            'choose_tenants' => 'true',
            'state' => $state,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function handleCallback(string $code, ?string $state): MarketplaceAccount
    {
        if (! $state || ! Cache::pull(self::STATE_CACHE_PREFIX.$state)) {
            throw new MagaluException('O estado (state) do login da Magalu é inválido ou expirou. Clique em conectar de novo.');
        }

        $payload = $this->post(Http::asJson(), [
            'grant_type' => 'authorization_code',
            'client_id' => config('services.magalu.client_id'),
            'client_secret' => config('services.magalu.client_secret'),
            'redirect_uri' => config('services.magalu.redirect_uri'),
            'code' => $code,
        ]);

        return $this->persistToken($payload);
    }

    public function refreshToken(MarketplaceAccount $account): MarketplaceAccount
    {
        if (! $account->refresh_token) {
            throw new MagaluException('Sem refresh_token da Magalu: conecte a conta de novo.');
        }

        $payload = $this->post(Http::asForm(), [
            'grant_type' => 'refresh_token',
            'client_id' => config('services.magalu.client_id'),
            'client_secret' => config('services.magalu.client_secret'),
            'refresh_token' => $account->refresh_token,
        ]);

        return $this->persistToken($payload);
    }

    public function ensureValidToken(?MarketplaceAccount $account = null): MarketplaceAccount
    {
        $account ??= $this->currentAccount();

        if (! $account?->isConnected()) {
            throw new MagaluException('A Magalu não está conectada. Use Integrações > Conectar Magalu.');
        }

        if ($account->token_expires_at && $account->token_expires_at->subSeconds(120)->isPast()) {
            // Trava para duas filas não renovarem ao mesmo tempo (o refresh
            // token pode ser de uso único).
            return Cache::lock('magalu.refresh', 30)->block(20, function () use ($account) {
                $account->refresh();

                return $account->token_expires_at && $account->token_expires_at->subSeconds(120)->isPast()
                    ? $this->refreshToken($account)
                    : $account;
            });
        }

        return $account;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function post(\Illuminate\Http\Client\PendingRequest $http, array $body): array
    {
        $response = $http->timeout(20)->acceptJson()->post(rtrim(config('services.magalu.id_base_url'), '/').'/oauth/token', $body);

        if ($response->failed() || ! $response->json('access_token')) {
            throw new MagaluException('O ID Magalu recusou o token: HTTP '.$response->status().' '.mb_substr($response->body(), 0, 300), $response->status());
        }

        return $response->json();
    }

    /** @param  array<string, mixed>  $payload */
    private function persistToken(array $payload): MarketplaceAccount
    {
        $account = $this->currentAccount() ?? new MarketplaceAccount(['channel' => MarketplaceAccount::CHANNEL_MAGALU]);

        $account->fill([
            'status' => MarketplaceAccount::STATUS_CONNECTED,
            'access_token' => $payload['access_token'],
            'refresh_token' => $payload['refresh_token'] ?? $account->refresh_token,
            'token_expires_at' => now()->addSeconds((int) ($payload['expires_in'] ?? 7200)),
            'connected_at' => $account->connected_at ?? now(),
            'metadata' => array_merge($account->metadata ?? [], ['scope' => $payload['scope'] ?? null]),
        ])->save();

        return $account;
    }
}
