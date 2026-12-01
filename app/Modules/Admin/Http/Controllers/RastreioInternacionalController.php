<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\RastreioInternacional;
use App\Modules\Checkout\Rastreio\RastreiosInternacionais;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Admin do pedido (28/11/2026): colar o código do fornecedor estrangeiro
 * (AliExpress/Cainiao, LP...) e consultar o rastreio internacional na hora.
 */
class RastreioInternacionalController extends Controller
{
    public function store(Request $request, Order $order, RastreiosInternacionais $rastreios): RedirectResponse
    {
        $dados = $request->validate([
            'codigo' => ['required', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9\- ]+$/'],
        ], [], ['codigo' => 'código do fornecedor']);

        $rastreio = $rastreios->salvarCodigo($order, $dados['codigo'], manual: true);

        $mensagem = $rastreios->ligado()
            ? ($rastreio?->fresh()?->registrado_em ? 'Código salvo e registrado no rastreio.' : 'Código salvo; o registro no rastreio roda em segundo plano.')
            : 'Código salvo. O rastreio automático está desligado (falta a chave do 17TRACK).';

        return back()->with('success', $mensagem);
    }

    public function consultar(Order $order, RastreiosInternacionais $rastreios): RedirectResponse
    {
        $rastreio = $order->rastreioInternacional;
        if (! $rastreio || ! $rastreios->ligado()) {
            return back()->with('error', 'Sem código registrado ou rastreio desligado.');
        }

        if (! $rastreio->registrado_em) {
            try {
                $rastreios->registrar($rastreio);
            } catch (\Throwable) {
                return back()->with('error', 'O provedor de rastreio não respondeu agora. Tenta de novo em alguns minutos.');
            }

            return back()->with('success', 'Registro tentado agora.');
        }

        return $rastreios->atualizar(collect([$rastreio])) > 0
            ? back()->with('success', 'Rastreio atualizado.')
            : back()->with('error', 'O provedor ainda não tem novidade (ou não respondeu).');
    }

    public function destroy(Order $order, RastreioInternacional $rastreio): RedirectResponse
    {
        abort_unless($rastreio->order_id === $order->id, 404);
        $rastreio->delete();

        return back()->with('success', 'Código removido do pedido.');
    }
}
