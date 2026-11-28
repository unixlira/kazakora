<?php

namespace App\Modules\Checkout\Rastreio;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * 17TRACK API v2.2 (28/11/2026): register uma vez por código (gasta cota),
 * gettrackinfo para consultar (até 40 por chamada, não gasta cota) e webhook
 * TRACKING_UPDATED/TRACKING_STOPPED assinado com sha256(corpo + "/" + chave)
 * no cabeçalho "sign". Doc: https://api.17track.net/en/doc
 */
class SeventeenTrack implements ProvedorDeRastreio
{
    /** Já registrado nesta conta: conta como sucesso. */
    public const JA_REGISTRADO = -18019901;

    public function nome(): string
    {
        return '17track';
    }

    public function ligado(): bool
    {
        return filled($this->chave());
    }

    public function registrar(string $codigo): bool
    {
        if (! $this->ligado()) {
            return false;
        }

        $data = $this->post('register', [['number' => $codigo]]);

        if (collect($data['accepted'] ?? [])->contains(fn ($a) => strcasecmp((string) ($a['number'] ?? ''), $codigo) === 0)) {
            return true;
        }

        foreach ($data['rejected'] ?? [] as $recusado) {
            if (strcasecmp((string) ($recusado['number'] ?? ''), $codigo) !== 0) {
                continue;
            }
            $erro = (int) data_get($recusado, 'error.code');
            if ($erro === self::JA_REGISTRADO) {
                return true;
            }
            // Cota acabou ou limite de frequência: tentar de novo mais tarde.
            if (in_array($erro, [-18019903, -18019904, -18019909, -18010013], true)) {
                throw new RuntimeException('17TRACK recusou por limite: '.data_get($recusado, 'error.message'));
            }

            return false;
        }

        throw new RuntimeException('17TRACK não respondeu sobre o código.');
    }

    public function consultar(array $codigos): array
    {
        $codigos = array_values(array_unique(array_filter($codigos)));
        if (! $this->ligado() || $codigos === []) {
            return [];
        }

        $saida = [];
        foreach (array_chunk($codigos, 40) as $lote) {
            $data = $this->post('gettrackinfo', array_map(fn ($c) => ['number' => $c], $lote));
            foreach ($data['accepted'] ?? [] as $item) {
                $dados = $this->dadosDoItem($item);
                if ($dados) {
                    $saida[$dados->codigo] = $dados;
                }
            }
        }

        return $saida;
    }

    public function notificacaoValida(Request $request): bool
    {
        $chave = $this->chave();
        $assinatura = (string) $request->header('sign', '');

        return filled($chave) && $assinatura !== ''
            && hash_equals(hash('sha256', $request->getContent().'/'.$chave), strtolower($assinatura));
    }

    public function lerNotificacao(array $payload): array
    {
        $data = $payload['data'] ?? [];
        // v2.2 manda o item direto em data; versões novas, data.accepted[].
        $itens = isset($data['accepted']) && is_array($data['accepted']) ? $data['accepted'] : [$data];

        return [
            'evento' => $payload['event'] ?? null,
            'dados' => array_values(array_filter(array_map(fn ($i) => is_array($i) ? $this->dadosDoItem($i) : null, $itens))),
        ];
    }

    /** Converte um item de track_info para DadosDoRastreio. */
    public function dadosDoItem(array $item): ?DadosDoRastreio
    {
        $codigo = trim((string) ($item['number'] ?? ''));
        if ($codigo === '') {
            return null;
        }

        $info = $item['track_info'] ?? [];
        $provedores = data_get($info, 'tracking.providers', []) ?: [];
        $eventos = [];
        $transportadoras = [];

        foreach ($provedores as $provedor) {
            if ($nome = data_get($provedor, 'provider.name')) {
                $transportadoras[] = $nome;
            }
            foreach ($provedor['events'] ?? [] as $e) {
                $eventos[] = [
                    'quando' => $e['time_iso'] ?? $e['time_utc'] ?? null,
                    'descricao' => isset($e['description']) ? mb_substr((string) $e['description'], 0, 500) : null,
                    'local' => isset($e['location']) && $e['location'] !== '' ? mb_substr((string) $e['location'], 0, 200) : null,
                    'pais' => data_get($e, 'address.country') ?: null,
                    'status' => $e['stage'] ?? null,
                    'sub_status' => $e['sub_status'] ?? null,
                ];
            }
        }

        // Do mais novo ao mais antigo, sem repetir o mesmo evento de dois provedores.
        usort($eventos, fn ($a, $b) => strcmp((string) $b['quando'], (string) $a['quando']));
        $eventos = array_values(collect($eventos)->unique(fn ($e) => $e['quando'].'|'.$e['descricao'])->all());

        return new DadosDoRastreio(
            codigo: $codigo,
            status: data_get($info, 'latest_status.status'),
            subStatus: data_get($info, 'latest_status.sub_status'),
            transportadora: $transportadoras ? mb_substr(implode(' → ', array_unique($transportadoras)), 0, 120) : null,
            eventos: $eventos,
        );
    }

    /** @return array<string, mixed> o "data" da resposta */
    private function post(string $acao, array $corpo): array
    {
        $resposta = Http::withHeaders(['17token' => (string) $this->chave()])
            ->acceptJson()
            ->asJson()
            ->timeout(max(3, (int) config('services.seventeen_track.timeout', 10)))
            ->post(rtrim((string) config('services.seventeen_track.url'), '/').'/'.$acao, $corpo);

        if (! $resposta->successful() || (int) $resposta->json('code', -1) !== 0) {
            throw new RuntimeException("17TRACK {$acao} falhou (HTTP {$resposta->status()}, código ".$resposta->json('code', '?').')');
        }

        return (array) $resposta->json('data', []);
    }

    private function chave(): ?string
    {
        $chave = config('services.seventeen_track.key');

        return is_string($chave) && trim($chave) !== '' ? trim($chave) : null;
    }
}
