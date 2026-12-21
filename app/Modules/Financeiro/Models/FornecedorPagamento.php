<?php

namespace App\Modules\Financeiro\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Um pagamento feito à Kicool (Pix/TED saindo do C6), com o comprovante:
 * ID da transação e autenticação. As linhas quitadas apontam para ele
 * (fornecedor_contas.fornecedor_pagamento_id).
 */
class FornecedorPagamento extends Model
{
    protected $table = 'fornecedor_pagamentos';

    protected $fillable = ['fornecedor', 'pago_em', 'valor', 'conta_origem', 'destino', 'transacao_id', 'autenticacao', 'observacao', 'registrado_por'];

    protected function casts(): array
    {
        return ['pago_em' => 'datetime', 'valor' => 'decimal:2'];
    }

    public function contas(): HasMany
    {
        return $this->hasMany(ContaFornecedor::class, 'fornecedor_pagamento_id');
    }
}
