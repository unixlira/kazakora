<?php

namespace Tests\Feature\Shopee;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Drivers\ShopeeDriver;
use App\Modules\Marketplace\Jobs\CheckShipmentLabelJob;
use App\Modules\Marketplace\Jobs\PokeShopeeLabelChecksJob;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * BUG REAL 2026-12-07 (pedido #5112): a Shopee respondia "The package should
 * print first" e o driver pedia o documento só com o order_sn, sem efeito.
 * Também: pedido antigo com envio confirmado agora ficava fora do empurrão.
 */
class EtiquetaDocumentoNaoCriadoTest extends TestCase
{
    use RefreshDatabase;

    private function pedido(): Order
    {
        MarketplaceAccount::create([
            'channel' => MarketplaceAccount::CHANNEL_SHOPEE, 'status' => MarketplaceAccount::STATUS_CONNECTED,
            'seller_id' => '564186623', 'access_token' => 't', 'refresh_token' => 'r',
            'token_expires_at' => now()->addHours(3), 'connected_at' => now(),
        ]);

        return Order::create([
            'user_id' => User::factory()->create(['role' => User::ROLE_CUSTOMER])->id,
            'origin' => Order::ORIGIN_SHOPEE, 'external_order_id' => 'SHOPEE-ORDER-10', 'status' => Order::STATUS_PAID,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => 100, 'total' => 100,
        ]);
    }

    public function test_documento_inexistente_e_pedido_com_rastreio_e_tipo_termico(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*/api/v2/logistics/get_shipping_document_result*' => Http::response(['error' => 'logistics.package_can_not_print', 'message' => 'The package should print first.']),
            '*/api/v2/logistics/get_tracking_number*' => Http::response(['response' => ['tracking_number' => 'BR-RASTREIO-10']]),
            '*/api/v2/logistics/create_shipping_document*' => Http::response(['response' => ['result_list' => [['order_sn' => 'SHOPEE-ORDER-10']]]]),
        ]);

        $label = app(ShopeeDriver::class)->fetchLabel($this->pedido());

        $this->assertFalse($label['ready']);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), 'create_shipping_document')
            && str_contains($r->body(), 'BR-RASTREIO-10') && str_contains($r->body(), 'THERMAL_AIR_WAYBILL'));
    }

    public function test_empurrao_pega_envio_antigo_confirmado_agora(): void
    {
        Queue::fake();
        $order = $this->pedido();
        $shipment = ChannelShipment::create(['order_id' => $order->id, 'channel' => 'shopee', 'status' => ChannelShipment::STATUS_CONFIRMED, 'confirmed_at' => now()]);
        $shipment->forceFill(['created_at' => now()->subDays(3)])->save();

        (new PokeShopeeLabelChecksJob)->handle();

        Queue::assertPushed(CheckShipmentLabelJob::class);
    }
}
