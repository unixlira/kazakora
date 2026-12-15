<?php

namespace App\Modules\Checkout\Models;

use App\Modules\Catalog\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Oferta "Leve junto" (order bump) do pagamento do checkout do site (pedido
 * do Lira 15/12/2026). preco_1 e preco_2 são o preço TOTAL de 1 e de 2
 * unidades; a regra do checkout está em App\Modules\Checkout\Support\LeveJunto.
 */
class OrderBump extends Model
{
    protected $fillable = ['product_id', 'titulo', 'descricao', 'preco_1', 'preco_2', 'ativo', 'ordem'];

    protected function casts(): array
    {
        return [
            'preco_1' => 'decimal:2',
            'preco_2' => 'decimal:2',
            'ativo' => 'boolean',
            'ordem' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function scopeAtivos(Builder $query): Builder
    {
        return $query->where('ativo', true)->orderBy('ordem')->orderBy('id');
    }

    /** Preço total configurado para a quantidade (null = opção inexistente). */
    public function precoPara(int $quantidade): ?float
    {
        $preco = match ($quantidade) {
            1 => $this->preco_1,
            2 => $this->preco_2,
            default => null,
        };

        return $preco !== null && (float) $preco > 0 ? round((float) $preco, 2) : null;
    }
}
