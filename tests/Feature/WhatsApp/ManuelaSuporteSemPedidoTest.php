<?php

namespace Tests\Feature\WhatsApp;

use App\Models\User;
use App\Modules\Checkout\Models\Order;
use App\Modules\WhatsApp\Models\WhatsAppConversation;
use App\Modules\WhatsApp\Services\ManuelaAutoReplyService;
use App\Modules\WhatsApp\Support\SuporteSemPedido;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Caso real de 01/01/2027: câmera A9 comprada em outra loja, suporte pedido aqui. */
class ManuelaSuporteSemPedidoTest extends TestCase
{
    use RefreshDatabase;

    private const PEDIDO_DO_TIME = 'Certo, para que eu possa te ajudar me passa seu email e plataforma que fez a compra';

    private function conversa(array $extra = []): WhatsAppConversation
    {
        return WhatsAppConversation::create($extra + ['wa_id' => '5548999990000', 'phone' => '5548999990000', 'ai_enabled' => true, 'loja' => 'kazakora']);
    }

    /** Cliente escreveu há $cliente horas e a loja respondeu há $loja horas. */
    private function parada(float $cliente = 6.5, float $loja = 5.5, string $texto = self::PEDIDO_DO_TIME, array $conversa = [], array $mensagem = []): WhatsAppConversation
    {
        $c = $this->conversa($conversa);
        $em = now()->subMinutes((int) ($cliente * 60));
        $c->registerMessage($c->messages()->create(['direction' => 'inbound', 'type' => 'text', 'body' => 'Não consigo instalar', 'status' => 'received', 'received_at' => $em]));
        $c->update(['last_customer_message_at' => $em]);
        $em = now()->subMinutes((int) ($loja * 60));
        $m = $c->messages()->create($mensagem + ['direction' => 'outbound', 'type' => 'text', 'sent_by' => 'José', 'body' => $texto, 'status' => 'sent', 'sent_at' => $em]);
        $m->forceFill(['created_at' => $em])->saveQuietly();
        $c->registerMessage($m);

        return $c->fresh();
    }

    private function pedido(array $extra = []): Order
    {
        $o = Order::create($extra + [
            'origin' => 'mercado_livre', 'external_order_id' => '2000020539541742', 'status' => Order::STATUS_COMPLETED,
            'shipping_name' => 'Maria Sigilosa', 'shipping_phone' => '(11) 98888-7777', 'shipping_zip' => '01001000',
            'shipping_street' => 'Rua Secreta', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'São Paulo', 'shipping_state' => 'SP', 'subtotal' => 42.9, 'shipping_cost' => 0, 'total' => 42.9,
        ]);
        $o->items()->create(['product_name' => 'Mini Câmera A9', 'product_price' => 42.9, 'quantity' => 1, 'subtotal' => 42.9]);

        return $o;
    }

