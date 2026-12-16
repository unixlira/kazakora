<?php

namespace App\Services\Bunny;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Psr\Http\Message\StreamInterface;
use RuntimeException;

/**
 * Bunny Storage (Lira, 15/12/2026): a tela Arquivos (Bunny) do admin lista,
 * envia, baixa, renomeia e apaga arquivos da zona `genesis-media` (São Paulo).
 *
 * API (cabeçalho AccessKey = senha da zona):
 *   GET    https://{host}/{zona}/{pasta}/       lista (JSON)
 *   GET    https://{host}/{zona}/{arquivo}      baixa
 *   PUT    https://{host}/{zona}/{arquivo}      envia (corpo binário)
 *   PUT    https://{host}/{zona}/{pasta}/       cria pasta vazia
 *   DELETE https://{host}/{zona}/{arquivo}      apaga (pasta com / no fim apaga tudo dentro)
 *
 * Não existe renomear: renomear = baixar para um arquivo temporário + subir
 * com o nome novo + apagar o antigo. Tudo em fluxo (stream), sem carregar o
 * arquivo inteiro na memória. A AccessKey nunca sai do servidor.
 *
 * Todo caminho recebido de fora passa por caminho()/pasta(): sem `..`, sem
 * caminho absoluto, sem caractere de controle; sempre relativo à zona.
 */
class BunnyStorage
{
    /** Uma hora: vídeo grande subindo ou descendo não pode cair no meio. */
    private const TIMEOUT = 3600;

    public function configurado(): bool
    {
        return filled(config('services.bunny.password')) && filled(config('services.bunny.zone'));
    }

    /**
     * Pasta normalizada ('' = raiz da zona), sem barra no começo nem no fim.
     */
    public static function pasta(?string $pasta): string
    {
        $pasta = trim((string) $pasta);
        if ($pasta === '' || $pasta === '/') {
            return '';
        }

        return self::caminho(rtrim($pasta, '/'));
    }

    /**
     * Caminho de arquivo (ou pasta) normalizado e seguro, relativo à zona.
     *
     * @throws InvalidArgumentException
     */
    public static function caminho(?string $caminho): string
    {
        $caminho = (string) $caminho;

        if (trim($caminho) === '') {
            throw new InvalidArgumentException('Caminho vazio.');
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $caminho)) {
            throw new InvalidArgumentException('Caminho com caractere inválido.');
        }
        if (str_contains($caminho, '\\')) {
            throw new InvalidArgumentException('Use / para separar pastas.');
        }
        if (str_starts_with($caminho, '/') || preg_match('/^[A-Za-z]:/', $caminho) || str_contains($caminho, '://')) {
            throw new InvalidArgumentException('Caminho absoluto não é permitido.');
        }
        if (mb_strlen($caminho) > 1000) {
            throw new InvalidArgumentException('Caminho longo demais.');
        }

        $partes = explode('/', rtrim($caminho, '/'));
        foreach ($partes as $parte) {
            if ($parte === '' || $parte === '.' || $parte === '..' || trim($parte) === '') {
                throw new InvalidArgumentException('Caminho inválido.');
            }
            if (str_contains($parte, '..')) {
                throw new InvalidArgumentException('Caminho com .. não é permitido.');
            }
        }

