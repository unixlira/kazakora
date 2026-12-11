<?php

namespace App\Modules\Checkout\Support;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Coupon;
use App\Modules\Checkout\Models\FreteCategoriaPacote;
use App\Modules\Checkout\Services\CorreiosTabelaPorEstado;
use App\Modules\Fiscal\Models\Company;
use App\Services\Correios\CorreiosTokenService;
use App\Services\MelhorEnvio\CotacaoMelhorEnvio;
use App\Support\FreteProvedor;
use App\Support\SiteAtual;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Frete embutido no preço (pedido do Lira em 2026-10-12, config/frete_embutido.php).
 *
 * Nas telas da loja (middleware AtivarFreteEmbutido) o final_price do produto
 * já vem com o frete do mais barato entre PAC e SEDEX do contrato para a
 * região do cliente; o carrinho, o pedido e a NF-e saem por esse preço e a
 * entrega aparece como grátis. Fora da loja (admin, marketplaces, filas) o
 * preço continua o de cadastro: o serviço fica desligado.
 *
 * Preço por destino e faixa de peso, cotado na API dos Correios uma vez por
 * CEP e guardado por 24 h (11 faixas x PAC/SEDEX, em lotes de 5).
 *
 * Tabela por localidade (pedido 2026-10-25, TabelaFreteLocalidades): produto
 * com categoria de tamanho (Pequeno, Médio, Grande, Extra Grande) usa o
 * PAC/SEDEX salvo no banco para a localidade do CEP, sem chamar os Correios.
 * As regras por lugar valem por cima dele do mesmo jeito.
 *
 * Regras por lugar (pedido 2026-10-24, RegrasDeFrete): onde houver regra
 * para a cidade, UF ou faixa de CEP do cliente, o frete embutido segue a
 * regra (valor fixo, acréscimo, desconto ou teto sobre os Correios). O custo
 * real da caixa (custo) continua o dos Correios: a loja paga a diferença.
 * A regra pode ser só de uma categoria de tamanho do pacote (Pequena, Média,
 * Grande, Extra Grande; FreteCategoriaPacote).
 *
 * Trava do frete (pedido 2026-10-24, TravaDeFrete): o frete que o visitante
 * viu ao calcular pelo CEP fica guardado pelo IP e pela hash do aparelho e,
 * enquanto valer, não sobe para ele.
 */
class FreteEmbutido
{
    public const PAC = '03298';

    public const SEDEX = '03220';

    /** shipping_carrier_name do pedido com TURBO (ContributionMargin abate do frete). */
    public const TURBO = 'SEDEX (TURBO)';

    private bool $ligado = false;

    private ?string $cepForcado = null;

    /** paraProdutoNoDestino(): frete do CEP atual, sem o preço fixo da navegação. */
    private bool $ignorarFixo = false;

    /** Estado em que o cliente navegou no FerraKora/Beauty Kora, mandado pelo site (usarUfDaNavegacao). */
    private ?string $ufNavegacaoInformada = null;

    /** @var array<string, ?array> tabela por CEP, nesta requisição */
    private array $tabelas = [];

    /** @var array<int, array{0: int, 1: float}>|null peso tarifável (g) e maior lado (cm) por produto */
    private ?array $pacotes = null;

    private ?array $destino = null;

    /** @var array<int, string>|null categoria de frete por produto (pais das variações) */
    private ?array $categorias = null;

    private const CACHE_CATEGORIAS = 'frete-embutido:categorias';

    /** @var list<array>|null regras de frete que valem para o destino atual */
    private ?array $regras = null;

    /** @var array<int, array{sku: ?string, cost_price: mixed}> sku e custo por produto, lidos do banco (dadoDoProduto) */
    private array $dadosDoBanco = [];

    public function __construct(private readonly Request $request)
    {
    }

    public function ligar(): void
    {
        $this->ligado = (bool) config('frete_embutido.ativo', true);
    }

    public function desligar(): void
    {
        $this->ligado = false;
    }

    public function ligado(): bool
    {
        return $this->ligado;
    }

    /**
     * Checkout do FerraKora e do Beauty Kora (preço único, 26/11/2026): o site
     * devolve o estado em que o cliente viu os preços (uf_navegacao do resumo),
     * porque o pedido chega pelo endereço do site, sem a região do IP.
     */
    public function usarUfDaNavegacao(?string $uf): void
    {
        $uf = strtoupper(trim((string) $uf));
        $this->ufNavegacaoInformada = isset(CorreiosTabelaPorEstado::CAPITAIS[$uf]) ? $uf : null;
    }

    /** CEP do endereço de entrega do checkout: vale acima de cookie e IP. */
    public function usarCep(?string $cep): void
    {
        $cep = self::digitos($cep);
        $this->cepForcado = strlen($cep) === 8 ? $cep : null;
        $this->destino = null;
        $this->regras = null;
    }

    /**
     * Região do cliente: CEP do checkout → CEP digitado (sessão/cookie) → estado
     * pelo IP (Cloudflare) → nenhuma.
     *
     * @return array{cep: ?string, uf: ?string, origem: ?string}
     */
    public function destino(): array
    {
        if ($this->destino !== null) {
            return $this->destino;
        }

        if ($this->cepForcado) {
            return $this->destino = ['cep' => $this->cepForcado, 'uf' => null, 'origem' => 'cep'];
        }

        $cep = self::digitos($this->request->hasSession() ? $this->request->session()->get('frete_embutido.cep') : null)
            ?: self::digitos($this->request->cookie((string) config('frete_embutido.cookie')));
        if (strlen($cep) === 8) {
            return $this->destino = ['cep' => $cep, 'uf' => null, 'origem' => 'cep'];
        }

        $uf = $this->ufPeloIp();
        if ($uf) {
            return $this->destino = ['cep' => CorreiosTabelaPorEstado::CAPITAIS[$uf][3], 'uf' => $uf, 'origem' => 'ip'];
        }

        return $this->destino = ['cep' => null, 'uf' => null, 'origem' => null];
    }

    /**
     * Estado da região em que o cliente navega (CEP digitado antes do checkout
     * ou IP). Chamar ANTES de usarCep(): o CEP da entrega vale acima dos dois.
     */
    public function ufDaNavegacao(): ?string
    {
        if ($this->ufNavegacaoInformada) {
            return $this->ufNavegacaoInformada;
        }

        $destino = $this->destino();

        return $destino['uf'] ?? CepUf::porCep($destino['cep'] ?? null);
    }

    /**
     * Estado pelo IP: cabeçalhos "visitor location" da Cloudflare (precisa da
     * regra "Add visitor location headers" ligada no painel). Fora do
     * kazakora.com, ?simular_uf=CE na URL testa sem Cloudflare (o homolog
     * roda com APP_ENV=production, então a regra é pelo domínio).
     */
    private function ufPeloIp(): ?string
    {
        if (parse_url((string) config('app.url'), PHP_URL_HOST) !== 'kazakora.com') {
            $simulada = strtoupper((string) ($this->request->query('simular_uf') ?? ($this->request->hasSession() ? $this->request->session()->get('frete_embutido.simular_uf') : '')));
            if (isset(CorreiosTabelaPorEstado::CAPITAIS[$simulada])) {
                if ($this->request->hasSession()) {
                    $this->request->session()->put('frete_embutido.simular_uf', $simulada);
                }

                return $simulada;
            }
        }

        if (strtoupper((string) $this->request->header('CF-IPCountry')) !== 'BR') {
            return null;
        }

        $uf = strtoupper((string) $this->request->header('CF-Region-Code'));

        return isset(CorreiosTabelaPorEstado::CAPITAIS[$uf]) ? $uf : null;
    }

