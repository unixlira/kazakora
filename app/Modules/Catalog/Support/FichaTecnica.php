<?php

namespace App\Modules\Catalog\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Fiscal\Models\ProductFiscalData;

/**
 * Ficha técnica que o cliente vê na página do produto (pedido 2026-10-24):
 * marca, modelo, cor, voltagem, dimensões e peso. SKU, categoria e variação
 * (rótulos internos) NÃO entram. Serve a loja KazaKora e a API dos sites
 * FerraKora e Beauty Kora, para os três mostrarem a mesma ficha.
 *
 * Dimensões e peso vêm do cadastro fiscal (medidas da embalagem, usadas no
 * frete): na variação sem medida própria vale a do produto pai. Voltagem não
 * tem coluna: sai de "110V", "127V", "220V" ou "bivolt" escrito na variação,
 * cor ou modelo; produto sem isso não mostra a linha.
 *
 * products.especificacoes (06/12/2026, Mini Power Bank) troca ou acrescenta
 * linhas só na página (rótulo => valor, ex. Marca "KazaKora"), sem mexer no
 * brand/model que vão para os marketplaces. A variação herda a do pai. Marca
 * "Sem Marca"/"Genérico" do cadastro não aparece.
 */
class FichaTecnica
{
    private const ROTULO_DIMENSOES = 'Dimensões da embalagem (C x L x A)';

    private const ROTULO_PESO = 'Peso com embalagem';

    /** @return array<int, array{0: string, 1: string}> pares [rótulo, valor] */
    public static function linhas(Product $produto): array
    {
        $linhas = [];
        $especificacoes = self::especificacoes($produto);
        $marcaCadastro = self::semMarca($produto->brand) ? null : $produto->brand;

        foreach ([['Marca', $marcaCadastro], ['Modelo', $produto->model], ['Cor', $produto->color]] as [$rotulo, $valor]) {
            $valor = $especificacoes[$rotulo] ?? $valor;
            unset($especificacoes[$rotulo]);

            if (filled($valor)) {
                $linhas[] = [$rotulo, trim((string) $valor)];
            }
        }

        // Linhas novas da página (ex. "Material") entram depois de Marca, Modelo e Cor.
        foreach ($especificacoes as $rotulo => $valor) {
            if (! in_array($rotulo, ['Voltagem', self::ROTULO_DIMENSOES, self::ROTULO_PESO], true) && filled($valor)) {
                $linhas[] = [(string) $rotulo, trim((string) $valor)];
                unset($especificacoes[$rotulo]);
            }
        }

        if ($voltagem = $especificacoes['Voltagem'] ?? self::voltagem($produto)) {
            $linhas[] = ['Voltagem', $voltagem];
        }

        $fiscal = self::medidas($produto);

        $comprimento = (float) $fiscal?->profundidade_cm;
        $largura = (float) $fiscal?->largura_cm;
        $altura = (float) $fiscal?->altura_cm;

        if (filled($especificacoes[self::ROTULO_DIMENSOES] ?? null)) {
            $linhas[] = [self::ROTULO_DIMENSOES, trim((string) $especificacoes[self::ROTULO_DIMENSOES])];
        } elseif ($comprimento > 0 && $largura > 0 && $altura > 0) {
            $linhas[] = [
                self::ROTULO_DIMENSOES,
                self::numero($comprimento).' x '.self::numero($largura).' x '.self::numero($altura).' cm',
            ];
        }

        $peso = (float) $fiscal?->peso_bruto;

        if (filled($especificacoes[self::ROTULO_PESO] ?? null)) {
            $linhas[] = [self::ROTULO_PESO, trim((string) $especificacoes[self::ROTULO_PESO])];
        } elseif ($peso > 0) {
            $linhas[] = [self::ROTULO_PESO, $peso < 1 ? self::numero($peso * 1000).' g' : self::numero($peso).' kg'];
        }

        return $linhas;
    }

    /**
     * Mostra a sanfona "Especificações" na página? Só quando o produto (ou o
     * pai, na variação) tem products.especificacoes preenchida: liga produto
     * a produto, sem mudar as outras páginas.
     */
    public static function naPagina(Product $produto): bool
    {
        return self::especificacoes($produto) !== [];
    }

    /**
     * Marca para o JSON-LD do produto: a da página, depois a do cadastro
     * (menos "Sem Marca"); null quando não há nenhuma.
     */
    public static function marca(Product $produto): ?string
    {
        $marca = self::especificacoes($produto)['Marca'] ?? (self::semMarca($produto->brand) ? null : $produto->brand);

        return filled($marca) ? trim((string) $marca) : null;
    }

    /** @return array<string, string> a do pai por baixo, a da variação por cima */
    private static function especificacoes(Product $produto): array
    {
        $proprias = is_array($produto->especificacoes) ? $produto->especificacoes : [];
        $doPai = $produto->parent_product_id && is_array($produto->parent?->especificacoes) ? $produto->parent->especificacoes : [];

        return array_filter([...$doPai, ...$proprias], fn ($valor) => filled($valor));
    }

    private static function semMarca(mixed $marca): bool
    {
        return ! filled($marca)
            || in_array(mb_strtolower(trim((string) $marca)), ['sem marca', 'genérico', 'generico', 'genérica', 'generica'], true);
    }

    /**
     * Medidas da embalagem para o fim da descrição (pedido 2026-10-25, no
     * lugar da tabela Informação adicional): "28C x 8L x 23A CM".
     */
    public static function dimensoesEmbalagem(Product $produto): ?string
    {
        $medidas = self::medidasEmbalagem($produto);

        return $medidas === null
            ? null
            : $medidas['comprimento'].'C x '.$medidas['largura'].'L x '.$medidas['altura'].'A CM';
    }

    /**
     * As mesmas medidas separadas, para a página montar o quadro com
     * comprimento, largura e altura (pedido 2026-11-17: o texto corrido
     * "3C x 25L x 25A CM" ficava feio).
     *
     * @return array{comprimento: string, largura: string, altura: string}|null
     */
    public static function medidasEmbalagem(Product $produto): ?array
    {
        $fiscal = self::medidas($produto);

        $comprimento = (float) $fiscal?->profundidade_cm;
        $largura = (float) $fiscal?->largura_cm;
        $altura = (float) $fiscal?->altura_cm;

        if ($comprimento <= 0 || $largura <= 0 || $altura <= 0) {
            return null;
        }

        return [
            'comprimento' => self::numero($comprimento),
            'largura' => self::numero($largura),
            'altura' => self::numero($altura),
        ];
    }

    public static function voltagem(Product $produto): ?string
    {
        foreach ([$produto->variation, $produto->color, $produto->model] as $texto) {
            if (! filled($texto)) {
                continue;
            }

            if (preg_match('/\bbi-?volt\b/i', (string) $texto)) {
                return 'Bivolt';
            }

            if (preg_match('/(?<![\d,.])(110|127|220)\s*v(?:olts?)?\b/i', (string) $texto, $achado)) {
                return $achado[1].'V';
            }
        }

        return null;
    }

    private static function medidas(Product $produto): ?ProductFiscalData
    {
        $proprio = $produto->fiscalData;

        if ($proprio && ($proprio->peso_bruto > 0 || $proprio->altura_cm > 0)) {
            return $proprio;
        }

        return $produto->parent_product_id ? $produto->parent?->fiscalData ?? $proprio : $proprio;
    }

    private static function numero(float $valor): string
    {
        return rtrim(rtrim(number_format($valor, 2, ',', ''), '0'), ',');
    }
}