        return implode('/', $partes);
    }

    /** Nome de arquivo ou pasta (um pedaço só, sem /). */
    public static function nome(?string $nome): string
    {
        $nome = trim((string) $nome);
        if (str_contains($nome, '/')) {
            throw new InvalidArgumentException('O nome não pode ter /.');
        }
        if (mb_strlen($nome) > 255) {
            throw new InvalidArgumentException('Nome longo demais.');
        }

        return self::caminho($nome);
    }

    public static function juntar(string $pasta, string $nome): string
    {
        return $pasta === '' ? $nome : $pasta.'/'.$nome;
    }

    /**
     * Itens de uma pasta: pastas primeiro, depois arquivos, por nome.
     *
     * @return array<int, array{nome: string, caminho: string, pasta: bool, tamanho: int, alterado_em: ?string}>
     */
    public function listar(string $pasta): array
    {
        $pasta = self::pasta($pasta);
        $resposta = $this->cliente(leitura: true)
            ->acceptJson()
            ->get($this->url($pasta, diretorio: true));

        if ($resposta->status() === 404) {
            return [];
        }
        $this->exigirSucesso($resposta, 'listar a pasta');

        $itens = [];
        foreach ((array) $resposta->json() as $obj) {
            $nome = (string) ($obj['ObjectName'] ?? '');
            if ($nome === '') {
                continue;
            }
            $itens[] = [
                'nome' => $nome,
                'caminho' => self::juntar($pasta, $nome),
                'pasta' => (bool) ($obj['IsDirectory'] ?? false),
                'tamanho' => (int) ($obj['Length'] ?? 0),
                'alterado_em' => $obj['LastChanged'] ?? null,
            ];
        }

        usort($itens, fn ($a, $b) => [$b['pasta'], mb_strtolower($a['nome'])] <=> [$a['pasta'], mb_strtolower($b['nome'])]);

        return $itens;
    }

    /** Item (arquivo ou pasta) pelo caminho, ou null se não existe. */
    public function item(string $caminho): ?array
    {
        $caminho = self::caminho($caminho);
        $pasta = str_contains($caminho, '/') ? substr($caminho, 0, strrpos($caminho, '/')) : '';

        foreach ($this->listar($pasta) as $item) {
            if ($item['caminho'] === $caminho) {
                return $item;
            }
        }

        return null;
    }

    /**
     * Quantos itens (arquivos + pastas) há dentro da pasta, em todos os níveis.
     * Para no limite para não varrer uma zona inteira só para mostrar um aviso.
     *
     * @return array{itens: int, arquivos: int, pastas: int, bytes: int, completo: bool}
     */
    public function contar(string $pasta, int $limite = 5000): array
    {
        $fila = [self::pasta($pasta)];
        $conta = ['itens' => 0, 'arquivos' => 0, 'pastas' => 0, 'bytes' => 0, 'completo' => true];
        $listagens = 0;

        while ($fila) {
            if ($conta['itens'] >= $limite || ++$listagens > 300) {
                $conta['completo'] = false;
                break;
            }
            foreach ($this->listar(array_shift($fila)) as $item) {
                $conta['itens']++;
                if ($item['pasta']) {
                    $conta['pastas']++;
                    $fila[] = $item['caminho'];
                } else {
                    $conta['arquivos']++;
                    $conta['bytes'] += $item['tamanho'];
                }
            }
        }

        return $conta;
    }

    /**
     * Envia um arquivo. $corpo pode ser recurso (fopen), StreamInterface ou string;
     * vai em fluxo, sem copiar para a memória.
     *
     * @param  resource|StreamInterface|string  $corpo
     */
    public function enviar(string $caminho, mixed $corpo): void
    {
        $caminho = self::caminho($caminho);
        $stream = $corpo instanceof StreamInterface ? $corpo : Utils::streamFor($corpo);

        $resposta = $this->cliente()
            ->withBody($stream, 'application/octet-stream')
            ->put($this->url($caminho));

        $this->exigirSucesso($resposta, 'enviar o arquivo');
    }

    /** Cria uma pasta vazia (PUT no caminho com / no fim). */
    public function criarPasta(string $pasta): void
    {
        $pasta = self::caminho($pasta);
        $resposta = $this->cliente()
            ->withBody('', 'application/octet-stream')
            ->put($this->url($pasta, diretorio: true));

        $this->exigirSucesso($resposta, 'criar a pasta');
    }

    /**
     * Abre o arquivo para ler em fluxo (proxy para o navegador). O chamador lê
     * $resposta->toPsrResponse()->getBody() aos pedaços. $range (ex.: "bytes=0-")
     * é repassado para o vídeo poder avançar.
     */
    public function abrir(string $caminho, ?string $range = null): Response
    {
        $caminho = self::caminho($caminho);
        $cliente = $this->cliente(leitura: true)->withOptions(['stream' => true]);
        if ($range !== null && preg_match('/^bytes=\d*-\d*(,\s*\d*-\d*)*$/', $range)) {
            $cliente = $cliente->withHeaders(['Range' => $range]);
        }

        $resposta = $cliente->get($this->url($caminho));
        if ($resposta->status() === 404) {
            throw new BunnyNaoEncontrado('Arquivo não encontrado no Bunny.');
        }
        if ($resposta->status() !== 416) {
            $this->exigirSucesso($resposta, 'baixar o arquivo');
        }

        return $resposta;
    }

    /**
     * Baixa para um arquivo local (sink), em fluxo.
     */
    public function baixarPara(string $caminho, string $destinoLocal): void
    {
        $caminho = self::caminho($caminho);
        $resposta = $this->cliente(leitura: true)
            ->sink($destinoLocal)
            ->get($this->url($caminho));

        if ($resposta->status() === 404) {
            throw new BunnyNaoEncontrado('Arquivo não encontrado no Bunny.');
        }
        $this->exigirSucesso($resposta, 'baixar o arquivo');
    }

    /**
     * Conteúdo de um arquivo pequeno (texto), lido até $limite bytes.
     * Retorna null se passar do limite.
     */
    public function lerTexto(string $caminho, int $limite): ?string
    {
        $corpo = $this->abrir($caminho)->toPsrResponse()->getBody();
        $texto = '';
        while (! $corpo->eof()) {
            $texto .= $corpo->read(65536);
            if (strlen($texto) > $limite) {
                $corpo->close();

                return null;
            }
        }

        return $texto;
    }

    /** Apaga um arquivo, ou uma pasta inteira (com tudo dentro) se $pasta. */
    public function apagar(string $caminho, bool $pasta = false): void
    {
        $caminho = self::caminho($caminho);
        $resposta = $this->cliente()->delete($this->url($caminho, diretorio: $pasta));

        if ($resposta->status() === 404) {
            return; // já não existe: o resultado é o mesmo
        }
        $this->exigirSucesso($resposta, 'apagar');
    }

    /**
     * Renomeia/move um arquivo: baixa para um temporário, sobe com o nome novo
     * e só então apaga o antigo (se a subida falhar, o original continua lá).
     */
    public function mover(string $de, string $para): void
    {
        $de = self::caminho($de);
        $para = self::caminho($para);
        if ($de === $para) {
            return;
        }

        $temporario = tempnam(sys_get_temp_dir(), 'bunny-mover-');
        if ($temporario === false) {
            throw new RuntimeException('Sem espaço temporário para mover o arquivo.');
        }

        try {
            $this->baixarPara($de, $temporario);
            $arquivo = fopen($temporario, 'rb');
            try {
                $this->enviar($para, $arquivo);
            } finally {
                if (is_resource($arquivo)) {
                    fclose($arquivo);
                }
            }
            $this->apagar($de);
        } finally {
            @unlink($temporario);
        }
    }

    private function cliente(bool $leitura = false): PendingRequest
    {
        if (! $this->configurado()) {
            throw new BunnyNaoConfigurado('Bunny não configurado: preencha BUNNY_STORAGE_PASSWORD no .env.');
        }

        $chave = $leitura && filled(config('services.bunny.readonly_password'))
            ? config('services.bunny.readonly_password')
            : config('services.bunny.password');

        return Http::withHeaders(['AccessKey' => (string) $chave])
            ->timeout(self::TIMEOUT)
            ->connectTimeout(15);
    }

    private function url(string $caminho, bool $diretorio = false): string
    {
        $host = trim((string) config('services.bunny.host'), '/');
        $zona = rawurlencode(trim((string) config('services.bunny.zone'), '/'));
        $partes = $caminho === '' ? [] : array_map('rawurlencode', explode('/', $caminho));
        $url = "https://{$host}/{$zona}".($partes ? '/'.implode('/', $partes) : '');

        return $diretorio ? $url.'/' : $url;
    }

    private function exigirSucesso(Response $resposta, string $acao): void
    {
        if ($resposta->successful()) {
            return;
        }
        if ($resposta->status() === 401) {
            throw new RuntimeException("Bunny recusou a senha ao {$acao} (401). Confira BUNNY_STORAGE_PASSWORD.");
        }

        throw new RuntimeException("Bunny respondeu {$resposta->status()} ao {$acao}.");
    }
}