    /** Valor somado ao preço do produto (0 com o serviço desligado). */
    public function acrescimo(Product $product): float
    {
        return $this->ligado ? $this->paraProduto($product)['embutido'] : 0.0;
    }

    /**
     * Frete de 1 unidade para o destino atual.
     *
     * @return array{embutido: float, servico: string, prazo: ?int, pac: float, sedex: float, prazo_pac: ?int, prazo_sedex: ?int, estimado: bool, correios?: float, regra?: string}
     */
    public function paraProduto(Product $product): array
    {
        $frete = $this->freteDoProduto($product);

        if ($this->semFreteEmbutido($product)) {
            return [...$frete, 'correios' => $frete['correios'] ?? $frete['embutido'], 'embutido' => 0.0];
        }

        $fixo = $this->fixoNaNavegacao($product, $frete);
        if (empty($fixo['fixo'])) {
            $final = $this->comPiso($product, $this->comTeto($product, $frete));
            $this->lembrarVisto($product, $final['embutido']);

            return $final;
        }

        // Preço que o cliente viu (pedido do Lira 2026-11-24): com o CEP de outra
        // região o frete no preço fica o da 1ª tela, já com teto e piso, nunca
        // recalculado pelo frete do CEP novo. O que faltar vira a linha "Frete"
        // do checkout (diferenca em entregaDoCarrinho()).
        $visto = $this->request->hasSession() ? $this->request->session()->get('frete_embutido.visto.'.$product->id) : null;
        if ($visto !== null) {
            return [...$fixo, 'embutido' => (float) $visto];
        }

        // Sessão de antes do "visto": teto e piso pela conta da região da 1ª tela.
        $conta = $this->comPiso($product, $this->comTeto($product, [...$fixo, 'correios' => $fixo['embutido']]));

        return [...$conta, 'correios' => $fixo['correios'], 'fixo' => true];
    }

    /**
     * Frete de 1 unidade como se o cliente tivesse navegado do destino atual
     * (mesmas regras, teto e piso), sem o preço fixo da navegação: é o frete
     * que o CEP de entrega pede (base da diferença cobrada no checkout).
     */
    public function paraProdutoNoDestino(Product $product): array
    {
        $antes = $this->ignorarFixo;
        $this->ignorarFixo = true;
        try {
            return $this->paraProduto($product);
        } finally {
            $this->ignorarFixo = $antes;
        }
    }

    /**
     * Frete do carrinho no CEP de entrega (pedido do Lira 2026-11-24), conta
     * única da cotação do checkout e do fechamento do pedido:
     * - embutido_fixo: frete que o cliente já paga no preço dos itens (o da
     *   região em que navegou, menos o desconto da caixa única);
     * - pac_real: frete que o CEP de entrega pede pelo mesmo carrinho;
     * - diferenca: o que passa do embutido (0 = frete grátis, sem aviso).
     *
     * @return array{embutido_fixo: float, pac_real: float, diferenca: float}
     */
    public function diferencaDoCarrinho(Collection $itens): array
    {
        if (! $this->ligado || $itens->isEmpty()) {
            return ['embutido_fixo' => 0.0, 'pac_real' => 0.0, 'diferenca' => 0.0];
        }

        $entrega = $this->entregaDoCarrinho($itens);

        return [
            'embutido_fixo' => (float) ($entrega['embutido'] ?? 0),
            'pac_real' => (float) ($entrega['pac_real'] ?? $entrega['embutido'] ?? 0),
            'diferenca' => (float) ($entrega['diferenca'] ?? 0),
        ];
    }

    /**
     * Entrega Expressa por SEDEX (o antigo TURBO) com o preço fixo da
     * navegação: cobra o SEDEX menos o frete que já está no preço. O TURBO de
     * entregaDoCarrinho() é o SEDEX menos o frete do destino; somando a
     * diferença (destino − embutido, negativa quando o embutido passa) fica
     * SEDEX − embutido. Sem preço fixo, o mesmo TURBO de sempre.
     *
     * @param  array{embutido?: float, pac_real?: float, turbo: ?array}  $entrega  entregaDoCarrinho()
     */
    public static function expressaPeloEmbutido(array $entrega, ?array $turbo = null): ?array
    {
        $turbo ??= $entrega['turbo'] ?? null;
        if (! $turbo) {
            return null;
        }

        $ajuste = (float) ($entrega['pac_real'] ?? $entrega['embutido'] ?? 0) - (float) ($entrega['embutido'] ?? 0);

        return [...$turbo, 'preco' => round(max(0.0, (float) $turbo['preco'] + $ajuste), 2)];
    }

    /**
     * Teto do frete somado ao preço (pedido do Lira em 2026-11-10: "fretes
     * altos em lugares mais longe"; no mesmo dia, "aplica em todos os
     * produtos", bike e árvore incluídas). Com o Melhor Envio a parafusadeira
     * somava R$ 19 em SP e R$ 49 no Norte. Acima do teto a loja paga a
     * diferença (o custo real fica em "correios"), MAS só até onde sobra a
     * margem mínima: ACHADO REAL 2026-11-10, com o teto puro 18 produtos
     * baratos davam prejuízo no Norte (bomba de ar de R$ 44,56 no AM perdia
     * R$ 18,52). Produto sem custo cadastrado não ganha teto.
     */
    private function comTeto(Product $product, array $frete): array
    {
        $teto = (float) config('frete_embutido.teto_embutido', 0);
        if ($teto <= 0 || $frete['embutido'] <= $teto) {
            return $frete;
        }

        if (in_array($this->categoria($product), (array) config('frete_embutido.teto_fora', []), true)) {
            return $frete;
        }

        $absorver = min($frete['embutido'] - $teto, $this->folgaParaAbsorver($product, $frete));
        if ($absorver < 0.01) {
            return $frete;
        }

        return [...$frete, 'correios' => $frete['correios'] ?? $frete['embutido'], 'embutido' => round($frete['embutido'] - $absorver, 2), 'teto' => true];
    }

