<?php

namespace Tests\Feature\WhatsApp;

use App\Modules\Catalog\Models\Product;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Models\WhatsAppMessage;
use App\Modules\WhatsApp\Services\ManuelaAgentClient;
use App\Modules\WhatsApp\Services\ManuelaPrazo;
use App\Modules\WhatsApp\Support\WhatsAppSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

/**
 * Manuela no jeito do Lira (pedido dele em 07/12/2026, conversas da Erika e
 * da Eloisa): quem vem da página do produto não ouve "É o X?", o prazo sai
 * pelo CEP e a confiança é respondida com os fatos da loja.
 */
class ManuelaComoOLiraTest extends TestCase
{
    use RefreshDatabase;

    private const LIVRO = 'Aprende Inglês e Português Ouvindo, Cria com Luz e Monta com Ímãs';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.whatsapp.app_secret' => null,
            'services.whatsapp.access_token' => 'meta-token',
            'services.whatsapp.phone_number_id' => '123',
            'services.whatsapp.manuela_url' => null,
            'services.gemini.api_key' => 'gemini-key',
            'services.gemini.chat_model' => 'gemini-test',
            'services.gemini.fallback_models' => [],
            'services.gemini.retry_delay_ms' => 0,
        ]);

        app(WhatsAppSettings::class)->setMany(['enabled' => true, 'auto_reply_enabled' => true]);
    }

    private function inbound(string $id, string $text): array
    {
        return [
            'object' => 'whatsapp_business_account',
            'entry' => [[
                'changes' => [[
                    'value' => [
                        'contacts' => [['wa_id' => '5511999990000', 'profile' => ['name' => 'Eloisa']]],
                        'messages' => [[
                            'from' => '5511999990000', 'id' => $id, 'timestamp' => (string) now()->timestamp,
                            'type' => 'text', 'text' => ['body' => $text],
                        ]],
                    ],
                ]],
            ]],
        ];
    }

    private function text(string $text): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]]];
    }

    private function geminiRequests(): array
    {
        return Http::recorded()
            ->filter(fn ($pair) => str_contains($pair[0]->url(), 'generativelanguage'))
            ->map(fn ($pair) => $pair[0]->data())
            ->values()
            ->all();
    }

    public function test_mensagem_do_site_ja_abre_o_produto_e_o_prompt_proibe_perguntar_de_novo(): void
    {
        $livro = Product::factory()->create(['name' => self::LIVRO, 'slug' => 'livro-falante', 'description' => '<p>Livro falante bilíngue.</p>', 'stock' => 10, 'is_active' => true]);
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()->push($this->text('Oi, Eloisa! Me passa seu CEP que eu já vejo o prazo pra você 😊')),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(8)]]]),
        ]);

        $this->postJson('/api/whatsapp/webhook', $this->inbound('wamid.IN1', 'Olá! Estou vendo o produto "'.self::LIVRO.'" no site da KazaKora e quero tirar uma dúvida. Quando chega?'))->assertOk();

        $ficha = WhatsAppConversation::query()->sole()->metadata[ManuelaAgentClient::PRODUCT_CONTEXT_KEY];
        $this->assertSame((string) $livro->id, $ficha['id']);

        $prompt = $this->geminiRequests()[0]['systemInstruction']['parts'][0]['text'];
        $this->assertStringContainsString('Livro falante bilíngue.', $prompt);
        $this->assertStringContainsString('NUNCA pergunte "É o X?"', $prompt);
        $this->assertStringContainsString('consultar_prazo', $prompt);
        $this->assertStringContainsString('Reclame Aqui', $prompt);
        $this->assertSame(['Oi, Eloisa! Me passa seu CEP que eu já vejo o prazo pra você 😊'], WhatsAppMessage::query()->where('direction', 'outbound')->pluck('body')->all());
    }

    public function test_consultar_prazo_usa_o_produto_aberto_e_o_cep(): void
    {
        $livro = Product::factory()->create(['name' => self::LIVRO, 'slug' => 'livro-falante', 'stock' => 10, 'is_active' => true]);
        $conversa = WhatsAppConversation::create([
            'wa_id' => '5511999990000', 'phone' => '5511999990000', 'ai_enabled' => true, 'status' => 'open',
            'metadata' => [ManuelaAgentClient::PRODUCT_CONTEXT_KEY => ['origem' => 'kazakora', 'id' => (string) $livro->id, 'nome' => self::LIVRO, 'aberto_em' => now()->toIso8601String()]],
        ]);
        $prazo = Mockery::mock(ManuelaPrazo::class);
        $prazo->shouldReceive('consultar')->once()->with('13020-390', $livro->id, 5)
            ->andReturn(['cidade' => 'Campinas/SP', 'opcoes' => [['nome' => 'Entrega Rápida', 'chega' => 'Chega até sex., 11/12', 'gratis' => true]]]);
        $this->app->instance(ManuelaPrazo::class, $prazo);

        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => 'consultar_prazo', 'args' => ['cep' => '13020-390', 'quantidade' => 5], 'id' => 'call_prazo']]]]]]])
                ->push($this->text('Para Campinas a entrega é grátis e, comprando hoje, chega até sexta (11/12) 😊')),
            'graph.facebook.com/*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.Str::random(8)]]]),
        ]);

        $this->postJson('/api/whatsapp/webhook', $this->inbound('wamid.IN2', '13020-390, vou levar 5'))->assertOk();

        $resposta = end($this->geminiRequests()[1]['contents'])['parts'][0]['functionResponse']['response'];
        $this->assertSame('Chega até sex., 11/12', $resposta['opcoes'][0]['chega']);
        $this->assertSame(['Para Campinas a entrega é grátis e, comprando hoje, chega até sexta (11/12) 😊'], WhatsAppMessage::query()->where('conversation_id', $conversa->id)->where('direction', 'outbound')->pluck('body')->all());
    }
}
