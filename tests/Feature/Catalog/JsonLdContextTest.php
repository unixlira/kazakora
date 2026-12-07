<?php

namespace Tests\Feature\Catalog;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * JSON-LD da loja (06/12/2026): '@context' escrito inteiro no app.blade.php virava a diretiva
 * @context do Blade e o schema saía quebrado em todas as páginas.
 */
class JsonLdContextTest extends TestCase
{
    public function test_app_blade_nao_tem_arroba_context_que_o_blade_compila(): void
    {
        $compilado = Blade::compileString(file_get_contents(resource_path('views/app.blade.php')));

        $this->assertStringNotContainsString('__contextArgs', $compilado);
    }
}
