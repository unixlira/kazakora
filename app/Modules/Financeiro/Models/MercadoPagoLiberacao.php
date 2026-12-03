<?php

namespace App\Modules\Financeiro\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Uma linha do relatório de liberações do Mercado Pago (o razão da conta):
 * pagamento liberado, frete creditado, reembolso, mediação, reserva...
 * Líquido do movimento = crédito − débito. Ver LiberacoesMercadoPago.
 */
class MercadoPagoLiberacao extends Model
{
    protected $table = 'mercado_pago_liberacoes';

    protected $fillable = ['data', 'mp_payment_id', 'descricao', 'credito', 'debito', 'bruto', 'tarifa', 'saldo', 'chave'];

    protected function casts(): array
    {
        return [
            'data' => 'datetime',
            'credito' => 'decimal:2',
            'debito' => 'decimal:2',
            'bruto' => 'decimal:2',
            'tarifa' => 'decimal:2',
            'saldo' => 'decimal:2',
        ];
    }
}
