<?php

namespace App\Modules\WhatsApp\Services;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Support\CompletarEnderecoPeloCep;
use App\Modules\Checkout\Support\DiaDeEntrega;
use App\Modules\Checkout\Support\EntregaExpressa;
use App\Modules\Checkout\Support\EntregasDaLoja;
use App\Modules\Checkout\Support\FreteEmbutido;
use App\Modules\Checkout\Support\PrazoPorCep;

/**
 * Prazo de entrega pelo CEP para a Manuela (pedido do Lira em 07/12/2026,
 * conversa da Eloisa): o cliente pergunta "quando chega?", ela pede o CEP e
 * responde com o dia, igual à página do produto ("Chega até sex., 11/12").
 * Mesma conta da rota /frete/prazo (CheckoutController::deliveryEstimate).
 * Sem valor em dinheiro: a Manuela não fala preço (ManuelaSemPreco), só se a
 * entrega é grátis ou paga à parte.
 */
class ManuelaPrazo
{
    /** @return array<string, mixed> */
    public function consultar(string $cep, ?int $produtoId, int $quantidade = 1): array
    {
        $cep = preg_replace('/\D/', '', $cep);
        if (strlen($cep) !== 8) {
            return ['erro' => 'CEP inválido: peça ao cliente o CEP com 8 números.'];
        }

        $produto = $produtoId ? Product::query()->with('fiscalData')->naKazaKora()->find($produtoId) : null;
        if (! $produto) {
            return ['erro' => 'Sem produto do site aberto: busque e abra o produto (buscar_produto/abrir_produto) antes de consultar o prazo.'];
        }

        $quantidade = max(1, min(99, $quantidade));
        $frete = app(FreteEmbutido::class);
        $frete->usarCep($cep);
        $prazo = app(PrazoPorCep::class)->consultar($cep, $produto);
        $entrega = rescue(fn () => $frete->entregaDoCarrinho(collect([['product' => $produto, 'quantity' => $quantidade]])), null, false);
        $fornecedor = $prazo['fornecedor'] ?? null;
        $turbo = $fornecedor ? null : ($entrega['turbo'] ?? null);
        if (! empty($turbo['prazo'])) {
            $turbo['mensagem'] = app(DiaDeEntrega::class)->fraseCorreios((int) $turbo['prazo']);
        }
        $motoboy = $fornecedor ? null : app(EntregaExpressa::class)->motoboyGrandeSp($cep, (float) ($entrega['embutido'] ?? 0));
        $opcoes = app(EntregasDaLoja::class)->opcoes($cep, $prazo['entrega_expressa'] ?? null, $entrega ? ['prazo' => $entrega['prazo'] ?? null, 'turbo' => $turbo] : null, $motoboy, fornecedor: $fornecedor);
        $endereco = rescue(fn () => app(CompletarEnderecoPeloCep::class)->buscar($cep), null, false);

        return [
            'cep' => $cep,
            'cidade' => $endereco ? trim(($endereco['localidade'] ?? '').'/'.($endereco['uf'] ?? ''), '/') : null,
            'produto' => $produto->name,
            'quantidade' => $quantidade,
            'em_estoque' => $produto->stock >= $quantidade,
            'opcoes' => collect($opcoes)->map(fn (array $o) => [
                'nome' => $o['nome'] ?? null,
                'chega' => $o['chega'] ?? null,
                'gratis' => (float) ($o['preco'] ?? 0) <= 0,
            ])->values()->all(),
            'como_falar' => 'Diga o dia que chega (campo chega) e se é grátis, "comprando hoje". Entrega paga: diga só que tem a opção mais rápida, com o valor no checkout. Nunca escreva valor em dinheiro.',
        ];
    }
}
