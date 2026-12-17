<?php

namespace Tests\Unit\Support;

use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Precificação da Magalu na calculadora (17/12/2026): a conta fica no front
 * (resources/js/Shared/magaluPricing.js) e os casos de borda por faixa de
 * preço e de peso estão em tests/magalu-precificacao.test.mjs.
 */
class MagaluPrecificacaoFrenteTest extends TestCase
{
    public function test_conta_da_magalu_no_front(): void
    {
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('node não instalado');
        }

        $processo = new Process([$node, '--test', base_path('tests/magalu-precificacao.test.mjs')], base_path());
        $processo->run();

        $this->assertTrue($processo->isSuccessful(), $processo->getOutput().$processo->getErrorOutput());
    }

    public function test_card_da_magalu_e_abas_do_mercado_livre_na_tela(): void
    {
        $tela = file_get_contents(resource_path('js/Modules/Admin/PricingCalculator/Index.vue'));
        $card = file_get_contents(resource_path('js/Modules/Admin/PricingCalculator/MagaluCard.vue'));
        $taxas = file_get_contents(resource_path('js/Shared/marketplaceFees.js'));

        $this->assertStringContainsString('<MagaluCard', $tela);
        $this->assertStringContainsString("import { MAGALU_COMISSAO_PADRAO_PCT", str_replace("\n    ", ' ', $card));
        $this->assertStringContainsString('precificarMagalu(opcoes.value)', $card);
        $this->assertSame(2, substr_count($taxas, "group: 'mercado_livre'"));
    }
}
