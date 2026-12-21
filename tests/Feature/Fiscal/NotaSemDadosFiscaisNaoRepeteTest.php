<?php

namespace Tests\Feature\Fiscal;

use App\Console\Commands\RetryStuckInvoices;
use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Support\OrderFulfillmentTimeline;
use App\Modules\Fiscal\Exceptions\DadosFiscaisAusentesException;
use App\Modules\Fiscal\Jobs\GenerateInvoiceJob;
use App\Modules\Fiscal\Models\InvoiceGenerationLog;
use App\Modules\Fiscal\Models\ProductFiscalData;
use App\Modules\Fiscal\Services\InvoiceService;
use App\Modules\Marketplace\Support\OrderImportService;
use App\Notifications\InvoiceIssuanceFailedNotification;
use Illuminate\Contracts\Queue\Job as QueueJobContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\TestCase;

/**
 * Pedido #6111 (2026-12-19): produto sem dados fiscais fazia a NF-e falhar
 * em 3 tentativas, o nfe:retry-stuck recomeçava a cada 15 min e cada ciclo
 * mandava um aviso novo ao sino — 416 tentativas e 126 avisos num dia.
 */
class NotaSemDadosFiscaisNaoRepeteTest extends TestCase
{
    use RefreshDatabase;

    private function pedidoComProduto(Product $product): Order
    {
        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);

