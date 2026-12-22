<?php

namespace Tests\Feature\Magalu;

use App\Modules\Marketplace\Support\Code39Termica;
use App\Modules\Marketplace\Support\CodigoBarrasMagaluPdf;
use App\Modules\Marketplace\Support\LabelProcessingService;
use setasign\Fpdi\PdfParser\PdfParser;
use setasign\Fpdi\PdfParser\StreamReader;
use setasign\Fpdi\PdfReader\PdfReader;
use Tests\TestCase;

class MagaluEtiquetaBarrasTest extends TestCase
{
    public function test_code39_de_a_com_inicio_e_fim_barra_e_espaco_iguais(): void
    {
        // * = nwnnwnwnn, A = wnnnnwnnw; estreito 3, largo 8, sem afinar a barra
        // (22/12/2026: barra de 2 pontos saiu fraca na térmica), 3 entre caracteres.
        $asterisco = [[true, 3], [false, 8], [true, 3], [false, 3], [true, 8], [false, 3], [true, 8], [false, 3], [true, 3]];
        $letraA = [[true, 8], [false, 3], [true, 3], [false, 3], [true, 3], [false, 8], [true, 3], [false, 3], [true, 8]];

        $this->assertSame(
            [...$asterisco, [false, 3], ...$letraA, [false, 3], ...$asterisco],
            Code39Termica::elementos('A'),
        );
    }

    public function test_code39_sem_compensacao_usa_2_e_5(): void
    {
        $this->assertSame(
            [[true, 2], [false, 5], [true, 2], [false, 2], [true, 5], [false, 2], [true, 5], [false, 2], [true, 2]],
            array_slice(Code39Termica::elementos('0', 2, 5, 0), 0, 9),
        );
    }

    public function test_code39_do_codigo_da_magalu_cabe_na_caixa_com_3_e_8(): void
    {
        $sequencia = Code39Termica::elementos('206196435-01');

        // 14 caracteres (com * e *) x 9 elementos + 13 espaços entre eles.
        $this->assertCount(14 * 9 + 13, $sequencia);
        $this->assertCount(70, array_filter($sequencia, fn ($e) => $e[0]));
        // Cada caractere: 3 largos + 6 estreitos = 42 pontos, sem compensação.
        $this->assertSame(14 * 42 + 13 * 3, array_sum(array_column($sequencia, 1)));
        $this->assertSame([3, 8], array_values(array_unique(array_column(array_filter($sequencia, fn ($e) => $e[0]), 1))));
        $this->assertLessThan(251.2, Code39Termica::alturaPt($sequencia));
    }

    public function test_code39_recusa_texto_fora_da_tabela(): void
    {
        $this->assertFalse(Code39Termica::codificavel(''));
        $this->assertFalse(Code39Termica::codificavel('abc'));
        $this->assertFalse(Code39Termica::codificavel('12*3'));
        $this->assertTrue(Code39Termica::codificavel('206196435-01'));

        $this->expectException(\InvalidArgumentException::class);
        Code39Termica::elementos('a');
    }

    public function test_le_o_codigo_escrito_um_caractere_por_vez_com_to_unicode(): void
    {
        $cmap = CodigoBarrasMagaluPdf::lerCmap(
            "2 beginbfchar\n<002D> <002D>\n<0001> <0050>\nendbfchar\n1 beginbfrange\n<0010> <0019> <0030>\nendbfrange"
        );

        $this->assertSame(2, $cmap['bytes']);
        $this->assertSame('7', $cmap['mapa']['0017']);

        $conteudo = "BT /F2 9 Tf [<0001> 0] TJ ET\n"
            .'BT /F2 13.6 Tf 1 0 0 -1 0 0 Tm <0012> Tj <0010> Tj <0016> Tj <0011> Tj <0019> Tj <0016> Tj <0014> Tj <0013> Tj <0015> Tj <002D> Tj <0010> Tj <0011> Tj ET';

        $this->assertSame('206196435-01', CodigoBarrasMagaluPdf::codigoDaEtiqueta($conteudo, ['F2' => $cmap]));
    }

    public function test_sem_codigo_ou_com_dois_codigos_nao_escolhe_nenhum(): void
    {
        $this->assertNull(CodigoBarrasMagaluPdf::codigoDaEtiqueta('BT (Pedido: 1593070115809960) Tj ET'));
        $this->assertNull(CodigoBarrasMagaluPdf::codigoDaEtiqueta('BT (206196435-01) Tj ET BT (206197078-01) Tj ET'));
        $this->assertSame('206196435-01', CodigoBarrasMagaluPdf::codigoDaEtiqueta('BT (206196435-01) Tj ET BT (206196435-01) Tj ET'));
    }

