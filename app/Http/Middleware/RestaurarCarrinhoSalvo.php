<?php

namespace App\Http\Middleware;

use App\Modules\Cart\Support\CartManager;
use App\Support\CheckoutSeguro;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Carrinho salvo no aparelho (pedido 2026-12-04): sessão nova com o carrinho
 * vazio e o cookie kazakora_carrinho volta com os itens (CartManager::
 * restaurarDoAparelho). Antes do Inertia, para o ícone do topo já sair com a
 * quantidade. Sem o cookie não faz nada; com ele, uma consulta por sessão.
 */
class RestaurarCarrinhoSalvo
{
    public function __construct(private readonly CartManager $cart)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->hasSession() && $request->cookies->has(CartManager::COOKIE) && ! CheckoutSeguro::noSeguro($request)) {
            rescue(fn () => $this->cart->restaurarDoAparelho(), null, true);
        }

        return $next($request);
    }
}
