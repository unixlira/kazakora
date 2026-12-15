<?php

namespace Tests\Feature\Marketplace;

use App\Modules\Marketplace\Models\ShopeeRecuperacaoPagamento as Registro;
use App\Modules\Marketplace\Support\ShopeeChatService;
use App\Modules\Marketplace\Support\ShopeeRecuperacaoPagamentoService;
use App\Services\Shopee\Exceptions\ShopeeException;
use App\Services\Shopee\ShopeeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Mockery;
use Tests\TestCase;

/**
 * Regras da mensagem de recuperação de pagamento da Shopee, sem tocar na
 * Shopee: o cliente da API é falso e guarda cada envio.
 */
class ShopeeRecuperacaoPagamentoTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<array> */
    private array $enviados = [];

    /** @var list<array> */
    private array $cartoes = [];

    /** @param array<string, array{status: string, buyer: int, criado?: int}|\Throwable> $pedidos */
    private function servico(array $pedidos, ?\Throwable $erroLista = null, ?\Throwable $erroEnvio = null, ?\Throwable $erroChat = null): ShopeeRecuperacaoPagamentoService
    {
        $client = Mockery::mock(ShopeeClient::class);
        $client->shouldReceive('get')->andReturnUsing(function (string $path, array $q) use ($pedidos, $erroLista) {
            if ($path === '/api/v2/order/get_order_list') {
                if ($erroLista) {
                    throw $erroLista;
                }

                return ['response' => ['more' => false, 'order_list' => array_map(fn ($sn) => ['order_sn' => $sn], array_keys($pedidos))]];
            }
            $p = $pedidos[$q['order_sn_list']];
            if ($p instanceof \Throwable) {
                throw $p;
            }

            return ['response' => ['order_list' => [[
                'order_sn' => $q['order_sn_list'], 'order_status' => $p['status'], 'buyer_user_id' => $p['buyer'],
                'create_time' => $p['criado'] ?? now()->subHours(2)->getTimestamp(),
            ]]]];
        });
        $client->shouldReceive('post')->andReturnUsing(function (string $path, array $dados) use ($erroEnvio) {
            if ($erroEnvio) {
                throw $erroEnvio;
            }
            if ($dados['message_type'] === 'order') {
                $this->cartoes[] = $dados;

                return ['response' => ['message_id' => 'o'.count($this->cartoes)]];
            }
            $this->enviados[] = $dados;

            return ['response' => ['message_id' => 'm'.count($this->enviados), 'created_timestamp' => time()]];
        });

        $chat = Mockery::mock(ShopeeChatService::class);
        if ($erroChat) {
            $chat->shouldReceive('sincronizar')->andThrow($erroChat);
        } else {
            $chat->shouldReceive('sincronizar')->andReturn(['lista_ok' => true]);
        }

        return new ShopeeRecuperacaoPagamentoService($client, $chat);
    }

    public function test_pedido_aguardando_pagamento_ha_mais_de_1h_recebe_a_mensagem_exata(): void
    {
        $r = $this->servico(['A1' => ['status' => 'UNPAID', 'buyer' => 10]])->executar();

        $this->assertSame('enviado', $r['decisoes'][0]['decisao']);
        $this->assertCount(1, $this->enviados);
        $this->assertSame(10, $this->enviados[0]['to_id']);
        $this->assertSame([['to_id' => 10, 'message_type' => 'order', 'content' => ['order_sn' => 'A1']]], $this->cartoes, 'o cartão do pedido vai antes do texto');
        $this->assertSame(ShopeeRecuperacaoPagamentoService::MENSAGEM, $this->enviados[0]['content']['text']);
        $this->assertStringStartsWith('Oi, tudo bem? 😊 Aqui é a Giovanna, da KazaKora!', ShopeeRecuperacaoPagamentoService::MENSAGEM);
        $this->assertDatabaseHas('shopee_recuperacao_pagamentos', ['order_sn' => 'A1', 'buyer_user_id' => 10, 'status' => 'enviado', 'message_id' => 'm1']);
    }

    public function test_pedido_pago_cancelado_ou_expirado_nao_recebe(): void
    {
        $r = $this->servico([
            'PAGO' => ['status' => 'READY_TO_SHIP', 'buyer' => 1],
            'CANC' => ['status' => 'CANCELLED', 'buyer' => 2],
            'EXP' => ['status' => 'IN_CANCEL', 'buyer' => 3],
        ])->executar();

        $this->assertCount(0, $this->enviados);
        $this->assertSame(['nao_envia_status'], array_values(array_unique(array_column($r['decisoes'], 'decisao'))));
        $this->assertSame(3, Registro::query()->where('status', 'ignorado')->count());
    }

    public function test_pedido_ja_contatado_nao_recebe_de_novo_nem_depois_de_reiniciar(): void
    {
        $this->servico(['A1' => ['status' => 'UNPAID', 'buyer' => 10]])->executar();
        $this->travel(3)->days();
        $r = $this->servico(['A1' => ['status' => 'UNPAID', 'buyer' => 10]])->executar();

        $this->assertCount(1, $this->enviados);
        $this->assertSame('ja_registrado', $r['decisoes'][0]['decisao']);
    }

    public function test_pedido_com_menos_de_1h_espera(): void
    {
        $r = $this->servico(['N' => ['status' => 'UNPAID', 'buyer' => 5, 'criado' => now()->subMinutes(20)->getTimestamp()]])->executar();

        $this->assertCount(0, $this->enviados);
        $this->assertSame('ainda_nao_fez_1h', $r['decisoes'][0]['decisao']);
        $this->assertDatabaseCount('shopee_recuperacao_pagamentos', 0);
    }

    public function test_mesmo_cliente_com_varios_pedidos_recebe_uma_vez_em_24h(): void
    {
        $pedidos = ['A1' => ['status' => 'UNPAID', 'buyer' => 7], 'A2' => ['status' => 'UNPAID', 'buyer' => 7]];
        $r = $this->servico($pedidos)->executar();

        $this->assertCount(1, $this->enviados);
        $this->assertContains('cliente_ja_recebeu_24h', array_column($r['decisoes'], 'decisao'));

        $this->travel(25)->hours();
        $this->servico($pedidos)->executar();
        $this->assertCount(2, $this->enviados, 'depois de 24 h o outro pedido pode receber');
    }

    public function test_sem_confirmar_status_nao_envia_e_registra(): void
    {
        $r = $this->servico(['X' => new ShopeeException('timeout')])->executar();

        $this->assertCount(0, $this->enviados);
        $this->assertSame('erro_verificacao', $r['decisoes'][0]['decisao']);
        $this->assertDatabaseHas('shopee_recuperacao_pagamentos', ['order_sn' => 'X', 'status' => 'erro_verificacao']);
    }

    public function test_lista_indisponivel_nao_envia(): void
    {
        $r = $this->servico([], new ShopeeException('fora do ar'))->executar();

        $this->assertFalse($r['ok']);
        $this->assertCount(0, $this->enviados);
    }

    public function test_envio_incerto_sem_historico_nao_repete(): void
    {
        $this->servico(['A1' => ['status' => 'UNPAID', 'buyer' => 10]], null, new \RuntimeException('conexão caiu'))->executar();
        $this->assertDatabaseHas('shopee_recuperacao_pagamentos', ['order_sn' => 'A1', 'status' => 'incerto']);

        $r = $this->servico(['A1' => ['status' => 'UNPAID', 'buyer' => 10]], null, null, new \RuntimeException('chat fora'))->executar();

        $this->assertCount(0, $this->enviados);
        $this->assertSame('incerto_sem_historico', $r['decisoes'][0]['decisao']);
    }

    public function test_execucao_simultanea_nao_envia(): void
    {
        $trava = Cache::lock('shopee-recuperacao-pagamento', 900);
        $trava->get();

        $r = $this->servico(['A1' => ['status' => 'UNPAID', 'buyer' => 10]])->executar();
        $trava->release();

        $this->assertCount(0, $this->enviados);
        $this->assertSame('outra_execucao_em_andamento', $r['decisoes'][0]['decisao']);
    }

    public function test_simular_nao_envia_nem_grava(): void
    {
        $r = $this->servico(['A1' => ['status' => 'UNPAID', 'buyer' => 10], 'P' => ['status' => 'COMPLETED', 'buyer' => 2]])->executar(true);

        $this->assertCount(0, $this->enviados);
        $this->assertSame(['enviaria', 'nao_envia_status'], array_column($r['decisoes'], 'decisao'));
        $this->assertDatabaseCount('shopee_recuperacao_pagamentos', 0);
    }
}
