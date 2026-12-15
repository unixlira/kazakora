<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Marketplace\Models\ShopeeChatConversa;
use App\Modules\Marketplace\Models\ShopeeRecuperacaoPagamento as Registro;
use App\Services\Shopee\Exceptions\ShopeeException;
use App\Services\Shopee\ShopeeClient;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Recuperação de pedido da Shopee aguardando pagamento (pedido do Lira,
 * 15/12/2026): UMA mensagem pelo chat da Shopee, 1 h depois de o pedido ser
 * criado, só se ele continuar UNPAID na hora do envio.
 *
 * Regras (todas cobertas em ShopeeRecuperacaoPagamentoTest):
 * - status conferido na Shopee no momento do envio; qualquer coisa que não
 *   seja UNPAID não recebe (pago, cancelado, expirado...);
 * - uma mensagem por pedido: a linha do pedido é gravada ANTES de chamar a
 *   Shopee (order_sn único), e qualquer linha final bloqueia para sempre;
 * - um cliente recebe no máximo uma mensagem a cada 24 h;
 * - duas execuções não enviam juntas: trava global + reserva atômica da linha;
 * - envio com resultado incerto só é repetido depois de conferir o histórico
 *   do chat; se não der para conferir, não envia e registra;
 * - se não der para confirmar o status, não envia e registra.
 */
class ShopeeRecuperacaoPagamentoService
{
    public const MENSAGEM = "Oi, tudo bem? 😊 Aqui é a Giovanna, da KazaKora! Vi que você escolheu seu produto, mas o pagamento ainda não foi concluído. Finalize o pagamento para liberarmos seu pedido para envio e você começar a aproveitar sua compra! 📦🧡\n\nÉ só abrir seu pedido na Shopee e concluir por lá.\n\nFicou algo que te fez deixar a compra para depois? Me conta por aqui, quero te ajudar!";

    /** Começo fixo da mensagem, para achá-la no histórico do chat. */
    private const ASSINATURA = 'Aqui é a Giovanna, da KazaKora! Vi que você escolheu seu produto';

    private const ESPERA_MINUTOS = 60;

    private const JANELA_DIAS = 7;

    private const MAX_TENTATIVAS_VERIFICACAO = 3;

    private const TRAVA = 'shopee-recuperacao-pagamento';

    public function __construct(
        private readonly ShopeeClient $client,
        private readonly ShopeeChatService $chat,
    ) {}

    /**
     * @return array{ok: bool, decisoes: list<array{order_sn: string, buyer: int|null, decisao: string, detalhe?: string}>}
     */
    public function executar(bool $simular = false): array
    {
        $trava = Cache::lock(self::TRAVA, 900);
        if (! $trava->get()) {
            return ['ok' => false, 'decisoes' => [['order_sn' => '-', 'buyer' => null, 'decisao' => 'outra_execucao_em_andamento']]];
        }

        try {
            return $this->rodar($simular);
        } finally {
            $trava->release();
        }
    }

    private function rodar(bool $simular): array
    {
        try {
            $pendentes = $this->listarPendentes();
        } catch (Throwable $e) {
            $this->avisar('lista_falhou', ['erro' => $e->getMessage()]);

            return ['ok' => false, 'decisoes' => [['order_sn' => '-', 'buyer' => null, 'decisao' => 'lista_falhou', 'detalhe' => $e->getMessage()]]];
        }

        $decisoes = [];
        foreach ($pendentes as $sn) {
            $decisoes[] = $this->processar($sn, $simular);
        }

        return ['ok' => true, 'decisoes' => $decisoes];
    }

    /** @return list<string> pedidos UNPAID criados entre 7 dias e 1 hora atrás, mais antigos primeiro */
    private function listarPendentes(): array
    {
        $ate = now()->subMinutes(self::ESPERA_MINUTOS)->getTimestamp();
        $de = now()->subDays(self::JANELA_DIAS)->getTimestamp();
        $sns = [];
        $cursor = '';

        do {
            $r = $this->client->get('/api/v2/order/get_order_list', array_filter([
                'time_range_field' => 'create_time',
                'time_from' => $de,
                'time_to' => $ate,
                'page_size' => 100,
                'order_status' => 'UNPAID',
                'cursor' => $cursor,
            ], fn ($v) => $v !== ''));
            foreach ($r['response']['order_list'] ?? [] as $o) {
                $sns[] = (string) $o['order_sn'];
            }
            $cursor = (string) ($r['response']['next_cursor'] ?? '');
        } while (($r['response']['more'] ?? false) && $cursor !== '');

        return array_values(array_unique($sns));
    }

