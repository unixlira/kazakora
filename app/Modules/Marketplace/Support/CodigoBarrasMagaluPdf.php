<?php

namespace App\Modules\Marketplace\Support;

use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfParser\Type\PdfDictionary;
use setasign\Fpdi\PdfParser\Type\PdfName;
use setasign\Fpdi\PdfParser\Type\PdfNumeric;
use setasign\Fpdi\PdfParser\Type\PdfStream;
use setasign\Fpdi\PdfParser\Type\PdfType;
use setasign\Fpdi\PdfReader\PdfReader;

/**
 * Acha, na 1ª página do PDF da Magalu Entregas, o código da etiqueta (o
 * "tag_code", ex. 206197078-01, impresso em texto) e a caixa da imagem do
 * código de barras (imagem alta, barras deitadas, código na vertical).
 *
 * A API da Magalu não devolve esse código (tracking vem vazio), então ele é
 * lido do texto do próprio PDF, sem decodificar imagem. Qualquer coisa fora
 * do esperado (nenhum ou mais de um código, nenhuma ou mais de uma imagem
 * alta dentro do quadro 10x15) devolve null e a etiqueta não é mexida.
 */
final class CodigoBarrasMagaluPdf
{
    /** Quadro 10x15 no canto de cima à esquerda da página, em pt. */
    private const QUADRO_LARGURA = 288;

    private const QUADRO_ALTURA = 432;

    /**
     * @return array{codigo: string, caixa: array{x: float, y: float, w: float, h: float}}|null
     *                                                                                          caixa em pt, y a partir do topo da página
     */
    public static function localizar(string $pdfBytes): ?array
    {
        $parser = new PdfParser(StreamReader::createByString($pdfBytes));
        $pagina = (new PdfReader($parser))->getPage(1);
        $conteudo = $pagina->getContentStream();
        [, $alturaPagina] = $pagina->getWidthAndHeight();

        $recursos = PdfType::resolve($pagina->getAttribute('Resources'), $parser);

        if (! $recursos instanceof PdfDictionary) {
            return null;
        }

        $codigo = self::codigoDaEtiqueta($conteudo, self::fontes($recursos, $parser));
        $caixa = self::caixaDasBarras($conteudo, (float) $alturaPagina, $recursos, $parser);

        if ($codigo === null || $caixa === null) {
            return null;
        }

        return ['codigo' => $codigo, 'caixa' => $caixa];
    }

    /** Único texto da página no formato 123456789-01. */
    public static function codigoDaEtiqueta(string $conteudo, array $fontes = []): ?string
    {
        $achados = [];

        foreach (self::textos($conteudo, $fontes) as $texto) {
            $texto = trim($texto);

            if (preg_match('/^\d{6,12}-\d{2}$/', $texto)) {
                $achados[$texto] = true;
            }
        }

        return count($achados) === 1 ? (string) array_key_first($achados) : null;
    }

    /**
     * Textos de cada Tj/TJ do fluxo, decodificados pelo ToUnicode da fonte
     * em uso (pdfmake grava glifos em hex de 2 bytes).
     *
     * @param  array<string, array{bytes: int, mapa: array<string, string>}>  $fontes
     * @return list<string>
     */
    public static function textos(string $conteudo, array $fontes = []): array
    {
        $padrao = '~/([^\s/\[\]<>()]+)\s+-?[\d.]+\s+Tf'
            .'|\[((?:[^\]\\\\]|\\\\.)*)\]\s*TJ'
            .'|(<[0-9A-Fa-f\s]*>|\((?:[^()\\\\]|\\\\.)*\))\s*Tj~s';

        // Um texto por bloco BT..ET: o pdfmake escreve o código da etiqueta
        // girado, um Tj por caractere, todos no mesmo bloco.
        preg_match_all('/\bBT\b(.*?)\bET\b/s', $conteudo, $blocos);

        $fonte = null;
        $textos = [];

        foreach ($blocos[1] as $bloco) {
            preg_match_all($padrao, $bloco, $operacoes, PREG_SET_ORDER);
            $texto = '';

            foreach ($operacoes as $operacao) {
                if (($operacao[1] ?? '') !== '') {
                    $fonte = $fontes[$operacao[1]] ?? null;

                    continue;
                }

                $strings = ($operacao[2] ?? '') !== '' ? self::stringsDoArray($operacao[2]) : [$operacao[3] ?? ''];
                $texto .= implode('', array_map(fn (string $s) => self::decodificar($s, $fonte), $strings));
            }

            $textos[] = $texto;
        }

        return $textos;
    }

