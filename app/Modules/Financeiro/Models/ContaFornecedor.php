<?php

namespace App\Modules\Financeiro\Models;

use App\Modules\Checkout\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Um pedido retirado no fornecedor sem pagar, que é pago ao fornecedor quando
 * a plataforma deposita o dinheiro da venda (30/11/2026). `custo` é o preço de
 * custo dos produtos no dia da retirada; `repasse_*` é o que a plataforma
 * pagou de verdade, achado pelo número da venda (RepasseDoPedido).
 */
class ContaFornecedor extends Model
{
    protected $table = 'fornecedor_contas';

    protected $fillable = [
        'order_id', 'canal', 'external_order_id', 'vendido_em', 'retirado_em', 'custo', 'itens',
        'repasse_em', 'repasse_valor', 'repasse_fonte', 'avisado_em', 'pago_fornecedor_em', 'observacao',
    ];

    protected function casts(): array
    {
        return [
            'vendido_em' => 'date',
            'retirado_em' => 'date',
            'custo' => 'decimal:2',
            'itens' => 'array',
            'repasse_em' => 'datetime',
            'repasse_valor' => 'decimal:2',
            'avisado_em' => 'datetime',
            'pago_fornecedor_em' => 'datetime',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
