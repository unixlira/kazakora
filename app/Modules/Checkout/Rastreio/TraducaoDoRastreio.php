<?php

namespace App\Modules\Checkout\Rastreio;

use App\Modules\Checkout\Models\RastreioInternacional;

/**
 * Linha do tempo do rastreio internacional em português simples (28/11/2026).
 *
 * O cliente vê só títulos nossos ("Postado na China", "Em trânsito
 * internacional", "Chegou no Brasil", "Na alfândega", "Saiu para entrega",
 * "Entregue"...), a data e, no Brasil, a cidade. Nunca a descrição original
 * do provedor, que traz nome do marketplace, do vendedor e do armazém.
 * O admin vê tudo (paraAdmin).
 */
class TraducaoDoRastreio
{
    /** Palavras que nunca chegam ao cliente, nem no local. */
    private const PROIBIDAS = '/ali\s*express|aliexpress|cainiao|alibaba|taobao|1688|temu|shein|lazada|seller|vendedor|fornecedor|warehouse|armaz[eé]m|sorting center|hub/i';

    /** Status principal do provedor em português (sem eventos ainda). */
    public static function status(?string $status, ?string $subStatus = null): string
    {
        if ($subStatus && str_starts_with($subStatus, 'InTransit_Customs')) {
            return $subStatus === 'InTransit_CustomsReleased' ? 'Liberado pela alfândega' : 'Na alfândega';
        }
        if (in_array($subStatus, ['Exception_Returning', 'Exception_Returned'], true)) {
            return 'Em devolução';
        }

        return match ($status) {
            'InfoReceived' => 'Postado na China',
            'InTransit' => 'Em trânsito internacional',
            'AvailableForPickup' => 'Disponível para retirada',
            'OutForDelivery' => 'Saiu para entrega',
            'DeliveryFailure' => 'Tentativa de entrega sem sucesso',
            'Delivered' => 'Entregue',
            'Exception' => 'Ocorrência no envio, estamos acompanhando',
            'Expired' => 'Sem atualização recente, estamos acompanhando',
            default => 'Aguardando a primeira atualização',
        };
    }

    /**
     * Títulos em português para cada evento (mesma ordem: do mais novo ao mais antigo).
     *
     * @param  list<array<string, mixed>>  $eventos
     * @return list<string>
     */
    public static function titulos(array $eventos): array
    {
        // "Chegou no Brasil" é o primeiro evento no Brasil (o mais antigo); os outros, "Em trânsito no Brasil".
        $primeiroNoBrasil = null;
        foreach (array_reverse(array_keys($eventos)) as $i) {
            if (self::noBrasil($eventos[$i]) && self::emTransito($eventos[$i])) {
                $primeiroNoBrasil = $i;
                break;
            }
        }

        $titulos = [];
        foreach ($eventos as $i => $evento) {
            $titulos[] = self::tituloDoEvento($evento, $i === $primeiroNoBrasil);
        }

        return $titulos;
    }

    /**
     * Para a tela do cliente. null = nada para mostrar (a tela segue como antes).
     *
     * @return array{titulo: string, atualizado_em: ?string, entregue: bool, eventos: list<array{titulo: string, quando: ?string, local: ?string}>}|null
     */
    public static function paraCliente(?RastreioInternacional $rastreio): ?array
    {
        if (! $rastreio || (! $rastreio->registrado_em && empty($rastreio->eventos))) {
            return null;
        }

        $eventos = array_values($rastreio->eventos ?? []);
        $titulos = self::titulos($eventos);
        $linha = [];
        foreach ($eventos as $i => $evento) {
            $item = [
                'titulo' => $titulos[$i],
                'quando' => $evento['quando'] ?? null,
                'local' => self::localParaCliente($evento),
            ];
            // Vários "Em trânsito internacional" seguidos viram um só (fica o mais novo).
            $anterior = end($linha);
            if ($anterior && $anterior['titulo'] === $item['titulo'] && $anterior['local'] === $item['local']) {
                continue;
            }
            $linha[] = $item;
        }

        return [
            'titulo' => $linha[0]['titulo'] ?? self::status($rastreio->status, $rastreio->sub_status),
            'atualizado_em' => ($rastreio->consultado_em ?? $rastreio->registrado_em)?->toIso8601String(),
            'entregue' => $rastreio->status === 'Delivered',
            'eventos' => $linha,
        ];
    }

