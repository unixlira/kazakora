<?php

namespace App\Modules\Marketplace\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;

/**
 * A variação de um item do pedido (cor, tamanho, voltagem, kit, modelo) do
 * jeito que a separação precisa ver: selos curtos em maiúsculas
 * ("COR: ROSA", "TAM: G/GG", "VOLT: 220V", "KIT: 2 UNIDADES").
 *
 * Pedido do Lira 10/12/2026 ("o pessoal tá se perdendo pra separar"): até
 * aqui o KoraSync mostrava só products.color, em letra pequena e cinza. O
 * tamanho das roupas, a voltagem do soprador e do moedor, o tamanho do
 * alicate, o kit do livro e a cor que o cliente escolheu no anúncio do
 * Mercado Livre (só no fim do título) não apareciam em lugar nenhum.
 *
 * De onde vem, nesta ordem:
 *  1. o que o canal mandou no pedido (order_items.variacao_canal: ML
 *     variation_attributes, Shopee model_name); nos pedidos antigos, o fim
 *     do título (Shopee "anúncio - variação", ML "... Branco");
 *  2. a variante do produto vinculado (color, variation, nome_interno);
 *  3. o SKU (CAR-...-ROS-0001 = rosa; -220V);
 * Se o produto tem variações (família, model_id do canal) e nada disso
 * identifica qual foi, o item sai com `conferir` = true ("CONFERIR
 * VARIAÇÃO" em vermelho). Cor do anúncio diferente da cor cadastrada no
 * produto também pede conferência: vale a do cliente.
 */
class VariacaoDoItem
{
    /** Cores reconhecidas (sem acento, minúsculas) => cor do selo. */
    private const CORES = [
        'preto' => '#111111', 'preta' => '#111111',
        'branco' => '#FFFFFF', 'branca' => '#FFFFFF',
        'rosa' => '#F472B6', 'pink' => '#F472B6',
        'azul' => '#3B82F6', 'azul marinho' => '#1E3A8A', 'marinho' => '#1E3A8A', 'azul claro' => '#7DD3FC',
        'amarelo' => '#FACC15', 'amarela' => '#FACC15',
        'verde' => '#22C55E',
        'vermelho' => '#EF4444', 'vermelha' => '#EF4444',
        'laranja' => '#F97316',
        'roxo' => '#A855F7', 'roxa' => '#A855F7', 'lilas' => '#C084FC',
        'cinza' => '#9CA3AF', 'chumbo' => '#4B5563', 'grafite' => '#4B5563',
        'marrom' => '#92400E', 'bege' => '#D6C4A8', 'nude' => '#E8C4A8', 'caramelo' => '#B45309',
        'dourado' => '#D4AF37', 'dourada' => '#D4AF37', 'prata' => '#C0C0C0', 'prateado' => '#C0C0C0', 'prateada' => '#C0C0C0',
        'transparente' => '#E5E7EB', 'colorido' => null, 'colorida' => null, 'multicolorido' => null,
        'sortido' => null, 'sortida' => null, 'variado' => null, 'variada' => null,
    ];

    /** Cor que não escolhe nada ("sortido") só vale como variação dentro de uma família. */
    private const CORES_VAGAS = ['sortido', 'sortida', 'sortidos', 'sortidas', 'variado', 'variada', 'variados', 'variadas', 'aleatorio', 'aleatoria', 'nao informado', 'nao informada', '-'];

    /** Pedaços do SKU que dizem a cor sem dúvida. */
    private const CORES_NO_SKU = [
        'PRE' => 'Preto', 'PRETO' => 'Preto', 'BRA' => 'Branco', 'BRANCO' => 'Branco',
        'ROS' => 'Rosa', 'ROSA' => 'Rosa', 'AZU' => 'Azul', 'AZUL' => 'Azul', 'AZM' => 'Azul Marinho',
        'AMA' => 'Amarelo', 'ROX' => 'Roxo', 'ROXO' => 'Roxo', 'CIN' => 'Cinza', 'CHU' => 'Chumbo',
        'LAR' => 'Laranja', 'DOU' => 'Dourado', 'PRA' => 'Prata', 'MAR' => 'Marrom',
        'VERM' => 'Vermelho', 'VERD' => 'Verde',
    ];

    /** @var array<int, true>|null ids de produto que têm variações filhas */
    private ?array $pais = null;

