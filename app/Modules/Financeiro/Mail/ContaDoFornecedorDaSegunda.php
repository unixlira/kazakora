<?php

namespace App\Modules\Financeiro\Mail;

use Illuminate\Mail\Mailable;

/** Aviso de segunda-feira da conta com a Kicool (21/12/2026) — ver AvisarContaFornecedorSegunda. */
class ContaDoFornecedorDaSegunda extends Mailable
{
    /** @param  array<string, mixed>  $aberto  ContaDoFornecedor::aberto() */
    public function __construct(public readonly array $aberto) {}

    public function build(): self
    {
        $brl = fn ($v) => 'R$ '.number_format((float) $v, 2, ',', '.');

        return $this->subject('Kicool: pagar '.$brl($this->aberto['pagar']).' · espera '.$brl($this->aberto['espera']).' · Cora '.$brl(max(0, $this->aberto['deposito']['cora'])))
            ->view('emails.conta-fornecedor-segunda');
    }
}
