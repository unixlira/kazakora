<?php

namespace Tests\Feature\BeautyKora;

use App\Modules\Checkout\Models\Order;
use App\Support\MarcaDoEmail;
use Tests\TestCase;

/**
 * E-mails dos pedidos da Beauty Kora com a marca dela (pedido do Lira 30/11/2026):
 * antes saíam com logo, laranja e WhatsApp da KazaKora.
 */
class EmailMarcaBeautyKoraTest extends TestCase
{
    public function test_pedido_da_beauty_kora_usa_a_marca_dela(): void
    {
        $order = new Order(['site_origem' => Order::SITE_BEAUTYKORA]);

        $marca = MarcaDoEmail::doPedido($order);

        $this->assertSame('Beauty Kora', $marca['nome']);
        $this->assertSame('#c2416b', $marca['cor']);
        $this->assertStringEndsWith('/images/marca/beautykora-email.png', $marca['logo']);
        $this->assertSame('https://wa.me/5511920424955', $marca['whatsapp_link']);
        $this->assertStringStartsWith('https://beautykora.com', $marca['site']);
    }

    public function test_pedido_da_kazakora_continua_com_a_marca_kazakora(): void
    {
        $this->assertSame('KazaKora', MarcaDoEmail::doPedido(new Order)['nome']);
    }

    public function test_logo_do_email_existe(): void
    {
        $this->assertFileExists(public_path('images/marca/beautykora-email.png'));
    }
}
