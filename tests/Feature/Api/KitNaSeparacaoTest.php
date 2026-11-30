<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Support\ComposicaoKit;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Support\EtiquetaMelhorEnvioComMarca;
use Illuminate\Foundation\Testing\RefreshDatabase;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

/**
 * Kit separado errado na expedição (#4731, pedido do Lira 30/11/2026): o
 * KoraSync e a etiqueta da KazaKora mostram cada produto do kit e a
 * quantidade, já vezes o que foi vendido.
 */
class KitNaSeparacaoTest extends TestCase
{
    use RefreshDatabase;

    private function kit(): Product
    {
        return Product::factory()->create([
            'sku' => 'BRI-LIV-KIT-0003',
            'kit_itens' => [
                ['nome' => 'Livro Falante Bilíngue', 'quantidade' => 1],
                ['nome' => 'Lousa Mágica LED', 'quantidade' => 1],
                ['nome' => 'Quebra-Cabeça Magnético', 'quantidade' => 1],
            ],
        ]);
    }

    public function test_composicao_multiplica_pela_quantidade_vendida(): void
    {
        $kit = $this->kit();

        $this->assertSame([
            ['nome' => 'Livro Falante Bilíngue', 'quantidade' => 2],
            ['nome' => 'Lousa Mágica LED', 'quantidade' => 2],
            ['nome' => 'Quebra-Cabeça Magnético', 'quantidade' => 2],
        ], ComposicaoKit::itens($kit, 2));
        $this->assertSame('1x Livro Falante Bilíngue + 1x Lousa Mágica LED + 1x Quebra-Cabeça Magnético', ComposicaoKit::texto($kit));
        $this->assertSame([], ComposicaoKit::itens(Product::factory()->create(), 3));
        $this->assertSame([], ComposicaoKit::itens(null));
    }

    public function test_fila_do_korasync_manda_o_que_vai_dentro_do_kit(): void
    {
        $kit = $this->kit();
        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $order = Order::create([
            'user_id' => $user->id, 'status' => Order::STATUS_PAID, 'origin' => Order::ORIGIN_STORE,
            'shipping_name' => 'Itala', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'Salvador', 'shipping_state' => 'BA', 'subtotal' => 100, 'total' => 100,
        ]);
        $order->items()->create(['product_id' => $kit->id, 'product_name' => 'Kit Sem Telas', 'product_price' => 100, 'quantity' => 1, 'subtotal' => 100]);

        $res = $this->withHeaders(['Authorization' => 'Bearer test-print-agent-token'])->getJson('/api/print-agent/dashboard/queue')->assertOk();

        $card = collect($res->json('queue'))->merge($res->json('out_of_stock'))->firstWhere('id', $order->id);
        $this->assertNotNull($card);
        $this->assertSame([
            ['nome' => 'Livro Falante Bilíngue', 'quantidade' => 1],
            ['nome' => 'Lousa Mágica LED', 'quantidade' => 1],
            ['nome' => 'Quebra-Cabeça Magnético', 'quantidade' => 1],
        ], $card['products'][0]['kit']);
    }

    public function test_etiqueta_escreve_uma_linha_por_produto_do_kit(): void
    {
        $pdf = new Fpdi('P', 'pt', [577.5, 813]);
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->Text(50, 50, 'etiqueta');
        $original = $pdf->Output('S');

        $soSku = app(EtiquetaMelhorEnvioComMarca::class)->aplicar($original, 'Correios SEDEX', 1, null, [['sku' => 'BRI-LIV-KIT-0003', 'quantidade' => 1]]);
        $comKit = app(EtiquetaMelhorEnvioComMarca::class)->aplicar($original, 'Correios SEDEX', 1, null, [
            ['sku' => 'BRI-LIV-KIT-0003', 'quantidade' => 1],
            ['nome' => 'Livro Falante Bilíngue', 'quantidade' => 1],
            ['nome' => 'Lousa Mágica LED', 'quantidade' => 1],
        ]);

        // Cada produto do kit é uma linha a mais escrita na etiqueta.
        $umaLinha = app(EtiquetaMelhorEnvioComMarca::class)->aplicar($original, 'Correios SEDEX', 1, null, [
            ['sku' => 'BRI-LIV-KIT-0003', 'quantidade' => 1],
            ['nome' => 'Livro Falante Bilíngue', 'quantidade' => 1],
        ]);
        $this->assertGreaterThan(strlen($umaLinha), strlen($comKit));
        $this->assertGreaterThan(strlen($soSku), strlen($comKit));
    }
}
