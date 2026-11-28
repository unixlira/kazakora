<?php

namespace App\Modules\Checkout\Models;

use App\Modules\Checkout\Rastreio\DadosDoRastreio;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Código do fornecedor estrangeiro (dropshipping) do pedido e o cache dos
 * eventos do provedor de rastreio (28/11/2026). Ver ProvedorDeRastreio.
 *
 * @property list<array{quando: ?string, descricao: ?string, local: ?string, pais: ?string, status: ?string, sub_status: ?string}>|null $eventos
 */
class RastreioInternacional extends Model
{
    protected $table = 'rastreios_internacionais';

    protected $fillable = [
        'order_id', 'codigo', 'provedor', 'transportadora', 'status', 'sub_status', 'eventos',
        'registrado_em', 'ultimo_evento_em', 'consultado_em', 'parado_em', 'tentativas', 'erro',
    ];

    protected function casts(): array
    {
        return [
            'eventos' => 'array',
            'registrado_em' => 'datetime',
            'ultimo_evento_em' => 'datetime',
            'consultado_em' => 'datetime',
            'parado_em' => 'datetime',
            'tentativas' => 'integer',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** Já entregue ou devolvido: não precisa mais consultar. */
    public function encerrado(): bool
    {
        return $this->status === 'Delivered' || $this->sub_status === 'Exception_Returned';
    }

    /** Grava o que o provedor devolveu (consulta ou webhook). */
    public function aplicar(DadosDoRastreio $dados): void
    {
        $eventos = $dados->eventos;
        $this->fill([
            'transportadora' => $dados->transportadora ?: $this->transportadora,
            'status' => $dados->status ?: $this->status,
            'sub_status' => $dados->subStatus ?: $this->sub_status,
            // Sem eventos na resposta (ainda não sincronizou) não apaga os que já tínhamos.
            'eventos' => $eventos !== [] ? $eventos : ($this->eventos ?? []),
            'ultimo_evento_em' => $eventos[0]['quando'] ?? $this->ultimo_evento_em,
            'consultado_em' => now(),
            'erro' => null,
        ])->save();
    }
}
