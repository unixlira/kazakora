<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Marketplace\Models\ChannelInvoiceSubmission;
use App\Modules\Marketplace\Support\ChannelInvoiceSubmissionService;
use App\Services\Shopee\ShopeeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/** Vigia que reenvia as notas recusadas pela Shopee na alta demanda (15/12/2026). */
class VigiaNotasShopeeTest extends TestCase
{
    use RefreshDatabase;

    private function pedido(string $sn, string $status = Order::STATUS_PAID): Order
    {
        $order = Order::create([
            'status' => $status, 'origin' => Order::ORIGIN_SHOPEE, 'external_order_id' => $sn,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => 89.99, 'total' => 89.99,
        ]);
        $nota = Invoice::create([
            'order_id' => $order->id, 'status' => Invoice::STATUS_AUTHORIZED, 'serie' => 2, 'numero' => random_int(1, 9999),
            'valor_total' => 89.99, 'chave_acesso' => str_pad((string) $order->id, 44, '3', STR_PAD_LEFT), 'xml_path' => 'nfe/x.xml',
        ]);
        ChannelInvoiceSubmission::create([
            'order_id' => $order->id, 'invoice_id' => $nota->id, 'channel' => 'shopee',
            'status' => ChannelInvoiceSubmission::STATUS_ERROR, 'error_message' => 'This order cannot accept invoices yet.',
        ]);

        return $order;
    }

    public function test_reenvia_so_o_que_ainda_esta_para_enviar_na_shopee(): void
    {
        $pronto = $this->pedido('SN-PRONTO');
        $this->pedido('SN-CANCELADO-SHOPEE');
        $this->pedido('SN-CANCELADO-AQUI', Order::STATUS_CANCELLED);

        $this->mock(ShopeeClient::class, fn ($m) => $m->shouldReceive('get')->andReturn(['response' => ['order_list' => [
            ['order_sn' => 'SN-PRONTO', 'order_status' => 'READY_TO_SHIP'],
            ['order_sn' => 'SN-CANCELADO-SHOPEE', 'order_status' => 'CANCELLED'],
        ]]]));
        $this->mock(ChannelInvoiceSubmissionService::class, function ($m) use ($pronto) {
            $m->shouldReceive('submit')->once()->withArgs(fn (Order $o, bool $reenviar) => $o->id === $pronto->id && $reenviar)
                ->andReturn(new ChannelInvoiceSubmission(['status' => ChannelInvoiceSubmission::STATUS_SENT]));
        });

        $this->artisan('shopee:vigia-notas')->expectsOutputToContain('Aceitas 1, ainda recusadas 0, puladas 1.')->assertSuccessful();
    }

    public function test_simular_nao_reenvia(): void
    {
        $this->pedido('SN-PRONTO');
        $this->mock(ShopeeClient::class, fn ($m) => $m->shouldReceive('get')->andReturn(['response' => ['order_list' => [
            ['order_sn' => 'SN-PRONTO', 'order_status' => 'READY_TO_SHIP'],
        ]]]));
        $this->mock(ChannelInvoiceSubmissionService::class, fn ($m) => $m->shouldNotReceive('submit'));

        $this->artisan('shopee:vigia-notas --simular')->expectsOutputToContain('reenviaria')->assertSuccessful();
    }
}
