<?php

namespace App\Modules\Cart\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Espelho do carrinho de uma sessão (que hoje vive só em `session()->get('cart')`,
 * sem tabela própria) — existe só pra dar visibilidade agregada (ex: dashboard
 * admin) sobre quantos carrinhos estão ativos, sem virar a fonte de verdade do
 * carrinho em si. Um registro só existe enquanto o carrinho tiver item — ver
 * App\Modules\Cart\Support\CartManager::save()/clear().
 *
 * Desde 2026-12-04 também é o carrinho salvo do aparelho: `token` é o valor do
 * cookie kazakora_carrinho (60 dias) e devolve os itens a uma sessão nova.
 */
class CartSnapshot extends Model
{
    protected $hidden = ['token'];

    protected $fillable = [
        'session_id',
        'user_id',
        'items_count',
        'total',
        'email',
        'itens',
        'ultima_atividade_em',
        'lembretes_enviados',
        'ultimo_lembrete_em',
        'lembretes_parados',
        'token',
    ];

    protected function casts(): array
    {
        return [
            'total' => 'decimal:2',
            'itens' => 'array',
            'ultima_atividade_em' => 'datetime',
            'ultimo_lembrete_em' => 'datetime',
            'lembretes_parados' => 'boolean',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