    /**
     * Piso de margem (pedido do Lira em 2026-11-10, "aumenta a margem nessas
     * regiões, pois temos que vender"): onde o frete real deixa a venda no
     * prejuízo (cerca de 30 produtos baratos em estados longe, ex. bomba de ar
     * de R$ 60,49 no AM perdia R$ 4,55), o frete somado sobe até sobrar a
     * margem mínima. Só onde daria prejuízo: produto com lucro, mesmo abaixo
     * de 10%, não muda. Produto sem custo cadastrado fica como está.
     */
    private function comPiso(Product $product, array $frete): array
    {
        if (! config('frete_embutido.piso_margem', true)) {
            return $frete;
        }

        $conta = $this->contaDaMargem($product, $frete);
        if ($conta === null || $conta['preco'] >= $conta['minimo_sem_lucro']) {
            return $frete;
        }

        $novo = ceil(($conta['minimo'] - $conta['base']) * 100) / 100;

        return [...$frete, 'correios' => $frete['correios'] ?? $frete['embutido'], 'embutido' => max($frete['embutido'], $novo), 'piso' => true];
    }

    /** @var array<int, ?float> custo do produto pai, por id */
    private array $custosDosPais = [];

    /**
     * Quanto do frete a loja pode pagar mantendo a margem mínima
     * (frete_embutido.teto_margem_minima, % do preço).
     */
    private function folgaParaAbsorver(Product $product, array $frete): float
    {
        $conta = $this->contaDaMargem($product, $frete);

        return $conta === null ? 0.0 : max(0.0, round($conta['preco'] - $conta['minimo'], 2));
    }

    /**
     * Preço sem frete (base), preço com o frete somado, e os preços que deixam
     * margem zero e a margem mínima. Margem = preço × (1 − imposto − taxa do
     * pagamento) − custo − frete real − insumos. null: produto sem custo.
     *
     * @return array{base: float, preco: float, minimo: float, minimo_sem_lucro: float}|null
     */
    private function contaDaMargem(Product $product, array $frete): ?array
    {
        $custo = (float) ($this->dadoDoProduto($product, 'cost_price') ?: 0);
        if ($custo <= 0 && $product->parent_product_id) {
            $pai = $product->parent_product_id;
            $this->custosDosPais[$pai] ??= Product::query()->whereKey($pai)->value('cost_price');
            $custo = (float) ($this->custosDosPais[$pai] ?? 0);
        }
        if ($custo <= 0) {
            return null;
        }

        $promocional = $product->precoPromocional();
        $base = $promocional !== null ? min($product->precoSemOferta(), $promocional) : $product->precoSemOferta();
        $gastos = $custo + (float) ($frete['correios'] ?? $frete['embutido']) + (float) config('frete_embutido.teto_insumos', 2);
        $taxas = ((float) config('loja.simples.aliquota', 4.5) + (float) config('frete_embutido.teto_taxa_pagamento', 5)) / 100;

        // Cupom só deste produto valendo agora (BLACKFRIDAY30 do massageador, 2026-11-12):
        // a conta é feita no preço que o cliente paga com o cupom, e a margem mínima
        // passa a ser a do cupom (0 = só não dar prejuízo).
        $cupom = $promocional === null ? $this->cupomDoProduto($product) : 0.0;
        $fator = 1 - $cupom / 100;
        $margem = $cupom > 0
            ? (float) config('frete_embutido.piso_margem_com_cupom', 0)
            : (float) config('frete_embutido.teto_margem_minima', 10);
        $fatia = 1 - $taxas - $margem / 100;
        if ($fatia <= 0 || $taxas >= 1 || $fator <= 0) {
            return null;
        }

        return ['base' => $base, 'preco' => $base + $frete['embutido'], 'minimo' => $gastos / ($fator * $fatia), 'minimo_sem_lucro' => $gastos / ($fator * (1 - $taxas))];
    }

    /** @var array<int, float>|null maior % de cupom ativo por id de produto (cupons só de produtos escolhidos) */
    private ?array $cuponsDosProdutos = null;

    public const CACHE_CUPONS = 'frete-embutido:cupons-produto';

    /**
     * Maior desconto (%) de cupom ativo agora, de produtos escolhidos, que vale
     * para este produto no site atual. Cupom do carrinho todo não entra: ele
     * não é anunciado por produto.
     */
    private function cupomDoProduto(Product $product): float
    {
        if ($this->cuponsDosProdutos === null) {
            // Só os dados do cupom no cache (vale para todos os sites); o filtro do site é aqui.
            $cupons = rescue(fn () => Cache::remember(self::CACHE_CUPONS, now()->addMinutes(5), fn () => Coupon::query()
                ->where('is_active', true)
                ->where('discount_type', Coupon::TYPE_PERCENTAGE)
                ->whereNotNull('produtos')
                ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
                ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>=', now()))
                ->get()
                ->map(fn (Coupon $c) => ['produtos' => array_map('intval', (array) $c->produtos), 'pct' => (float) $c->discount_value, 'so_kazakora' => (bool) $c->so_kazakora])
                ->all()), [], false);

            $this->cuponsDosProdutos = [];
            foreach ((array) $cupons as $c) {
                if ($c['so_kazakora'] && $this->site() !== SiteAtual::KAZAKORA) {
                    continue;
                }
                foreach ($c['produtos'] as $id) {
                    $this->cuponsDosProdutos[$id] = max($this->cuponsDosProdutos[$id] ?? 0.0, $c['pct']);
                }
            }
        }

        return (float) ($this->cuponsDosProdutos[(int) $product->id] ?? ($product->parent_product_id ? ($this->cuponsDosProdutos[(int) $product->parent_product_id] ?? 0) : 0));
    }

    /**
     * Preço fixo na navegação (pedido do Lira em 2026-10-25): o frete somado
     * ao produto na primeira tela em que o visitante o viu (pela região dele:
     * CEP digitado ou estado pelo IP) fica guardado na sessão e vale na
     * vitrine, no produto, no carrinho, no checkout e no pagamento, mesmo que
     * o CEP mude depois. O custo real da caixa (correios) continua o do
     * destino atual: a loja paga a diferença.
     */
    private function fixoNaNavegacao(Product $product, array $frete): array
    {
        if (! $this->guardaPrecoFixo()) {
            return $this->fixoDosOutrosSites($product, $frete);
        }

        $chave = 'frete_embutido.fixo.'.$product->id;
        $fixo = $this->request->session()->get($chave);
        if ($fixo === null) {
            $this->request->session()->put($chave, $frete['embutido']);

            return $frete;
        }

        if (abs((float) $fixo - $frete['embutido']) < 0.005) {
            return $frete;
        }

        return [...$frete, 'correios' => $frete['correios'] ?? $frete['embutido'], 'embutido' => (float) $fixo, 'fixo' => true];
    }

