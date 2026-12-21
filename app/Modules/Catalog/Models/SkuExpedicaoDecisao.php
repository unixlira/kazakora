<?php

namespace App\Modules\Catalog\Models;

use App\Support\Rbac\Auditable;
use Illuminate\Database\Eloquent\Model;

/**
 * Resposta dada a uma pendência da tela SKU de expedição (ver
 * App\Modules\Catalog\Support\AuditoriaSkuExpedicao). A chave identifica a
 * pendência: "duvidoso:34-805", "variacao:15:<motivo>", "kit:246"...
 */
class SkuExpedicaoDecisao extends Model
{
    use Auditable;

    protected $table = 'sku_expedicao_decisoes';

    protected $fillable = ['chave', 'tipo', 'decisao', 'dados', 'user_id'];

    protected function casts(): array
    {
        return ['dados' => 'array'];
    }

    public static function decidir(string $chave, string $tipo, string $decisao, array $dados = []): self
    {
        return self::query()->updateOrCreate(['chave' => mb_substr($chave, 0, 120)], [
            'tipo' => $tipo, 'decisao' => $decisao, 'dados' => $dados, 'user_id' => auth()->id(),
        ]);
    }
}