    private function gemini(string $resposta): void
    {
        config(['services.gemini.api_key' => 'gemini-key', 'services.whatsapp.manuela_url' => null]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $resposta]]]]]])]);
    }

    private function enviadas(WhatsAppConversation $c): int
    {
        return $c->messages()->where('body', 'like', 'A KazaKora agradece%')->count();
    }

    public function test_nao_achei_o_pedido_vai_ao_cliente_e_nao_vira_alerta_mudo(): void
    {
        $this->gemini('[SEM_PEDIDO] Não encontrei o seu pedido aqui. Pode me mandar o código?');
        $c = $this->conversa();
        $c->messages()->create(['direction' => 'inbound', 'type' => 'text', 'body' => 'Veio com defeito, comprei na Shopee', 'status' => 'received']);

        $r = app(ManuelaAutoReplyService::class)->buildReply($c, 'Veio com defeito, comprei na Shopee');

        $this->assertSame('Não encontrei o seu pedido aqui. Pode me mandar o código?', $r['reply']);
        $this->assertFalse($r['alerta_atendimento']);
        $this->assertFalse($r['needs_human']);
        $this->assertArrayHasKey(SuporteSemPedido::CHAVE, $c->fresh()->metadata);
    }

    public function test_consulta_sem_argumento_volta_como_objeto_para_a_ia(): void
    {
        config(['services.gemini.api_key' => 'gemini-key', 'services.whatsapp.manuela_url' => null]);
        $parte = fn (array $p) => Http::response(['candidates' => [['content' => ['parts' => [$p]]]]]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->pushResponse($parte(['functionCall' => ['name' => 'consultar_pedido', 'args' => []]]))
            ->pushResponse($parte(['text' => '[SEM_PEDIDO] Me passa o e-mail da compra e a plataforma?']))]);
        $c = $this->conversa();
        $c->messages()->create(['direction' => 'inbound', 'type' => 'text', 'body' => 'Não consigo instalar', 'status' => 'received']);

        $r = app(ManuelaAutoReplyService::class)->buildReply($c, 'Não consigo instalar');

        $this->assertSame('Me passa o e-mail da compra e a plataforma?', $r['reply']);
        $this->assertMatchesRegularExpression('/"args":\s*\{\}/', Http::recorded()->last()[0]->body());
    }

    public function test_acha_pelo_codigo_sem_entregar_dados_de_quem_comprou(): void
    {
        $this->pedido();
        $this->pedido(['origin' => 'amazon', 'external_order_id' => '702-3634529-0391433']);
        $this->pedido(['origin' => 'shopee', 'external_order_id' => '270102FT4P7GMM']);
        $c = $this->conversa();
        SuporteSemPedido::marcarSemPedido($c);

        foreach (['#2000020539541742', '70236345290391433', '270102ft4p7gmm'] as $codigo) {
            $r = app(SuporteSemPedido::class)->consultar($c, $codigo, null);
            $this->assertTrue($r['encontrado'], $codigo);
            $this->assertDoesNotMatchRegularExpression('/Sigilosa|Secreta|98888/', json_encode($r, JSON_UNESCAPED_UNICODE));
        }
        $this->assertArrayNotHasKey(SuporteSemPedido::CHAVE, $c->fresh()->metadata);
        $this->assertStringContainsString('já identificado', app(ManuelaAutoReplyService::class)->systemPrompt($c->fresh()));
    }

    public function test_acha_pelo_email_do_cadastro_e_pelo_telefone(): void
    {
        $user = User::factory()->create(['email' => 'cliente@example.com']);
        $this->pedido(['origin' => 'loja', 'external_order_id' => '2612141SMBRP24', 'user_id' => $user->id]);
        $this->assertTrue(app(SuporteSemPedido::class)->consultar($this->conversa(), null, 'Cliente@Example.com')['encontrado']);

        $outra = $this->conversa(['wa_id' => '551188887777', 'phone' => '551188887777']);
        $this->assertTrue(app(SuporteSemPedido::class)->consultar($outra, null, null)['encontrado']);
    }

    public function test_codigo_errado_id_interno_e_nota_avulsa_nao_contam(): void
    {
        $o = $this->pedido();
        $this->pedido(['origin' => 'nota_fiscal_avulsa', 'external_order_id' => 'AVULSA123']);

        foreach (['9999999999', (string) $o->id, 'AVULSA123', ''] as $codigo) {
            $this->assertFalse(app(SuporteSemPedido::class)->consultar($this->conversa(['wa_id' => '55489'.random_int(10000000, 99999999)]), $codigo, null)['encontrado'], $codigo);
        }
    }

    public function test_despede_uma_vez_depois_de_5_horas_e_encerra(): void
    {
        $c = $this->parada();

        $this->artisan('whatsapp:despedida-sem-pedido --simular')->assertSuccessful();
        $this->assertSame(0, $this->enviadas($c));

        $this->artisan('whatsapp:despedida-sem-pedido')->assertSuccessful();
        $this->artisan('whatsapp:despedida-sem-pedido')->assertSuccessful();

        $this->assertSame(1, $this->enviadas($c));
        $this->assertSame('resolved', $c->fresh()->status);
    }

    public function test_despede_quando_a_manuela_marcou_a_conversa(): void
    {
        $c = $this->parada(texto: 'Aconselho falar com a loja da compra. Posso te ajudar em algo mais?', conversa: ['metadata' => [SuporteSemPedido::CHAVE => now()->toIso8601String()]], mensagem: ['sent_by' => 'manuela']);
        $this->artisan('whatsapp:despedida-sem-pedido')->assertSuccessful();
        $this->assertSame(1, $this->enviadas($c));
    }

    public function test_nao_despede_nos_outros_casos(): void
    {
        $casos = [
            'menos de 5 horas' => fn () => $this->parada(loja: 4.5),
            'fora das 24 horas' => fn () => $this->parada(cliente: 25),
            'time assumiu' => fn () => $this->parada(conversa: ['ai_enabled' => false]),
            'espera uma pessoa' => fn () => $this->parada(conversa: ['needs_human' => true]),
            'já encerrada' => fn () => $this->parada(conversa: ['status' => 'resolved']),
            'conversa de venda' => fn () => $this->parada(texto: 'Aqui está o link do produto 😊'),
            'pedido achado' => fn () => $this->parada(conversa: ['metadata' => [SuporteSemPedido::CHAVE_PEDIDO => 1]]),
            'FerraKora' => fn () => $this->parada(conversa: ['loja' => 'ferrakora']),
            'mensagem automática' => fn () => $this->parada(mensagem: ['sent_by' => 'system']),
            'cliente falou por último' => function () {
                $c = $this->parada();
                $c->registerMessage($c->messages()->create(['direction' => 'inbound', 'type' => 'text', 'body' => 'Shopee', 'status' => 'received', 'received_at' => now()->subHours(5)]));

                return $c;
            },
            'telefone com pedido' => function () {
                $this->pedido(['shipping_phone' => '(48) 99999-0000']);

                return $this->parada();
            },
        ];
        foreach ($casos as $nome => $montar) {
            $c = $montar();
            $this->artisan('whatsapp:despedida-sem-pedido')->assertSuccessful();
            $this->assertSame(0, $this->enviadas($c), $nome);
            $c->messages()->delete();
            $c->delete();
        }
    }

    public function test_votos_seguem_a_hora_de_brasilia(): void
    {
        foreach (['01:30' => 'boa noite', '05:00' => 'bom dia', '11:59' => 'bom dia', '12:00' => 'boa tarde', '17:59' => 'boa tarde', '18:00' => 'boa noite'] as $hora => $votos) {
            $this->travelTo(now('America/Sao_Paulo')->setTimeFromTimeString($hora));
            $this->assertStringContainsString($votos, SuporteSemPedido::despedida(), $hora);
        }
    }
}
