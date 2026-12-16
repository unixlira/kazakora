<?php

namespace Tests\Feature\Magalu;

use App\Modules\Marketplace\Support\LabelProcessingService;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

class MagaluEtiquetaRecorteTest extends TestCase
{
    public function test_a4_com_danfe_vira_uma_pagina_10x15_so_com_a_etiqueta(): void
    {
        $a4 = new \FPDF('P', 'mm', 'A4');
        $a4->SetFont('Arial', '', 12);
        $a4->AddPage();
        $a4->Text(10, 20, 'ETIQUETA');
        $a4->AddPage();
        $a4->Text(10, 20, 'DANFE');

        $saida = app(LabelProcessingService::class)->recortarEtiquetaMagaluA4($a4->Output('S'));

        $arquivo = tempnam(sys_get_temp_dir(), 't').'.pdf';
        file_put_contents($arquivo, $saida);
        $leitor = new Fpdi();
        $this->assertSame(1, $leitor->setSourceFile($arquivo));
        $tamanho = $leitor->getTemplateSize($leitor->importPage(1));
        $this->assertEqualsWithDelta(101.6, $tamanho['width'], 0.5);
        $this->assertEqualsWithDelta(152.4, $tamanho['height'], 0.5);
        @unlink($arquivo);
    }

    public function test_pdf_que_ja_e_10x15_sai_igual(): void
    {
        $pdf = new \FPDF('P', 'mm', [101.6, 152.4]);
        $pdf->AddPage();
        $bytes = $pdf->Output('S');

        $this->assertSame($bytes, app(LabelProcessingService::class)->recortarEtiquetaMagaluA4($bytes));
    }
}
