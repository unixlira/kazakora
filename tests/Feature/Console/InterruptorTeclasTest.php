<?php

namespace Tests\Feature\Console;

use App\Models\User;
use App\Modules\Catalog\Models\Category;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Marketplace\Models\MarketplaceSkuAlias;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Modules\Marketplace\Support\MagaluEstoqueSync;
use App\Modules\Marketplace\Support\VariacaoDoItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * loja:interruptor-teclas (pedido do Lira 22/12/2026): o Interruptor Wi-Fi tem número de teclas como
 * variação além da cor, no site e na separação.
 */
class InterruptorTeclasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Storage::fake('public');
    }

    private function interruptor(): Product
    {
        $pai = Product::factory()->create([
            'id' => 200,
            'category_id' => Category::factory()->create()->id,
            'name' => 'Acenda a Luz pelo Celular: Interruptor Inteligente Wi-Fi de 1 a 4 Teclas',
            'nome_interno' => 'Interruptor Inteligente Wi-Fi Tuya Alexa 1, 2, 3 ou 4 Teclas',
            'slug' => 'controle-a-luz-pelo-celular-interruptor-wi-fi-1-a-4-teclas',
            'sku' => 'UTE-INT-SEM-TOU-PRE-0001',
            'color' => 'Preto',
            'variation' => null,
            'price' => 71.50,
            'discount_percentage' => 23.0769,
            'cost_price' => 23,
            'stock' => 92,
            'is_active' => true,
        ]);
        ProductFiscalData::query()->forceCreate(['product_id' => 200, 'ncm' => '85365090', 'cfop' => '5102', 'peso_bruto' => 0.15]);
        $pai->images()->create(['path' => 'products/200/a.jpg', 'thumb_path' => 'products/200/t.webp', 'medium_path' => 'products/200/m.webp', 'mini_path' => 'products/200/p.webp', 'position' => 0, 'is_primary' => true, 'is_variant' => false]);
        $pai->images()->create(['path' => 'products/200/b.jpg', 'thumb_path' => 'products/200/t2.webp', 'medium_path' => 'products/200/m2.webp', 'mini_path' => 'products/200/p2.webp', 'position' => 1, 'is_primary' => false, 'is_variant' => false]);

        ProductChannelListing::query()->create(['product_id' => 200, 'channel' => 'magalu', 'is_enabled' => true, 'status' => 'published', 'external_id' => 'TUYA-INTER-P-1']);
        ProductChannelListing::query()->create(['product_id' => 200, 'channel' => 'shopee', 'is_enabled' => true, 'status' => 'published', 'external_id' => '58218939457']);
        ProductChannelListing::query()->create(['product_id' => 200, 'channel' => 'mercado_livre', 'is_enabled' => true, 'status' => 'published', 'external_id' => 'MLB5289063467']);
        foreach (['P', 'B'] as $c) {
            foreach ([1, 2, 3, 4] as $n) {
                MarketplaceSkuAlias::query()->create(['channel' => 'magalu', 'external_sku' => "TUYA-INTER-{$c}-{$n}", 'product_id' => 200]);
            }
        }

        return $pai;
    }

    private function combinacao(string $cor, string $teclas): Product
    {
        return Product::query()->where(fn ($q) => $q->where('id', 200)->orWhere('parent_product_id', 200))
            ->where('color', $cor)->where('variation', $teclas)->firstOrFail();
    }

    public function test_dry_run_nao_grava(): void
    {
        $this->interruptor();

        $this->artisan('loja:interruptor-teclas', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, Product::query()->where('parent_product_id', 200)->count());
        $this->assertNull(Product::query()->find(200)->variation);
    }

    public function test_cria_as_8_combinacoes_com_preco_estoque_e_foto_do_200(): void
    {
        $this->interruptor();

        $this->artisan('loja:interruptor-teclas')->assertSuccessful();

        $pai = Product::query()->find(200);
        $this->assertSame('4 Teclas', $pai->variation);
        $this->assertSame('Preto', $pai->color);
        $this->assertSame('Interruptor Inteligente Wi-Fi Tuya Alexa 4 Teclas Preto', $pai->nome_interno);
        $this->assertSame('UTE-INT-SEM-TOU-PRE-0001', $pai->sku);

        $filhas = Product::query()->where('parent_product_id', 200)->get();
        $this->assertCount(7, $filhas);
        $this->assertEqualsCanonicalizing(
            ['Preto 1 Tecla', 'Preto 2 Teclas', 'Preto 3 Teclas', 'Branco 1 Tecla', 'Branco 2 Teclas', 'Branco 3 Teclas', 'Branco 4 Teclas'],
            $filhas->map(fn ($p) => "{$p->color} {$p->variation}")->all(),
        );

        $b2 = $this->combinacao('Branco', '2 Teclas');
        $this->assertSame('UTE-INT-SEM-TOU-BRA-2T01', $b2->sku);
        $this->assertSame('71.50', (string) $b2->price);
        $this->assertEquals(23.0769, (float) $b2->discount_percentage);
        $this->assertSame(92, $b2->stock);
        $this->assertSame('Interruptor Inteligente Wi-Fi Tuya Alexa 2 Teclas Branco', $b2->nome_interno);
        $this->assertSame('Acenda a Luz pelo Celular: Interruptor Inteligente Wi-Fi 2 Teclas Branco', $b2->name);
        $this->assertSame('85365090', $b2->fiscalData()->first()->ncm);
        $this->assertSame(['products/200/a.jpg'], $b2->images()->pluck('path')->all());
        $this->assertSame(92, (int) StockMovement::query()->where('product_id', $b2->id)->sum('quantity'));
        $this->assertSame('1 Tecla', $this->combinacao('Preto', '1 Tecla')->variation);

        // Rodar de novo não duplica.
        $this->artisan('loja:interruptor-teclas')->assertSuccessful();
        $this->assertSame(7, Product::query()->where('parent_product_id', 200)->count());
    }

    public function test_skus_dos_canais_apontam_para_a_combinacao_certa(): void
    {
        $this->interruptor();

        $this->artisan('loja:interruptor-teclas')->assertSuccessful();

        $sync = app(MagaluEstoqueSync::class);
        $this->assertSame(200, $sync->produtoDoSku('TUYA-INTER-P-4')->id);
        $this->assertSame($this->combinacao('Branco', '3 Teclas')->id, $sync->produtoDoSku('TUYA-INTER-B-3')->id);
        // O vínculo do anúncio (TUYA-INTER-P-1) sai do 200 e vai para a 1 Tecla Preto.
        $this->assertSame($this->combinacao('Preto', '1 Tecla')->id, $sync->produtoDoSku('TUYA-INTER-P-1')->id);

        $shopee = ProductChannelListing::query()->where('channel', 'shopee')->where('external_id', '58218939457');
        $this->assertSame(8, (clone $shopee)->count());
        $this->assertSame($this->combinacao('Branco', '4 Teclas')->id, (clone $shopee)->where('external_model_id', '401846700561')->value('product_id'));
        $this->assertSame(200, (clone $shopee)->whereNull('external_model_id')->value('product_id'));

        $this->assertSame($this->combinacao('Preto', '2 Teclas')->id, ProductChannelListing::query()->where('external_id', 'MLB8004977876')->value('product_id'));
        $this->assertSame(200, ProductChannelListing::query()->where('external_id', 'MLB5289063467')->value('product_id'));
    }

    public function test_separacao_mostra_cor_e_teclas(): void
    {
        $this->interruptor();
        $this->artisan('loja:interruptor-teclas')->assertSuccessful();

        $order = Order::create([
            'user_id' => User::factory()->create()->id, 'status' => Order::STATUS_PAID, 'origin' => 'magalu', 'external_order_id' => 'MG-1',
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000', 'shipping_street' => 'Rua X',
            'shipping_number' => '1', 'shipping_neighborhood' => 'Centro', 'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => 50, 'total' => 50,
        ]);
        $base = ['product_price' => 50, 'quantity' => 1, 'subtotal' => 50];
        $p4 = $order->items()->create($base + ['product_id' => 200, 'product_name' => 'Interruptor Inteligente Wi-Fi Touch 4 Teclas Preto Alexa Google Home', 'external_item_id' => 'TUYA-INTER-P-4']);
        $b1 = $order->items()->create($base + ['product_id' => $this->combinacao('Branco', '1 Tecla')->id, 'product_name' => 'Interruptor 1 Tecla Branco']);
        $shopee = $order->items()->create($base + ['product_id' => $this->combinacao('Preto', '3 Teclas')->id, 'product_name' => 'Interruptor', 'external_model_id' => '401846700560', 'variacao_canal' => '3 teclas pretas']);
        $magaluAtributo = $order->items()->create($base + ['product_id' => 200, 'product_name' => 'Interruptor', 'variacao_canal' => 'Cor: Preto · Quantidade de teclas: 4']);

        $v = app(VariacaoDoItem::class);
        $this->assertSame('COR: PRETO · TECLAS: 4 TECLAS', $v->doItem($p4->fresh('product'), 'magalu')['texto']);
        $this->assertSame('COR: BRANCO · TECLAS: 1 TECLA', $v->doItem($b1->fresh('product'), 'site')['texto']);
        $this->assertSame('COR: PRETO · TECLAS: 3 TECLAS', $v->doItem($shopee->fresh('product'), 'shopee')['texto']);
        $resultado = $v->doItem($magaluAtributo->fresh('product'), 'magalu');
        $this->assertSame('COR: PRETO · TECLAS: 4 TECLAS', $resultado['texto']);
        $this->assertFalse($resultado['conferir']);
    }
}
