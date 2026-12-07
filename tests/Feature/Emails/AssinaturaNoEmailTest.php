<?php

namespace Tests\Feature\Emails;

use App\Support\MarcaDoEmail;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/** Assinatura do José nos e-mails da KazaKora (pedido do Lira em 07/12/2026). */
class AssinaturaNoEmailTest extends TestCase
{
    private function render(array $marca, string $extra = ''): string
    {
        return Blade::render("@extends('emails.layout') @section('content') Olá! @endsection ".$extra, ['marcaEmail' => $marca]);
    }

    public function test_email_da_kazakora_fecha_com_a_assinatura(): void
    {
        $html = $this->render(MarcaDoEmail::kazakora());

        $this->assertStringContainsString('/images/marca/assinatura-jose-lira.png', $html);
        $this->assertStringContainsString('José Roberto Lira · Fundador · KazaKora', $html);
    }

    public function test_ferrakora_e_email_que_pede_ficam_sem_assinatura(): void
    {
        $this->assertStringNotContainsString('assinatura-jose-lira', $this->render(MarcaDoEmail::ferrakora()));
        $this->assertStringNotContainsString('assinatura-jose-lira', $this->render(MarcaDoEmail::kazakora(), "@section('sem-assinatura') 1 @endsection"));
    }
}