    /**
     * @return array{itens: list<array{rotulo: string, valor: string, hex: ?string}>, texto: string, conferir: bool, motivo: ?string}
     */
    public function doItem(OrderItem $item, ?string $canal = null): array
    {
        $produto = $item->product;
        $canal ??= $item->relationLoaded('order') ? $item->order?->origin : null;

        $doProduto = $this->doProduto($produto);
        $doCanal = $this->doCanal($item, $canal);

        $itens = $doProduto;
        $motivo = null;

        foreach ($doCanal as $selo) {
            $mesmoRotulo = array_values(array_filter($itens, fn (array $s) => $s['rotulo'] === $selo['rotulo']));
            if ($mesmoRotulo === []) {
                $itens[] = $selo;

                continue;
            }
            if ($this->equivale($mesmoRotulo, $selo)) {
                continue;
            }
            if ($selo['rotulo'] === 'COR') {
                // O cliente escolheu outra cor no anúncio: vale a dele, e
                // alguém confere o vínculo do produto.
                $cadastro = $mesmoRotulo[0]['valor'];
                $itens = array_values(array_filter($itens, fn (array $s) => $s['rotulo'] !== 'COR'));
                array_unshift($itens, $selo);
                $motivo = "Anúncio diz {$selo['valor']}, cadastro diz {$cadastro}";

                continue;
            }
            // Outro modelo/kit no canal: só soma se não repete o que já está.
            if (! $this->contidoEm($selo['valor'], $itens)) {
                $itens[] = $selo;
            }
        }

        $itens = $this->ordenar($itens);
        $temVariacoes = $this->temVariacoes($item, $produto);
        if ($itens === [] && $temVariacoes) {
            $motivo = 'Produto com variações e o pedido não diz qual';
        }

        return [
            'itens' => $itens,
            'texto' => implode(' · ', array_map(fn (array $s) => $s['rotulo'].': '.$s['valor'], $itens)),
            'conferir' => $motivo !== null,
            'motivo' => $motivo,
        ];
    }

    /**
     * Linha curta para campos de texto antigos (variation_name do KoraSync,
     * etiqueta): "COR: ROSA · TAM: G" ou "CONFERIR VARIAÇÃO".
     *
     * @param  array{texto: string, conferir: bool}  $variacao
     */
    public static function linha(array $variacao): string
    {
        if ($variacao['texto'] === '') {
            return $variacao['conferir'] ? 'CONFERIR VARIAÇÃO' : '';
        }

        return $variacao['conferir'] ? $variacao['texto'].' · CONFERIR' : $variacao['texto'];
    }

    /**
     * Texto que o canal mandou para a variação (gravado na importação).
     *
     * ML: order_items[].item.variation_attributes [{name, value_name}].
     * Shopee: model_name ("-" = sem variação).
     *
     * @param  array<int, array<string, mixed>>|string|null  $dado
     */
    public static function textoDoCanal(array|string|null $dado): ?string
    {
        if (is_string($dado)) {
            $texto = trim($dado);

            return $texto === '' || $texto === '-' ? null : mb_substr($texto, 0, 190);
        }

        $partes = collect($dado ?? [])
            ->map(function ($atributo) {
                $nome = trim((string) ($atributo['name'] ?? ''));
                $valor = trim((string) ($atributo['value_name'] ?? ''));

                return $valor === '' ? null : ($nome !== '' ? "{$nome}: {$valor}" : $valor);
            })
            ->filter()
            ->implode(' · ');

        return $partes === '' ? null : mb_substr($partes, 0, 190);
    }

