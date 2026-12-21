<?php

namespace App\Modules\Fiscal\Exceptions;

use RuntimeException;

/**
 * Item do pedido sem dados fiscais (produto sem NCM/CFOP cadastrado). É erro
 * de CADASTRO, não de comunicação com a SEFAZ: tentar de novo com o mesmo
 * cadastro dá sempre o mesmo erro. O GenerateInvoiceJob não faz retry, avisa
 * uma vez e a nota volta a sair quando o cadastro é preenchido (ver
 * RetryStuckInvoices e ProductFiscalController).
 *
 * Estende RuntimeException para quem já tratava a mensagem genérica.
 */
class DadosFiscaisAusentesException extends RuntimeException
{
    /** @param  list<int>  $productIds */
    public function __construct(string $message, public readonly array $productIds = [])
    {
        parent::__construct($message);
    }
}