    /**
     * Preço único no FerraKora e no Beauty Kora (incidente 26/11/2026): o card
     * mostra o frete da região de quem navega (IP) e o checkout trocava pelo
     * do CEP de entrega, então o mesmo produto subia de R$ 236,52 para
     * R$ 244,15 (CE) ou R$ 247,00 (AM) só no checkout. Como na KazaKora, o
     * item fica com o frete da região da navegação e o que o CEP pedir a
     * mais vira a linha "Frete" (diferenca de entregaDoCarrinho()). Sem a
     * região da navegação (nem IP nem uf_navegacao), fica o do CEP.
     */
    private function fixoDosOutrosSites(Product $product, array $frete): array
    {
        if (! $this->ligado || $this->ignorarFixo || ! $this->cepForcado || ! config('frete_embutido.fixo_na_navegacao', true)
            || $this->site() === SiteAtual::KAZAKORA) {
            return $frete;
        }

        $uf = $this->ufNavegacaoInformada ?? $this->ufPeloIp();
        if (! $uf) {
            return $frete;
        }

        [$cep, $destino, $regras] = [$this->cepForcado, $this->destino, $this->regras];
        $this->cepForcado = null;
        $this->destino = ['cep' => CorreiosTabelaPorEstado::CAPITAIS[$uf][3], 'uf' => $uf, 'origem' => 'ip'];
        $this->regras = null;
        try {
            $navegacao = $this->freteDoProduto($product);
        } finally {
            [$this->cepForcado, $this->destino, $this->regras] = [$cep, $destino, $regras];
        }

        if (abs($navegacao['embutido'] - $frete['embutido']) < 0.005) {
            return $frete;
        }

        return [...$frete, 'correios' => $frete['correios'] ?? $frete['embutido'], 'embutido' => (float) $navegacao['embutido'], 'fixo' => true];
    }

    private function guardaPrecoFixo(): bool
    {
        return $this->ligado && ! $this->ignorarFixo && config('frete_embutido.fixo_na_navegacao', true)
            && $this->site() === SiteAtual::KAZAKORA && $this->request->hasSession();
    }

    /** Frete no preço que o cliente está vendo na região dele (com teto e piso). */
    private function lembrarVisto(Product $product, float $embutido): void
    {
        if ($this->guardaPrecoFixo()) {
            $this->request->session()->put('frete_embutido.visto.'.$product->id, round($embutido, 2));
        }
    }

    /**
     * Produto com preço fixo na tela do KazaKora (frete_embutido.produtos_sem_frete,
     * pedido 2026-10-25): nada somado ao preço; a loja paga o frete da caixa.
     */
    public function semFreteEmbutido(Product $product): bool
    {
        // Kits da escada do Compressor (pedido do Lira 26/11/2026): preço fixo pelo SKU,
        // na KazaKora e nos outros sites (FerraKora), para o "de/por" do cartão ser o mesmo em todo CEP.
        $skus = array_map('strval', (array) config('frete_embutido.skus_preco_fixo', []));
        $sku = $this->dadoDoProduto($product, 'sku');
        if ($skus !== [] && filled($sku) && in_array((string) $sku, $skus, true)) {
            return true;
        }

        $ids = array_map('intval', (array) config('frete_embutido.produtos_sem_frete', []));
        if ($ids === [] || $this->site() !== SiteAtual::KAZAKORA) {
            return false;
        }

        return in_array((int) $product->id, $ids, true)
            || ($product->parent_product_id && in_array((int) $product->parent_product_id, $ids, true));
    }

    /**
     * Preço único em todas as telas (incidente 26/11/2026): o card da vitrine,
     * a busca e as variações carregam o produto só com algumas colunas
     * (Product::scopeForCard, sem sku e sem cost_price). Sem o sku o kit de
     * preço fixo ganhava frete somado só no card (R$ 317,42 na listagem e
     * R$ 297,90 na página) e sem o custo o teto/piso não entrava (R$ 744,01 x
     * R$ 743,89). Campo que não veio na consulta é lido do banco: o preço não
     * depende de quais colunas a tela pediu.
     */
    private function dadoDoProduto(Product $product, string $campo): mixed
    {
        if (array_key_exists($campo, $product->getAttributes()) || ! $product->id) {
            return $product->getAttribute($campo);
        }

        // Uma consulta para o catálogo todo na 1ª falta (a vitrine tem dezenas de cards);
        // produto criado depois disso na mesma requisição é lido sozinho.
        $id = (int) $product->id;
        if ($this->dadosDoBanco === []) {
            $this->dadosDoBanco = DB::table('products')->get(['id', 'sku', 'cost_price'])
                ->mapWithKeys(fn ($l) => [(int) $l->id => ['sku' => $l->sku, 'cost_price' => $l->cost_price]])->all();
        }
        if (! array_key_exists($id, $this->dadosDoBanco)) {
            $linha = DB::table('products')->where('id', $id)->first(['sku', 'cost_price']);
            $this->dadosDoBanco[$id] = ['sku' => $linha?->sku, 'cost_price' => $linha?->cost_price];
        }

        return $this->dadosDoBanco[$id][$campo] ?? null;
    }

    private function freteDoProduto(Product $product): array
    {
        $peso = $this->pesoTarifavel($product);
        $categoria = $this->categoria($product);

        if ($salvo = $this->daTabelaDeLocalidades($product)) {
            return $this->comTrava($product, $this->comRegra($salvo, $peso, $categoria));
        }

        $tabela = $this->tabela($this->destino()['cep']);

        $faixa = $this->faixa($tabela, $peso);

        if (! $faixa) {
            $pac = (float) config('frete_embutido.fallback_pac', 30);
            $sedex = (float) config('frete_embutido.fallback_sedex', 60);

            return $this->comTrava($product, $this->comRegra(['embutido' => $pac, 'servico' => 'pac', 'prazo' => null, 'pac' => $pac, 'sedex' => $sedex, 'prazo_pac' => null, 'prazo_sedex' => null, 'estimado' => true], $peso, $categoria));
        }

        // O mais barato dos dois vai embutido (em SP o SEDEX do contrato sai mais em conta que o PAC).
        $sedexMaisBarato = $faixa['sedex'] <= $faixa['pac'];

        return $this->comTrava($product, $this->comRegra([
            'embutido' => $sedexMaisBarato ? $faixa['sedex'] : $faixa['pac'],
            'servico' => $sedexMaisBarato ? 'sedex' : 'pac',
            'prazo' => $sedexMaisBarato ? $faixa['prazo_sedex'] : $faixa['prazo_pac'],
            'pac' => $faixa['pac'],
            'sedex' => $faixa['sedex'],
            'prazo_pac' => $faixa['prazo_pac'],
            'prazo_sedex' => $faixa['prazo_sedex'],
            'estimado' => false,
        ], $peso, $categoria));
    }

    /**
     * Frete salvo na tabela por localidade (pedido 2026-10-25,
     * TabelaFreteLocalidades): produto que o Lira classificou numa categoria
     * de tamanho e destino já cotado usam o PAC/SEDEX gravado, sem chamar os
     * Correios. Sem classificação ou sem cotação para o CEP, null: segue a
     * cotação por peso.
     */
    private function daTabelaDeLocalidades(Product $product): ?array
    {
        $categoria = $this->categoriaFrete($product);
        $linha = $categoria ? app(TabelaFreteLocalidades::class)->linha($this->destino()['cep'], $categoria) : null;
        if (! $linha) {
            return null;
        }

        // Localidade sem um dos serviços: vale o que tem.
        $pac = $linha['pac'] ?? $linha['sedex'];
        $sedex = $linha['sedex'] ?? $linha['pac'];
        $prazoPac = $linha['pac'] !== null ? $linha['prazo_pac'] : $linha['prazo_sedex'];
        $prazoSedex = $linha['sedex'] !== null ? $linha['prazo_sedex'] : $linha['prazo_pac'];
        $sedexMaisBarato = $sedex <= $pac;

        return [
            'embutido' => $sedexMaisBarato ? $sedex : $pac,
            'servico' => $sedexMaisBarato ? 'sedex' : 'pac',
            'prazo' => $sedexMaisBarato ? $prazoSedex : $prazoPac,
            'pac' => $pac,
            'sedex' => $sedex,
            'prazo_pac' => $prazoPac,
            'prazo_sedex' => $prazoSedex,
            'estimado' => false,
            'tabela' => $categoria,
            // Idade da cotação: TURBO de tabela velha é cotado de novo (conferirTurbo).
            'cotado_em' => $linha['cotado_em'] ?? null,
        ];
    }

