<?php

namespace App\Modules\Marketing\Models;

use Illuminate\Database\Eloquent\Model;

/** Um e-mail ou telefone que saiu do marketing. Ver ForaDoMarketing. */
class MarketingSaida extends Model
{
    public const EMAIL = 'email';

    public const TELEFONE = 'telefone';

    protected $table = 'marketing_saidas';

    protected $guarded = [];
}
