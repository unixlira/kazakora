<?php

namespace App\Services\Magalu;

use App\Services\Magalu\Exceptions\MagaluException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Chamadas autenticadas à API da Magalu. Dois hosts:
 * - api.magalu.com: pedidos (/seller/v1/orders), entregas
 *   (/seller/v1/deliveries), NF-e da entrega (/seller/v1/deliveries/{id}/invoices),
 *   etiqueta (/seller/v1/logistics/shipping-labels).
 * - services.magalu.com: chat com o cliente (/v0/conversations).
 */
class MagaluClient
{
    public function __construct(private readonly MagaluAuthService $auth) {}

    /** @param  array<string, mixed>  $query */
    public function get(string $path, array $query = [], bool $services = false): array
    {
        return $this->send('get', $path, $query, $services);
    }

    /** @param  array<string, mixed>  $body */
    public function post(string $path, array $body = [], bool $services = false): array
    {
        return $this->send('post', $path, $body, $services);
    }

    /** @param  array<string, mixed>  $body */
    public function patch(string $path, array $body = []): array
    {
        return $this->send('patch', $path, $body, false);
    }

    /** @param  array<string, mixed>  $data */
    private function send(string $method, string $path, array $data, bool $services): array
    {
        $base = $services ? config('services.magalu.services_base_url') : config('services.magalu.api_base_url');
        $response = $this->request($method, $base, $path, $data);

        // Token vencido no meio do caminho: renova uma vez e repete.
        if ($response->status() === 401) {
            $this->auth->refreshToken($this->auth->ensureValidToken());
            $response = $this->request($method, $base, $path, $data);
        }

        if ($response->failed()) {
            throw new MagaluException("Magalu {$method} {$path}: HTTP {$response->status()} ".mb_substr($response->body(), 0, 500), $response->status());
        }

        return $response->json() ?? [];
    }

    /** @param  array<string, mixed>  $data */
    private function request(string $method, string $base, string $path, array $data): Response
    {
        $token = $this->auth->ensureValidToken()->access_token;
        $http = Http::baseUrl(rtrim($base, '/'))->withToken($token)->acceptJson()->timeout(30);

        return match ($method) {
            'get' => $http->get(ltrim($path, '/'), $data),
            'patch' => $http->asJson()->patch(ltrim($path, '/'), $data),
            default => $http->asJson()->post(ltrim($path, '/'), $data),
        };
    }
}
