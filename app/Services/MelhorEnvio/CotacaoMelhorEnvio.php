<?php

namespace App\Services\MelhorEnvio;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Várias cotações do Melhor Envio de uma vez (me/shipment/calculate, um
 * pacote por chamada, em paralelo pelo Http::pool). Usada quando o Melhor
 * Envio é o provedor do frete (App\Support\FreteProvedor): frete embutido
 * no preço, tabela por localidade e etiqueta.
 *
 * Cada pacote volta com as opções de todas as transportadoras ativas na
 * conta, da mais barata para a mais cara. Sem token válido lança (quem chama
 * decide se para ou segue sem cotação).
 */
class CotacaoMelhorEnvio
{
    /**
     * Chaves da última cotar() que o Melhor Envio recusou por CEP inválido
     * (422 em postal_code). Não adianta tentar de novo: ACHADO REAL
     * 2026-11-09, CEPs que os Correios aceitam (ex.: 06730-001) e o Melhor
     * Envio não; a tabela por localidade parava neles.
     *
     * @var list<string>
     */
    public array $cepRecusado = [];

    /**
     * Serviços que só compram etiqueta com uma unidade/agência escolhida
     * (campo "agency" no me/cart) quando não há coleta. Nosso carrinho não
     * manda agência, então eles saem da cotação (do cliente e da etiqueta):
     * não vendemos frete que não conseguimos comprar.
     *
     * ACHADO REAL 2026-11-29 (#4731, TURBO): a cotação escolheu a LATAM
     * Cargo (12) e o me/cart devolveu 422 "Envios sem solicitação de coleta
     * requerem uma unidade LATAM Cargo válida selecionada" 31 vezes. A doc
     * do Melhor Envio (Inserir fretes no carrinho) lista LATAM Cargo, Azul
     * Cargo e Buslog como as que exigem agência; a Azul Cargo, além disso,
     * não vende etiqueta pela API (Compra de fretes). Jadlog (3, 4, 27),
     * Correios, Loggi e J&T não exigem.
     *
     *   12 = LATAM Cargo · 15, 16 = Azul Cargo · 22 = Buslog
     */
    public const SERVICOS_EXIGEM_AGENCIA = [12, 15, 16, 22];

    /** Pedidos ao mesmo tempo, para não estourar o limite da API. */
    private const SIMULTANEOS = 8;

    public function __construct(private readonly MelhorEnvioAuthService $auth) {}

    /**
     * @param  array<string, array{origem: string, cep: string, peso_g: int, comprimento: float, largura: float, altura: float, valor?: float}>  $pacotes  chave => pacote
     * @return array<string, list<array{servico_id: int, transportadora: string, servico: string, nome: string, preco: float, prazo: ?int}>|null>  chave => opções (null = sem resposta da API)
     */
    public function cotar(array $pacotes): array
    {
        if ($pacotes === []) {
            return [];
        }

        $token = $this->auth->ensureValidToken($this->auth->currentToken())->access_token;
        $url = rtrim((string) config('services.melhorenvio.api_base_url'), '/').'/me/shipment/calculate';

        $resultado = [];
        $this->cepRecusado = [];
        foreach (array_chunk($pacotes, self::SIMULTANEOS, true) as $grupo) {
            try {
                $respostas = Http::pool(function (Pool $pool) use ($grupo, $token, $url) {
                    $pedidos = [];
                    foreach ($grupo as $chave => $p) {
                        $pedidos[] = $pool->as((string) $chave)->withToken($token)
                            ->withHeaders(['User-Agent' => config('melhorenvio.user_agent')])
                            ->acceptJson()->timeout(20)->connectTimeout(5)
                            ->post($url, self::corpo($p));
                    }

                    return $pedidos;
                });
            } catch (Throwable $e) {
                Log::channel(config('melhorenvio.log_channel'))->warning('melhorenvio.cotacao_lote_falhou', ['message' => $e->getMessage()]);
                foreach (array_keys($grupo) as $chave) {
                    $resultado[$chave] = null;
                }

                continue;
            }

            foreach (array_keys($grupo) as $chave) {
                $resposta = $respostas[(string) $chave] ?? null;
                if ($resposta instanceof Response && $resposta->status() === 422 && $resposta->json('errors.postal_code')) {
                    $this->cepRecusado[] = (string) $chave;
                }
                if (! $resposta instanceof Response || $resposta->failed()) {
                    Log::channel(config('melhorenvio.log_channel'))->warning('melhorenvio.cotacao_falhou', [
                        'chave' => $chave,
                        'status' => $resposta instanceof Response ? $resposta->status() : null,
                    ]);
                    $resultado[$chave] = null;

                    continue;
                }
                $resultado[$chave] = self::opcoes((array) $resposta->json());
            }
        }

        return $resultado;
    }

