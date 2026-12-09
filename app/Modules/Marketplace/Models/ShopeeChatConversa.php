<?php

namespace App\Modules\Marketplace\Models;

use App\Modules\Marketplace\Models\Concerns\VistaNoAdmin;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Conversa do chat da Shopee (sellerchat) espelhada para o admin. */
class ShopeeChatConversa extends Model
{
    use VistaNoAdmin;

    protected $table = 'shopee_chat_conversas';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'ultima_do_cliente' => 'boolean',
            'ultima_mensagem_em' => 'datetime',
            'sincronizada_em' => 'datetime',
            'visto_em' => 'datetime',
            'visto_ate' => 'datetime',
        ];
    }

    public function mensagens(): HasMany
    {
        return $this->hasMany(ShopeeChatMensagem::class, 'conversa_id');
    }
}
