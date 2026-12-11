<?php

namespace App\Modules\Checkout\Support;

use App\Models\IbgeMunicipio;
use App\Modules\Fiscal\Models\Company;
use App\Services\Correios\CorreiosTokenService;
use App\Services\MelhorEnvio\CotacaoMelhorEnvio;
use App\Support\FreteProvedor;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Tabela de frete própria por localidade (pedido do Lira em 2026-10-25): o
 * site calcula o frete pelo que está salvo no banco, sem depender da API dos
 * Correios na hora da compra.
 *
 * 1. Localidades: API de CEP dos Correios (/cep/v1/localidades, mesma
 *    credencial do Preço/Prazo), por UF. Traz municípios (M), distritos (D)
 *    e povoados (P) com o CEP geral e as faixas de CEP do município. Ex.:
 *    Água Doce do Norte (ES) 29820-000, com os distritos Vila Nelita
 *    29822-000, Santa Luzia do Azul 29823-000, Santo Agostinho 29824-000 e
 *    Governador Lacerda de Aguiar 29826-000. Cidade com CEP por rua não tem
 *    CEP geral: a cotação usa o primeiro CEP da faixa de logradouros (C), não
 *    o início da faixa total (ver cepDoMunicipio). Distrito sem CEP próprio usa o do município.
 * 2. Cotação: para cada CEP de cotação, PAC e SEDEX (preço do contrato e
 *    prazo) das 4 categorias de tamanho (caixa de referência em
 *    frete_categorias_pacote). Categoria que
 *    passa do limite dos Correios não vai para a API: fica com o erro.
 *    Localidades com o mesmo CEP dividem a cotação.
 * 3. Consulta: CEP do cliente → localidade (CEP exato do distrito ou faixa
 *    do município) → linha da categoria do produto.
 *
 * Quem roda: PreencherTabelaFreteJob (fila default), comando
 * frete:tabela-localidades e o agendamento mensal.
 *
 * Provedor (pedido do Lira em 2026-11-03, App\Support\FreteProvedor): a
 * cotação, a consulta e as telas usam só as linhas do provedor conectado
 * (coluna provedor). As localidades continuam vindo da API de CEP dos
 * Correios. No Melhor Envio, "pac" = serviço mais barato e "sedex" = mais
 * rápido, de qualquer transportadora da conta (um pacote por chamada, até
 * 250 chamadas por minuto).
 */
class TabelaFreteLocalidades
{
    public const PAC = '03298';

    public const SEDEX = '03220';

    public const UFS = ['AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG', 'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO'];

    /**
     * Cotação mais velha que isso (dias) volta para a fila: config
     * frete_embutido.tabela_validade_dias, 6 com a cotação semanal (era 25 com
     * a mensal, e a tabela de 09/11 ficou de fora do dia 1º/12, pedido #5543).
     */
    public static function validadeDias(): int
    {
        return max(1, (int) config('frete_embutido.tabela_validade_dias', 6));
    }

    /** Limites do PAC/SEDEX para pacote. */
    private const PESO_MAX_G = 30000;

    private const LADO_MAX_CM = 100;

    private const SOMA_MAX_CM = 200;

    /** A API de Preço/Prazo aceita no máximo 5 itens por lote (PRZ-109). */
    private const LOTE = 5;

    /** Pedidos ao mesmo tempo, para não estourar o limite da API. */
    private const SIMULTANEOS = 8;

    private const VERSAO = 'frete-tabela:versao';

    public function __construct(private readonly CorreiosTokenService $tokens) {}

    // ------------------------------------------------------------------
    // 1. Localidades
    // ------------------------------------------------------------------

