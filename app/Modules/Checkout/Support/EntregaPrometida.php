<?php

namespace App\Modules\Checkout\Support;

use App\Modules\Checkout\Http\Controllers\CheckoutController;
use App\Modules\Checkout\Models\Order;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Data de entrega que o cliente viu no checkout (pedido do Lira 11/12/2026:
 * "tem que colocar isso na tela do pedido também, quero saber quando é a
 * data"). Ex.: #5543, TURBO numa sexta: "Chega até ter., 15/12".
 *
 * doCheckout() refaz no servidor a MESMA conta da tela (entregaGratis →
 * EntregasDaLoja::opcoes) para a opção que o pedido levou (Entrega Rápida/
 * Normal grátis, Full, SEDEX TURBO, motoboy ou prazo do fornecedor), nunca o
 * que veio do navegador. paraTela() é o que o admin e o app de vendas mostram:
 * vermelho quando passou do dia e não foi entregue, amarelo quando vence hoje
 * ou amanhã.
 */
class EntregaPrometida
{
    /** Marca do texto dos pedidos antigos preenchidos pelo comando. */
    public const ESTIMADA = '(estimada)';

    public function __construct(private readonly EntregasDaLoja $entregas) {}

    /**
     * Colunas do pedido (entrega_prometida_*) para o checkout do site. Vazio
     * quando não há o que prometer (entrega em mãos, sem CEP).
     *
     * @return array{entrega_prometida_em?: string, entrega_prometida_texto?: string, entrega_prometida_prazo_dias?: ?int}
     */
    public function doCheckout(Collection $cartItems, ?string $cep, ?string $transportadora, ?CarbonInterface $agora = null): array
    {
        $cep = preg_replace('/\D/', '', (string) $cep);
        if (strlen($cep) !== 8 || $transportadora === Order::ENTREGA_EM_MAOS) {
            return [];
        }

        // Mesmas entradas de CheckoutController::entregaGratis().
        $fornecedor = PrazoDoFornecedor::doCarrinho($cartItems);
        $full = $fornecedor ? null : app(EntregaExpressa::class)->consultar($cep, $agora);
        $entrega = app(FreteEmbutido::class)->entregaDoCarrinho($cartItems);
        $turbo = $fornecedor ? null : FreteEmbutido::expressaPeloEmbutido($entrega, $full ? FreteEmbutido::turboNoFull($entrega['turbo']) : $entrega['turbo']);
        $motoboy = ! $fornecedor && $transportadora === CheckoutController::MOTOBOY
            ? app(EntregaExpressa::class)->motoboyGrandeSp($cep, (float) ($entrega['embutido'] ?? 0), $agora)
            : null;

        $opcoes = $this->entregas->opcoes($cep, $full, ['prazo' => $entrega['prazo'], 'turbo' => $turbo], $motoboy, $agora, $fornecedor);

        $tipo = match ($transportadora) {
            CheckoutController::MOTOBOY => 'motoboy',
            FreteEmbutido::TURBO => 'sedex',
            default => null,
        };
        $opcao = collect($opcoes)->first(fn (array $o) => $tipo ? $o['tipo'] === $tipo : $o['id'] === 'gratis');

        if (! $opcao || empty($opcao['dia'])) {
            return [];
        }

        return [
            'entrega_prometida_em' => $opcao['dia'],
            'entrega_prometida_texto' => mb_substr($opcao['nome'].' · '.$opcao['chega'], 0, 160),
            'entrega_prometida_prazo_dias' => $opcao['prazo_dias'],
        ];
    }

    /**
     * O que o admin e o app de vendas mostram.
     *
     * situacao: entregue | cancelado | atrasada (passou do dia) | vence (hoje
     * ou amanhã) | no_prazo.
     *
     * @return array{data: string, dia: string, servico: ?string, prazo: ?string, rotulo: string, texto: ?string, estimada: bool, situacao: string, aviso: ?string}|null
     */
    public static function paraTela(Order $order, ?CarbonInterface $agora = null): ?array
    {
        $data = $order->entrega_prometida_em;
        if (! $data) {
            return null;
        }

        $dia = Carbon::parse($data->format('Y-m-d'), 'America/Sao_Paulo')->startOfDay();
        $hoje = Carbon::instance($agora ?? now())->setTimezone('America/Sao_Paulo')->startOfDay();
        $servico = self::servico($order->shipping_carrier_name);
        $prazo = self::prazo($order->entrega_prometida_prazo_dias, $order->shipping_carrier_name);
        $detalhe = implode(' · ', array_filter([$servico, $prazo]));

        $situacao = match (true) {
            $order->status === Order::STATUS_COMPLETED || $order->entregue_em !== null => 'entregue',
            $order->status === Order::STATUS_CANCELLED => 'cancelado',
            $hoje->gt($dia) => 'atrasada',
            (int) $hoje->diffInDays($dia) <= 1 => 'vence',
            default => 'no_prazo',
        };

        $faltam = (int) $hoje->diffInDays($dia, false);
        $aviso = match ($situacao) {
            'entregue' => 'Entregue',
            'cancelado' => 'Cancelado',
            'atrasada' => 'Atrasada '.(-$faltam).' '.(-$faltam === 1 ? 'dia' : 'dias'),
            'vence' => $faltam === 0 ? 'Vence hoje' : 'Vence amanhã',
            default => null,
        };

        $diaCurto = app(DiaDeEntrega::class)->diaCurto($dia);
        $estimada = str_contains((string) $order->entrega_prometida_texto, self::ESTIMADA);

        return [
            'data' => $dia->toDateString(),
            'dia' => $diaCurto,
            'servico' => $servico,
            'prazo' => $prazo,
            'rotulo' => $diaCurto.($detalhe !== '' ? " ({$detalhe})" : '').($estimada ? ' '.self::ESTIMADA : ''),
            'texto' => $order->entrega_prometida_texto,
            'estimada' => $estimada,
            'situacao' => $situacao,
            'aviso' => $aviso,
        ];
    }

    private static function servico(?string $transportadora): ?string
    {
        return match ($transportadora) {
            FreteEmbutido::TURBO => 'SEDEX TURBO',
            CheckoutController::MOTOBOY => 'Motoboy',
            null, '' => null,
            default => $transportadora,
        };
    }

    private static function prazo(?int $dias, ?string $transportadora): ?string
    {
        if ($transportadora === CheckoutController::MOTOBOY) {
            return 'mesmo dia';
        }

        return $dias ? $dias.' '.($dias === 1 ? 'dia útil' : 'dias úteis') : null;
    }
}
