<?php

namespace Tests\Feature\Financeiro;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Financeiro\Mail\RepasseParaFornecedor;
use App\Modules\Financeiro\Models\ContaFornecedor;
use App\Modules\Financeiro\Models\MercadoPagoPagamento;
use App\Services\Shopee\ShopeeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Mockery;
use Tests\TestCase;

/** Pagamento ao fornecedor quando a plataforma deposita a venda (30/11/2026). */
class ContaFornecedorTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pedido(string $canal, string $externo, float $custo, string $status = Order::STATUS_PAID): Order
    {
        $produto = Product::factory()->create(['cost_price' => $custo]);
        $pedido = Order::create([
            'status' => $status, 'origin' => $canal, 'external_order_id' => $externo,
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => 100, 'total' => 100,
        ]);
        $pedido->forceFill(['created_at' => '2026-11-21 10:00:00'])->save();
        $pedido->items()->create(['product_id' => $produto->id, 'product_name' => 'Caixa de ferramentas', 'quantity' => 2, 'product_price' => 50, 'subtotal' => 100]);

        return $pedido;
    }

    public function test_registra_custo_e_avisa_so_o_que_a_plataforma_ja_pagou(): void
    {
        Carbon::setTestNow('2026-12-02 09:15:00');
        Mail::fake();
        config(['loja.email_relatorios' => 'dono@example.com']);

        $tiktok = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'TT1', 30);
        $tiktokEsperando = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'TT2', 10);
        $ml = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, 'ML1', 20);
        $mlFuturo = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, 'ML2', 5);
        $shopee = $this->pedido(Order::ORIGIN_SHOPEE, 'SHP1', 15);
        $cancelado = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'TT3', 8, Order::STATUS_CANCELLED);

        $this->artisan('fornecedor:registrar', ['pedidos' => [$tiktok->id, $tiktokEsperando->id, $ml->id, $mlFuturo->id, $shopee->id, $cancelado->id]])->assertSuccessful();
        $this->assertSame('60.00', ContaFornecedor::query()->where('order_id', $tiktok->id)->value('custo'));

        DB::table('marketplace_settlement_details')->insert([
            ['channel' => 'tiktok_shop', 'external_order_id' => 'TT1', 'transaction_type' => 'Pedido', 'status' => 'Pagos', 'settlement_date' => '2026-12-01', 'payout_amount' => 82.5],
            ['channel' => 'tiktok_shop', 'external_order_id' => 'TT2', 'transaction_type' => 'Pedido', 'status' => 'Pagos', 'settlement_date' => '2026-12-09', 'payout_amount' => 80],
        ]);
        MercadoPagoPagamento::create(['mp_payment_id' => '1', 'canal' => 'mercado_livre', 'ml_order_id' => 'ML1', 'status' => 'approved', 'data_liberacao' => '2026-12-02 06:00:00', 'valor' => 100, 'liquido' => 70, 'reembolsado' => 0]);
        MercadoPagoPagamento::create(['mp_payment_id' => '2', 'canal' => 'mercado_livre', 'ml_order_id' => 'ML2', 'status' => 'approved', 'data_liberacao' => '2026-12-20 06:00:00', 'valor' => 100, 'liquido' => 70, 'reembolsado' => 0]);

        $shopeeClient = Mockery::mock(ShopeeClient::class);
        $shopeeClient->shouldReceive('get')->andReturn(['response' => ['more' => false, 'transaction_list' => [
            ['transaction_id' => 11, 'order_sn' => 'SHP1', 'transaction_type' => 'ESCROW_VERIFIED_ADD', 'amount' => 66.4, 'create_time' => Carbon::parse('2026-12-01 14:00')->timestamp],
            ['transaction_id' => 12, 'order_sn' => '', 'transaction_type' => 'SPM_DEDUCT', 'amount' => -100, 'create_time' => Carbon::parse('2026-12-01 15:00')->timestamp],
        ]]]);
        $this->app->instance(ShopeeClient::class, $shopeeClient);

        $this->artisan('fornecedor:repasses', ['--avisar' => true])->assertSuccessful();

        Mail::assertSent(RepasseParaFornecedor::class, function (RepasseParaFornecedor $mail) use ($tiktok, $ml, $shopee, $cancelado) {
            return $mail->pagos->pluck('order_id')->sort()->values()->all() === [$tiktok->id, $ml->id, $shopee->id]
                && (float) $mail->pagos->sum('custo') === 130.0
                && $mail->aguardando->count() === 2
                && $mail->cancelados->pluck('order_id')->all() === [$cancelado->id];
        });
        $this->assertSame('66.40', ContaFornecedor::query()->where('order_id', $shopee->id)->value('repasse_valor'));
        $this->assertNotNull(ContaFornecedor::query()->where('order_id', $ml->id)->value('avisado_em'));

        // No dia seguinte, sem repasse novo: e-mail sai (todo dia às 07h) sem repetir pedido já avisado.
        Mail::fake();
        $this->artisan('fornecedor:repasses', ['--avisar' => true])->assertSuccessful();
        Mail::assertSent(RepasseParaFornecedor::class, fn ($mail) => $mail->pagos->isEmpty() && $mail->aguardando->count() === 2);
    }

    public function test_email_renderiza(): void
    {
        Carbon::setTestNow('2026-12-02 09:15:00');
        $pedido = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, 'TT9', 30);
        $conta = ContaFornecedor::create(['order_id' => $pedido->id, 'canal' => 'tiktok_shop', 'external_order_id' => 'TT9', 'vendido_em' => '2026-11-21', 'retirado_em' => '2026-11-30',
            'custo' => 60, 'itens' => [['nome' => 'Caixa de ferramentas', 'qtd' => 2, 'custo' => 30]], 'repasse_em' => '2026-12-01', 'repasse_valor' => 82.5, 'repasse_fonte' => 'Demonstrativo TikTok']);

        $html = (new RepasseParaFornecedor(collect([$conta]), collect(), collect()))->render();

        $this->assertStringContainsString('TikTok Shop', $html);
        $this->assertStringContainsString('vendido em 21/11', $html);
        $this->assertStringContainsString('pagar R$ 60,00', $html);
    }
}