    /**
     * Baixa as localidades de uma UF e grava (atualiza as que já existem).
     *
     * @return int quantas localidades vieram
     */
    public function importarUf(string $uf): int
    {
        $uf = strtoupper($uf);
        $token = $this->token();
        $url = rtrim((string) config('services.correios.cep_base_url'), '/').'/v1/localidades';

        $itens = [];
        $pagina = 0;
        do {
            $resposta = Http::withToken($token)->acceptJson()->timeout(60)
                ->retry(2, 3000, throw: false)
                ->get($url, ['uf' => $uf, 'page' => $pagina, 'size' => 1000]);

            if ($resposta->failed()) {
                throw new RuntimeException("API de CEP dos Correios ({$uf}): HTTP {$resposta->status()}");
            }

            $itens = array_merge($itens, array_filter((array) $resposta->json('itens'), 'is_array'));
            $pagina++;
        } while ($pagina < (int) $resposta->json('page.totalPages', 1));

        if ($itens === []) {
            return 0;
        }

        $porNumero = [];
        foreach ($itens as $item) {
            $porNumero[(int) $item['numero']] = $item;
        }

        $agora = now();
        $linhas = [];
        $faixas = [];
        foreach ($porNumero as $numero => $item) {
            $municipio = $this->municipioDe($item, $porNumero);
            $cep = self::cep($item['cep'] ?? null);
            $cepMunicipio = $municipio ? $this->cepDoMunicipio($municipio) : null;

            $linhas[] = [
                'numero_correios' => $numero,
                'uf' => $uf,
                'nome' => (string) $item['localidade'],
                'nome_normalizado' => IbgeMunicipio::normalizar((string) $item['localidade']),
                'tipo' => in_array($item['tipo'] ?? '', ['M', 'D', 'P'], true) ? $item['tipo'] : 'D',
                'municipio_id' => isset($municipio['codigoIbge']) ? (int) $municipio['codigoIbge'] : null,
                'superior_numero' => isset($item['numeroLocalidadeSuperior']) ? (int) $item['numeroLocalidadeSuperior'] : null,
                'municipio_nome' => $municipio['localidade'] ?? null,
                'cep' => $cep,
                'cep_cotacao' => $cep ?? $cepMunicipio,
                'cep_herdado' => $cep === null && $cepMunicipio !== null,
                'created_at' => $agora,
                'updated_at' => $agora,
            ];

            foreach ((array) ($item['faixas'] ?? []) as $f) {
                $inicio = self::cep($f['cepInicial'] ?? null);
                $fim = self::cep($f['cepFinal'] ?? null);
                if ($inicio && $fim) {
                    $faixas[$numero][$inicio.$fim] = ['cep_inicial' => $inicio, 'cep_final' => $fim];
                }
            }
        }

        DB::transaction(function () use ($uf, $linhas, $faixas) {
            foreach (array_chunk($linhas, 500) as $lote) {
                DB::table('frete_localidades')->upsert($lote, ['numero_correios'], [
                    'uf', 'nome', 'nome_normalizado', 'tipo', 'municipio_id', 'superior_numero', 'municipio_nome',
                    'cep', 'cep_cotacao', 'cep_herdado', 'updated_at',
                ]);
            }

            $ids = DB::table('frete_localidades')->where('uf', $uf)->pluck('id', 'numero_correios');
            DB::table('frete_localidade_faixas')->whereIn('frete_localidade_id', $ids->values())->delete();

            $novas = [];
            foreach ($faixas as $numero => $lista) {
                foreach ($lista as $f) {
                    if (isset($ids[$numero])) {
                        $novas[] = ['frete_localidade_id' => $ids[$numero], ...$f];
                    }
                }
            }
            foreach (array_chunk($novas, 500) as $lote) {
                DB::table('frete_localidade_faixas')->insert($lote);
            }
        });

        $this->novaVersao();

        return count($linhas);
    }

    /** Município da localidade: ela mesma (M) ou a superior, subindo até achar um. */
    private function municipioDe(array $item, array $porNumero): ?array
    {
        for ($i = 0; $i < 5 && $item; $i++) {
            if (($item['tipo'] ?? null) === 'M') {
                return $item;
            }
            $item = $porNumero[(int) ($item['numeroLocalidadeSuperior'] ?? 0)] ?? null;
        }

        return null;
    }

    /**
     * CEP geral do município ou, na cidade com CEP por rua, o primeiro CEP da
     * faixa de logradouros (tipoFaixa C). O início da faixa total (T, final
     * 000) não é endereço e às vezes cai em outra tarifa: em 25/10 Cachoeiro
     * de Itapemirim (ES) cotava 29300-000 a R$ 25,94 (interior) e qualquer
     * rua da cidade, 29300-001 em diante, a R$ 22,30. Sem faixa C, fica a T.
     */
    private function cepDoMunicipio(array $municipio): ?string
    {
        if ($cep = self::cep($municipio['cep'] ?? null)) {
            return $cep;
        }

        $faixas = collect((array) ($municipio['faixas'] ?? []))->filter(fn ($f) => self::cep($f['cepInicial'] ?? null));
        $faixa = $faixas->where('tipoFaixa', 'C')->sortBy('cepInicial')->first()
            ?? $faixas->firstWhere('tipoFaixa', 'T')
            ?? $faixas->first();

        return self::cep($faixa['cepInicial'] ?? null);
    }

    // ------------------------------------------------------------------
    // 2. Cotação
    // ------------------------------------------------------------------

