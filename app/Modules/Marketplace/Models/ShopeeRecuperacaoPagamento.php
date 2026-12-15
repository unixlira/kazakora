<?php

namespace App\Modules\Marketplace\Models;

use Illuminate\Database\Eloquent\Model;

/** Uma mensagem de recuperação de pagamento por pedido da Shopee (ver migration de 15/12/2026). */
class ShopeeRecuperacaoPagamento extends Model
{
    public const ENVIANDO = 'enviando';

    public const ENVIADO = 'enviado';

    public const IGNORADO = 'ignorado';

    public const ERRO_VERIFICACAO = 'erro_verificacao';

    public const FALHOU = 'falhou';

    public const INCERTO = 'incerto';

    protected $table = 'shopee_recuperacao_pagamentos';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'pedido_criado_em' => 'datetime',
            'enviado_em' => 'datetime',
        ];
    }
}
