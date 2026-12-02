<?php

namespace App\Modules\WhatsApp\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Aparelho inscrito para receber aviso de mensagem nova do WhatsApp no
 * celular (app de conversas). Ver AvisoNoCelular.
 */
class WhatsAppPushInscricao extends Model
{
    protected $table = 'whatsapp_push_inscricoes';

    protected $fillable = ['user_id', 'endpoint', 'endpoint_hash', 'p256dh', 'auth', 'aparelho', 'ultimo_aviso_em'];

    protected $casts = ['ultimo_aviso_em' => 'datetime'];

    protected $hidden = ['p256dh', 'auth'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function hashDo(string $endpoint): string
    {
        return hash('sha256', $endpoint);
    }
}