    /**
     * CEPs de cotação sem as 4 categorias em dia (origem atual, dentro da
     * validade, com a caixa atual da categoria). $provedor null = o conectado;
     * o Melhor Envio pode ser preenchido com os Correios conectados (pedido
     * do Lira em 2026-11-03: dados de produção sem ativar o Melhor Envio).
     */
    public function cepsPendentes(int $limite, ?string $provedor = null): array
    {
        $provedor ??= FreteProvedor::ativo();
        $origem = $this->origem();
        $categorias = DB::table('frete_categorias_pacote')->whereNotNull('ref_peso_g')->count();
        if (! $origem || $categorias === 0) {
            return [];
        }

        $emDia = DB::table('frete_tabela as t')
            ->join('frete_categorias_pacote as c', 'c.chave', '=', 't.categoria')
            ->whereColumn('t.cep_destino', 'frete_localidades.cep_cotacao')
            ->where('t.cep_origem', $origem)
            ->where('t.provedor', $provedor)
            ->where('t.cotado_em', '>=', now()->subDays(self::validadeDias()))
            ->whereColumn('t.categoria_versao', 'c.versao')
            ->selectRaw('count(*)');

        return DB::table('frete_localidades')
            ->whereNotNull('cep_cotacao')
            ->whereRaw('('.$emDia->toSql().') < ?', [...$emDia->getBindings(), $categorias])
            ->distinct()
            ->orderBy('cep_cotacao')
            ->limit($limite)
            ->pluck('cep_cotacao')
            ->all();
    }

    /** Quantos CEPs de cotação existem e quantos estão em dia. */
    public function contagem(?string $provedor = null): array
    {
        $total = DB::table('frete_localidades')->whereNotNull('cep_cotacao')->distinct()->count('cep_cotacao');

        return ['ceps' => $total, 'pendentes' => count($this->cepsPendentes(1000000, $provedor))];
    }

