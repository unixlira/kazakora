<?php

namespace App\Services\MelhorEnvio;

use App\Services\MelhorEnvio\Exceptions\MelhorEnvioException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Thin HTTP client for the Melhor Envio API (OAuth2 — conta conectada via
 * MelhorEnvioAuthService, mesmo padrão de retry/log do MercadoLivreClient).
 */
class MelhorEnvioClient
{
    public function __construct(private readonly MelhorEnvioAuthService $auth)
    {
    }

    public function isConfigured(): bool
    {
        return $this->auth->currentToken() !== null;
    }

    /**
     * @return array<int|string, mixed>
     */
    public function post(string $uri, array $data = []): array
    {
        $resposta = $this->request('POST', $uri, $data);

        return is_array($resposta) ? $resposta : [$resposta];
    }

    /**
     * @return array<int|string, mixed>|string
     */
    public function get(string $uri): array|string
    {
        return $this->request('GET', $uri, []);
    }

    /**
     * @return array<int|string, mixed>|string
     */
    private function request(string $method, string $uri, array $data): array|string
    {
        $token = $this->auth->ensureValidToken($this->auth->currentToken());

        $request = Http::baseUrl(config('services.melhorenvio.api_base_url'))
            ->withToken($token->access_token)
            ->withHeaders(['User-Agent' => config('melhorenvio.user_agent')])
            ->timeout((int) config('melhorenvio.timeout'))
            ->connectTimeout((int) config('melhorenvio.connect_timeout'))
            ->acceptJson();

        $response = $this->sendWithRetry($request, $method, ltrim($uri, '/'), $data);

        $this->log($method, $uri, $response);

        return $this->handleResponse($response);
    }

    private function sendWithRetry(PendingRequest $request, string $method, string $uri, array $data): Response
    {
        $maxAttempts = max(1, (int) config('melhorenvio.retry.times'));
        $baseDelayMs = (int) config('melhorenvio.retry.base_delay_ms');

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $response = $request->send($method, $uri, $method === 'GET' ? [] : ['json' => $data]);
            } catch (ConnectionException $exception) {
                if ($attempt >= $maxAttempts) {
                    throw new MelhorEnvioException("Falha de conexão com a API do Melhor Envio: {$exception->getMessage()}");
                }

                $this->backoff($baseDelayMs, $attempt);

                continue;
            }

            if ($response->serverError() && $attempt < $maxAttempts) {
                $this->backoff($baseDelayMs, $attempt);

                continue;
            }

            return $response;
        }

        return $response;
    }

    private function backoff(int $baseDelayMs, int $attempt): void
    {
        usleep($baseDelayMs * 1000 * (2 ** ($attempt - 1)));
    }

    /**
     * @return array<int|string, mixed>|string
     */
    private function handleResponse(Response $response): array|string
    {
        if ($response->failed()) {
            throw new MelhorEnvioException(self::mensagemDeErro($response), $response->status());
        }

        $json = $response->json();

        // me/imprimir/pdf/{id} devolve a URL do arquivo como string JSON.
        return is_string($json) ? $json : ($json ?? []);
    }

    /**
     * Motivo do erro como o Melhor Envio devolve (29/11, #4731): às vezes em
     * "message", às vezes em "error" (ex.: "Envios sem solicitação de coleta
     * requerem uma unidade LATAM Cargo válida selecionada") e às vezes em
     * "errors" por campo. Vai para o painel e para a linha do tempo do
     * pedido, que antes só mostravam "HTTP 422".
     */
    public static function mensagemDeErro(Response $response): string
    {
        $json = $response->json();
        $motivo = null;

        if (is_array($json)) {
            foreach (['message', 'error'] as $campo) {
                if (is_string($json[$campo] ?? null) && trim($json[$campo]) !== '') {
                    $motivo = trim($json[$campo]);
                    break;
                }
            }
            if ($motivo === null && is_array($json['errors'] ?? null)) {
                $primeiro = collect($json['errors'])->flatten()->first(fn ($v) => is_string($v) && trim($v) !== '');
                $motivo = $primeiro !== null ? trim($primeiro) : null;
            }
        } elseif (is_string($json) && trim($json) !== '') {
            $motivo = trim($json);
        }

        // "The given data was invalid." não diz nada: o campo vem em "errors".
        if ($motivo !== null && is_array($json) && is_array($json['errors'] ?? null) && str_contains(mb_strtolower($motivo), 'given data was invalid')) {
            $detalhe = collect($json['errors'])->flatten()->first(fn ($v) => is_string($v) && trim($v) !== '');
            $motivo = $detalhe !== null ? trim($detalhe) : $motivo;
        }

        return "Melhor Envio HTTP {$response->status()}: ".($motivo ?? 'erro sem descrição.');
    }

    private function log(string $method, string $uri, Response $response): void
    {
        Log::channel(config('melhorenvio.log_channel'))->info('melhorenvio.request', [
            'method' => $method,
            'uri' => $uri,
            'status' => $response->status(),
        ]);
    }
}