    /** @return list<string> */
    private static function stringsDoArray(string $array): array
    {
        preg_match_all('~<[0-9A-Fa-f\s]*>|\((?:[^()\\\\]|\\\\.)*\)~s', $array, $m);

        return $m[0];
    }

    /** @param  array{bytes: int, mapa: array<string, string>}|null  $fonte */
    private static function decodificar(string $string, ?array $fonte): string
    {
        if (str_starts_with($string, '<')) {
            $hex = (string) preg_replace('/\s+/', '', substr($string, 1, -1));
            $bytes = (string) hex2bin(strlen($hex) % 2 ? $hex.'0' : $hex);
        } else {
            $bytes = stripcslashes(substr($string, 1, -1));
        }

        if (! $fonte || ! $fonte['mapa']) {
            return mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }

        $saida = '';

        foreach (str_split($bytes, max(1, $fonte['bytes'])) as $codigo) {
            $saida .= $fonte['mapa'][strtoupper(bin2hex($codigo))] ?? '';
        }

        return $saida;
    }

    /** @return array<string, array{bytes: int, mapa: array<string, string>}> */
    private static function fontes(PdfDictionary $recursos, PdfParser $parser): array
    {
        $fontes = PdfType::resolve(PdfDictionary::get($recursos, 'Font'), $parser);

        if (! $fontes instanceof PdfDictionary) {
            return [];
        }

        $saida = [];

        foreach ($fontes->value as $nome => $fonte) {
            $fonte = PdfType::resolve($fonte, $parser);
            $cmap = $fonte instanceof PdfDictionary ? PdfType::resolve(PdfDictionary::get($fonte, 'ToUnicode'), $parser) : null;
            $saida[$nome] = $cmap instanceof PdfStream ? self::lerCmap($cmap->getUnfilteredStream()) : ['bytes' => 1, 'mapa' => []];
        }

        return $saida;
    }

    /** @return array{bytes: int, mapa: array<string, string>} */
    public static function lerCmap(string $cmap): array
    {
        $mapa = [];
        $bytes = 1;
        $unicode = fn (string $hex) => mb_convert_encoding((string) hex2bin($hex), 'UTF-8', 'UTF-16BE');

        preg_match_all('/beginbfchar(.*?)endbfchar/s', $cmap, $blocos);

        foreach ($blocos[1] as $bloco) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/', $bloco, $pares, PREG_SET_ORDER);

            foreach ($pares as [, $origem, $destino]) {
                $bytes = max($bytes, intdiv(strlen($origem), 2));
                $mapa[strtoupper($origem)] = $unicode($destino);
            }
        }

        preg_match_all('/beginbfrange(.*?)endbfrange/s', $cmap, $blocos);

        foreach ($blocos[1] as $bloco) {
            preg_match_all('/<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(<[0-9A-Fa-f]+>|\[[^\]]*\])/', $bloco, $faixas, PREG_SET_ORDER);

            foreach ($faixas as [, $de, $ate, $destino]) {
                $largura = strlen($de);
                $bytes = max($bytes, intdiv($largura, 2));
                $lista = str_starts_with($destino, '[') ? (preg_match_all('/<([0-9A-Fa-f]+)>/', $destino, $m) ? $m[1] : []) : null;
                $base = $lista === null ? hexdec(substr($destino, 1, -1)) : 0;
                $larguraDestino = $lista === null ? strlen(substr($destino, 1, -1)) : 0;

                for ($c = hexdec($de), $i = 0; $c <= hexdec($ate) && $i < 65536; $c++, $i++) {
                    $chave = strtoupper(str_pad(dechex($c), $largura, '0', STR_PAD_LEFT));
                    $hex = $lista === null ? str_pad(dechex($base + $i), $larguraDestino, '0', STR_PAD_LEFT) : ($lista[$i] ?? null);

                    if ($hex !== null) {
                        $mapa[$chave] = $unicode($hex);
                    }
                }
            }
        }

