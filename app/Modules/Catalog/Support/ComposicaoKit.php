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
    public static function itens(?Product $produto, int $quantidadeVendida = 1, bool $vendaDoSite = false): array
    {
        // Kit do canônico (SKU de expedição, 21/12/2026): o anúncio de outro
        // canal que é o mesmo item separa igual. Sem kit no canônico, vale o
        // do próprio cadastro.
        $canonico = $produto?->paraExpedicao();
        $kit = $canonico?->kit_itens ?: $produto?->kit_itens;
        $itens = [];
        if (! is_array($kit) || $kit === []) {
            $kit = [];
        }

        foreach ($kit as $item) {
            $nome = trim((string) ($item['nome'] ?? ''));
            if ($nome === '') {
                continue;
            }
            $itens[] = ['nome' => $nome, 'quantidade' => max(1, (int) ($item['quantidade'] ?? 1)) * max(1, $quantidadeVendida)];
        }

        // Brinde físico da oferta (products.brinde_fisico) SÓ em venda do site. Regra do Lira 15/12/2026:
        // o power bank de brinde era só da KazaKora e saiu num pedido da Shopee porque tinha sido posto
        // dentro do kit_itens, que vale para todos os canais. Brinde nunca vai em kit_itens.
        $brinde = $produto?->brinde_fisico ?: $produto?->parent?->brinde_fisico;
        $nomeBrinde = trim((string) ($brinde['nome'] ?? ''));
        if ($vendaDoSite && $nomeBrinde !== '') {
            if ($itens === []) {
                $itens[] = ['nome' => $produto->nomeDeExpedicao(), 'quantidade' => max(1, $quantidadeVendida)];
            }
            $itens[] = ['nome' => 'BRINDE '.$nomeBrinde, 'quantidade' => max(1, (int) ($brinde['quantidade'] ?? 1)) * max(1, $quantidadeVendida)];
        }

        return $itens;
    }

    /** "1x Livro Falante Bilíngue + 1x Lousa Mágica LED" (vazio se não for kit). */
    public static function texto(?Product $produto, int $quantidadeVendida = 1): string
    {
        return implode(' + ', array_map(fn (array $i) => $i['quantidade'].'x '.$i['nome'], self::itens($produto, $quantidadeVendida)));
    }
}