    private function processar(string $sn, bool $simular): array
    {
        $registro = Registro::query()->where('order_sn', $sn)->first();

        if ($registro && in_array($registro->status, [Registro::ENVIADO, Registro::IGNORADO, Registro::FALHOU], true)) {
            return $this->decisao($sn, $registro->buyer_user_id, 'ja_registrado', $registro->status);
        }

        if ($registro && in_array($registro->status, [Registro::ENVIANDO, Registro::INCERTO], true)) {
            $foi = $this->mensagemNoHistorico((int) $registro->buyer_user_id, $registro->created_at);
            if ($foi === true) {
                $registro->update(['status' => Registro::ENVIADO, 'enviado_em' => $registro->enviado_em ?? now(), 'detalhe' => 'confirmado no histórico do chat']);

                return $this->decisao($sn, $registro->buyer_user_id, 'ja_enviado_confirmado_no_chat');
            }
            if ($foi === null) {
                $registro->update(['status' => Registro::INCERTO, 'detalhe' => 'não deu para consultar o histórico do chat; não reenviado']);
                $this->avisar('historico_indisponivel', ['order_sn' => $sn]);

                return $this->decisao($sn, $registro->buyer_user_id, 'incerto_sem_historico');
            }
            // histórico consultado e a mensagem não está lá: pode tentar de novo.
        }

        if ($registro && $registro->status === Registro::ERRO_VERIFICACAO && $registro->tentativas >= self::MAX_TENTATIVAS_VERIFICACAO) {
            return $this->decisao($sn, $registro->buyer_user_id, 'erro_verificacao_esgotado');
        }

        // Status na Shopee AGORA (também traz o comprador).
        try {
            $pedido = $this->client->get('/api/v2/order/get_order_detail', [
                'order_sn_list' => $sn,
                'response_optional_fields' => 'buyer_user_id,create_time',
            ])['response']['order_list'][0] ?? null;
            if (! $pedido || empty($pedido['order_status']) || empty($pedido['buyer_user_id'])) {
                throw new ShopeeException('Shopee não devolveu status ou comprador do pedido.');
            }
        } catch (Throwable $e) {
            if (! $simular) {
                $this->gravarErroVerificacao($sn, $registro, $e->getMessage());
            }

            return $this->decisao($sn, $registro?->buyer_user_id, 'erro_verificacao', $e->getMessage());
        }

        $buyer = (int) $pedido['buyer_user_id'];
        $status = (string) $pedido['order_status'];
        $criado = isset($pedido['create_time']) ? Carbon::createFromTimestamp((int) $pedido['create_time']) : null;

        if ($status !== 'UNPAID') {
            if (! $simular) {
                Registro::query()->updateOrCreate(['order_sn' => $sn], [
                    'buyer_user_id' => $buyer, 'pedido_criado_em' => $criado, 'status' => Registro::IGNORADO,
                    'status_shopee' => $status, 'detalhe' => 'status na Shopee no momento do envio: '.$status,
                ]);
            }

            return $this->decisao($sn, $buyer, 'nao_envia_status', $status);
        }

        if ($criado && $criado->gt(now()->subMinutes(self::ESPERA_MINUTOS))) {
            return $this->decisao($sn, $buyer, 'ainda_nao_fez_1h');
        }

        if ($this->clienteContatadoEm24h($buyer, $sn)) {
            return $this->decisao($sn, $buyer, 'cliente_ja_recebeu_24h');
        }

        if ($simular) {
            return $this->decisao($sn, $buyer, 'enviaria');
        }

        $reservado = $this->reservar($sn, $buyer, $criado);
        if (! $reservado) {
            return $this->decisao($sn, $buyer, 'reservado_por_outra_execucao');
        }

        return $this->enviar($reservado);
    }

    private function enviar(Registro $registro): array
    {
        try {
            // A Shopee só aceita mensagem pela API para quem ainda não tem
            // conversa com a loja se ela levar o pedido (erro real 15/12:
            // "If 2 users have no existing conversation, the message must
            // contain order information"). Por isso o cartão do pedido vai
            // primeiro, e o texto logo depois, na mesma conversa.
            $this->client->post('/api/v2/sellerchat/send_message', [
                'to_id' => (int) $registro->buyer_user_id,
                'message_type' => 'order',
                'content' => ['order_sn' => $registro->order_sn],
            ]);
            $resp = $this->client->post('/api/v2/sellerchat/send_message', [
                'to_id' => (int) $registro->buyer_user_id,
                'message_type' => 'text',
                'content' => ['text' => self::MENSAGEM],
            ])['response'] ?? [];
        } catch (ShopeeException $e) {
            // A Shopee respondeu com erro: a mensagem não foi aceita.
            $registro->update(['status' => Registro::FALHOU, 'detalhe' => 'Shopee recusou: '.$e->getMessage()]);
            $this->avisar('envio_recusado', ['order_sn' => $registro->order_sn, 'erro' => $e->getMessage()]);

            return $this->decisao($registro->order_sn, $registro->buyer_user_id, 'falhou', $e->getMessage());
        } catch (Throwable $e) {
            // Sem resposta (rede, timeout): pode ter ido. Fica incerto até o histórico dizer.
            $registro->update(['status' => Registro::INCERTO, 'detalhe' => 'sem resposta da Shopee: '.$e->getMessage()]);
            $this->avisar('envio_incerto', ['order_sn' => $registro->order_sn, 'erro' => $e->getMessage()]);

            return $this->decisao($registro->order_sn, $registro->buyer_user_id, 'incerto', $e->getMessage());
        }

        if (empty($resp['message_id'])) {
            $registro->update(['status' => Registro::INCERTO, 'detalhe' => 'Shopee respondeu sem message_id: '.json_encode($resp)]);

            return $this->decisao($registro->order_sn, $registro->buyer_user_id, 'incerto', 'sem message_id');
        }

        $registro->update([
            'status' => Registro::ENVIADO,
            'message_id' => (string) $resp['message_id'],
            'enviado_em' => isset($resp['created_timestamp']) ? Carbon::createFromTimestamp((int) $resp['created_timestamp']) : now(),
            'detalhe' => null,
        ]);
        Log::info('shopee.recuperacao_pagamento.enviado', ['order_sn' => $registro->order_sn, 'buyer' => $registro->buyer_user_id]);

        return $this->decisao($registro->order_sn, $registro->buyer_user_id, 'enviado');
    }

