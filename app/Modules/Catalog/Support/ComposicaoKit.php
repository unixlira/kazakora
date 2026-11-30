<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;

/**
 * O que vai dentro de um kit (products.kit_itens), já multiplicado pela
 * quantidade vendida. Pedido do Lira 30/11/2026: kit separado errado na
 * expedição (#4731). Aparece no card do KoraSync e na etiqueta da KazaKora.
 */
class ComposicaoKit
{
    /**
     * @return list<array{nome: string, quantidade: int}> vazio = não é kit
     */
    public static function itens(?Product $produto, int $quantidadeVendida = 1): array
    {
        $kit = $produto?->kit_itens;
        if (! is_array($kit) || $kit === []) {
            return [];
        }

        $itens = [];
        foreach ($kit as $item) {
            $nome = trim((string) ($item['nome'] ?? ''));
            if ($nome === '') {
                continue;
            }
            $itens[] = ['nome' => $nome, 'quantidade' => max(1, (int) ($item['quantidade'] ?? 1)) * max(1, $quantidadeVendida)];
        }

        return $itens;
    }

    /** "1x Livro Falante Bilíngue + 1x Lousa Mágica LED" (vazio se não for kit). */
    public static function texto(?Product $produto, int $quantidadeVendida = 1): string
    {
        return implode(' + ', array_map(fn (array $i) => $i['quantidade'].'x '.$i['nome'], self::itens($produto, $quantidadeVendida)));
    }
}