    /** Categoria escolhida no produto (a do pai, na variação sem a própria); null = não classificado. */
    public function categoriaFrete(Product $product): ?string
    {
        if ($product->categoria_frete) {
            return $product->categoria_frete;
        }
        if (! $product->parent_product_id) {
            return null;
        }

        $this->categorias ??= Cache::remember(self::CACHE_CATEGORIAS, now()->addMinutes(10), fn () => DB::table('products')
            ->whereNotNull('categoria_frete')->pluck('categoria_frete', 'id')->all());

        return $this->categorias[$product->parent_product_id] ?? null;
    }

    /** Limpa o mapa de categorias depois de classificar produtos. */
    public static function esquecerCategorias(): void
    {
        Cache::forget(self::CACHE_CATEGORIAS);
    }

    /**
     * Aplica a regra de frete do destino (se houver) ao frete de 1 unidade:
     * embutido passa a ser o da regra e correios guarda a cotação original.
     */
    private function comRegra(array $frete, int $peso, ?string $categoria): array
    {
        $regra = RegrasDeFrete::paraPacote($this->regras(), $peso, $categoria);
        if (! $regra) {
            return $frete;
        }

        return [
            ...$frete,
            'correios' => $frete['embutido'],
            'embutido' => RegrasDeFrete::aplicar($regra, $frete['embutido']),
            'prazo' => $regra['prazo_dias'] ?? $frete['prazo'],
            'regra' => $regra['nome'],
        ];
    }

    /**
     * Trava do visitante para o produto e o CEP (TravaDeFrete): o frete nunca
     * sobe acima do que ele já viu. Só com CEP digitado e na loja.
     */
    private function comTrava(Product $product, array $frete): array
    {
        $cep = $this->cepDigitado();
        if (! $cep) {
            return $frete;
        }

        $trava = app(TravaDeFrete::class)->doProduto($this->site(), $cep, (int) $product->id, $product->parent_product_id ? (int) $product->parent_product_id : null);
        if (! $trava || $trava->embutido >= $frete['embutido']) {
            return $frete;
        }

        return [
            ...$frete,
            'correios' => $frete['correios'] ?? $frete['embutido'],
            'embutido' => $trava->embutido,
            'prazo' => $trava->prazo_dias ?? $frete['prazo'],
            'travado' => true,
        ];
    }

    /** CEP que o visitante digitou (produto ou checkout), na loja; null fora dela ou pelo IP. */
    private function cepDigitado(): ?string
    {
        $destino = $this->destino();

        return $this->ligado && $destino['origem'] === 'cep' ? $destino['cep'] : null;
    }

    private function site(): string
    {
        return app(SiteAtual::class)->atual() ?? SiteAtual::KAZAKORA;
    }

    /** Regras de frete do site atual que valem para o destino (memória da requisição). */
    public function regras(): array
    {
        if ($this->regras !== null) {
            return $this->regras;
        }

        $destino = $this->destino();
        // Destino pelo IP é o CEP da capital: só a regra da UF vale, não a da cidade.
        $cep = $destino['origem'] === 'cep' ? $destino['cep'] : null;
        if (! $cep && ! $destino['uf']) {
            return $this->regras = [];
        }

        return $this->regras = app(RegrasDeFrete::class)->paraDestino(
            $this->site(),
            $cep,
            $destino['uf'],
        );
    }

    /**
     * Entrega do carrinho para o destino atual.
     *
     * - prazo da entrega grátis;
     * - desconto_plataforma: com mais de uma unidade, os itens vão numa caixa
     *   só e o frete real (peso somado) sai menor que o frete embutido item a
     *   item; a diferença volta como desconto (pedido 2026-10-12);
     * - turbo: SEDEX da caixa inteira pela diferença, quando chega antes;
     * - servico, custo e peso_g: serviço e frete da caixa que o preço já paga
     *   e o peso tarifável somado (base das outras transportadoras).
     *
     * @param  Collection<int, array{product: Product, quantity: int}>  $itens
     * - embutido: frete que o cliente já paga no preço dos itens (base do
     *   excedente da Entrega Expressa por motoboy, pedido 2026-11-24).
     * - pac_real e diferenca: frete que o CEP de entrega pede pelos mesmos
     *   itens e o quanto ele passa do embutido (preço fixo da navegação,
     *   pedido do Lira 2026-11-24; ver diferencaDoCarrinho()).
     *
     * @return array{prazo: ?int, turbo: ?array{preco: float, prazo: ?int, dias_a_menos: ?int}, estimado: bool, desconto_plataforma: float, servico?: string, custo?: float, peso_g?: int, embutido?: float, pac_real: float, diferenca: float}
     */
    public function entregaDoCarrinho(Collection $itens): array
    {
        $entrega = $this->montarEntrega($itens);
        $duvida = $entrega['turbo_duvida'] ?? null;
        $cotadoEm = $entrega['cotado_em'] ?? null;
        unset($entrega['turbo_duvida'], $entrega['cotado_em']);

        return $this->conferirTurbo($itens, $entrega, $cotadoEm, $duvida);
    }

