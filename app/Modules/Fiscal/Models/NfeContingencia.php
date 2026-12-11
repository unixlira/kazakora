<?php

namespace App\Modules\Fiscal\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Uma entrada em contingência da NF-e (hoje só SVC-AN, tpEmis 6). A ativa é
 * a linha sem desativada_em. Ver NFeContingenciaService.
 */
class NfeContingencia extends Model
{
    protected $table = 'nfe_contingencias';

    protected $guarded = [];

    protected $casts = [
        'desde' => 'datetime',
        'desativada_em' => 'datetime',
        'tp_emis' => 'integer',
    ];
}
