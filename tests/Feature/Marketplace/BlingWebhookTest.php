<?php

namespace Tests\Feature\Marketplace;

use App\Jobs\ProcessBlingOrderWebhook;
use App\Modules\Marketplace\Models\ChannelWebhookLog;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Webhook do Bling (pedido de venda do TikTok Shop em tempo real). As
 * regras testadas aqui são exigências do próprio Bling, não escolhas
 * nossas: assinatura HMAC do corpo bruto, 2xx para entrega duplicada
 * (que ele avisa ser esperada) e 2xx para evento que não nos interessa —
 * qualquer resposta fora de 2xx entra em retentativa por 3 dias e depois
 * DESLIGA a configuração do webhook.
 */
class BlingWebhookTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'segredo-do-app-bling';

    private const LOJA_TIKTOK = 205510;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.bling.client_secret' => self::SECRET]);

        MarketplaceAccount::create([
            'channel' => MarketplaceAccount::CHANNEL_BLING,
            'status' => MarketplaceAccount::STATUS_CONNECTED,
            'metadata' => ['tiktok_loja_id' => self::LOJA_TIKTOK],
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'eventId' => '01945027-150e-72b4-e7cf-4943a042cd9c',
            'date' => '2026-09-02T12:18:46Z',
            'version' => 'v1',
            'event' => 'order.created',
            'companyId' => 'd4475854366a36c86a37e792f9634a51',
            'data' => [
                'id' => 6423813145,
                'numero' => 123,
                'numeroLoja' => '585839246415267075',
                'total' => 123.45,
                'loja' => ['id' => self::LOJA_TIKTOK],
                'situacao' => ['id' => 6, 'valor' => 6],
            ],
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function postWebhook(array $payload, ?string $signature = null): \Illuminate\Testing\TestResponse
    {
        $raw = json_encode($payload);

        return $this->call(
            'POST',
            '/api/bling/webhook',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_BLING_SIGNATURE_256' => $signature ?? 'sha256='.hash_hmac('sha256', $raw, self::SECRET)],
            $raw,
        );
    }

    public function test_valid_event_of_the_tiktok_store_is_accepted_and_queued(): void
    {
        Queue::fake();

        $this->postWebhook($this->payload())->assertOk()->assertJson(['status' => 'received']);

        Queue::assertPushed(ProcessBlingOrderWebhook::class);
        $this->assertDatabaseHas('channel_webhook_logs', [
            'channel' => MarketplaceAccount::CHANNEL_TIKTOK_SHOP,
            'event_type' => 'order.created',
            'status' => ChannelWebhookLog::STATUS_RECEIVED,
        ]);
    }

    public function test_event_with_a_wrong_signature_is_rejected_and_never_queued(): void
    {
        Queue::fake();

        $this->postWebhook($this->payload(), 'sha256=assinatura-errada')->assertStatus(401);

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('channel_webhook_logs', ['status' => ChannelWebhookLog::STATUS_REJECTED]);
    }

    /**
     * O Bling avisa que a mesma entrega pode chegar 2x e que AS DUAS têm
     * que responder 2xx — a segunda não pode virar um segundo import.
     */
    public function test_duplicated_event_id_answers_2xx_but_is_processed_only_once(): void
    {
        Queue::fake();

        $this->postWebhook($this->payload())->assertOk();
        $this->postWebhook($this->payload())->assertOk()->assertJson(['status' => 'duplicate']);

        Queue::assertPushed(ProcessBlingOrderWebhook::class, 1);
    }

    /**
     * A Amazon (loja "KoraMix Shop") entra pelo mesmo webhook desde
     * 2026-09-25 — e o log fica no canal Amazon, que é onde alguém vai
     * procurar.
     */
    public function test_event_of_the_amazon_store_is_accepted_and_queued_as_amazon(): void
    {
        Queue::fake();
        config(['services.bling.amazon_loja_id' => 206308488]);

        $payload = $this->payload(['eventId' => 'evento-amazon-1']);
        $payload['data']['numeroLoja'] = '701-1234567-1234567';
        $payload['data']['loja']['id'] = 206308488;

        $this->postWebhook($payload)->assertOk()->assertJson(['status' => 'received']);

        Queue::assertPushed(ProcessBlingOrderWebhook::class);
        $this->assertDatabaseHas('channel_webhook_logs', [
            'channel' => MarketplaceAccount::CHANNEL_AMAZON,
            'event_type' => 'order.created',
            'status' => ChannelWebhookLog::STATUS_RECEIVED,
        ]);
    }

    /**
     * Magalu pelo Bling (22/12/2026): o aviso de venda da loja Magalu
     * chegava na hora e era descartado como "outra loja". Agora entra como
     * Magalu e o job importa pela API direta, com o id da entrega que vem
     * no numeroLoja. A nota não vem do Bling (quem emite é o KazaKora).
     */
    public function test_event_of_the_magalu_store_is_imported_as_magalu(): void
    {
        Queue::fake();
        config(['services.bling.magalu_loja_id' => 206401010]);

        $payload = $this->payload(['eventId' => 'evento-magalu-1']);
        $payload['data']['numeroLoja'] = '2d7c3049-b69d-49e9-8f7c-8042ffe2f9a0';
        $payload['data']['loja']['id'] = 206401010;

        $this->postWebhook($payload)->assertOk()->assertJson(['status' => 'received']);

        $this->assertDatabaseHas('channel_webhook_logs', ['channel' => MarketplaceAccount::CHANNEL_MAGALU, 'status' => ChannelWebhookLog::STATUS_RECEIVED]);

        $job = null;
        Queue::assertPushed(ProcessBlingOrderWebhook::class, function ($j) use (&$job) {
            $job = $j;

            return true;
        });

        $importer = \Mockery::mock(\App\Modules\Marketplace\Support\OrderImportService::class);
        $importer->shouldReceive('import')->once()->with(MarketplaceAccount::CHANNEL_MAGALU, '2d7c3049-b69d-49e9-8f7c-8042ffe2f9a0')->andReturn(new \App\Modules\Checkout\Models\Order(['origin' => 'magalu']));
        $invoices = $this->mock(\App\Services\Bling\BlingInvoiceImporter::class);
        $invoices->shouldNotReceive('syncForOrder');

        $job->handle($importer, app(\App\Services\Bling\BlingOrderService::class));

        $this->assertDatabaseHas('channel_webhook_logs', ['channel' => MarketplaceAccount::CHANNEL_MAGALU, 'status' => ChannelWebhookLog::STATUS_PROCESSED]);
    }

    /**
     * O webhook dispara pra toda a conta Bling, não só pra loja do TikTok
     * Shop. Descartar com 2xx, senão o Bling retenta por 3 dias um evento
     * que nunca vamos querer.
     */
    public function test_event_from_another_store_is_ignored_with_2xx(): void
    {
        Queue::fake();

        $payload = $this->payload();
        $payload['data']['loja']['id'] = 999999;

        $this->postWebhook($payload)->assertOk()->assertJson(['status' => 'ignored']);

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('channel_webhook_logs', ['status' => ChannelWebhookLog::STATUS_IGNORED]);
    }

    /**
     * O mesmo servidor de webhook atende `order` e `invoice` (os dois
     * ativos na conta desde 02/09/2026). Evento de nota não é pedido: não
     * tem numeroLoja e não pode entrar no caminho de import.
     */
    public function test_invoice_event_is_recorded_without_touching_the_order_pipeline(): void
    {
        Queue::fake();

        $payload = $this->payload([
            'eventId' => 'evento-de-nota-1',
            'event' => 'invoice.updated',
            'data' => ['id' => 987, 'situacao' => 5, 'numero' => 1744, 'loja' => ['id' => self::LOJA_TIKTOK]],
        ]);

        $this->postWebhook($payload)->assertOk()->assertJson(['status' => 'ignored']);

        Queue::assertNothingPushed();
        $this->assertDatabaseHas('channel_webhook_logs', [
            'event_type' => 'invoice.updated',
            'status' => ChannelWebhookLog::STATUS_IGNORED,
        ]);
    }

    public function test_get_on_the_webhook_url_answers_ok_for_panel_checks(): void
    {
        $this->get('/api/bling/webhook')->assertOk()->assertJson(['status' => 'ok']);
    }
}
