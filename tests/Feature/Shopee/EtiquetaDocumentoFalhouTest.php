<?php

namespace Tests\Feature\Shopee;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Drivers\ShopeeDriver;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * BUG REAL 2026-12-02 (pedido #4920): o documento de envio da Shopee voltou
 * FAILED e o driver só esperava READY, sem pedir de novo. A etiqueta nunca
 * saiu. Com FAILED, o driver tem que pedir create_shipping_document de novo.
 */
class EtiquetaDocumentoFalhouTest extends TestCase
{
    use RefreshDatabase;

    public function test_documento_failed_pede_para_gerar_de_novo_com_o_rastreio(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*/api/v2/logistics/get_shipping_document_result*' => Http::response(['response' => ['result_list' => [['order_sn' => 'SHOPEE-ORDER-9', 'status' => 'FAILED']]]]),
            '*/api/v2/logistics/get_tracking_number*' => Http::response(['response' => ['tracking_number' => 'BR-RASTREIO-9']]),
            '*/api/v2/logistics/create_shipping_document*' => Http::response(['response' => ['result_list' => [['order_sn' => 'SHOPEE-ORDER-9']]]]),
        ]);

        MarketplaceAccount::create([
            'channel' => MarketplaceAccount::CHANNEL_SHOPEE,
            'status' => MarketplaceAccount::STATUS_CONNECTED,
            'seller_id' => '564186623',
            'access_token' => 'shopee-access-token',
            'refresh_token' => 'shopee-refresh-token',
            'token_expires_at' => now()->addHours(3),
            'connected_at' => now(),
        ]);

        $order = Order::create([
            'user_id' => User::factory()->create(['role' => User::ROLE_CUSTOMER])->id,
            'origin' => Order::ORIGIN_SHOPEE,
            'external_order_id' => 'SHOPEE-ORDER-9',
            'status' => Order::STATUS_PAID,
            'shipping_name' => 'Cliente',
            'shipping_phone' => '11999999999',
            'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X',
            'shipping_number' => '1',
            'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo',
            'shipping_state' => 'SP',
            'subtotal' => 100,
            'total' => 100,
        ]);

        $label = app(ShopeeDriver::class)->fetchLabel($order);

        $this->assertFalse($label['ready']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'create_shipping_document')
            && str_contains($r->body(), 'BR-RASTREIO-9'));
    }
}