    /** Para o admin do pedido: tudo, com o título que o cliente vê ao lado. */
    public static function paraAdmin(?RastreioInternacional $rastreio): ?array
    {
        if (! $rastreio) {
            return null;
        }
        $eventos = array_values($rastreio->eventos ?? []);
        $titulos = self::titulos($eventos);

        return [
            'id' => $rastreio->id,
            'codigo' => $rastreio->codigo,
            'provedor' => $rastreio->provedor,
            'transportadora' => $rastreio->transportadora,
            'status' => $rastreio->status,
            'sub_status' => $rastreio->sub_status,
            'titulo' => $titulos[0] ?? self::status($rastreio->status, $rastreio->sub_status),
            'registrado_em' => $rastreio->registrado_em?->toIso8601String(),
            'consultado_em' => $rastreio->consultado_em?->toIso8601String(),
            'parado_em' => $rastreio->parado_em?->toIso8601String(),
            'tentativas' => $rastreio->tentativas,
            'erro' => $rastreio->erro,
            'eventos' => array_map(fn ($e, $t) => $e + ['titulo' => $t], $eventos, $titulos),
        ];
    }

    private static function tituloDoEvento(array $evento, bool $primeiroNoBrasil): string
    {
        $sub = (string) ($evento['sub_status'] ?? '');
        $etapa = (string) ($evento['status'] ?? '');
        $principal = $sub !== '' ? explode('_', $sub)[0] : $etapa;
        $texto = (string) ($evento['descricao'] ?? '');

        if ($principal === 'Delivered' || $etapa === 'Delivered') {
            return 'Entregue';
        }
        if ($principal === 'OutForDelivery' || $etapa === 'OutForDelivery') {
            return 'Saiu para entrega';
        }
        if ($principal === 'AvailableForPickup' || $etapa === 'AvailableForPickup') {
            return 'Disponível para retirada';
        }
        if ($principal === 'DeliveryFailure') {
            return 'Tentativa de entrega sem sucesso';
        }
        if (in_array($sub, ['Exception_Returning', 'Exception_Returned'], true) || in_array($etapa, ['Returning', 'Returned'], true)) {
            return 'Em devolução';
        }
        if ($principal === 'Exception') {
            return 'Ocorrência no envio, estamos acompanhando';
        }
        if (str_starts_with($sub, 'InTransit_Customs') || preg_match('/customs|alf[aâ]ndega|aduan|fiscaliza|clearance|tribut|清关|海关/iu', $texto)) {
            return $sub === 'InTransit_CustomsReleased' || preg_match('/released|liberad|cleared|conclu[ií]d/iu', $texto)
                ? 'Liberado pela alfândega' : 'Na alfândega';
        }
        if (self::noBrasil($evento)) {
            return $primeiroNoBrasil ? 'Chegou no Brasil' : 'Em trânsito no Brasil';
        }
        if (in_array($principal, ['InfoReceived'], true) || in_array($sub, ['InTransit_PickedUp'], true) || in_array($etapa, ['InfoReceived', 'PickedUp'], true)) {
            return in_array($evento['pais'] ?? null, [null, '', 'CN', 'HK'], true) ? 'Postado na China' : 'Postado no exterior';
        }
        if ($principal === 'NotFound' || $principal === 'Expired') {
            return 'Aguardando atualização';
        }

        return 'Em trânsito internacional';
    }

    private static function emTransito(array $evento): bool
    {
        $sub = (string) ($evento['sub_status'] ?? '');

        return $sub === '' || str_starts_with($sub, 'InTransit') || str_starts_with($sub, 'InfoReceived');
    }

    /** O evento aconteceu no Brasil (país do provedor, local ou texto). */
    public static function noBrasil(array $evento): bool
    {
        if (filled($evento['pais'] ?? null)) {
            return strtoupper((string) $evento['pais']) === 'BR';
        }
        $local = (string) ($evento['local'] ?? '');
        $texto = (string) ($evento['descricao'] ?? '');

        return (bool) preg_match('/\bbra[sz]il\b|\b[A-Z][A-Za-zÀ-ú ]+ ?[-\/] ?(AC|AL|AP|AM|BA|CE|DF|ES|GO|MA|MT|MS|MG|PA|PB|PR|PE|PI|RJ|RN|RS|RO|RR|SC|SP|SE|TO)\b/u', $local)
            || (bool) preg_match('/\bbra[sz]il\b|destination country|pa[ií]s de destino/iu', $texto);
    }

    /** Local que o cliente vê: cidade no Brasil, "China" lá fora; nada que cite loja ou armazém. */
    private static function localParaCliente(array $evento): ?string
    {
        if (! self::noBrasil($evento)) {
            return in_array($evento['pais'] ?? null, ['CN', 'HK'], true) ? 'China' : null;
        }
        $local = trim((string) ($evento['local'] ?? ''));
        if ($local === '' || preg_match(self::PROIBIDAS, $local)) {
            return 'Brasil';
        }

        return str_ireplace(['Brazil', 'Brasil'], 'Brasil', self::formatarCidade($local));
    }

    private static function formatarCidade(string $local): string
    {
        // "CURITIBA - PR" → "Curitiba - PR"; a UF segue em maiúsculas.
        return preg_replace_callback('/\b([A-Za-zÀ-ú]{3,})\b/u', fn ($m) => mb_convert_case(mb_strtolower($m[1]), MB_CASE_TITLE, 'UTF-8'), $local);
    }
}
