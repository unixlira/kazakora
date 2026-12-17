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
 * impressora (estreito 3, largo 7) e as barras saem 1 ponto mais finas e os
 * espaços 1 ponto mais largos, para compensar o ganho da cabeça térmica.
 */
final class Code39Termica
{
    /** 1 ponto da térmica de 203 dpi, em pt (1/72"). */
    public const PONTO_PT = 72 / 203;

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
    public static function elementos(string $texto, int $estreito = 3, int $largo = 7, int $ganho = 1): array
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
     * correndo na vertical, centralizado na altura. Usa 3/7 com compensação;
     * se não couber, 2/5 sem compensação; se nem assim couber, não mexe.
     *
     * @param  array{x: float, y: float, w: float, h: float}  $caixa
     */
    public static function desenharVertical(Fpdi $pdf, array $caixa, string $texto): bool
    {
        $sequencia = self::elementos($texto);

        if (self::alturaPt($sequencia) > $caixa['h']) {
            $sequencia = self::elementos($texto, 2, 5, 0);
        }

        $total = self::alturaPt($sequencia);

        if ($total > $caixa['h']) {
            return false;
        }

        $mm = 25.4 / 72;
        $pdf->SetFillColor(255, 255, 255);
        $pdf->Rect(($caixa['x'] - 2) * $mm, ($caixa['y'] - 2) * $mm, ($caixa['w'] + 4) * $mm, ($caixa['h'] + 4) * $mm, 'F');
        $pdf->SetFillColor(0, 0, 0);

        $pontos = 0;
        $topo = $caixa['y'] + ($caixa['h'] - $total) / 2;

        foreach ($sequencia as [$barra, $largura]) {
            if ($barra) {
                $pdf->Rect($caixa['x'] * $mm, ($topo + $pontos * self::PONTO_PT) * $mm, $caixa['w'] * $mm, $largura * self::PONTO_PT * $mm, 'F');
            }

            $pontos += $largura;
        }

        return true;
    }

    /** @param  list<array{0: bool, 1: int}>  $sequencia */
    public static function alturaPt(array $sequencia): float
    {
        return array_sum(array_column($sequencia, 1)) * self::PONTO_PT;
    }
}