    /**
     * TURBO pelo preço de verdade (incidente do pedido #5543, 11/12/2026): o
     * cliente paga o serviço que a etiqueta do TURBO vai comprar menos o frete
     * grátis que a loja pagaria (o mais barato), para o pacote real. Vale igual
     * para produto com frete no preço e para o de preço fixo (produtos_sem_frete,
     * em que o grátis sai do bolso da loja).
     *
     * - Tabela por localidade cotada há até frete_embutido.turbo_validade_dias
     *   (ou a cotação por faixa de peso, que é do dia): fica a conta da tabela.
     * - Tabela mais velha que isso, ou sem cotação (valor de segurança): cota o
     *   carrinho ao vivo (TurboAoVivo, mesma escolha da etiqueta).
     * - API fora do ar: nunca cobra menos que o SEDEX de segurança. O cliente paga
     *   o maior entre fallback_sedex e o SEDEX salvo, menos o frete que já está no
     *   preço; acima de turbo_max o TURBO some, como sempre.
     *
     * Sem destino nenhum (nem CEP nem estado pelo IP) fica o valor de segurança
     * de antes; o pedido sempre passa por aqui de novo com o CEP de entrega.
     *
     * @param  ?float  $duvida  TURBO de segurança (montarEntrega)
     */
    private function conferirTurbo(Collection $itens, array $entrega, ?string $cotadoEm, ?float $duvida): array
    {
        $turbo = $entrega['turbo'] ?? null;
        $destino = $this->destino();
        if (! $turbo || ! $destino['cep']) {
            return $entrega;
        }

        $dias = (int) config('frete_embutido.turbo_validade_dias', 3);
        $emDia = $cotadoEm === null || ($dias > 0 && Carbon::parse($cotadoEm)->gte(now()->subDays($dias)));
        if (empty($entrega['estimado']) && $emDia) {
            return $entrega;
        }

        $vivo = app(TurboAoVivo::class)->cotar($itens, $destino['cep'], Company::query()->value('zip'));
        if (! $vivo) {
            $preco = round(max((float) $turbo['preco'], (float) $duvida), 2);

            return [...$entrega, 'turbo' => self::turboAteOTeto([...$turbo, 'preco' => $preco])];
        }

        // O prazo do grátis é o da tabela (o que a loja promete); o do TURBO, o da cotação.
        $prazo = $vivo['prazo_sedex'] ?? $turbo['prazo'];
        $prazoGratis = $vivo['prazo_base'] ?? (isset($turbo['prazo'], $turbo['dias_a_menos']) ? $turbo['prazo'] + $turbo['dias_a_menos'] : null);
        $maisRapido = $prazo === null || $prazoGratis === null || $prazo < $prazoGratis;
        if ($vivo['sedex'] <= $vivo['base'] || ! $maisRapido) {
            return [...$entrega, 'turbo' => null];
        }

        return [...$entrega, 'turbo' => self::turboAteOTeto([
            'preco' => round($vivo['sedex'] - $vivo['base'], 2),
            'prazo' => $prazo,
            'dias_a_menos' => $prazo !== null && $prazoGratis !== null ? $prazoGratis - $prazo : $turbo['dias_a_menos'],
        ])];
    }

    private function montarEntrega(Collection $itens): array
    {
        $embutido = 0.0;
        // Frete que o CEP de entrega pede pelos mesmos itens (sem o preço fixo da navegação).
        $noDestino = 0.0;
        $extraItemAItem = 0.0;
        // TURBO de segurança: o maior entre fallback_sedex e o SEDEX salvo, menos o frete no preço.
        $duvida = 0.0;
        $sedexSeguranca = (float) config('frete_embutido.fallback_sedex', 60);
        $peso = 0;
        $lado = 0.0;
        $unidades = 0;
        $estimado = false;
        $prazosTravados = [];
        $cepDigitado = $this->cepDigitado();
        $fretes = [];

        foreach ($itens as $item) {
            $qtd = (int) $item['quantity'];
            $f = $this->paraProduto($item['product']);
            $destino = empty($f['fixo']) ? $f : $this->paraProdutoNoDestino($item['product']);
            $fretes[] = [$f, $qtd];
            $estimado = $estimado || $f['estimado'];
            $embutido += $f['embutido'] * $qtd;
            $noDestino += $destino['embutido'] * $qtd;
            $extraItemAItem += max(0, $f['sedex'] - ($f['correios'] ?? $f['embutido'])) * $qtd;
            $duvida += max(0, max($sedexSeguranca, (float) $f['sedex']) - (float) $f['embutido']) * $qtd;
            $peso += $this->pesoTarifavel($item['product']) * $qtd;
            $lado = max($lado, $this->maiorLado($item['product']));
            $unidades += $qtd;
            if (! empty($f['travado'])) {
                $prazosTravados[] = $f['prazo'];
            }
            // Frete calculado pelo CEP do visitante: fica travado para ele. É o
            // frete do CEP (sem o preço fixo da navegação): travar o fixo zeraria
            // a diferença cobrada na próxima cotação.
            if ($cepDigitado) {
                app(TravaDeFrete::class)->registrar($this->site(), $cepDigitado, (int) $item['product']->id, $destino);
            }
        }

        if ($itens->isEmpty()) {
            return ['prazo' => null, 'turbo' => null, 'estimado' => false, 'desconto_plataforma' => 0.0, 'servico' => 'pac', 'custo' => 0.0, 'peso_g' => 0, 'embutido' => 0.0, 'pac_real' => 0.0, 'diferenca' => 0.0];
        }

        if (collect($fretes)->every(fn ($par) => isset($par[0]['tabela']))) {
            $cotadoEm = collect($fretes)->map(fn ($par) => $par[0]['cotado_em'] ?? null)->filter()->min();

            return [...self::comDiferenca($this->entregaPelaTabela($fretes, $peso), $noDestino), 'cotado_em' => $cotadoEm, 'turbo_duvida' => $duvida];
        }

        // A caixa inteira (peso somado) na tabela do destino.
        $caixa = $estimado ? null : $this->faixa($this->tabela($this->destino()['cep']), $peso);

        if (! $caixa) {
            // Sem cotação (ou acima de 30 kg): fica o frete item a item, sem
            // desconto. O TURBO continua aparecendo, pelo valor de segurança.
            return self::comDiferenca([
                'prazo' => null,
                'turbo' => self::turboAteOTeto($extraItemAItem > 0 ? ['preco' => round($extraItemAItem, 2), 'prazo' => null, 'dias_a_menos' => null] : null),
                'estimado' => true,
                'desconto_plataforma' => 0.0,
                'servico' => 'pac',
                'custo' => round($embutido, 2),
                'peso_g' => $peso,
                'embutido' => round($embutido, 2),
                'turbo_duvida' => $duvida,
            ], $noDestino);
        }

        $sedexMaisBarato = $caixa['sedex'] <= $caixa['pac'];
        $real = $sedexMaisBarato ? $caixa['sedex'] : $caixa['pac'];
        $prazo = $sedexMaisBarato ? $caixa['prazo_sedex'] : $caixa['prazo_pac'];

        // Regra da cidade/UF: o cliente paga o frete da regra pela caixa inteira
        // (categoria da caixa: peso somado e o maior lado dos itens).
        $regra = RegrasDeFrete::paraPacote($this->regras(), $peso, FreteCategoriaPacote::classificar($peso, $lado));
        $doCliente = $regra ? RegrasDeFrete::aplicar($regra, $real) : $real;
        $prazo = $regra['prazo_dias'] ?? $prazo;
        // Todos os itens travados: vale o prazo que o visitante já viu.
        if ($prazosTravados !== [] && count($prazosTravados) === $itens->count() && ! in_array(null, $prazosTravados, true)) {
            $prazo = max($prazosTravados);
        }

        $turbo = null;
        if (! $sedexMaisBarato && $caixa['prazo_pac'] && $caixa['prazo_sedex'] && $caixa['prazo_sedex'] < $caixa['prazo_pac']) {
            $turbo = [
                'preco' => round($caixa['sedex'] - $caixa['pac'], 2),
                'prazo' => $caixa['prazo_sedex'],
                'dias_a_menos' => $caixa['prazo_pac'] - $caixa['prazo_sedex'],
            ];
        }

        return self::comDiferenca([
            'prazo' => $prazo,
            'turbo' => self::turboAteOTeto($turbo),
            'estimado' => false,
            'desconto_plataforma' => $unidades > 1 ? round(max(0, $embutido - $doCliente), 2) : 0.0,
            // Frete da caixa que o preço já paga (o desconto acima devolve o excesso).
            'servico' => $sedexMaisBarato ? 'sedex' : 'pac',
            'custo' => round($real, 2),
            'peso_g' => $peso,
            'regra' => $regra['nome'] ?? null,
            // Frete que o cliente já paga no preço dos itens (menos o desconto da caixa única).
            'embutido' => round($unidades > 1 ? min($embutido, $doCliente) : $embutido, 2),
        ], $unidades > 1 ? min($noDestino, $doCliente) : $noDestino);
    }

