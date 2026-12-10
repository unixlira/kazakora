<?php

namespace Tests\Unit\Support;

use App\Support\DescontoPix;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Pix do Kit 24 da caneta puff (10/12/2026): a página e o servidor davam R$ 161,40 e o checkout
 * mostrava R$ 161,41 (169,90 x 5% = 8,495 arredondado diferente no PHP e no JavaScript).
 * O front passou a usar resources/js/Shared/centavos.js, com o mesmo arredondamento do PHP.
 */
class CentavosPixFrenteTest extends TestCase
{
    public function test_servidor_arredonda_meio_centavo_para_cima(): void
    {
        $this->assertSame(8.5, DescontoPix::desconto(169.90, 5.0));
        $this->assertSame(5.0, DescontoPix::desconto(99.90, 5.0));
        $this->assertSame(3.0, DescontoPix::desconto(59.90, 5.0));
    }

    public function test_front_arredonda_igual_ao_servidor(): void
    {
        $node = (new ExecutableFinder)->find('node');
        if (! $node) {
            $this->markTestSkipped('node não instalado');
        }

        $processo = new Process([$node, '--test', base_path('tests/centavos.test.mjs')], base_path());
        $processo->run();

        $this->assertTrue($processo->isSuccessful(), $processo->getOutput().$processo->getErrorOutput());
    }

    public function test_checkout_e_pagina_usam_o_arredondamento_do_php(): void
    {
        $checkout = file_get_contents(resource_path('js/Modules/Checkout/CheckoutV2.vue'));
        $pagina = file_get_contents(resource_path('js/Modules/Catalog/ProductDetailV2.vue'));

        $this->assertStringContainsString("import { centavos } from '@/Shared/centavos';", $checkout);
        $this->assertStringContainsString('const round2 = centavos;', $checkout);
        $this->assertStringContainsString("import { centavos } from '@/Shared/centavos';", $pagina);
        $this->assertStringNotContainsString('Math.round(subtotal * pct) / 100', $pagina);
    }
}