        return ['bytes' => $bytes, 'mapa' => $mapa];
    }

    /**
     * Caixa da única imagem alta (altura > 2x largura) desenhada no quadro
     * 10x15. Só entende "a 0 0 d e f cm /Nome Do" sem rotação, com o fluxo
     * todo em coordenadas normais ou virado de cabeça para baixo logo no
     * início ("1 0 0 -1 0 H cm", como faz o pdfmake da Magalu).
     *
     * @return array{x: float, y: float, w: float, h: float}|null
     */
    public static function caixaDasBarras(string $conteudo, float $alturaPagina, ?PdfDictionary $recursos = null, ?PdfParser $parser = null): ?array
    {
        $virado = (bool) preg_match('/^\s*1\s+0\s+0\s+-1\s+0\s+([\d.]+)\s+cm/', $conteudo, $flip)
            && abs((float) $flip[1] - $alturaPagina) < 1;

        $numero = '(-?\d*\.?\d+)';
        preg_match_all("~{$numero}\s+{$numero}\s+{$numero}\s+{$numero}\s+{$numero}\s+{$numero}\s+cm\s*/([^\s/\[\]<>()]+)\s+Do~", $conteudo, $imagens, PREG_SET_ORDER);

        $candidatas = [];

        foreach ($imagens as [, $a, $b, $c, $d, $e, $f, $nome]) {
            if ((float) $b != 0.0 || (float) $c != 0.0 || (float) $a <= 0) {
                continue;
            }

            $largura = (float) $a;
            $altura = abs((float) $d);
            $y1 = (float) $f;
            $y2 = (float) $f + (float) $d;
            $topo = $virado ? min($y1, $y2) : $alturaPagina - max($y1, $y2);
            $caixa = ['x' => (float) $e, 'y' => $topo, 'w' => $largura, 'h' => $altura];

            if ($altura <= 2 * $largura || $caixa['x'] < 0 || $caixa['y'] < 0
                || $caixa['x'] + $largura > self::QUADRO_LARGURA || $caixa['y'] + $altura > self::QUADRO_ALTURA) {
                continue;
            }

            if ($recursos && $parser && ! self::ehImagemAlta($recursos, $parser, $nome)) {
                continue;
            }

            $candidatas[] = $caixa;
        }

        return count($candidatas) === 1 ? $candidatas[0] : null;
    }

    private static function ehImagemAlta(PdfDictionary $recursos, PdfParser $parser, string $nome): bool
    {
        $xobjetos = PdfType::resolve(PdfDictionary::get($recursos, 'XObject'), $parser);

        if (! $xobjetos instanceof PdfDictionary) {
            return false;
        }

        $imagem = PdfType::resolve(PdfDictionary::get($xobjetos, $nome), $parser);

        if (! $imagem instanceof PdfStream) {
            return false;
        }

        $dicionario = $imagem->value;
        $tipo = PdfType::resolve(PdfDictionary::get($dicionario, 'Subtype'), $parser);
        $largura = PdfType::resolve(PdfDictionary::get($dicionario, 'Width'), $parser);
        $altura = PdfType::resolve(PdfDictionary::get($dicionario, 'Height'), $parser);

        return $tipo instanceof PdfName && $tipo->value === 'Image'
            && $largura instanceof PdfNumeric && $altura instanceof PdfNumeric
            && $altura->value > 2 * $largura->value;
    }
}
