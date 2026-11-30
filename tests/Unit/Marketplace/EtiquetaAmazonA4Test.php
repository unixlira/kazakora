<?php

namespace Tests\Unit\Marketplace;

use App\Modules\Marketplace\Support\LabelProcessingService;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

/**
 * Etiqueta da Amazon DBA vinha numa folha A4 e a térmica 10x15 imprimia o
 * topo em branco (#4645, #4767, #4781 em 30/11/2026).
 */
class EtiquetaAmazonA4Test extends TestCase
{
    private function pdf(array $tamanho): string
    {
        $pdf = new Fpdi('P', 'mm', $tamanho);
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 10);
        $pdf->Text(5, $tamanho[1] - 20, 'TBR481087773');

        return $pdf->Output('S');
    }

    private function tamanho(string $bytes): array
    {
        $arquivo = tempnam(sys_get_temp_dir(), 't').'.pdf';
        file_put_contents($arquivo, $bytes);
        $f = new Fpdi();
        $f->setSourceFile($arquivo);
        $t = $f->getTemplateSize($f->importPage(1));
        @unlink($arquivo);

        return [round($t['width'], 1), round($t['height'], 1)];
    }

    public function test_folha_a4_vira_pagina_4x6(): void
    {
        $saida = app(LabelProcessingService::class)->recortarEtiquetaAmazonA4($this->pdf([210, 297]));

        $this->assertSame([101.6, 152.4], $this->tamanho($saida));
    }

    public function test_etiqueta_que_ja_e_4x6_sai_igual(): void
    {
        $original = $this->pdf([101.6, 152.4]);

        $this->assertSame($original, app(LabelProcessingService::class)->recortarEtiquetaAmazonA4($original));
    }
}