    /** @return list<array{rotulo: string, valor: string, hex: ?string}> */
    private function doProduto(?Product $produto): array
    {
        if (! $produto) {
            return [];
        }

        $naFamilia = $this->naFamilia($produto);
        $selos = [];

        $cor = trim((string) $produto->color);
        if ($cor !== '' && ($naFamilia || ! $this->corVaga($cor))) {
            $selos[] = $this->selo('COR', $cor);
        }

        foreach ($this->partes((string) $produto->variation) as $parte) {
            $selo = $this->classificar($parte);
            if ($selo['rotulo'] === 'COR' && $this->contidoEm($selo['valor'], $selos)) {
                continue;
            }
            if ($selo['rotulo'] === 'COR' && $this->corVaga($parte) && ! $naFamilia) {
                continue;
            }
            if ($selo['rotulo'] === 'COR' && collect($selos)->contains('rotulo', 'COR')) {
                continue;
            }
            $selos[] = $selo;
        }

        // Família que se diferencia só pelo nome interno (Quebra-Cabeça
        // "Menino" / "Caminho Divertido", Ring Light "Iphone").
        $semModelo = ! collect($selos)->contains(fn (array $s) => $s['rotulo'] !== 'COR');
        if ($naFamilia && $semModelo) {
            $interno = trim((string) $produto->nome_interno);
            $doPai = trim((string) ($produto->parent?->nome_interno ?: $produto->parent?->name));
            if ($interno !== '' && mb_strlen($interno) <= 40 && $produto->parent_product_id && $this->normalizar($interno) !== $this->normalizar($doPai)) {
                $selos[] = $this->selo('MODELO', $interno);
            }
        }

        if (! collect($selos)->contains('rotulo', 'COR') && $naFamilia) {
            foreach ($this->doSku((string) $produto->sku) as $selo) {
                if (! collect($selos)->contains('rotulo', $selo['rotulo'])) {
                    $selos[] = $selo;
                }
            }
        }

        return $selos;
    }

    /** @return list<array{rotulo: string, valor: string, hex: ?string}> */
    private function doCanal(OrderItem $item, ?string $canal): array
    {
        $texto = trim((string) ($item->variacao_canal ?? ''));

        // Pedido importado antes de gravar a variação do canal: a Shopee
        // junta "anúncio - variação" no nome, quando há model_id.
        if ($texto === '' && $canal === Order::ORIGIN_SHOPEE && $item->external_model_id) {
            $nome = (string) $item->product_name;
            $pos = mb_strrpos($nome, ' - ');
            if ($pos !== false) {
                $texto = trim(mb_substr($nome, $pos + 3));
            }
        }

        if ($texto !== '') {
            $selos = [];
            foreach ($this->partes($texto) as $parte) {
                // "Cor: Rosa" / "Tamanho: G" / "Voltagem: 220V"
                if (preg_match('/^([^:]{1,30}):\s*(.+)$/u', $parte, $m)) {
                    $selos[] = $this->classificar(trim($m[2]), $this->rotuloDoNome($m[1]));

                    continue;
                }
                foreach (preg_split('/\s*,\s*/u', $parte) as $pedaco) {
                    if (trim($pedaco) !== '') {
                        $selos[] = $this->classificar(trim($pedaco));
                    }
                }
            }

            return array_values(array_filter($selos, fn (array $s) => ! ($s['rotulo'] === 'COR' && $this->corVaga($s['valor']))));
        }

        // Mercado Livre (e o anúncio de outros canais) põe a cor escolhida no
        // fim do título: "Arma ... Piscina Branco", "Bicicleta ... Preto/vermelho".
        $cor = $this->corNoFimDoTitulo((string) $item->product_name);

        return $cor ? [$this->selo('COR', $cor)] : [];
    }

    private function temVariacoes(OrderItem $item, ?Product $produto): bool
    {
        if (filled($item->external_model_id) || filled($item->variacao_canal ?? null)) {
            return true;
        }

        return $produto !== null && $this->naFamilia($produto);
    }

