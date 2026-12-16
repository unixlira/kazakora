<?php

namespace App\Modules\Checkout\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;

/**
 * Teste A/B do checkout "pagamento primeiro" (V2 experimental, pedido do Lira
 * 15/12/2026). Desligado por padrão (CHECKOUT_V2_PERCENTUAL=0).
 *
 * - Ligado (1 a 100): o visitante sem grupo é sorteado UMA vez e o grupo fica
 *   no cookie kazakora_checkout_ab (sem dado pessoal, só "atual" ou
 *   "pagamento_primeiro"); quem cai na V2 é mandado para /finalizacao/v2.
 * - A variante que a pessoa está VENDO fica na sessão e vai para o pedido
 *   (orders.checkout_variante) e para os leads (leads e lead_checkout), para
 *   comparar a conversão. Quem estava na V2 e clicou "prefere preencher os
 *   dados primeiro?" vira "pagamento_primeiro_trocou" (não se perde do grupo).
 */
class CheckoutVariante
{
    public const ATUAL = 'atual';

    public const PAGAMENTO_PRIMEIRO = 'pagamento_primeiro';

    public const TROCOU = 'pagamento_primeiro_trocou';

    public const COOKIE = 'kazakora_checkout_ab';

    private const SESSAO = 'checkout_variante';

    /** Quem trocou da V2 para o checkout atual não é mandado de volta. */
    private const SESSAO_TROCOU = 'checkout_variante_trocou';

    private const DURACAO_MINUTOS = 60 * 24 * 30;

    public static function percentual(): int
    {
        return (int) config('loja.checkout_pagamento_primeiro.percentual', 0);
    }

    public static function testeLigado(): bool
    {
        return self::percentual() > 0;
    }

    /**
     * Grupo do visitante no teste (sorteia e grava o cookie na 1ª vez).
     * Null com o teste desligado: ninguém é mandado para a V2.
     */
    public static function grupo(Request $request): ?string
    {
        if (! self::testeLigado()) {
            return null;
        }

        $cookie = $request->cookie(self::COOKIE);
        if (in_array($cookie, [self::ATUAL, self::PAGAMENTO_PRIMEIRO], true)) {
            return $cookie;
        }

        $grupo = random_int(1, 100) <= self::percentual() ? self::PAGAMENTO_PRIMEIRO : self::ATUAL;
        Cookie::queue(Cookie::make(self::COOKIE, $grupo, self::DURACAO_MINUTOS, null, null, null, true, false, 'lax'));

        return $grupo;
    }

    /** Abriu o checkout atual: manda para a V2 se o sorteio disse V2 e a pessoa não trocou. */
    public static function deveIrParaV2(Request $request): bool
    {
        return ! $request->session()->get(self::SESSAO_TROCOU) && self::grupo($request) === self::PAGAMENTO_PRIMEIRO;
    }

    /** Marca na sessão a variante que a pessoa está vendo. */
    public static function abriuAtual(Request $request): void
    {
        if ($request->boolean('dados_primeiro')) {
            $request->session()->put(self::SESSAO_TROCOU, true);
        }

        $trocou = $request->session()->get(self::SESSAO_TROCOU);
        // Sem teste e sem ter passado pela V2: nada a medir.
        if (! $trocou && ! self::testeLigado()) {
            $request->session()->forget(self::SESSAO);

            return;
        }

        $request->session()->put(self::SESSAO, $trocou ? self::TROCOU : self::ATUAL);
    }

    public static function abriuPagamentoPrimeiro(Request $request): void
    {
        $request->session()->forget(self::SESSAO_TROCOU);
        $request->session()->put(self::SESSAO, self::PAGAMENTO_PRIMEIRO);
    }

    /** Variante da sessão atual, para o pedido e os leads (null fora do teste). */
    public static function daSessao(?Request $request = null): ?string
    {
        $request ??= request();

        if (! $request->hasSession()) {
            return null;
        }

        $valor = $request->session()->get(self::SESSAO);

        return in_array($valor, [self::ATUAL, self::PAGAMENTO_PRIMEIRO, self::TROCOU], true) ? $valor : null;
    }
}
