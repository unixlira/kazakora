<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use Illuminate\Support\Str;

/**
 * SKU legível para a expedição (pedido #6111, 21/12/2026). O auto-import
 * cria o produto com o SKU do anúncio ("ML-MLB7217644920", "SHOPEE-582…",
 * com sufixo aleatório na colisão). Na separação dois desses são quase
 * iguais e o ring light foi embalado como máquina de algodão doce. Aqui se
 * reconhece esse SKU automático e se propõe um no padrão dos produtos
 * antigos: CATEGORIA-PRODUTO-PALAVRA-COR-VARIAÇÃO-0001.
 */
class SkuDeExpedicao
{
    private const AUTOMATICO = '/^(ML|MLB|MELI|SHOPEE|SHP|TIKTOK|TTS|TT|AMZ|AMAZON|MGL|MAGALU|PROD)-/i';

    public static function automatico(?string $sku): bool
    {
        return $sku === null || trim($sku) === '' || preg_match(self::AUTOMATICO, trim($sku)) === 1;
    }

    /**
     * @param  list<string>  $reservados  SKUs já propostos nesta rodada
     */
    public function propor(Product $produto, array $reservados = []): string
    {
        $produto->loadMissing('category:id,name');
        $nome = (string) ($produto->nome_interno ?: $produto->name);
        $palavras = CanonicoDeExpedicao::palavras($nome);

        $partes = array_filter([
            self::abreviar((string) $produto->category?->name, 3),
            self::abreviar($palavras[0] ?? '', 3),
            self::abreviar($palavras[1] ?? '', 3),
            self::atributo((string) $produto->color),
            self::atributo((string) $produto->variation),
        ]);
        $prefixo = $partes === [] ? 'KZ' : implode('-', $partes);

        $usados = Product::withTrashed()
            ->where(fn ($q) => $q->where('sku', 'like', $prefixo.'-%')->orWhere('sku_expedicao', 'like', $prefixo.'-%'))
            ->get(['sku', 'sku_expedicao'])
            ->flatMap(fn (Product $p) => [$p->sku, $p->sku_expedicao])
            ->merge($reservados)
            ->filter()
            ->map(fn ($s) => mb_strtoupper((string) $s))
            ->all();

        $n = 1;
        do {
            $candidato = sprintf('%s-%04d', $prefixo, $n++);
        } while (in_array($candidato, $usados, true));

        return $candidato;
    }

    private static function abreviar(string $texto, int $tamanho): string
    {
        $palavra = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', Str::ascii(preg_split('/\s+/', trim($texto))[0] ?? '')));

        return mb_substr($palavra, 0, $tamanho);
    }

    /** Cor/voltagem/tamanho: curto fica inteiro (110V, P, RGB), longo vira 3 letras. */
    private static function atributo(string $texto): string
    {
        $palavra = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', Str::ascii(preg_split('/[\s,\/·]+/', trim($texto))[0] ?? '')));
        if ($palavra === '' || in_array($palavra, ['SORTIDO', 'SORTIDA', 'UNICA', 'UNICO'], true)) {
            return '';
        }

        return mb_strlen($palavra) <= 4 || preg_match('/\d/', $palavra) ? mb_substr($palavra, 0, 6) : mb_substr($palavra, 0, 3);
    }
}