    private function naFamilia(Product $produto): bool
    {
        if ($produto->parent_product_id) {
            return true;
        }

        $this->pais ??= Product::query()->whereNotNull('parent_product_id')->distinct()->pluck('parent_product_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();

        return isset($this->pais[(int) $produto->id]);
    }

    /** @return list<array{rotulo: string, valor: string, hex: ?string}> */
    private function doSku(string $sku): array
    {
        $selos = [];
        foreach (preg_split('/[-_\s]+/', mb_strtoupper($sku)) ?: [] as $pedaco) {
            if (isset(self::CORES_NO_SKU[$pedaco]) && ! collect($selos)->contains('rotulo', 'COR')) {
                $selos[] = $this->selo('COR', self::CORES_NO_SKU[$pedaco]);
            } elseif (preg_match('/^(110|127|220)V$/', $pedaco) || $pedaco === 'BIVOLT') {
                $selos[] = $this->selo('VOLT', $pedaco);
            }
        }

        return $selos;
    }

    private function corNoFimDoTitulo(string $titulo): ?string
    {
        $titulo = trim($titulo);
        if ($titulo === '') {
            return null;
        }

        // Último pedaço: uma cor, duas cores com "/" ("Preto/vermelho") ou
        // cor composta ("Azul Marinho").
        $palavras = preg_split('/\s+/u', $titulo) ?: [];
        $ultima = (string) end($palavras);
        $penultima = count($palavras) > 1 ? (string) $palavras[count($palavras) - 2] : '';

        if ($penultima !== '' && $this->ehCor($penultima.' '.$ultima)) {
            return $penultima.' '.$ultima;
        }
        $cores = explode('/', $ultima);
        if ($cores !== [] && collect($cores)->every(fn ($c) => $c !== '' && $this->ehCor($c) && ! $this->corVaga($c))) {
            $antepenultima = count($palavras) > 2 ? (string) $palavras[count($palavras) - 3] : '';
            $ligacao = $this->normalizar($penultima);

            // "Preto e Vermelho" / "Preto com Vermelho": as duas cores. Sem
            // cor antes do "e", não dá para saber: não chuta (achado em
            // homolog 10/12: "... 150kg Preto e Vermelho" saía só VERMELHO).
            if (in_array($ligacao, ['e', 'com', '&', '+'], true)) {
                return $antepenultima !== '' && $this->ehCor($antepenultima) ? "{$antepenultima} {$penultima} {$ultima}" : null;
            }
            // Duas cores seguidas ("Rosa Pink"): as duas.
            if ($penultima !== '' && $this->ehCor($penultima)) {
                return "{$penultima} {$ultima}";
            }
            // "Laranja" sozinho no fim é fruta muitas vezes (Espremedor De
            // Laranja); só vale se a penúltima não for "de".
            if (count($cores) === 1 && in_array($ligacao, ['de', 'da', 'do', 'sabor'], true)) {
                return null;
            }

            return $ultima;
        }

        return null;
    }

    /** "Preto · P/M (Veste 36 ao 42)" => ["Preto", "P/M (Veste 36 ao 42)"] */
    private function partes(string $texto): array
    {
        return array_values(array_filter(
            array_map('trim', preg_split('/\s*[·|;]\s*/u', $texto) ?: []),
            fn ($p) => $p !== '' && $p !== '-',
        ));
    }

    /** @return array{rotulo: string, valor: string, hex: ?string} */
    private function classificar(string $parte, ?string $rotulo = null): array
    {
        $parte = trim($parte);
        if ($rotulo === 'TECLAS' && preg_match('/^\d+$/', trim($parte))) {
            $parte .= trim($parte) === '1' ? ' Tecla' : ' Teclas';
        }
        if ($rotulo !== null && $rotulo !== 'VARIAÇÃO') {
            return $this->selo($rotulo, $rotulo === 'KIT' ? $this->semPalavraKit($parte) : $parte);
        }

        $n = $this->normalizar($parte);

        if ($this->ehCor($parte) || collect(explode('/', $parte))->every(fn ($c) => trim($c) !== '' && $this->ehCor(trim($c)))) {
            return $this->selo('COR', $parte);
        }
        if (preg_match('/\b(110|127|220)\s?v\b|bivolt/u', $n)) {
            return $this->selo('VOLT', $parte);
        }
        // Interruptor (22/12/2026): "4 Teclas", "4 teclas pretas" (Shopee). A cor vem do produto.
        if (preg_match('/^(\d+)\s*(teclas?|botoes)\b/u', $n, $m)) {
            return $this->selo('TECLAS', $m[1] === '1' ? '1 Tecla' : $m[1].' Teclas');
        }
        if (preg_match('/^(tam(anho)?\.?\s|numero\s)/u', $n)) {
            return $this->selo('TAM', preg_replace('/^(tam(anho)?\.?|n[uú]mero)\s*:?\s*/iu', '', $parte));
        }
        if (preg_match('/^(pp|p|m|g|gg|xg|xgg|eg|exg|p\/m|m\/g|g\/gg|unico)(\s|\(|$)/u', $n)
            || preg_match('/^\d{2}(\/\d{2})?(\s*\(|$)/u', mb_strtolower($parte))
            || preg_match('/^\d+([.,]\d+)?\s?("|”|pol|polegadas|cm|mm|m|ml|l|litros?)(\s|$)/u', $n)) {
            return $this->selo('TAM', $parte);
        }
        if (preg_match('/^kit\b/u', $n)) {
            return $this->selo('KIT', $this->semPalavraKit($parte));
        }
        if (preg_match('/^\d+\s*(x\s|un\b|unid|unidades?\b|kits?\b|pecas?\b|pares?\b|canetas?\b|microfones?\b|pcs\b)/u', $n)) {
            return $this->selo('KIT', $parte);
        }

        // "Modelo 303" => "303"
        $semPrefixo = trim((string) preg_replace('/^modelo\s+/iu', '', $parte));

        return $this->selo('MODELO', $semPrefixo === '' ? $parte : $semPrefixo);
    }

    private function rotuloDoNome(string $nome): string
    {
        $n = $this->normalizar($nome);

        return match (true) {
            // "Quantidade de teclas" (Magalu) / "Quantidade de botões" (ML): antes do KIT da "quantidade".
            str_contains($n, 'tecla') || str_contains($n, 'botoes') => 'TECLAS',
            str_contains($n, 'cor') => 'COR',
            str_contains($n, 'tamanho') || str_contains($n, 'size') || str_contains($n, 'numero') => 'TAM',
            str_contains($n, 'volt') || str_contains($n, 'tensao') => 'VOLT',
            str_contains($n, 'sabor') => 'SABOR',
            str_contains($n, 'kit') || str_contains($n, 'quantidade') || str_contains($n, 'unidades') => 'KIT',
            str_contains($n, 'modelo') || str_contains($n, 'tipo') || str_contains($n, 'estilo') => 'MODELO',
            default => 'VARIAÇÃO',
        };
    }

    private function semPalavraKit(string $texto): string
    {
        $sem = trim((string) preg_replace('/^kit\s+(de\s+)?/iu', '', $texto));

        return $sem === '' ? $texto : $sem;
    }

    /** @return array{rotulo: string, valor: string, hex: ?string} */
    private function selo(string $rotulo, string $valor): array
    {
        $valor = trim(preg_replace('/\s+/u', ' ', $valor) ?? $valor);

        return [
            'rotulo' => $rotulo,
            'valor' => mb_strtoupper($valor),
            'hex' => $rotulo === 'COR' ? (self::CORES[$this->normalizar($valor)] ?? null) : null,
        ];
    }

    private function ehCor(string $texto): bool
    {
        return array_key_exists($this->normalizar($texto), self::CORES);
    }

    private function corVaga(string $texto): bool
    {
        return in_array($this->normalizar($texto), self::CORES_VAGAS, true);
    }

    /** @param list<array{rotulo: string, valor: string}> $selos */
    private function equivale(array $selos, array $selo): bool
    {
        $alvo = $this->raizDaCor($selo['valor']);
        foreach ($selos as $s) {
            $atual = $this->raizDaCor($s['valor']);
            if ($atual === $alvo || str_contains($atual, $alvo) || str_contains($alvo, $atual)) {
                return true;
            }
        }

        return false;
    }

    /** @param list<array{rotulo: string, valor: string}> $selos */
    private function contidoEm(string $valor, array $selos): bool
    {
        $alvo = $this->normalizar($valor);

        return collect($selos)->contains(fn (array $s) => str_contains($this->normalizar($s['valor']), $alvo) || str_contains($alvo, $this->normalizar($s['valor'])));
    }

    /** "PRETA" e "PRETO" são a mesma cor. */
    private function raizDaCor(string $valor): string
    {
        return (string) preg_replace('/(o|a)\b/u', '', $this->normalizar($valor));
    }

    /** @param list<array{rotulo: string, valor: string, hex: ?string}> $selos */
    private function ordenar(array $selos): array
    {
        $ordem = ['COR' => 0, 'TECLAS' => 1, 'TAM' => 1, 'VOLT' => 2, 'SABOR' => 3, 'MODELO' => 4, 'VARIAÇÃO' => 5, 'KIT' => 6];
        $unicos = [];
        foreach ($selos as $s) {
            $unicos[$s['rotulo'].'|'.$s['valor']] = $s;
        }
        $lista = array_values($unicos);
        usort($lista, fn ($a, $b) => ($ordem[$a['rotulo']] ?? 9) <=> ($ordem[$b['rotulo']] ?? 9));

        return $lista;
    }

    private function normalizar(string $texto): string
    {
        $texto = mb_strtolower(trim($texto));
        $sem = @iconv('UTF-8', 'ASCII//TRANSLIT', $texto);
        $texto = $sem !== false ? $sem : $texto;

        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^a-z0-9\/\s",.]/', '', $texto)));
    }
}
