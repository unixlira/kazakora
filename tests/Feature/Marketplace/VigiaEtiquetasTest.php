<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\PrintJob;
use App\Modules\Marketplace\Support\LabelFetchService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Vigia de etiquetas: regra do Lira 15/12/2026, "pode imprimir sempre". */
class VigiaEtiquetasTest extends TestCase
{
    use RefreshDatabase;

    private function pedidoComEtiqueta(string $sn, array $pedido = []): ChannelShipment
    {
        $order = Order::create(array_merge([
            'status' => Order::STATUS_PAID, 'origin' => 'amazon', 'external_order_id' => $sn,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'Londrina', 'shipping_state' => 'PR', 'subtotal' => 100, 'total' => 100,
        ], $pedido));

        return ChannelShipment::create([
            'order_id' => $order->id, 'channel' => 'amazon', 'external_shipment_id' => 'S-'.$sn,
            'shipping_method' => 'dba', 'status' => ChannelShipment::STATUS_LABEL_READY,
            'confirmed_at' => now(), 'tracking_code' => 'TBR'.$sn, 'label_path' => "labels/{$sn}.pdf",
        ]);
    }

    public function test_imprime_etiqueta_pronta_nunca_impressa_e_a_que_falhou_mesmo_travada(): void
    {
        $nunca = $this->pedidoComEtiqueta('1', ['auto_print_blocked' => true]);
        $falhou = $this->pedidoComEtiqueta('2');
        PrintJob::create(['order_id' => $falhou->order_id, 'label_path' => 'x.pdf', 'status' => PrintJob::STATUS_FAILED]);
        $impressa = $this->pedidoComEtiqueta('3');
        PrintJob::create(['order_id' => $impressa->order_id, 'label_path' => 'x.pdf', 'status' => PrintJob::STATUS_PRINTED, 'printed_at' => now()]);
        $this->pedidoComEtiqueta('4', ['packed_at' => now()]);
        $this->pedidoComEtiqueta('5', ['status' => Order::STATUS_CANCELLED]);

        $ids = [];
        $this->mock(LabelFetchService::class, function ($m) use (&$ids) {
            $m->shouldReceive('queuePrintInBatch')->andReturnUsing(function (ChannelShipment $s) use (&$ids) {
                $ids[] = $s->order_id;

                return true;
            });
        });

        $this->artisan('etiquetas:vigia')->expectsOutputToContain('2 etiqueta(s)')->assertSuccessful();

        $this->assertEqualsCanonicalizing([$nunca->order_id, $falhou->order_id], $ids);
        $this->assertFalse($nunca->order->fresh()->auto_print_blocked);
    }

    public function test_simular_nao_imprime(): void
    {
        $this->pedidoComEtiqueta('1');
        $this->mock(LabelFetchService::class, fn ($m) => $m->shouldNotReceive('queuePrintInBatch'));

        $this->artisan('etiquetas:vigia --simular')->expectsOutputToContain('imprimiria (nunca impressa)')->assertSuccessful();
    }
}
