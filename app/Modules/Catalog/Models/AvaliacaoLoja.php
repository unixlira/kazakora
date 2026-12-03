<?php

namespace App\Modules\Catalog\Models;

use App\Modules\Checkout\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Nota da loja e do atendimento dada no link de avaliação do pedido
 * (pedido do Lira 03/12/2026). Uma por pedido; o cliente pode mudar
 * enquanto o link valer.
 */
class AvaliacaoLoja extends Model
{
    protected $table = 'avaliacoes_loja';

    protected $fillable = ['order_id', 'nota_loja', 'nota_atendimento', 'comentario'];

    protected $casts = ['nota_loja' => 'integer', 'nota_atendimento' => 'integer'];

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