    /**
     * Cota PAC e SEDEX das categorias para os CEPs e grava em frete_tabela.
     * Item com erro dos Correios (CEP não atendido, medida fora do limite)
     * fica gravado com o erro; falha da API (HTTP) não grava nada e o CEP
     * continua pendente. Lote em que os Correios recusam todas as cotações
     * lança exceção sem gravar (o job tenta de novo e alerta no painel).
     *
     * $provedor null = o conectado em Logística.
     *
     * @param  list<string>  $ceps
     * @return int quantos CEPs ficaram gravados
     */
    public function cotar(array $ceps, ?string $provedor = null): int
    {
        $origem = $this->origem();
        if (! $origem || $ceps === []) {
            return 0;
        }

        if (($provedor ?? FreteProvedor::ativo()) === FreteProvedor::MELHOR_ENVIO) {
            return $this->cotarMelhorEnvio($origem, $ceps);
        }

        $token = $this->token();
        $categorias = DB::table('frete_categorias_pacote')->whereNotNull('ref_peso_g')->orderBy('ordem')->get();

        $precos = [];
        $prazos = [];
        $foraDoLimite = [];
        foreach ($ceps as $cep) {
            foreach ([self::PAC, self::SEDEX] as $servico) {
                $prazos[] = ['coProduto' => $servico, 'nuRequisicao' => "{$cep}-{$servico}", 'cepOrigem' => $origem, 'cepDestino' => $cep];
            }
            foreach ($categorias as $c) {
                if ($motivo = self::foraDoLimite($c)) {
                    $foraDoLimite[$c->chave] = $motivo;

                    continue;
                }
                foreach ([self::PAC, self::SEDEX] as $servico) {
                    $precos[] = [
                        'coProduto' => $servico,
                        'nuRequisicao' => "{$cep}-{$c->chave}-{$servico}",
                        'cepOrigem' => $origem,
                        'cepDestino' => $cep,
                        'psObjeto' => (string) $c->ref_peso_g,
                        'tpObjeto' => '2',
                        // Caixa mínima dos Correios: 16 x 11 x 2 cm.
                        'comprimento' => (string) max(16, (float) $c->ref_comprimento_cm),
                        'largura' => (string) max(11, (float) $c->ref_largura_cm),
                        'altura' => (string) max(2, (float) $c->ref_altura_cm),
                    ];
                }
            }
        }

        $urlPreco = rtrim((string) config('services.correios.preco_base_url'), '/').'/v1/nacional';
        $urlPrazo = rtrim((string) config('services.correios.prazo_base_url'), '/').'/v1/nacional';

        $pedidos = [];
        foreach (array_chunk($precos, self::LOTE) as $lote) {
            $pedidos[] = [$urlPreco, ['idLote' => (string) Str::uuid(), 'parametrosProduto' => $lote]];
        }
        foreach (array_chunk($prazos, self::LOTE) as $lote) {
            $pedidos[] = [$urlPrazo, ['idLote' => (string) Str::uuid(), 'parametrosPrazo' => $lote]];
        }

        // nuRequisicao => [preco?, prazo?, erro?]; requisições sem resposta = CEP fica pendente.
        $dados = [];
        $semResposta = [];
        foreach (array_chunk($pedidos, self::SIMULTANEOS) as $grupo) {
            $respostas = Http::pool(fn (Pool $pool) => array_map(
                fn ($p) => $pool->withToken($token)->acceptJson()->timeout(20)->post($p[0], $p[1]),
                $grupo,
            ));

            foreach ($respostas as $i => $resposta) {
                $itens = $grupo[$i][1]['parametrosProduto'] ?? $grupo[$i][1]['parametrosPrazo'];
                if (! $resposta instanceof Response || $resposta->failed()) {
                    foreach ($itens as $it) {
                        $semResposta[$it['cepDestino']] = true;
                    }
                    Log::channel('correios')->warning('frete_tabela.lote_falhou', [
                        'status' => $resposta instanceof Response ? $resposta->status() : null,
                        'erro' => $resposta instanceof Throwable ? $resposta->getMessage() : null,
                    ]);

                    continue;
                }

                foreach ((array) $resposta->json() as $item) {
                    if (! is_array($item) || ! isset($item['nuRequisicao'])) {
                        continue;
                    }
                    $k = (string) $item['nuRequisicao'];
                    if (isset($item['pcFinal']) && empty($item['txErro'])) {
                        $dados[$k]['preco'] = self::valor($item['pcFinal']);
                    }
                    if (isset($item['prazoEntrega'])) {
                        $dados[$k]['prazo'] = (int) $item['prazoEntrega'];
                    }
                    if (! empty($item['txErro'])) {
                        $dados[$k]['erro'] = Str::limit((string) $item['txErro'], 120, '');
                    }
                }
            }
        }

        // Correios responderam mas recusaram todas as cotações do lote
        // (contrato, credencial, serviço fora do cartão): não grava, para
        // não trocar o preço bom salvo por linhas só com erro.
        $respondidos = array_diff($ceps, array_keys($semResposta));
        if ($precos !== [] && $respondidos !== [] && ! collect($dados)->contains(fn ($d) => isset($d['preco']))) {
            $erro = collect($dados)->pluck('erro')->filter()->first() ?? 'sem preço na resposta';

            throw new RuntimeException('Os Correios recusaram todas as cotações do lote: '.$erro);
        }

        $agora = now();
        $linhas = [];
        $gravados = 0;
        foreach ($ceps as $cep) {
            if (isset($semResposta[$cep])) {
                continue;
            }
            $gravados++;
            $prazoPac = $dados["{$cep}-".self::PAC]['prazo'] ?? null;
            $prazoSedex = $dados["{$cep}-".self::SEDEX]['prazo'] ?? null;

            foreach ($categorias as $c) {
                $pac = $dados["{$cep}-{$c->chave}-".self::PAC] ?? [];
                $sedex = $dados["{$cep}-{$c->chave}-".self::SEDEX] ?? [];
                $erros = array_unique(array_filter([
                    $foraDoLimite[$c->chave] ?? null,
                    isset($pac['erro']) ? "PAC: {$pac['erro']}" : null,
                    isset($sedex['erro']) ? "SEDEX: {$sedex['erro']}" : null,
                ]));

                $linhas[] = [
                    'cep_destino' => $cep,
                    'categoria' => $c->chave,
                    'categoria_versao' => (int) $c->versao,
                    'cep_origem' => $origem,
                    'provedor' => FreteProvedor::CORREIOS,
                    'pac_preco' => $pac['preco'] ?? null,
                    'pac_prazo' => isset($pac['preco']) ? $prazoPac : null,
                    'sedex_preco' => $sedex['preco'] ?? null,
                    'sedex_prazo' => isset($sedex['preco']) ? $prazoSedex : null,
                    'erro' => $erros ? Str::limit(implode(' | ', $erros), 250, '') : null,
                    'cotado_em' => $agora,
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ];
            }
        }

        $this->gravar($linhas);

        if ($semResposta !== [] && $gravados === 0) {
            throw new RuntimeException('A API de Preço/Prazo dos Correios não respondeu.');
        }

        $this->novaVersao();

        return $gravados;
    }

