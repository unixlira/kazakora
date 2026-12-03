<?php

namespace App\Modules\Financeiro\Models;

use Illuminate\Database\Eloquent\Model;

/** Um lançamento da carteira da Shopee (ver ConciliacaoShopee). */
class ShopeeCarteiraLancamento extends Model
{
    protected $table = 'shopee_carteira_lancamentos';

    protected $fillable = ['transaction_id', 'order_sn', 'tipo', 'valor', 'data', 'descricao'];

    protected function casts(): array
    {
        return ['valor' => 'decimal:2', 'data' => 'datetime'];
    }
}
