<?php

namespace App\Modules\BeautyKora\Services;

use App\Modules\BeautyKora\Models\BeautyKoraProduto;
use App\Modules\Checkout\Models\Coupon;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Services\CheckoutOutroSite;
use App\Support\CupomAutomatico;
use Illuminate\Support\Collection;

/**
 * Checkout do Beauty Kora pelo Mercado Pago da KazaKora (pedido do Lira
 * 2026-10-14, só homolog): sai o checkout da Hostinger, o dinheiro cai na
 * mesma conta da KazaKora. Regras em CheckoutOutroSite. Só produtos do
 * catálogo do KazaKora (kzv-); os da Hostinger não passam por aqui.
 */
class CheckoutBeautyKora extends CheckoutOutroSite
{
    public function site(): string
    {
        return Order::SITE_BEAUTYKORA;
    }

    protected function modeloPublicado(): string
    {
        return BeautyKoraProduto::class;
    }

    protected function nomeDoSite(): string
    {
        return 'Beauty Kora';
    }

    /** Clonado: +5% sobre o anúncio, igual ao card (CatalogoBeautyKora). */
    protected function acrescimos(array $paiIds): array
    {
        return BeautyKoraProduto::query()
            ->whereIn('product_id', $paiIds)
            ->get()
            ->mapWithKeys(fn (BeautyKoraProduto $registro) => [$registro->product_id => $registro->acrescimo()])
            ->all();
    }

    /**
     * Sem desconto no Pix na Beauty Kora (pedido do Lira 29/12/2026: "não é
     * para dar desconto no Pix, a não ser se colocar o cupom do bem-vindo").
     * Só com o BEMVINDO (CupomAutomatico) aplicado o Pix volta a descontar.
     */
    protected function percentualPix(Collection $itens, ?Coupon $cupom): float
    {
        return $cupom && CupomAutomatico::eh($cupom->code) ? parent::percentualPix($itens, $cupom) : 0.0;
    }
}