        $order = Order::create([
            'user_id' => $user->id,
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

        $order->items()->create([
            'product_id' => $product->id,
            'product_name' => $product->name,
            'product_price' => 100,
            'quantity' => 1,
            'subtotal' => 100,
        ]);

        return $order;
    }

    private function rodarJob(Order $order, InvoiceService $invoices, int $tentativa = 1): void
    {
        $queueJob = Mockery::mock(QueueJobContract::class);
        $queueJob->shouldReceive('attempts')->andReturn($tentativa);
        $queueJob->shouldReceive('fail', 'release', 'delete', 'isDeleted', 'isReleased', 'hasFailed')->andReturnNull();

        $orderImport = Mockery::mock(OrderImportService::class);
        $orderImport->shouldReceive('refreshBuyerInfo')->andReturnNull();

        $job = new GenerateInvoiceJob($order->id);
        $job->setJob($queueJob);
        $job->handle($invoices, new OrderFulfillmentTimeline(), $orderImport);
    }

    public function test_falta_de_dados_fiscais_nao_relanca_e_avisa_uma_vez_so(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $order = $this->pedidoComProduto(Product::factory()->create(['name' => 'Organizador']));

        $invoices = Mockery::mock(InvoiceService::class);
        $invoices->shouldReceive('issue')->andThrow(new DadosFiscaisAusentesException('Produto "Organizador" não tem dados fiscais cadastrados.'));

        // 5 ciclos do retry-stuck: nenhum lança (sem retry da fila).
        for ($i = 0; $i < 5; $i++) {
            $this->rodarJob($order, $invoices);
        }

        $this->assertSame(1, $admin->notifications()->where('type', InvoiceIssuanceFailedNotification::class)->count());
        $this->assertSame(1, InvoiceGenerationLog::query()->where('order_id', $order->id)->count());
        $this->assertSame(0, InvoiceGenerationLog::query()->where('status', InvoiceGenerationLog::STATUS_RETRYING)->count());
    }

    public function test_motivo_novo_avisa_de_novo_e_substitui_o_aviso_antigo_nao_lido(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $order = $this->pedidoComProduto(Product::factory()->create());

        $primeiro = Mockery::mock(InvoiceService::class);
        $primeiro->shouldReceive('issue')->andThrow(new DadosFiscaisAusentesException('Produto "A" não tem dados fiscais cadastrados.'));
        $this->rodarJob($order, $primeiro);

        $segundo = Mockery::mock(InvoiceService::class);
        $segundo->shouldReceive('issue')->andThrow(new DadosFiscaisAusentesException('Produto "B" não tem dados fiscais cadastrados.'));
        $this->rodarJob($order, $segundo);

        $avisos = $admin->notifications()->where('type', InvoiceIssuanceFailedNotification::class)->get();
        $this->assertCount(1, $avisos, 'o aviso antigo não lido é trocado pelo novo');
        $this->assertStringContainsString('"B"', $avisos->first()->data['reason']);
    }

    public function test_erro_de_comunicacao_com_a_sefaz_continua_com_retry(): void
    {
        Queue::fake();
        $order = $this->pedidoComProduto(Product::factory()->create());

        $invoices = Mockery::mock(InvoiceService::class);
        $invoices->shouldReceive('issue')->andThrow(new \RuntimeException('cURL error 28: Connection timed out'));

        $this->expectException(\RuntimeException::class);

        try {
            $this->rodarJob($order, $invoices);
        } finally {
            $this->assertDatabaseHas('invoice_generation_logs', [
                'order_id' => $order->id,
                'status' => InvoiceGenerationLog::STATUS_RETRYING,
            ]);
        }
    }

    public function test_falha_sefaz_repetida_avisa_uma_vez_por_pedido_e_motivo(): void
    {
        Queue::fake();
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $order = $this->pedidoComProduto(Product::factory()->create());

        for ($i = 0; $i < 4; $i++) {
            (new GenerateInvoiceJob($order->id))->failed(new \RuntimeException('Connection reset by peer'));
        }

        $this->assertSame(1, $admin->notifications()->where('type', InvoiceIssuanceFailedNotification::class)->count());
    }

    public function test_retry_stuck_pula_pedido_sem_cadastro_fiscal_e_volta_quando_preenchido(): void
    {
        Queue::fake();
        $product = Product::factory()->create();
        $order = $this->pedidoComProduto($product);

        $this->assertTrue(RetryStuckInvoices::semCadastroFiscal($order));
        $this->artisan('nfe:retry-stuck', ['--forcar' => true])->assertSuccessful();
        Queue::assertNotPushed(GenerateInvoiceJob::class, fn (GenerateInvoiceJob $job) => $job->orderId === $order->id);

        ProductFiscalData::create([
            'product_id' => $product->id,
            'ncm' => '39249000',
            'cfop' => '5102',
            'cfop_outros_estados' => '6102',
            'origem' => 0,
            'icms_situacao_tributaria' => '102',
            'unidade_tributavel' => 'UN',
        ]);

        $this->assertFalse(RetryStuckInvoices::semCadastroFiscal($order));
        $this->artisan('nfe:retry-stuck', ['--forcar' => true])->assertSuccessful();
        Queue::assertPushed(GenerateInvoiceJob::class, fn (GenerateInvoiceJob $job) => $job->orderId === $order->id);
    }

    public function test_sino_agrupa_avisos_repetidos_antigos_e_ler_um_le_o_grupo(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $order = $this->pedidoComProduto(Product::factory()->create());
        $outro = $this->pedidoComProduto(Product::factory()->create());

        // Repetidos de antes da correção: gravados direto, sem a deduplicação.
        for ($i = 0; $i < 3; $i++) {
            $admin->notifyNow(new InvoiceIssuanceFailedNotification($order, 'Produto "X" não tem dados fiscais cadastrados.'));
        }
        $admin->notifyNow(new InvoiceIssuanceFailedNotification($outro, 'Produto "X" não tem dados fiscais cadastrados.'));

        $props = $this->actingAs($admin)->get('/admin/painel/marketplaces/resultado')->viewData('page')['props'];
        $sino = $props['notifications'];

        $this->assertSame(2, $sino['unreadCount'], '3 repetidos do mesmo pedido viram 1 + 1 do outro pedido');
        $this->assertCount(2, $sino['items']);
        $doPedido = collect($sino['items'])->first(fn ($item) => str_contains($item['message'], "#{$order->id}:"));
        $this->assertStringEndsWith('(3x)', $doPedido['message']);

        $this->actingAs($admin)->post("/notificacoes/{$doPedido['id']}/lida");

        $this->assertSame(1, DatabaseNotification::query()->whereNull('read_at')->count(), 'o grupo inteiro foi lido; sobra o do outro pedido');
    }
}
