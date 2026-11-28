<?php

namespace App\Modules\Checkout\Rastreio;

/**
 * O que um provedor de rastreio devolve de um código, já no formato da casa.
 * Status no vocabulário do 17TRACK (NotFound, InfoReceived, InTransit,
 * Expired, AvailableForPickup, OutForDelivery, DeliveryFailure, Delivered,
 * Exception), que outro provedor deve traduzir para o mesmo conjunto.
 */
final class DadosDoRastreio
{
    /**
     * @param  list<array{quando: ?string, descricao: ?string, local: ?string, pais: ?string, status: ?string, sub_status: ?string}>  $eventos  do mais novo ao mais antigo
     */
    public function __construct(
        public readonly string $codigo,
        public readonly ?string $status,
        public readonly ?string $subStatus,
        public readonly ?string $transportadora,
        public readonly array $eventos,
    ) {}
}
