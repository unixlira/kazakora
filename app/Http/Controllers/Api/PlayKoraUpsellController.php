<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Modules\Checkout\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Upsell do PlayKora (Lira, 29/12/2026): depois de assinar o PlayKora, a
 * pessoa vê a oferta do carregador (produto 220) e compra aqui na loja, com
 * utm_source=playkora (upsell) ou o cupom PLAYKORA10 (downsell). O PlayKora
 * pergunta a cada minuto quem pagou esse pedido e, se o e-mail for o de um
 * assinante novo, troca o aviso de venda do Lira por "assinatura +
 * carregador portátil" com a soma dos valores.
 *
 * Consulta (o PlayKora busca, a loja não chama ninguém): assim nada entra no
 * fluxo de pagamento da loja, e um aviso perdido (PlayKora fora do ar) volta
 * sozinho na consulta seguinte.
 *
 *   GET /api/interno/playkora-upsell?desde=2026-12-29T15:00:00-03:00
 *   Authorization: Bearer PLAYKORA_UPSELL_TOKEN
 *
 * Devolve só os pedidos pagos (pago, enviado, entregue) do site com o 220 e
 * origem PlayKora, pagos a partir de "desde" (no máximo 3 dias para trás).
 */
class PlayKoraUpsellController extends Controller
{
    public const CUPOM = 'PLAYKORA10';

    public function index(Request $request): JsonResponse
    {
        $token = (string) config('services.playkora.upsell_token');
        abort_if($token === '', 503, 'PlayKora não configurado no servidor.');
        abort_unless(hash_equals($token, (string) $request->bearerToken()), 401);

        $produtoId = (int) config('services.playkora.upsell_produto_id', 220);
        $limite = now()->subDays(3);
        $pedido = trim((string) $request->query('desde', ''));
        $desde = $pedido === '' ? null : rescue(fn () => Carbon::parse($pedido), null, false);
        if (! $desde || $desde->lt($limite)) {
            $desde = $limite;
        }
        // O banco guarda a hora local da loja: "desde" com outro fuso (ex.: Z) vira hora local.
        $desde = $desde->copy()->setTimezone(config('app.timezone'));

        $data = Order::dataDaVendaSql();
        $pedidos = Order::query()
            ->with(['items', 'user'])
            ->where('origin', Order::ORIGIN_STORE)
            ->whereNull('site_origem')
            ->whereIn('status', Order::STATUS_DE_VENDA)
            ->whereRaw("{$data} >= ?", [$desde])
            ->whereHas('items', fn ($item) => $item->where('product_id', $produtoId))
            ->where(function ($q) {
                $q->where('utm_source', 'playkora')
                    ->orWhereRaw('UPPER(coupon_code) = ?', [self::CUPOM]);
            })
            ->orderBy('id')
            ->limit(200)
            ->get();

        return response()->json([
            'pedidos' => $pedidos->map(fn (Order $pedido) => $this->linha($pedido, $produtoId))
                ->filter(fn (array $linha) => $linha['email'] !== '')
                ->values(),
        ]);
    }

    private function linha(Order $pedido, int $produtoId): array
    {
        $doUpsell = $pedido->items->where('product_id', $produtoId);
        // Só o carregador no pedido: vale o que a pessoa pagou (cupom e Pix
        // já descontados). Com outros produtos junto, só os itens do 220.
        $valor = $doUpsell->count() === $pedido->items->count()
            ? (float) $pedido->total
            : (float) $doUpsell->sum('subtotal');

        $email = mb_strtolower(trim((string) ($pedido->shipping_email ?: $pedido->user?->email)));
        $cupom = mb_strtoupper((string) $pedido->coupon_code) === self::CUPOM;

        return [
            'pedido' => $pedido->id,
            'email' => $email,
            'valor_centavos' => (int) round($valor * 100),
            'pago_em' => Carbon::parse($pedido->pago_em ?? $pedido->created_at)->toIso8601String(),
            'origem' => $cupom || $pedido->utm_content === 'downsell' ? 'downsell' : 'upsell',
        ];
    }
}
