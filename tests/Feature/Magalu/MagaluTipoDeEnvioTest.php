<?php

namespace Tests\Feature\Magalu;

use App\Modules\Marketplace\Support\TipoDeEnvio;
use Tests\TestCase;

class MagaluTipoDeEnvioTest extends TestCase
{
    public function test_magalu_aparece_so_como_ponto_de_coleta(): void
    {
        $envio = TipoDeEnvio::montar('magalu', 'Magalu Entregas (Agência Magalu)');

        $this->assertSame(TipoDeEnvio::EXPRESS_COLETA, $envio['tipo']);
        $this->assertSame('Ponto de Coleta', $envio['label']);
        $this->assertSame('Ponto de Coleta', $envio['curto']);
    }
}