    public function test_caixa_da_imagem_alta_no_fluxo_virado_do_pdfmake(): void
    {
        $conteudo = "1 0 0 -1 0 841.89 cm\nq\n117.68 0 0 -17.52 24.89 39.92 cm\n/I4 Do\nQ\nq\n72.244138 0 0 -251.243942 39.87931 394.484653 cm\n/I5 Do\nQ";

        $caixa = CodigoBarrasMagaluPdf::caixaDasBarras($conteudo, 841.89);

        $this->assertEqualsWithDelta(39.88, $caixa['x'], 0.01);
        $this->assertEqualsWithDelta(143.24, $caixa['y'], 0.01);
        $this->assertEqualsWithDelta(72.24, $caixa['w'], 0.01);
        $this->assertEqualsWithDelta(251.24, $caixa['h'], 0.01);
    }

    public function test_caixa_fora_do_quadro_ou_repetida_nao_vale(): void
    {
        $fora = "1 0 0 -1 0 841.89 cm\nq 72 0 0 -251 400 600 cm /I5 Do Q";
        $duas = "1 0 0 -1 0 841.89 cm\nq 72 0 0 -251 39 394 cm /I5 Do Q q 72 0 0 -251 150 394 cm /I6 Do Q";

        $this->assertNull(CodigoBarrasMagaluPdf::caixaDasBarras($fora, 841.89));
        $this->assertNull(CodigoBarrasMagaluPdf::caixaDasBarras($duas, 841.89));
    }

    public function test_etiqueta_a4_troca_a_imagem_por_barras_vetoriais(): void
    {
        $saida = app(LabelProcessingService::class)->recortarEtiquetaMagaluA4($this->etiquetaA4('206196435-01'));

        $conteudo = $this->conteudoDaPagina1($saida);

        // 1 retângulo branco cobrindo a imagem + 70 barras (14 caracteres x 5).
        $this->assertSame(71, preg_match_all('/\bre\s+f\b/', $conteudo));

        // Barras pretas em pontos inteiros da térmica de 203 dpi (borda no
        // meio de um ponto vira cinza na impressão): x, y, largura e altura.
        preg_match_all('/([\d.]+) ([\d.]+) ([\d.]+) (-[\d.]+) re f/', $conteudo, $barras, PREG_SET_ORDER);
        array_shift($barras);
        $this->assertCount(70, $barras);

        foreach ($barras as [, $x, $y, $largura, $altura]) {
            foreach ([$x, $y, $largura, $altura] as $valor) {
                $pontos = abs((float) $valor) / Code39Termica::PONTO_PT;
                $this->assertEqualsWithDelta(round($pontos), $pontos, 0.05, "Fora do grid: {$valor}");
            }

            $this->assertContains((int) round(abs((float) $altura) / Code39Termica::PONTO_PT), [3, 8]);
        }
    }

    public function test_sem_o_codigo_no_texto_a_etiqueta_so_e_recortada(): void
    {
        $saida = app(LabelProcessingService::class)->recortarEtiquetaMagaluA4($this->etiquetaA4(null));

        $this->assertSame(0, preg_match_all('/\bre\s+f\b/', $this->conteudoDaPagina1($saida)));
        $this->assertStringStartsWith('%PDF-', $saida);
    }

    public function test_pdf_ilegivel_volta_igual(): void
    {
        $this->assertSame('nao e pdf', app(LabelProcessingService::class)->recortarEtiquetaMagaluA4('nao e pdf'));
    }

    /** A4 no jeito da Magalu: imagem alta (código de barras) no canto de cima e o código em texto. */
    private function etiquetaA4(?string $codigo): string
    {
        if (! function_exists('imagecreate')) {
            $this->markTestSkipped('Extensão GD ausente.');
        }

        $png = tempnam(sys_get_temp_dir(), 'barras').'.png';
        $imagem = imagecreate(30, 90);
        imagecolorallocate($imagem, 0, 0, 0);
        imagepng($imagem, $png);
        imagedestroy($imagem);

        $a4 = new \FPDF('P', 'pt', 'A4');
        $a4->SetFont('Arial', '', 10);
        $a4->AddPage();
        $a4->Image($png, 39.88, 143.24, 72.24, 251.24);
        $a4->Text(150, 120, 'Pedido: 1593070115809960');

        if ($codigo) {
            $a4->Text(150, 300, $codigo);
        }

        $a4->AddPage();
        $a4->Text(20, 20, 'DANFE');
        @unlink($png);

        return $a4->Output('S');
    }

    private function conteudoDaPagina1(string $pdf): string
    {
        return (new PdfReader(new PdfParser(StreamReader::createByString($pdf))))->getPage(1)->getContentStream();
    }
}
