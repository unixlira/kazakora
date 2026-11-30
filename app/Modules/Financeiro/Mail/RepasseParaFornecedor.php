<?php

namespace App\Modules\Financeiro\Mail;

use App\Modules\Financeiro\Models\ContaFornecedor;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Collection;

/** "A plataforma pagou hoje — pague o fornecedor" (30/11/2026) — ver ConferirRepassesFornecedor. */
class RepasseParaFornecedor extends Mailable
{
    /**
     * @param  Collection<int, ContaFornecedor>  $pagos
     * @param  Collection<int, ContaFornecedor>  $aguardando
     * @param  Collection<int, ContaFornecedor>  $cancelados
     * @param  list<string>  $falhas
     */
    public function __construct(
        public readonly Collection $pagos,
        public readonly Collection $aguardando,
        public readonly Collection $cancelados,
        public readonly array $falhas = [],
    ) {}

    public function build(): self
    {
        $valor = 'R$ '.number_format((float) $this->pagos->sum('custo'), 2, ',', '.');
        $assunto = $this->pagos->isEmpty()
            ? 'Fornecedor: nada a pagar hoje · R$ '.number_format((float) $this->aguardando->sum('custo'), 2, ',', '.').' esperando a plataforma'
            : "Fornecedor: pagar {$valor} ({$this->pagos->count()} pedidos já depositados pela plataforma)";

        return $this->subject($assunto)->view('emails.repasse-fornecedor');
    }
}
