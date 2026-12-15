<?php

namespace App\Modules\Checkout\Support;

use RuntimeException;

/**
 * O "Leve junto" marcado na tela não vale mais (ou veio adulterado): o
 * pedido não é criado e o cliente confere o total antes de pagar.
 */
class LeveJuntoMudouException extends RuntimeException
{
    public const MENSAGEM = 'A oferta "Leve junto" mudou ou acabou. Confira o total e toque em "Finalizar pedido" de novo.';

    public function __construct()
    {
        parent::__construct(self::MENSAGEM);
    }
}
