<?php

namespace App\Modules\Marketplace\Support;

use setasign\Fpdi\Fpdi;

/**
 * Code39 desenhado em retângulos vetoriais alinhados aos pontos da térmica
 * de 203 dpi.
 *
 * Motivo real (17/12/2026): a etiqueta da Magalu Entregas traz o código de
 * barras como imagem preta com máscara alfa. Na térmica a imagem é
 * reamostrada, as barras engordam e grudam, e o leitor do galpão não lê.
 * Aqui cada barra e cada espaço tem um número inteiro de pontos da
 * impressora, começando num ponto inteiro da página.
 *
 * 22/12/2026 (pedidos #6349-#6352): com estreito 3 / largo 7 e as barras
 * 1 ponto mais finas (2 e 6 pontos, 0,25 mm) o código saiu fraco na
 * térmica do galpão, bem mais fino que o original da Magalu (~3,4 e ~10
 * pontos), e as bordas caíam no meio de um ponto (cinza na reamostragem).
 * Agora barra e espaço têm a mesma largura (estreito 3, largo 8, sem
 * compensação) e o código começa alinhado ao grid de 203 dpi.
 */
final class Code39Termica
{
    /** 1 ponto da térmica de 203 dpi, em pt (1/72"). */
    public const PONTO_PT = 72 / 203;

    /**
     * Módulos tentados em ordem: [estreito, largo, ganho]. O primeiro que
     * couber na caixa vence.
     */
    private const MODULOS = [[3, 8, 0], [3, 7, 0], [2, 5, 0]];

    /** n = estreito, w = largo; 9 elementos alternando barra/espaço, começando por barra. */
    private const TABELA = [
        '0' => 'nnnwwnwnn', '1' => 'wnnwnnnnw', '2' => 'nnwwnnnnw', '3' => 'wnwwnnnnn', '4' => 'nnnwwnnnw',
        '5' => 'wnnwwnnnn', '6' => 'nnwwwnnnn', '7' => 'nnnwnnwnw', '8' => 'wnnwnnwnn', '9' => 'nnwwnnwnn',
        'A' => 'wnnnnwnnw', 'B' => 'nnwnnwnnw', 'C' => 'wnwnnwnnn', 'D' => 'nnnnwwnnw', 'E' => 'wnnnwwnnn',
        'F' => 'nnwnwwnnn', 'G' => 'nnnnnwwnw', 'H' => 'wnnnnwwnn', 'I' => 'nnwnnwwnn', 'J' => 'nnnnwwwnn',
        'K' => 'wnnnnnnww', 'L' => 'nnwnnnnww', 'M' => 'wnwnnnnwn', 'N' => 'nnnnwnnww', 'O' => 'wnnnwnnwn',
        'P' => 'nnwnwnnwn', 'Q' => 'nnnnnnwww', 'R' => 'wnnnnnwwn', 'S' => 'nnwnnnwwn', 'T' => 'nnnnwnwwn',
        'U' => 'wwnnnnnnw', 'V' => 'nwwnnnnnw', 'W' => 'wwwnnnnnn', 'X' => 'nwnnwnnnw', 'Y' => 'wwnnwnnnn',
        'Z' => 'nwwnwnnnn', '-' => 'nwnnnnwnw', '.' => 'wwnnnnwnn', ' ' => 'nwwnnnwnn', '*' => 'nwnnwnwnn',
    ];

    public static function codificavel(string $texto): bool
    {
        if ($texto === '') {
            return false;
        }

        foreach (str_split($texto) as $caractere) {
            if ($caractere === '*' || ! isset(self::TABELA[$caractere])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Sequência de elementos de *TEXTO* (com início/fim), em pontos da térmica.
     *
     * @return list<array{0: bool, 1: int}> [é barra?, largura em pontos]
     */
    public static function elementos(string $texto, int $estreito = 3, int $largo = 8, int $ganho = 0): array
    {
        if (! self::codificavel($texto)) {
            throw new \InvalidArgumentException("Texto fora do Code39: {$texto}");
        }

        $sequencia = [];

        foreach (str_split('*'.$texto.'*') as $caractere) {
            foreach (str_split(self::TABELA[$caractere]) as $i => $elemento) {
                $barra = $i % 2 === 0;
                $largura = $elemento === 'w' ? $largo : $estreito;
                $sequencia[] = [$barra, $largura + ($barra ? -$ganho : $ganho)];
            }

            $sequencia[] = [false, $estreito]; // espaço entre caracteres
        }

        array_pop($sequencia);

        return $sequencia;
    }

    /**
     * Cobre a caixa (pt, a partir do topo da página) de branco e desenha o
     * código com as barras atravessando a largura da caixa e o código
     * correndo na vertical, centralizado na altura. Tenta os MODULOS em
     * ordem (3/8, 3/7, 2/5); se nenhum couber, não mexe. Topo, esquerda e
     * direita das barras caem em pontos inteiros da térmica.
     *
     * @param  array{x: float, y: float, w: float, h: float}  $caixa
     */
    public static function desenharVertical(Fpdi $pdf, array $caixa, string $texto): bool
    {
        $sequencia = null;

        foreach (self::MODULOS as [$estreito, $largo, $ganho]) {
            $tentativa = self::elementos($texto, $estreito, $largo, $ganho);

            if (self::alturaPt($tentativa) <= $caixa['h']) {
                $sequencia = $tentativa;

                break;
            }
        }

        if ($sequencia === null) {
            return false;
        }

        $total = self::alturaPt($sequencia);
        $mm = 25.4 / 72;
        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect(($caixa['x'] - 2) * $mm, ($caixa['y'] - 2) * $mm, ($caixa['w'] + 4) * $mm, ($caixa['h'] + 4) * $mm, 'F');
        $pdf->SetFillColor(0, 0, 0);

        $topo = (int) round(($caixa['y'] + ($caixa['h'] - $total) / 2) / self::PONTO_PT);
        $esquerda = (int) round($caixa['x'] / self::PONTO_PT);
        $largura = (int) round(($caixa['x'] + $caixa['w']) / self::PONTO_PT) - $esquerda;
        $pontos = $topo;

        foreach ($sequencia as [$barra, $tamanho]) {
            if ($barra) {
                $pdf->Rect($esquerda * self::PONTO_PT * $mm, $pontos * self::PONTO_PT * $mm, $largura * self::PONTO_PT * $mm, $tamanho * self::PONTO_PT * $mm, 'F');
            }

            $pontos += $tamanho;
        }

        return true;
    }

    /** @param  list<array{0: bool, 1: int}>  $sequencia */
    public static function alturaPt(array $sequencia): float
    {
        return array_sum(array_column($sequencia, 1)) * self::PONTO_PT;
    }
}
