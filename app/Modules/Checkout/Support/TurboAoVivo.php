<?php

namespace App\Modules\Checkout\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Services\CorreiosFreightQuoteService;
use App\Services\Correios\CorreiosPrePostagemService;
use App\Services\MelhorEnvio\CotacaoMelhorEnvio;
use App\Support\FreteProvedor;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cotação ao vivo da Entrega Expressa (TURBO) para o pacote real do carrinho
 * (incidente do pedido #5543, 11/12/2026).
 *
 * O Power Bank (preço fixo, frete grátis pago pela loja) foi para Fortaleza com
 * TURBO a R$ 7,84: a frete_tabela de 09/11 tinha como "sedex" a LATAM Cargo
 * (R$ 27,03), que desde 29/11 não se compra mais (exige agência,
 * CotacaoMelhorEnvio::SERVICOS_EXIGEM_AGENCIA), e a etiqueta saiu pelo Correios
 * SEDEX a R$ 52,37. Os preços das transportadoras não mudaram: a tabela é que
 * estava velha e com um serviço que a loja não consegue comprar.
 *
 * Regra (a mesma dos produtos com e sem frete no preço): o cliente paga o
 * serviço que a etiqueta do TURBO vai comprar menos o frete grátis que a loja
 * pagaria pelo mesmo pacote (o mais barato). As duas pontas saem da MESMA
 * cotação que MelhorEnvioAutoShipping usa na etiqueta (CotacaoMelhorEnvio::turbo
 * e ::maisBarata), com o pacote montado como na etiqueta (peso real somado,
 * caixa empilhada, mínimo 16 x 11 x 2 cm) e o valor dos itens como seguro.
 *
 * Fica em cache por frete_embutido.turbo_cache_minutos (o checkout e o
 * fechamento do pedido cobram o mesmo valor). Falha da API também fica em
 * cache por pouco tempo: quem chama decide o valor de segurança.
 */
class TurboAoVivo
{
    private const FALHA = 'falhou';

    private const FALHA_MINUTOS = 5;

    /** @var array<string, ?array> memória da requisição */
    private array $memoria = [];

    /**
     * @param  Collection<int, array{product: Product, quantity: int}>  $itens
     * @return array{sedex: float, base: float, prazo_sedex: ?int, prazo_base: ?int, servico: ?string}|null null = sem cotação
     */
    public function cotar(Collection $itens, string $cep, ?string $origem): ?array
    {
        $cep = preg_replace('/\D/', '', $cep) ?? '';
        $origem = preg_replace('/\D/', '', (string) $origem) ?? '';
        if (strlen($cep) !== 8 || strlen($origem) !== 8 || $itens->isEmpty()) {
            return null;
        }

        $pacote = $this->pacote($itens);
        $provedor = FreteProvedor::ativo();
        $chave = 'frete-turbo:'.FreteProvedor::chaveCache().":{$provedor}:{$origem}:{$cep}:".md5(json_encode($pacote));

        if (array_key_exists($chave, $this->memoria)) {
            return $this->memoria[$chave];
        }

        $salvo = Cache::get($chave);
        if ($salvo === null) {
            $salvo = $this->cotarNoProvedor($provedor, $origem, $cep, $pacote) ?? self::FALHA;
            Cache::put($chave, $salvo, $salvo === self::FALHA
                ? now()->addMinutes(self::FALHA_MINUTOS)
                : now()->addMinutes(max(1, (int) config('frete_embutido.turbo_cache_minutos', 30))));
        }

        return $this->memoria[$chave] = is_array($salvo) ? $salvo : null;
    }

    /**
     * Pacote do carrinho do jeito da etiqueta (PackageDataResolver): peso real
     * somado, maior altura e largura, comprimentos empilhados. Item sem medida
     * no cadastro fiscal usa a caixa de referência da categoria de tamanho dele
     * (maior que o produto: na dúvida, cota para cima).
     *
     * @param  Collection<int, array{product: Product, quantity: int}>  $itens
     * @return array{peso_g: int, altura: float, largura: float, comprimento: float, valor: float}
     */
    public function pacote(Collection $itens): array
    {
        $produtos = $itens->map(fn ($i) => $i['product']);
        $ids = $produtos->flatMap(fn (Product $p) => array_filter([$p->id, $p->parent_product_id]))->unique()->values();
        $fiscais = DB::table('product_fiscal_data')->whereIn('product_id', $ids)
            ->get(['product_id', 'peso_bruto', 'altura_cm', 'largura_cm', 'profundidade_cm'])->keyBy('product_id');
        $caixas = DB::table('frete_categorias_pacote')->get()->keyBy('chave');
        $frete = app(FreteEmbutido::class);

        $peso = 0;
        $altura = 0.0;
        $largura = 0.0;
        $comprimento = 0.0;
        $valor = 0.0;
        foreach ($itens as $item) {
            $p = $item['product'];
            $qtd = max(1, (int) $item['quantity']);
            $f = $fiscais[$p->id] ?? ($p->parent_product_id ? ($fiscais[$p->parent_product_id] ?? null) : null);

            $gramas = $f && (float) $f->peso_bruto > 0 ? (int) round((float) $f->peso_bruto * 1000) : $frete->pesoTarifavel($p);
            if ($f && (float) $f->altura_cm > 0 && (float) $f->largura_cm > 0 && (float) $f->profundidade_cm > 0) {
                [$a, $l, $c] = [(float) $f->altura_cm, (float) $f->largura_cm, (float) $f->profundidade_cm];
            } else {
                $ref = $caixas[$frete->categoria($p) ?? ''] ?? null;
                [$c, $l, $a] = $ref
                    ? [(float) $ref->ref_comprimento_cm, (float) $ref->ref_largura_cm, (float) $ref->ref_altura_cm]
                    : array_map('floatval', (array) config('frete_embutido.caixa_cm', [16, 11, 5]));
                $gramas = max($gramas, (int) ($ref->ref_peso_g ?? 0));
            }

            $peso += $gramas * $qtd;
            $altura = max($altura, $a);
            $largura = max($largura, $l);
            $comprimento += $c * $qtd;
            $valor += (float) $p->price * $qtd;
        }

        return [
            'peso_g' => max(1, $peso),
            'altura' => (float) ceil(max(2, $altura)),
            'largura' => (float) ceil(max(11, $largura)),
            'comprimento' => (float) ceil(max(16, $comprimento)),
            'valor' => round($valor, 2),
        ];
    }

    private function cotarNoProvedor(string $provedor, string $origem, string $cep, array $pacote): ?array
    {
        try {
            return $provedor === FreteProvedor::MELHOR_ENVIO
                ? $this->melhorEnvio($origem, $cep, $pacote)
                : $this->correios($cep, $pacote);
        } catch (Throwable $e) {
            Log::channel('correios')->warning('frete_turbo.cotacao_falhou', ['provedor' => $provedor, 'cep' => $cep, 'message' => $e->getMessage()]);

            return null;
        }
    }

    /** Mesma escolha da etiqueta: TURBO = CotacaoMelhorEnvio::turbo, grátis = a mais barata. */
    private function melhorEnvio(string $origem, string $cep, array $pacote): ?array
    {
        $opcoes = app(CotacaoMelhorEnvio::class)->cotarUm(['origem' => $origem, 'cep' => $cep, ...$pacote]);
        $rapida = $opcoes ? CotacaoMelhorEnvio::turbo($opcoes) : null;
        $barata = $opcoes ? CotacaoMelhorEnvio::maisBarata($opcoes) : null;
        if (! $rapida || ! $barata) {
            return null;
        }

        return [
            'sedex' => (float) $rapida['preco'],
            'base' => (float) $barata['preco'],
            'prazo_sedex' => isset($rapida['prazo']) ? (int) $rapida['prazo'] : null,
            'prazo_base' => isset($barata['prazo']) ? (int) $barata['prazo'] : null,
            'servico' => $rapida['nome'] ?? null,
        ];
    }

    /** Contrato dos Correios: SEDEX e o mais barato entre PAC e SEDEX (o prazo fica o da tabela). */
    private function correios(string $cep, array $pacote): ?array
    {
        $cotar = fn (string $servico) => app(CorreiosFreightQuoteService::class)->priceFor(
            $servico, $cep, (int) $pacote['peso_g'], '2', $pacote['altura'], $pacote['largura'], $pacote['comprimento'], null,
        );
        $sedex = $cotar(CorreiosPrePostagemService::SERVICO_SEDEX);
        $pac = $cotar(CorreiosPrePostagemService::SERVICO_PAC);
        if (! $sedex || ! $pac) {
            return null;
        }

        return ['sedex' => (float) $sedex, 'base' => (float) min($pac, $sedex), 'prazo_sedex' => null, 'prazo_base' => null, 'servico' => 'Correios SEDEX'];
    }
}