    /**
     * Mesma tabela pelo Melhor Envio: uma cotação por CEP e categoria (a
     * caixa de referência da categoria). "pac" fica com o serviço mais
     * barato e "sedex" com o do TURBO (CotacaoMelhorEnvio::turbo), com o nome da transportadora.
     * CEP sem resposta da API continua pendente; todos sem resposta lança.
     *
     * @param  list<string>  $ceps
     */
    private function cotarMelhorEnvio(string $origem, array $ceps): int
    {
        $categorias = DB::table('frete_categorias_pacote')->whereNotNull('ref_peso_g')->orderBy('ordem')->get();

        $pacotes = [];
        foreach ($ceps as $cep) {
            foreach ($categorias as $c) {
                $pacotes["{$cep}|{$c->chave}"] = [
                    'origem' => $origem, 'cep' => $cep, 'peso_g' => (int) $c->ref_peso_g,
                    'comprimento' => max(16, (float) $c->ref_comprimento_cm),
                    'largura' => max(11, (float) $c->ref_largura_cm),
                    'altura' => max(2, (float) $c->ref_altura_cm),
                ];
            }
        }

        $cotador = app(CotacaoMelhorEnvio::class);
        $cotacoes = $cotador->cotar($pacotes);
        $recusados = array_flip($cotador->cepRecusado);

        // CEP de faixa (XXXXX-001, cidade com CEP por rua: São Paulo, Osasco...)
        // não existe para o Melhor Envio. Tenta outros CEPs (cepsAlternativos)
        // e grava o preço do primeiro aceito no CEP da localidade.
        foreach ($ceps as $cep) {
            if (! $categorias->every(fn ($c) => isset($recusados["{$cep}|{$c->chave}"]))) {
                continue;
            }
            foreach ($this->cepsAlternativos($cep) as $alternativo) {
                $tentativa = [];
                foreach ($categorias as $c) {
                    $tentativa["{$cep}|{$c->chave}"] = ['cep' => $alternativo] + $pacotes["{$cep}|{$c->chave}"];
                }
                $respostas = $cotador->cotar($tentativa);
                if ($cotador->cepRecusado !== [] || in_array(null, $respostas, true)) {
                    continue;
                }
                foreach ($respostas as $chave => $opcoes) {
                    $cotacoes[$chave] = $opcoes;
                    unset($recusados[$chave]);
                }
                break;
            }
        }

        $agora = now();
        $linhas = [];
        $gravados = 0;
        foreach ($ceps as $cep) {
            // CEP que o Melhor Envio não reconhece: grava o frete dos Correios
            // da mesma localidade (é só o preço da vitrine; a etiqueta cota o
            // CEP real do cliente) e a tabela segue em vez de parar nele.
            if ($categorias->every(fn ($c) => isset($recusados["{$cep}|{$c->chave}"]))) {
                $gravados++;
                $correios = DB::table('frete_tabela')->where('cep_destino', $cep)->where('provedor', FreteProvedor::CORREIOS)->get()->keyBy('categoria');
                foreach ($categorias as $c) {
                    $r = $correios[$c->chave] ?? null;
                    $linhas[] = [
                        'cep_destino' => $cep, 'categoria' => $c->chave, 'categoria_versao' => (int) $c->versao,
                        'cep_origem' => $origem, 'provedor' => FreteProvedor::MELHOR_ENVIO,
                        'pac_preco' => $r?->pac_preco, 'pac_prazo' => $r?->pac_prazo, 'pac_servico' => $r ? 'Correios (CEP recusado pelo Melhor Envio)' : null,
                        'sedex_preco' => $r?->sedex_preco, 'sedex_prazo' => $r?->sedex_prazo, 'sedex_servico' => $r ? 'Correios (CEP recusado pelo Melhor Envio)' : null,
                        'erro' => 'CEP recusado pelo Melhor Envio'.($r ? ': preço dos Correios' : ''),
                        'cotado_em' => $agora, 'created_at' => $agora, 'updated_at' => $agora,
                    ];
                }

                continue;
            }
            if ($categorias->contains(fn ($c) => ($cotacoes["{$cep}|{$c->chave}"] ?? null) === null)) {
                continue; // falha da API em alguma categoria: o CEP fica pendente inteiro
            }
            $gravados++;
            foreach ($categorias as $c) {
                $opcoes = $cotacoes["{$cep}|{$c->chave}"];
                $barata = CotacaoMelhorEnvio::maisBarata($opcoes);
                $rapida = CotacaoMelhorEnvio::turbo($opcoes);

                $linhas[] = [
                    'cep_destino' => $cep,
                    'categoria' => $c->chave,
                    'categoria_versao' => (int) $c->versao,
                    'cep_origem' => $origem,
                    'provedor' => FreteProvedor::MELHOR_ENVIO,
                    'pac_preco' => $barata['preco'] ?? null,
                    'pac_prazo' => $barata['prazo'] ?? null,
                    'pac_servico' => isset($barata['nome']) ? Str::limit($barata['nome'], 80, '') : null,
                    'sedex_preco' => $rapida['preco'] ?? null,
                    'sedex_prazo' => $rapida['prazo'] ?? null,
                    'sedex_servico' => isset($rapida['nome']) ? Str::limit($rapida['nome'], 80, '') : null,
                    'erro' => $opcoes === [] ? 'Nenhuma transportadora do Melhor Envio atende' : null,
                    'cotado_em' => $agora,
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ];
            }
        }

        if ($gravados === 0) {
            throw new RuntimeException('A API do Melhor Envio não respondeu.');
        }

        $this->gravar($linhas);
        $this->novaVersao();

        return $gravados;
    }

