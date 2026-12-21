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
 *
 * Desde 21/12/2026 a linha pode não ter pedido (item da planilha da Kicool
 * sem venda ligada, compra de estoque com prazo) e pode ficar em espera
 * (devolução, mediação, cancelamento): ver ContaDoFornecedor::situacao().
 */
class ContaFornecedor extends Model
{
    protected $table = 'fornecedor_contas';

    protected $fillable = [
        'order_id', 'canal', 'external_order_id', 'vendido_em', 'retirado_em', 'custo', 'itens',
        'repasse_em', 'repasse_valor', 'repasse_fonte', 'avisado_em', 'pago_fornecedor_em', 'observacao',
        'fornecedor', 'origem', 'descricao', 'vence_em', 'espera_motivo', 'decisao', 'decidido_em',
        'devolvido_fornecedor_em', 'perda_extra', 'perda_motivo', 'fornecedor_pagamento_id', 'reembolso_c6_em',
    ];

    /** Lira decidiu pagar mesmo com devolução/cancelamento (o produto ficou com ele). */
    public const DECISAO_PAGAR = 'pagar';

    /** Registro automático (pedido embalado), planilha da Kicool ou lançamento à mão. */
    public const ORIGEM_AUTOMATICO = 'automatico';

    public const ORIGEM_PLANILHA = 'planilha';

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
            'vence_em' => 'date',
            'decidido_em' => 'datetime',
            'devolvido_fornecedor_em' => 'datetime',
            'perda_extra' => 'decimal:2',
            'reembolso_c6_em' => 'datetime',
        ];
    }

    public function pagamento(): BelongsTo
    {
        return $this->belongsTo(FornecedorPagamento::class, 'fornecedor_pagamento_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