    /**
     * Lista "services" de toda cotação no Melhor Envio: a de
     * config('melhorenvio.servicos') sem os que exigem agência.
     */
    public static function servicosParaCotar(): string
    {
        $ids = array_filter(array_map('intval', explode(',', (string) config('melhorenvio.servicos'))));

        return implode(',', array_values(array_filter(array_unique($ids), fn (int $id) => self::compravel($id))));
    }

    /** Serviço que dá para comprar pelo nosso me/cart (sem agência). */
    public static function compravel(int $servicoId): bool
    {
        return $servicoId > 0 && ! in_array($servicoId, self::SERVICOS_EXIGEM_AGENCIA, true);
    }

    /** Uma cotação só (null = sem resposta). */
    public function cotarUm(array $pacote): ?array
    {
        return $this->cotar(['um' => $pacote])['um'] ?? null;
    }

    /** A mais barata (desempate: a mais rápida). */
    public static function maisBarata(array $opcoes): ?array
    {
        usort($opcoes, fn ($a, $b) => [$a['preco'], $a['prazo'] ?? 999] <=> [$b['preco'], $b['prazo'] ?? 999]);

        return $opcoes[0] ?? null;
    }

    /**
     * Opção do TURBO (escolha do Lira em 2026-11-09): a mais barata entre as
     * que chegam em até 1 dia a mais que a mais rápida (desempate: a que
     * chega antes). Na tabela de 09/11 a "mais rápida a qualquer preço"
     * pegava a Azul Expresso em 13% dos CEPs, R$ 185 e 4,2 dias, pior que
     * o SEDEX; assim o cliente paga o SEDEX ou a J&T de 4 dias por R$ 79.
     */
    public static function turbo(array $opcoes): ?array
    {
        $comPrazo = array_values(array_filter($opcoes, fn ($o) => isset($o['prazo'])));
        if ($comPrazo === []) {
            return self::maisBarata($opcoes);
        }
        $limite = min(array_column($comPrazo, 'prazo')) + self::TURBO_FOLGA_DIAS;

        return self::maisBarata(array_values(array_filter($comPrazo, fn ($o) => $o['prazo'] <= $limite)));
    }

    /** Dias a mais que o TURBO aceita em troca de um frete mais barato. */
    public const TURBO_FOLGA_DIAS = 1;

    /** A que chega antes (desempate: a mais barata). */
    public static function maisRapida(array $opcoes): ?array
    {
        usort($opcoes, fn ($a, $b) => [$a['prazo'] ?? 999, $a['preco']] <=> [$b['prazo'] ?? 999, $b['preco']]);

        return $opcoes[0] ?? null;
    }

    private static function corpo(array $p): array
    {
        return [
            'from' => ['postal_code' => $p['origem']],
            'to' => ['postal_code' => $p['cep']],
            'package' => [
                'height' => (float) $p['altura'],
                'width' => (float) $p['largura'],
                'length' => (float) $p['comprimento'],
                'weight' => round(max(1, (int) $p['peso_g']) / 1000, 3),
            ],
            'options' => ['insurance_value' => round((float) ($p['valor'] ?? 0), 2), 'receipt' => false, 'own_hand' => false],
            'services' => self::servicosParaCotar(),
        ];
    }

    /** @return list<array{servico_id: int, transportadora: string, servico: string, nome: string, preco: float, prazo: ?int}> */
    private static function opcoes(array $resposta): array
    {
        $opcoes = [];
        // Um serviço só vem como objeto, não como lista.
        if (isset($resposta['id'])) {
            $resposta = [$resposta];
        }
        foreach ($resposta as $q) {
            if (! is_array($q) || ! empty($q['error']) || ! isset($q['id']) || ! isset($q['price']) && ! isset($q['custom_price'])) {
                continue;
            }
            if (! self::compravel((int) $q['id'])) {
                continue;
            }
            $transportadora = trim((string) ($q['company']['name'] ?? 'Transportadora'));
            $servico = trim((string) ($q['name'] ?? ''), " .\t");
            $opcoes[] = [
                'servico_id' => (int) $q['id'],
                'transportadora' => $transportadora,
                'servico' => $servico,
                'nome' => trim("{$transportadora} {$servico}"),
                'preco' => round((float) ($q['price'] ?? $q['custom_price']), 2),
                'prazo' => isset($q['delivery_time']) ? (int) $q['delivery_time'] : (isset($q['custom_delivery_time']) ? (int) $q['custom_delivery_time'] : null),
            ];
        }
        usort($opcoes, fn ($a, $b) => $a['preco'] <=> $b['preco']);

        return $opcoes;
    }
}
