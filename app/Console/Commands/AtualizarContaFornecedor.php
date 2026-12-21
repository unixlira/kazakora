<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Rodada da noite da Conta do fornecedor (pedido do Lira em 21/12/2026: "tela
 * atualizada todo dia à noite; cada dia vai acumulando a soma e na segunda eu
 * sei o que pagar"). Busca o que as plataformas liberaram e confere os
 * pedidos da Kicool, nesta ordem:
 *
 *  1. Mercado Pago: liberações e conciliação (Mercado Livre e site);
 *  2. Shopee: carteira e escrow;
 *  3. pedidos embalados que ainda não entraram na conta;
 *  4. fornecedor:repasses (marca o que caiu e grava "Atualizado em").
 *
 * Amazon e TikTok chegam pelo agente de coleta (demonstrativos); a rodada usa
 * o que já foi importado. Um passo que falha não impede os outros.
 *
 *   php artisan fornecedor:atualizar
 */
class AtualizarContaFornecedor extends Command
{
    protected $signature = 'fornecedor:atualizar';

    protected $description = 'Noite: busca o que as plataformas liberaram e atualiza a Conta do fornecedor';

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    public const PASSOS = [
        ['mercadopago:liberacoes', []],
        ['mercadopago:conciliar', []],
        ['shopee:conciliar', []],
        ['fornecedor:registrar', ['--embalados' => true]],
        ['fornecedor:repasses', []],
    ];

    public function handle(): int
    {
        $falhas = 0;
        foreach (self::PASSOS as [$comando, $argumentos]) {
            try {
                $codigo = Artisan::call($comando, $argumentos);
                $this->line(sprintf('%s: %s', $comando, $codigo === 0 ? 'ok' : 'saiu com código '.$codigo));
                $falhas += $codigo === 0 ? 0 : 1;
            } catch (Throwable $e) {
                report($e);
                $this->warn($comando.': '.$e->getMessage());
                $falhas++;
            }
        }

        return $falhas === count(self::PASSOS) ? self::FAILURE : self::SUCCESS;
    }
}