    /** Reserva atômica: só uma execução consegue pôr o pedido em "enviando". */
    private function reservar(string $sn, int $buyer, ?Carbon $criado): ?Registro
    {
        try {
            return DB::transaction(function () use ($sn, $buyer, $criado) {
                $r = Registro::query()->where('order_sn', $sn)->lockForUpdate()->first();
                if (! $r) {
                    return Registro::query()->create([
                        'order_sn' => $sn, 'buyer_user_id' => $buyer, 'pedido_criado_em' => $criado,
                        'status' => Registro::ENVIANDO, 'status_shopee' => 'UNPAID', 'tentativas' => 1,
                    ]);
                }
                if (! in_array($r->status, [Registro::ERRO_VERIFICACAO, Registro::INCERTO, Registro::ENVIANDO], true)) {
                    return null;
                }
                $r->update(['status' => Registro::ENVIANDO, 'buyer_user_id' => $buyer, 'status_shopee' => 'UNPAID', 'tentativas' => $r->tentativas + 1]);

                return $r;
            });
        } catch (QueryException) {
            return null; // order_sn único: outra execução gravou primeiro.
        }
    }

    private function gravarErroVerificacao(string $sn, ?Registro $registro, string $erro): void
    {
        if ($registro && in_array($registro->status, [Registro::ENVIANDO, Registro::INCERTO], true)) {
            $registro->update(['detalhe' => 'não deu para confirmar o status: '.$erro]);
        } elseif ($registro) {
            $registro->update(['status' => Registro::ERRO_VERIFICACAO, 'tentativas' => $registro->tentativas + 1, 'detalhe' => $erro]);
        } else {
            Registro::query()->create(['order_sn' => $sn, 'buyer_user_id' => 0, 'status' => Registro::ERRO_VERIFICACAO, 'tentativas' => 1, 'detalhe' => $erro]);
        }
        $this->avisar('status_nao_confirmado', ['order_sn' => $sn, 'erro' => $erro]);
    }

    private function clienteContatadoEm24h(int $buyer, string $sn): bool
    {
        return Registro::query()
            ->where('buyer_user_id', $buyer)
            ->where('order_sn', '!=', $sn)
            ->whereIn('status', [Registro::ENVIADO, Registro::ENVIANDO, Registro::INCERTO])
            ->where('created_at', '>=', now()->subDay())
            ->exists();
    }

    /**
     * A mensagem está no chat com esse cliente?
     * true = está; false = conferido e não está; null = não deu para conferir.
     */
    private function mensagemNoHistorico(int $buyer, ?Carbon $desde): ?bool
    {
        try {
            $r = $this->chat->sincronizar(2, 40);
            $conversa = ShopeeChatConversa::query()->where('comprador_id', $buyer)->first();
            if (! $conversa) {
                return ($r['lista_ok'] ?? false) ? false : null;
            }
            $this->chat->sincronizarMensagens($conversa);

            return $conversa->mensagens()
                ->where('do_cliente', false)
                ->where('texto', 'like', '%'.self::ASSINATURA.'%')
                ->when($desde, fn ($q) => $q->where('enviada_em', '>=', $desde->copy()->subMinutes(5)))
                ->exists();
        } catch (Throwable $e) {
            Log::warning('shopee.recuperacao_pagamento.historico_falhou', ['buyer' => $buyer, 'erro' => $e->getMessage()]);

            return null;
        }
    }

    private function avisar(string $evento, array $dados): void
    {
        Log::warning('shopee.recuperacao_pagamento.'.$evento, $dados);
    }

    private function decisao(string $sn, ?int $buyer, string $decisao, ?string $detalhe = null): array
    {
        return array_filter(['order_sn' => $sn, 'buyer' => $buyer, 'decisao' => $decisao, 'detalhe' => $detalhe], fn ($v) => $v !== null);
    }
}