    /** Até quantos CEPs alternativos tentar por CEP recusado (cada um = 1 cotação por categoria). */
    private const ALTERNATIVOS_MAX = 8;

    /**
     * CEPs para cotar no lugar de um que o Melhor Envio recusa, na ordem:
     * 1. padrões da mesma faixa (cepsReaisDaFaixa, até 4);
     * 2. o CEP da sede do município, para distrito e povoado (ACHADO REAL
     *    09/11: Serrinha do Rosário 97844-700 recusado, Rolador 97843-000 aceito);
     * 3. CEPs de rua reais do município pelo ViaCEP, primeiro os de dentro
     *    da faixa (ACHADO REAL 09/11: BH 30000-001 e todos os padrões
     *    30010-000, 30020-000... recusados; 31744-805 e 30660-250, do
     *    ViaCEP, aceitos).
     *
     * @return list<string>
     */
    public function cepsAlternativos(string $cep): array
    {
        $candidatos = array_slice($this->cepsReaisDaFaixa($cep), 0, 4);

        $localidades = DB::table('frete_localidades')->where('cep_cotacao', $cep)->get();
        $sede = DB::table('frete_localidades')->where('tipo', 'M')
            ->whereIn('municipio_id', $localidades->pluck('municipio_id')->filter()->unique())
            ->whereNotNull('cep_cotacao')
            ->pluck('cep_cotacao');
        array_push($candidatos, ...$sede->all());

        $municipio = $localidades->first(fn ($l) => $l->municipio_nome);
        if ($municipio) {
            $faixas = DB::table('frete_localidade_faixas')->whereIn('frete_localidade_id', $localidades->pluck('id'))->get();
            $naFaixa = fn (string $c) => $faixas->contains(fn ($f) => (int) $c >= (int) $f->cep_inicial && (int) $c <= (int) $f->cep_final);
            $deRua = collect($this->cepsDeRua($municipio->uf, $municipio->municipio_nome))
                ->sortBy(fn ($c) => $naFaixa($c) ? 0 : 1)
                ->take(3);
            array_push($candidatos, ...$deRua->all());
        }

        return array_slice(array_values(array_unique(array_filter($candidatos, fn ($c) => $c && $c !== $cep))), 0, self::ALTERNATIVOS_MAX);
    }

    /**
     * CEPs de logradouro do município no ViaCEP (busca por "Rua"). Vazio se
     * o ViaCEP falhar ou a cidade tiver CEP único.
     *
     * @return list<string>
     */
    private function cepsDeRua(string $uf, string $municipio): array
    {
        if (mb_strlen($municipio) < 3) {
            return [];
        }

        $resposta = rescue(fn () => Http::acceptJson()->timeout(8)->connectTimeout(4)
            ->get('https://viacep.com.br/ws/'.rawurlencode($uf).'/'.rawurlencode($municipio).'/Rua/json/'), null, false);

        if (! $resposta instanceof Response || $resposta->failed() || ! is_array($resposta->json())) {
            return [];
        }

        return collect($resposta->json())
            ->filter(fn ($i) => is_array($i) && empty($i['erro']))
            ->map(fn ($i) => self::cep($i['cep'] ?? null))
            ->filter()->unique()->values()->all();
    }

    /** CEPs de cotação que o Melhor Envio recusou e ficaram com o preço dos Correios. */
    public function cepsRecusadosMelhorEnvio(): array
    {
        return DB::table('frete_tabela')
            ->where('provedor', FreteProvedor::MELHOR_ENVIO)
            ->where('erro', 'like', 'CEP recusado pelo Melhor Envio%')
            ->distinct()->orderBy('cep_destino')
            ->pluck('cep_destino')->all();
    }

