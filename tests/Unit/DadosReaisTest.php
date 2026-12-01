<?php

namespace Tests\Unit;

use App\Support\DadosReais;
use PHPUnit\Framework\TestCase;

class DadosReaisTest extends TestCase
{
    public function test_nome(): void
    {
        foreach (['Maria Cliente', 'Ana Souza Lima', 'José da Silva', "Joana D'Arc Lima", 'Ana-Clara Souza', 'Isaac Newton'] as $ok) {
            $this->assertTrue(DadosReais::nome($ok), $ok);
        }
        foreach (['A aaaaaaaaa', 'Ana', 'aaaa bbbb', 'Maria 123', 'Teste T', 'M Souza', '', 'Joao Silva2'] as $ruim) {
            $this->assertFalse(DadosReais::nome($ruim), $ruim);
        }
    }

    public function test_email(): void
    {
        foreach (['maria@exemplo.com', 'joao123@gmail.com', 'ana.souza@hotmail.com', 'x.y.z.w.k.q@gmail.com', 'contato@kazakora.com'] as $ok) {
            $this->assertTrue(DadosReais::email($ok), $ok);
        }
        foreach (['a@gmail.com', 'aaaa@hotmail.com', 'ana@gmail.com', 'fulano@mailinator.com', 'maria@gmial.com', 'maria', ''] as $ruim) {
            $this->assertFalse(DadosReais::email($ruim), $ruim);
        }
    }
}