    /**
     * pac_real e diferenca da entrega (pedido do Lira 2026-11-24): o frete que
     * o CEP pede (mesma conta do embutido: item a item × quantidade, caixa
     * única quando cabe) e o quanto ele passa do frete já no preço.
     */
    private static function comDiferenca(array $entrega, float $noDestino): array
    {
        $pacReal = round($noDestino, 2);

        $diferenca = config('frete_embutido.cobrar_diferenca', false)
            ? round(max(0.0, $pacReal - (float) $entrega['embutido']), 2)
            : 0.0;

        return [...$entrega, 'pac_real' => $pacReal, 'diferenca' => $diferenca];
    }

    /**
     * Carrinho todo com frete da tabela por localidade (pedido 2026-10-25):
     * cada item vai na caixa da categoria dele, então o frete é o somado item
     * a item, sem desconto de caixa única e sem chamar os Correios. Prazo = o
     * do item mais demorado; TURBO = SEDEX de todos pela diferença, quando
     * chega antes.
     *
     * @param  list<array{0: array, 1: int}>  $fretes  frete de 1 unidade e quantidade
     */
    private function entregaPelaTabela(array $fretes, int $peso): array
    {
        $custo = 0.0;
        $noPreco = 0.0;
        $extra = 0.0;
        $prazo = null;
        $prazoBase = null;
        $prazoSedex = null;
        $todosSedex = true;

        foreach ($fretes as [$f, $qtd]) {
            $base = $f['correios'] ?? $f['embutido'];
            $custo += $base * $qtd;
            $noPreco += (float) $f['embutido'] * $qtd;
            $extra += max(0, $f['sedex'] - $base) * $qtd;
            $prazo = max($prazo, $f['prazo']);
            $prazoBase = max($prazoBase, $f['servico'] === 'sedex' ? $f['prazo_sedex'] : $f['prazo_pac']);
            $prazoSedex = max($prazoSedex, $f['prazo_sedex']);
            $todosSedex = $todosSedex && $f['servico'] === 'sedex';
        }

        $turbo = $extra > 0 && $prazoSedex && $prazoBase && $prazoSedex < $prazoBase
            ? ['preco' => round($extra, 2), 'prazo' => $prazoSedex, 'dias_a_menos' => $prazoBase - $prazoSedex]
            : null;

        return [
            'prazo' => $prazo,
            'turbo' => self::turboAteOTeto($turbo),
            'estimado' => false,
            'desconto_plataforma' => 0.0,
            'servico' => $todosSedex ? 'sedex' : 'pac',
            'custo' => round($custo, 2),
            'peso_g' => $peso,
            'embutido' => round($noPreco, 2),
            'regra' => collect($fretes)->map(fn ($par) => $par[0]['regra'] ?? null)->filter()->first(),
        ];
    }

    /**
     * TURBO na área FULL (pedido 2026-10-23): mesmo preço (SEDEX pela
     * diferença), sem o "dias antes", que compara com o PAC.
     *
     * @param  array{preco: float, prazo: ?int, dias_a_menos: ?int}|null  $turbo
     */
    public static function turboNoFull(?array $turbo): ?array
    {
        return $turbo ? [...$turbo, 'dias_a_menos' => null] : null;
    }

    /** TURBO acima de frete_embutido.turbo_max some do checkout (pedido 2026-10-12). */
    private static function turboAteOTeto(?array $turbo): ?array
    {
        return $turbo && $turbo['preco'] <= (float) config('frete_embutido.turbo_max', 60) ? $turbo : null;
    }

    /** Linha da tabela que comporta o peso (null = sem tabela ou acima da última faixa). */
    private function faixa(?array $tabela, int $peso): ?array
    {
        foreach ($tabela ?? [] as $limite => $linha) {
            if ($peso <= $limite) {
                return $linha['pac'] !== null && $linha['sedex'] !== null ? $linha : null;
            }
        }

        return null;
    }

    /**
     * Preço e prazo de PAC e SEDEX por faixa de peso para um CEP (null = sem
     * cotação: entra o valor de segurança).
     *
     * @return array<int, array{pac: ?float, sedex: ?float, prazo_pac: ?int, prazo_sedex: ?int}>|null
     */
    public function tabela(?string $cep): ?array
    {
        if (! $cep) {
            return null;
        }

        if (array_key_exists($cep, $this->tabelas)) {
            return $this->tabelas[$cep];
        }

        $origem = self::digitos(Company::query()->value('zip'));
        $chave = 'frete-embutido:'.FreteProvedor::chaveCache().":{$origem}:{$cep}";
        $tabela = Cache::get($chave);

        if ($tabela === null) {
            $tabela = $this->cotar($origem, $cep);
            // Falha da API não fica presa: só guarda o que veio com preço.
            if ($tabela) {
                Cache::put($chave, $tabela, now()->addDay());
            }
        }

        return $this->tabelas[$cep] = $tabela ?: null;
    }