    /**
     * CEPs reais candidatos dentro da faixa da localidade do CEP de cotação,
     * do mais provável ao menos (padrões que o Melhor Envio aceitou em
     * 09/11: 01010-000 em São Paulo, 06010-000 em Osasco, 06410-000 em Barueri).
     *
     * @return list<string>
     */
    public function cepsReaisDaFaixa(string $cep): array
    {
        $faixas = DB::table('frete_localidades as l')
            ->join('frete_localidade_faixas as f', 'f.frete_localidade_id', '=', 'l.id')
            ->where('l.cep_cotacao', $cep)
            ->get(['f.cep_inicial', 'f.cep_final']);

        $padroes = [
            substr($cep, 0, 3).'10000', substr($cep, 0, 4).'1000', substr($cep, 0, 5).'010',
            substr($cep, 0, 5).'100', substr($cep, 0, 5).'970', substr($cep, 0, 3).'20000',
        ];
        foreach ($faixas as $f) {
            $inicio = (int) $f->cep_inicial;
            $padroes[] = str_pad((string) (intdiv($inicio, 1000) * 1000 + 1000), 8, '0', STR_PAD_LEFT);
            $padroes[] = str_pad((string) (intdiv($inicio, 10000) * 10000 + 10000), 8, '0', STR_PAD_LEFT);
        }

        return array_values(array_unique(array_filter($padroes, fn ($c) => $c !== $cep && $faixas->contains(
            fn ($f) => (int) $c >= (int) $f->cep_inicial && (int) $c <= (int) $f->cep_final,
        ))));
    }

    private function gravar(array $linhas): void
    {
        foreach (array_chunk($linhas, 500) as $lote) {
            DB::table('frete_tabela')->upsert($lote, ['cep_destino', 'categoria', 'provedor'], [
                'categoria_versao', 'cep_origem', 'pac_preco', 'pac_prazo', 'pac_servico', 'sedex_preco', 'sedex_prazo', 'sedex_servico', 'erro', 'cotado_em', 'updated_at',
            ]);
        }
    }

    /** CEP de cotação da localidade do CEP (null = fora da tabela). */
    public function cepDeCotacao(?string $cep): ?string
    {
        $cep = self::cep($cep);
        $localidade = $cep ? $this->localidadeDoCep($cep) : null;

        return $localidade?->cep_cotacao ?: null;
    }

    /** Motivo de a caixa não ir para os Correios (null = dentro do limite). */
    public static function foraDoLimite(object $categoria): ?string
    {
        $lados = [(float) $categoria->ref_comprimento_cm, (float) $categoria->ref_largura_cm, (float) $categoria->ref_altura_cm];

        return match (true) {
            (int) $categoria->ref_peso_g > self::PESO_MAX_G => 'Correios não atende: passa de 30 kg',
            max($lados) > self::LADO_MAX_CM => 'Correios não atende: lado acima de 100 cm',
            array_sum($lados) > self::SOMA_MAX_CM => 'Correios não atende: soma dos lados acima de 200 cm',
            default => null,
        };
    }

    // ------------------------------------------------------------------
    // 3. Consulta
    // ------------------------------------------------------------------

    /**
     * Localidade do CEP e frete salvo das categorias (null = CEP fora da
     * tabela ou ainda sem cotação). Em cache até a próxima gravação.
     *
     * @return array{localidade: array<string, mixed>, categorias: array<string, array{pac: ?float, sedex: ?float, prazo_pac: ?int, prazo_sedex: ?int, erro: ?string, cotado_em: ?string}>}|null
     */
    public function paraCep(?string $cep): ?array
    {
        $cep = self::cep($cep);
        if (! $cep) {
            return null;
        }

        $versao = (int) Cache::get(self::VERSAO, 0);

        $provedor = FreteProvedor::ativo();

        return rescue(fn () => Cache::remember("frete-tabela:{$versao}:{$provedor}:{$cep}", now()->addHours(6), function () use ($cep, $provedor) {
            $localidade = $this->localidadeDoCep($cep);
            if (! $localidade || ! $localidade->cep_cotacao) {
                return null;
            }

            $categorias = DB::table('frete_tabela')
                ->where('cep_destino', $localidade->cep_cotacao)
                ->where('cep_origem', $this->origem())
                ->where('provedor', $provedor)
                ->get()
                ->mapWithKeys(fn ($t) => [$t->categoria => [
                    'pac' => $t->pac_preco !== null ? (float) $t->pac_preco : null,
                    'sedex' => $t->sedex_preco !== null ? (float) $t->sedex_preco : null,
                    'prazo_pac' => $t->pac_prazo !== null ? (int) $t->pac_prazo : null,
                    'prazo_sedex' => $t->sedex_prazo !== null ? (int) $t->sedex_prazo : null,
                    'servico_pac' => $t->pac_servico,
                    'servico_sedex' => $t->sedex_servico,
                    'erro' => $t->erro,
                    'cotado_em' => $t->cotado_em,
                ]])
                ->all();

            return $categorias === [] ? null : ['localidade' => (array) $localidade, 'categorias' => $categorias];
        }), null, false);
    }

