<?php

namespace Tests\Unit\MercadoPago;

use App\Services\MercadoPago\MercadoPagoPaymentService;
use Tests\TestCase;

class NomeNaFaturaTest extends TestCase
{
    private function payload(array $pm = []): array
    {
        return ['transactions' => ['payments' => [['amount' => '10.00', 'payment_method' => array_merge(['id' => 'visa', 'type' => 'credit_card'], $pm)]]]];
    }

    public function test_coloca_o_nome_da_variavel(): void
    {
        config(['services.mercadopago.statement_descriptor' => 'KAZAKORA']);
        $p = MercadoPagoPaymentService::comNomeNaFatura($this->payload());
        $this->assertSame('KAZAKORA', $p['transactions']['payments'][0]['payment_method']['statement_descriptor']);
    }

    public function test_nao_sobrescreve_quem_ja_mandou(): void
    {
        config(['services.mercadopago.statement_descriptor' => 'KAZAKORA']);
        $p = MercadoPagoPaymentService::comNomeNaFatura($this->payload(['statement_descriptor' => 'OUTRO']));
        $this->assertSame('OUTRO', $p['transactions']['payments'][0]['payment_method']['statement_descriptor']);
    }

    public function test_variavel_vazia_mantem_o_payload(): void
    {
        config(['services.mercadopago.statement_descriptor' => '']);
        $this->assertSame($this->payload(), MercadoPagoPaymentService::comNomeNaFatura($this->payload()));
    }
}