    private function cotar(string $origem, string $cep): ?array
    {
        if (FreteProvedor::melhorEnvio()) {
            return $this->cotarMelhorEnvio($origem, $cep);
        }

        $tokens = app(CorreiosTokenService::class);
        if (strlen($origem) !== 8 || ! $tokens->isConfigured()) {
            return null;
        }

        try {
            $token = $tokens->tokenForPrecoPrazo();
        } catch (Throwable $exception) {
            Log::channel('correios')->warning('frete_embutido.token_failed', ['message' => $exception->getMessage()]);

            return null;
        }

        $faixas = array_map('intval', (array) config('frete_embutido.faixas_g'));
        $precos = [];
        $prazos = [];
        foreach ([self::PAC, self::SEDEX] as $servico) {
            $prazos[] = ['coProduto' => $servico, 'nuRequisicao' => $servico, 'cepOrigem' => $origem, 'cepDestino' => $cep];
            foreach ($faixas as $peso) {
                // Caixa mínima dos Correios: o peso já é o tarifável (real ou cúbico).
                $precos[] = [
                    'coProduto' => $servico, 'nuRequisicao' => "{$servico}-{$peso}", 'cepOrigem' => $origem, 'cepDestino' => $cep,
                    'psObjeto' => (string) $peso, 'tpObjeto' => '2', 'comprimento' => '16', 'largura' => '11', 'altura' => '2',
                ];
            }
        }

        $urlPreco = rtrim((string) config('services.correios.preco_base_url'), '/').'/v1/nacional';
        $urlPrazo = rtrim((string) config('services.correios.prazo_base_url'), '/').'/v1/nacional';

        try {
            $respostas = Http::pool(function (Pool $pool) use ($token, $precos, $prazos, $urlPreco, $urlPrazo) {
                $pedidos = [];
                foreach (array_chunk($precos, 5) as $lote) {
                    $pedidos[] = $pool->withToken($token)->acceptJson()->timeout(15)->post($urlPreco, ['idLote' => (string) Str::uuid(), 'parametrosProduto' => $lote]);
                }
                $pedidos[] = $pool->withToken($token)->acceptJson()->timeout(15)->post($urlPrazo, ['idLote' => (string) Str::uuid(), 'parametrosPrazo' => $prazos]);

                return $pedidos;
            });
        } catch (Throwable $exception) {
            Log::channel('correios')->warning('frete_embutido.request_failed', ['message' => $exception->getMessage()]);

            return null;
        }

        $preco = [];
        $prazo = [];
        foreach ($respostas as $resposta) {
            if (! $resposta instanceof Response || $resposta->failed()) {
                continue;
            }
            foreach ((array) $resposta->json() as $item) {
                if (! is_array($item) || ! isset($item['nuRequisicao'])) {
                    continue;
                }
                if (isset($item['pcFinal']) && empty($item['txErro'])) {
                    $preco[(string) $item['nuRequisicao']] = (float) str_replace(',', '.', (string) $item['pcFinal']);
                }
                if (isset($item['prazoEntrega'])) {
                    $prazo[(string) $item['nuRequisicao']] = (int) $item['prazoEntrega'];
                }
            }
        }

        if ($preco === []) {
            Log::channel('correios')->warning('frete_embutido.sem_preco', ['cep' => $cep]);

            return null;
        }

        $tabela = [];
        foreach ($faixas as $peso) {
            $tabela[$peso] = [
                'pac' => $preco[self::PAC."-{$peso}"] ?? null,
                'sedex' => $preco[self::SEDEX."-{$peso}"] ?? null,
                'prazo_pac' => $prazo[self::PAC] ?? null,
                'prazo_sedex' => $prazo[self::SEDEX] ?? null,
            ];
        }

        return $tabela;
    }

    /**
     * Mesma tabela por faixa de peso pelo Melhor Envio (provedor escolhido em
     * Logística, 2026-11-03): caixa de config frete_embutido.caixa_cm com o
     * peso da faixa; "pac" = serviço mais barato, "sedex" = o mais rápido,
     * de qualquer transportadora da conta. Sem conta válida: null (entra o
     * valor de segurança, como com os Correios fora do ar).
     */
    private function cotarMelhorEnvio(string $origem, string $cep): ?array
    {
        if (strlen($origem) !== 8) {
            return null;
        }

        [$comprimento, $largura, $altura] = (array) config('frete_embutido.caixa_cm', [16, 11, 5]);
        $faixas = array_map('intval', (array) config('frete_embutido.faixas_g'));
        $pacotes = [];
        foreach ($faixas as $peso) {
            $pacotes[(string) $peso] = ['origem' => $origem, 'cep' => $cep, 'peso_g' => $peso, 'comprimento' => $comprimento, 'largura' => $largura, 'altura' => $altura];
        }

        try {
            $cotacoes = app(CotacaoMelhorEnvio::class)->cotar($pacotes);
        } catch (Throwable $exception) {
            Log::channel(config('melhorenvio.log_channel'))->warning('frete_embutido.melhor_envio_falhou', ['message' => $exception->getMessage()]);

            return null;
        }

        $tabela = [];
        foreach ($faixas as $peso) {
            $opcoes = $cotacoes[(string) $peso] ?? null;
            $barata = $opcoes ? CotacaoMelhorEnvio::maisBarata($opcoes) : null;
            $rapida = $opcoes ? CotacaoMelhorEnvio::turbo($opcoes) : null;
            $tabela[$peso] = [
                'pac' => $barata['preco'] ?? null,
                'sedex' => $rapida['preco'] ?? null,
                'prazo_pac' => $barata['prazo'] ?? null,
                'prazo_sedex' => $rapida['prazo'] ?? null,
            ];
        }

        if (! collect($tabela)->contains(fn ($l) => $l['pac'] !== null)) {
            Log::channel(config('melhorenvio.log_channel'))->warning('frete_embutido.melhor_envio_sem_preco', ['cep' => $cep]);

            return null;
        }

        return $tabela;
    }

    /**
     * Peso que os Correios cobram (g): o real, ou o cúbico (C x L x A / 6000 kg)
     * quando ele passa de 5 kg (regra do PAC/SEDEX).
     */
    public function pesoTarifavel(Product $product): int
    {
        return $this->pacoteDoProduto($product)[0] ?? (int) config('frete_embutido.peso_padrao_g', 1000);
    }

    /** Maior lado da caixa do produto (cm); sem medidas = 0. */
    public function maiorLado(Product $product): float
    {
        return $this->pacoteDoProduto($product)[1] ?? 0.0;
    }

    /**
     * Categoria de tamanho do pacote de 1 unidade (FreteCategoriaPacote): a
     * que o Lira escolheu no produto (2026-10-25) ou, sem ela, pelo peso
     * tarifável e pelo maior lado.
     */
    public function categoria(Product $product): ?string
    {
        return $this->categoriaFrete($product)
            ?? FreteCategoriaPacote::classificar($this->pesoTarifavel($product), $this->maiorLado($product));
    }

    /**
     * Peso tarifável e maior lado do produto (ou do pai). Mapa de todos os
     * produtos em cache por 1 h (uma consulta só por requisição).
     *
     * @return array{0: int, 1: float}|null
     */
    private function pacoteDoProduto(Product $product): ?array
    {
        if ($this->pacotes === null) {
            $this->pacotes = Cache::remember('frete-embutido:pacotes', now()->addHour(), fn () => DB::table('product_fiscal_data')
                ->whereNotNull('peso_bruto')->where('peso_bruto', '>', 0)
                ->get(['product_id', 'peso_bruto', 'altura_cm', 'largura_cm', 'profundidade_cm'])
                ->mapWithKeys(function ($f) {
                    $real = (int) round((float) $f->peso_bruto * 1000);
                    $cubico = (int) round((float) $f->altura_cm * (float) $f->largura_cm * (float) $f->profundidade_cm / 6);

                    return [(int) $f->product_id => [
                        $cubico > 5000 ? max($real, $cubico) : $real,
                        (float) max((float) $f->altura_cm, (float) $f->largura_cm, (float) $f->profundidade_cm),
                    ]];
                })->all());
        }

        return $this->pacotes[$product->id]
            ?? ($product->parent_product_id ? ($this->pacotes[$product->parent_product_id] ?? null) : null);
    }

    private static function digitos(mixed $valor): string
    {
        return preg_replace('/\D/', '', (string) $valor) ?? '';
    }
}