    /** Frete salvo de uma categoria para o CEP (null = sem cotação utilizável). */
    public function linha(?string $cep, ?string $categoria): ?array
    {
        if (! $categoria) {
            return null;
        }

        $linha = $this->paraCep($cep)['categorias'][$categoria] ?? null;

        return $linha && ($linha['pac'] !== null || $linha['sedex'] !== null) ? $linha : null;
    }

    /**
     * Localidades (linhas de frete_localidades) com o PAC e o SEDEX salvos de
     * cada categoria, no formato das tabelas do admin (página da cidade em
     * Fretes por estado). Sem provedor, o conectado; a aba da tela pede o outro
     * (2026-11-03).
     */
    public function paraTela(Collection $localidades, ?string $provedor = null): array
    {
        $cotacoes = DB::table('frete_tabela')
            ->whereIn('cep_destino', $localidades->pluck('cep_cotacao')->filter()->unique())
            ->where('cep_origem', $this->origem())
            ->where('provedor', $provedor ?? FreteProvedor::ativo())
            ->get()
            ->groupBy('cep_destino');

        return $localidades->map(fn ($l) => [
            'id' => $l->id,
            'uf' => $l->uf,
            'nome' => $l->nome,
            'tipo' => $l->tipo,
            'municipio' => $l->municipio_nome,
            'cep' => $l->cep,
            'cep_cotacao' => $l->cep_cotacao,
            'cep_herdado' => (bool) $l->cep_herdado,
            'regras' => collect($cotacoes[$l->cep_cotacao] ?? [])->mapWithKeys(fn ($t) => [$t->categoria => [
                'pac' => $t->pac_preco !== null ? (float) $t->pac_preco : null,
                'pac_prazo' => $t->pac_prazo,
                'sedex' => $t->sedex_preco !== null ? (float) $t->sedex_preco : null,
                'sedex_prazo' => $t->sedex_prazo,
                'pac_servico' => $t->pac_servico,
                'sedex_servico' => $t->sedex_servico,
                'erro' => $t->erro,
                'cotado_em' => $t->cotado_em,
            ]]),
        ])->values()->all();
    }

    /** CEP exato (distrito ou CEP geral) e, sem ele, a menor faixa de município que contém o CEP. */
    public function localidadeDoCep(string $cep): ?object
    {
        $colunas = ['l.id', 'l.uf', 'l.nome', 'l.tipo', 'l.municipio_id', 'l.municipio_nome', 'l.cep', 'l.cep_cotacao', 'l.cep_herdado'];

        return DB::table('frete_localidades as l')
            ->where('l.cep', $cep)
            ->orderByRaw("case l.tipo when 'M' then 0 when 'D' then 1 else 2 end")
            ->first($colunas)
            ?? DB::table('frete_localidades as l')
                ->join('frete_localidade_faixas as f', 'f.frete_localidade_id', '=', 'l.id')
                ->where('f.cep_inicial', '<=', $cep)
                ->where('f.cep_final', '>=', $cep)
                ->orderByRaw('(f.cep_final - f.cep_inicial)')
                ->first($colunas);
    }

    // ------------------------------------------------------------------

    public function origem(): ?string
    {
        $cep = self::cep(Company::query()->value('zip'));

        return $cep ?: null;
    }

    private function token(): string
    {
        if (! $this->tokens->isConfigured()) {
            throw new RuntimeException('A integração com os Correios não está configurada.');
        }

        return $this->tokens->tokenForPrecoPrazo();
    }

    /** Invalida o cache das consultas (paraCep) depois de gravar. */
    public function novaVersao(): void
    {
        Cache::forever(self::VERSAO, (int) Cache::get(self::VERSAO, 0) + 1);
    }

    /** pcFinal vem como string em formato brasileiro ("23,45" ou "1.234,56"), em reais com 2 casas. */
    public static function valor(mixed $pcFinal): float
    {
        $texto = (string) $pcFinal;
        if (str_contains($texto, ',')) {
            $texto = str_replace(['.', ','], ['', '.'], $texto);
        }

        return round((float) $texto, 2);
    }

    private static function cep(mixed $valor): ?string
    {
        $digitos = preg_replace('/\D/', '', (string) $valor) ?? '';

        return strlen($digitos) === 8 ? $digitos : null;
    }
}
