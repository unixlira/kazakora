<?php

namespace Tests\Feature\WhatsApp;

use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Services\ManuelaAutoReplyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Pedido do Lira 30/11/2026 ("ela parece ser muito burra e não interpreta
 * corretamente"). Casos reais: a Manuela se reapresentou para a cliente no
 * dia seguinte, ignorou o que o José tinha combinado e repetiu "uma pessoa
 * vai continuar o atendimento" até para link e emoji.
 */
class ManuelaContinuidadeTest extends TestCase
{
    use RefreshDatabase;

    private function gemini(string $resposta): void
    {
        config(['services.gemini.api_key' => 'gemini-key', 'services.whatsapp.manuela_url' => null]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $resposta]]]]]])]);
    }

    private function conversaDaDenize(): WhatsAppConversation
    {
        $c = WhatsAppConversation::create(['wa_id' => '5511999990001', 'phone' => '5511999990001', 'ai_enabled' => true]);
        $this->travel(-1)->days();
        $c->messages()->create(['direction' => 'inbound', 'type' => 'text', 'body' => 'Gostaria de solicitar cancelamento', 'status' => 'received']);
        $c->messages()->create(['direction' => 'outbound', 'type' => 'text', 'sent_by' => 'José', 'body' => 'Se até amanhã não te entregarem eu te faço o reembolso na hora', 'status' => 'sent']);
        $this->travelBack();
        $c->messages()->create(['direction' => 'inbound', 'type' => 'text', 'body' => 'Bom dia. Aguardo até amanhã, ok?', 'status' => 'received']);

        return $c;
    }

    public function test_historico_vai_com_data_hora_e_quem_escreveu(): void
    {
        $this->gemini('Bom dia, Denize! Combinado, aguardamos até amanhã.');

        app(ManuelaAutoReplyService::class)->buildReply($this->conversaDaDenize(), 'Bom dia. Aguardo até amanhã, ok?');

        $pedido = Http::recorded(fn (HttpRequest $r) => str_contains($r->url(), 'generativelanguage'))->first()[0];
        $textos = collect($pedido['contents'])->map(fn ($c) => $c['parts'][0]['text'])->implode("\n");

        $this->assertStringContainsString('· José, pessoa do time da loja] Se até amanhã', $textos);
        $this->assertStringContainsString('· cliente] Bom dia. Aguardo', $textos);
        $this->assertStringContainsString('O que uma pessoa do time combinou vale como palavra da loja', $pedido['systemInstruction']['parts'][0]['text']);
    }

    public function test_nao_se_reapresenta_em_conversa_que_ja_tem_fala_da_loja(): void
    {
        $this->gemini('Bom dia, Denize! Eu sou a Manuela do KazaKora. Como posso te ajudar hoje?');

        $r = app(ManuelaAutoReplyService::class)->buildReply($this->conversaDaDenize(), 'Bom dia');

        $this->assertSame('Bom dia, Denize!', $r['reply']);
    }

    public function test_primeira_resposta_ainda_se_apresenta(): void
    {
        $this->gemini('Bom dia! Eu sou a Manuela do KazaKora. Como posso te ajudar hoje?');
        $c = WhatsAppConversation::create(['wa_id' => '5511999990002', 'phone' => '5511999990002', 'ai_enabled' => true]);
        $c->messages()->create(['direction' => 'inbound', 'type' => 'text', 'body' => 'Bom dia', 'status' => 'received']);

        $r = app(ManuelaAutoReplyService::class)->buildReply($c, 'Bom dia');

        $this->assertSame('Bom dia! Eu sou a Manuela do KazaKora. Como posso te ajudar hoje?', $r['reply']);
    }

    public function test_aviso_de_chamar_pessoa_nao_se_repete_vira_alerta(): void
    {
        $this->gemini('[HUMANO] Entendo, sinto muito por isso. Uma pessoa do nosso time já vai continuar o atendimento por aqui com você.');
        $c = WhatsAppConversation::create(['wa_id' => '5511999990003', 'phone' => '5511999990003', 'ai_enabled' => true]);
        $c->messages()->create(['direction' => 'inbound', 'type' => 'text', 'body' => 'José, por favor, dê notícias.', 'status' => 'received']);
        $c->messages()->create(['direction' => 'outbound', 'type' => 'text', 'sent_by' => 'manuela', 'body' => 'Entendo a sua insatisfação. Uma pessoa da nossa equipe já vai assumir a conversa por aqui.', 'status' => 'sent']);
        $c->messages()->create(['direction' => 'inbound', 'type' => 'text', 'body' => 'https://www.facebook.com/share/r/1d4egyxmWn/', 'status' => 'received']);

        $r = app(ManuelaAutoReplyService::class)->buildReply($c, 'https://www.facebook.com/share/r/1d4egyxmWn/');

        $this->assertSame('', $r['reply']);
        $this->assertTrue($r['alerta_atendimento']);
        $this->assertTrue($r['needs_human']);
    }

    public function test_rotulo_copiado_pela_ia_sai_da_resposta(): void
    {
        $this->gemini('[30/11 09:07 · você (Manuela)] Combinado, Denize!');

        $r = app(ManuelaAutoReplyService::class)->buildReply($this->conversaDaDenize(), 'Aguardo até amanhã, ok?');

        $this->assertSame('Combinado, Denize!', $r['reply']);
    }
}
