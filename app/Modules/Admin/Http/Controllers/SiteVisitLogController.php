<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\IbgeEstado;
use App\Models\IbgeMunicipio;
use App\Models\User;
use App\Modules\Analytics\Models\SiteVisit;
use App\Modules\Analytics\Support\LocalDoIp;
use App\Modules\Analytics\Support\LocalizacaoDaVisita;
use App\Modules\Analytics\Support\OrigemVisita;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Checkout\Models\Order;
use App\Support\Privacidade\Cookies;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Sistema › Visitas ao site (pedido 2026-10-12): o log das visitas à loja,
 * com o IP de quem abriu. Lê a tabela site_visits que o TrackSiteVisit já
 * grava; não grava nada e não muda o rastreamento.
 *
 * A lista tem uma linha por visitante no período (o IP; visita anonimizada,
 * sem IP, agrupa pelo visitor_id), com a hora do primeiro acesso. O olho
 * abre o histórico do visitante (visitante()) e a lixeira apaga as visitas
 * dele no período (apagar(), decisão do Lira em 12/10/2026).
 *
 * Visita com mais de 6 meses volta sem IP e sem navegador
 * (privacidade:limpar): a tela mostra o que existir.
 *
 * "Esconder equipe e robôs" usa a mesma regra do painel
 * (SiteVisit::soDeFora), aplicada ao período escolhido.
 *
 * Origem (pedido 2026-10-12): a coluna mostra por onde o visitante entrou
 * no período (primeira visita que não é navegação interna, regra em
 * OrigemVisita); o olho mostra cada entrada com o site de onde veio, UTM e
 * identificador de clique. Visita antiga sem Referer nem UTM = "Sem dado".
 *
 * Cidades do estado (pedido 2026-10-24): no histórico, a coluna Ações de
 * cada visita abre as cidades do estado daquele IP (cidades(), paginado).
 * O estado vem da base DB-IP no servidor (LocalDoIp), a lista do IBGE
 * (ibge_municipios). O histórico mostra CPF sim/não do cliente logado no
 * lugar de aparelho, origem e navegador.
 *
 * Rotas do visitante (pedido 2026-10-25): o histórico volta a mostrar a
 * página (path, com link para a loja) de cada acesso, numerado em ordem
 * de horário.
 *
 * Valor (pedido 2026-11-12): o preço que a página de produto mostrou ao
 * visitante quando abriu, gravado na visita (site_visits.preco_visto, regra
 * em PrecoVisto). A lista mostra o do último produto aberto no período e
 * quantos outros produtos ele viu; o olho, o valor de cada página com o
 * frete que estava dentro dele (frete_visto) e o que sobra para o produto.
 * A tela de pagamento guarda o total e os itens do checkout (itens_vistos):
 * a rota dela tem um olho que abre a lista do que estava no carrinho.
 * Visita anterior a 12/11/2026 e as outras páginas ficam sem valor.
 */
class SiteVisitLogController extends Controller
{
    private const POR_PAGINA = 50;

    /** Período máximo de uma consulta: a regra de equipe/robô agrupa o período inteiro. */
    private const MAX_DIAS = 92;

    /** Linhas por página no histórico de um visitante (robô passa de mil páginas num dia). */
    private const POR_PAGINA_HISTORICO = 100;

    /** Cidades por página na lista do estado do IP. */
    private const POR_PAGINA_CIDADES = 50;

    /** Visitas de fora (não internas) lidas para o "De onde veio" do olho. */
    private const MAX_ENTRADAS = 500;

    /** Rotas diferentes listadas no "Rotas visitadas" do olho. */
    private const MAX_ROTAS = 200;

    /** Produtos diferentes listados no "também viu" da coluna Valor. */
    private const MAX_PRODUTOS_VISTOS = 10;

    /** Agrupa visitas sem IP (anonimizadas) pelo cookie; com IP, o IP basta. */
    private const CHAVE_ANONIMO = 'CASE WHEN ip IS NULL THEN visitor_id END';

    public function index(Request $request): Response
    {
        $validated = $request->validate([
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d'],
            'ip' => ['nullable', 'string', 'max:45'],
            'pagina' => ['nullable', 'string', 'max:200'],
            'todos' => ['nullable', 'boolean'],
            'origem' => ['nullable', 'string', 'in:'.implode(',', array_keys(self::filtrosDeOrigem()))],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        [$de, $ate, $fim] = $this->periodo($validated);
        $hoje = Carbon::today();
        $site = $this->site($request);

        $ip = trim((string) ($validated['ip'] ?? ''));
        $pagina = trim((string) ($validated['pagina'] ?? ''));
        $origem = (string) ($validated['origem'] ?? '');
        $esconder = ! (bool) ($validated['todos'] ?? false);

        $periodo = fn (): Builder => $this->doSite($site)
            ->where('created_at', '>=', $de)
            ->where('created_at', '<', $fim);

        $query = $periodo()
            ->when($ip !== '', fn (Builder $q) => filter_var($ip, FILTER_VALIDATE_IP)
                ? $q->where('ip', $ip)
                : $q->where('ip', 'like', $this->like($ip).'%'))
            ->when($pagina !== '', fn (Builder $q) => $q->where('path', 'like', '%'.$this->like($pagina).'%'))
            ->when($origem !== '', fn (Builder $q) => $this->chegouPor($q, $periodo(), $origem));

        $escondidas = 0;
        if ($esconder) {
            $antes = (clone $query)->count();
            $this->tirarEquipeERobos($query, $periodo());
            $escondidas = $antes - (clone $query)->count();
        }

        $totais = (clone $query)->toBase()
            ->selectRaw('COUNT(*) as visitas, COUNT(DISTINCT ip) as ips')
            ->first();

        // Uma linha por visitante. Só agregados no SELECT (ONLY_FULL_GROUP_BY
        // do MariaDB), e o total conta os grupos numa subconsulta.
        $porVisitante = (clone $query)->toBase()
            ->selectRaw('ip, MIN('.self::CHAVE_ANONIMO.') as anonimo, MIN(created_at) as primeiro, COUNT(*) as paginas, MAX(user_id) as user_id')
            ->groupBy('ip', DB::raw(self::CHAVE_ANONIMO));

        $total = DB::query()->fromSub(clone $porVisitante, 'visitantes')->count();
        $paginaAtual = max(1, min((int) ($validated['page'] ?? 1), (int) max(1, ceil($total / self::POR_PAGINA))));

        $linhas = $porVisitante
            ->orderByDesc('primeiro')
            ->orderBy('ip')
            ->orderBy('anonimo')
            ->forPage($paginaAtual, self::POR_PAGINA)
            ->get();

        $nomes = User::query()->whereIn('id', $linhas->pluck('user_id')->filter()->unique()->all())->pluck('name', 'id');
        $equipe = $this->equipe();
        $apagaveis = $this->contarApagaveis($site, $linhas, $de, $fim);
        $origens = $this->origensDeEntrada(clone $query, $linhas);
        $valores = $this->produtosVistos(clone $query, $linhas);
        $viramProduto = $this->abriramProduto(clone $query, $linhas, $site);
        $compradores = $this->compradoresDaPagina(clone $query, $linhas, $site);

        $visitas = (new LengthAwarePaginator(
            $linhas->map(fn ($l) => [
                'chave' => $l->ip ?? 'v:'.$l->anonimo,
                'quando' => Carbon::parse($l->primeiro)->format('d/m/Y H:i:s'),
                'ip' => $l->ip,
                'visitor_id' => $l->ip === null ? $l->anonimo : null,
                'paginas' => (int) $l->paginas,
                // Sem login, o cliente aparece pelo pedido que ele fez (caso 4637, 2026-12-30).
                'cliente' => $l->user_id !== null
                    ? ($nomes[$l->user_id] ?? 'Cliente')
                    : ($compradores[$l->ip ?? 'v:'.$l->anonimo]['nome'] ?? null),
                'pedido' => $l->user_id === null ? ($compradores[$l->ip ?? 'v:'.$l->anonimo]['pedido'] ?? null) : null,
                'equipe' => $l->user_id !== null && in_array((int) $l->user_id, $equipe, true),
                'apagaveis' => $apagaveis[$l->ip ?? 'v:'.$l->anonimo] ?? 0,
                'origem' => $origens[$l->ip ?? 'v:'.$l->anonimo] ?? ['chave' => 'interno', 'rotulo' => OrigemVisita::rotulo('interno'), 'outras' => []],
                'produto' => $valores[$l->ip ?? 'v:'.$l->anonimo] ?? null,
                // Selo Sim/Não da lista (pedido 2026-11-12): abriu alguma página de produto no período.
                'viu_produto' => isset($viramProduto[$l->ip ?? 'v:'.$l->anonimo]),
            ])->values(),
            $total,
            self::POR_PAGINA,
            $paginaAtual,
            ['path' => $request->url(), 'pageName' => 'page'],
        ))->withQueryString();

        return Inertia::render('Admin/VisitasSite/Index', [
            'visitas' => $visitas,
            'totais' => [
                'visitas' => (int) ($totais->visitas ?? 0),
                'ips' => (int) ($totais->ips ?? 0),
                'visitantes' => $total,
                'escondidas' => $escondidas,
            ],
            'filtros' => [
                'de' => $de->toDateString(),
                'ate' => $ate->toDateString(),
                'ip' => $ip,
                'pagina' => $pagina,
                'todos' => ! $esconder,
                'origem' => $origem,
            ],
            'origens' => collect(self::filtrosDeOrigem())->map(fn ($rotulo, $chave) => ['valor' => $chave, 'rotulo' => $rotulo])->values(),
            'hoje' => $hoje->toDateString(),
            'maxDias' => self::MAX_DIAS,
            'site' => [
                'chave' => $site,
                'nome' => $site === SiteVisit::SITE_LOJA ? 'Kazakora' : SiteVisit::OUTROS_SITES[$site],
                'base' => $site === SiteVisit::SITE_LOJA ? '/admin/visitas-site' : "/admin/visitas-{$site}",
            ],
        ]);
    }

    /**
     * O olho: todas as páginas que o visitante abriu no período, em ordem
     * de horário. Segue o "esconder equipe e robôs" da lista, para o
     * primeiro acesso bater com a linha clicada. O filtro de página não
     * entra: aqui é o caminho inteiro da pessoa.
     *
     * Paginado (POR_PAGINA_HISTORICO, parâmetro page); "De onde veio",
     * "sem dado", cookies e localização olham o período inteiro, não só a
     * página.
     */
    public function visitante(Request $request, LocalDoIp $local): JsonResponse
    {
        $validated = $this->validarVisitante($request, [
            'todos' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);
        [$de, $ate, $fim] = $this->periodo($validated);
        $doSite = $this->site($request);

        $periodo = fn (): Builder => $this->doSite($doSite)
            ->where('created_at', '>=', $de)
            ->where('created_at', '<', $fim);

        $query = $this->doVisitante($periodo(), $validated);
        if (! (bool) ($validated['todos'] ?? false)) {
            $this->tirarEquipeERobos($query, $periodo());
        }

        $total = (clone $query)->count();
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA_HISTORICO));
        $paginaAtual = min((int) ($validated['page'] ?? 1), $paginas);
        $cookies = $this->cookiesDoVisitante($query);
        $equipe = $this->equipe();
        $site = $this->enderecoDoSite($doSite);

        $compradores = $this->compradoresPeloCookie($doSite, (clone $query)->toBase()->distinct()->pluck('visitor_id')->all());

        $visitas = (clone $query)
            ->with('user:id,name,cpf')
            ->orderBy('created_at')
            ->orderBy('id')
            ->forPage($paginaAtual, self::POR_PAGINA_HISTORICO)
            ->get()
            ->map(fn (SiteVisit $v) => [
                'id' => $v->id,
                'quando' => $v->created_at?->format('d/m/Y H:i:s'),
                'path' => $v->path,
                'url' => $site.$v->path,
                'valor' => $v->preco_visto,
                // Frete que estava dentro do valor e o que sobra para o produto (2026-11-12).
                'frete' => $v->preco_visto !== null ? $v->frete_visto : null,
                'sem_frete' => $v->preco_visto !== null && $v->frete_visto !== null ? round($v->preco_visto - $v->frete_visto, 2) : null,
                'itens' => $v->itens_vistos ?? [],
                'cliente' => $v->user?->name ?? ($compradores[$v->visitor_id]['nome'] ?? null),
                'pedido' => $v->user_id === null ? ($compradores[$v->visitor_id]['pedido'] ?? null) : null,
                'cpf' => filled($v->user?->cpf),
                'equipe' => $v->user_id !== null && in_array((int) $v->user_id, $equipe, true),
                'dispositivo' => $v->dispositivo,
                'origem' => $this->origemDaVisita($v),
                'navegador' => $this->navegador($v->user_agent),
                'consentiu' => (bool) $v->consentiu,
            ]);

        // Por onde entrou, no período inteiro: cada visita que não é navegação
        // interna, sem repetir a mesma origem seguida (recarregar a página
        // repete o Referer).
        $entradas = (clone $query)
            ->where(fn (Builder $q) => $q->whereNull('origem')->orWhere('origem', '!=', 'interno'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit(self::MAX_ENTRADAS)
            ->get()
            ->map(fn (SiteVisit $v) => [
                'quando' => $v->created_at?->format('d/m/Y H:i:s'),
                'path' => $v->path,
                'origem' => $this->origemDaVisita($v),
            ])
            ->filter(fn ($v) => ! in_array($v['origem']['chave'], ['interno', OrigemVisita::SEM_DADO], true))
            ->reduce(function (Collection $lista, array $v) {
                $assinatura = json_encode(array_diff_key($v['origem'], ['rotulo' => 1]));
                if (($lista->last()['assinatura'] ?? null) === $assinatura) {
                    return $lista;
                }

                return $lista->push(['assinatura' => $assinatura, 'quando' => $v['quando'], 'path' => $v['path'], ...$v['origem']]);
            }, collect())
            ->map(fn (array $e) => array_diff_key($e, ['assinatura' => 1]))
            ->values();

        // Rotas visitadas no período inteiro (pedido 2026-10-25): cada página
        // diferente com quantas vezes foi aberta, da mais vista para a menos.
        $rotas = (clone $query)->toBase()
            ->selectRaw('path, COUNT(*) as vezes, MAX(created_at) as ultima')
            ->groupBy('path')
            ->orderByDesc('vezes')
            ->orderBy('path')
            ->get();

        // Valor de cada rota de produto (pedido 2026-11-12): o da última vez que abriu.
        $valoresDasRotas = (clone $query)->toBase()->whereNotNull('preco_visto')
            ->orderByDesc('created_at')->orderByDesc('id')
            ->get(['path', 'preco_visto', 'frete_visto', 'itens_vistos'])
            ->unique('path')->keyBy('path');

        return response()->json([
            'rotas' => [
                'distintas' => $rotas->count(),
                'lista' => $rotas->take(self::MAX_ROTAS)->map(fn ($r) => [
                    'path' => $r->path,
                    'url' => $site.$r->path,
                    'produto' => self::rotaDeProduto($doSite, $r->path),
                    'valor' => isset($valoresDasRotas[$r->path]) ? (float) $valoresDasRotas[$r->path]->preco_visto : null,
                    'frete' => isset($valoresDasRotas[$r->path]) && $valoresDasRotas[$r->path]->frete_visto !== null ? (float) $valoresDasRotas[$r->path]->frete_visto : null,
                    // Tela de pagamento: o que estava no checkout na última vez (olho da rota, 2026-11-12).
                    'itens' => isset($valoresDasRotas[$r->path]) ? (json_decode((string) $valoresDasRotas[$r->path]->itens_vistos, true) ?: []) : [],
                    'vezes' => (int) $r->vezes,
                    'ultima' => Carbon::parse($r->ultima)->format('d/m/Y H:i'),
                ])->values(),
            ],
            'visitantes' => (clone $query)->distinct()->count('visitor_id'),
            'entradas' => $entradas,
            // Mesma regra de chave(): sem origem gravada, sem Referer e sem UTM.
            'sem_dado' => (clone $query)->whereNull('origem')->whereNull('referer')->whereNull('utm_source')->exists(),
            'cookies' => $cookies,
            'localizacao' => LocalizacaoDaVisita::resumo($query, $validated['ip'] ?? null, $local),
            'ip' => $validated['ip'] ?? null,
            'visitor_id' => isset($validated['ip']) ? null : $validated['visitor_id'],
            'de' => $de->format('d/m/Y'),
            'ate' => $ate->format('d/m/Y'),
            'total' => $total,
            'pagina' => $paginaAtual,
            'paginas' => $paginas,
            'por_pagina' => self::POR_PAGINA_HISTORICO,
            'visitas' => $visitas,
        ]);
    }

    /**
     * Cidades do estado do IP (olho da coluna Ações do histórico), em
     * ordem alfabética e paginadas; a cidade que a base aponta para o IP
     * vem marcada. IP de fora do Brasil, sem registro ou sem a base: lista
     * vazia com o motivo.
     */
    public function cidades(Request $request, LocalDoIp $local): JsonResponse
    {
        $validated = $request->validate([
            'ip' => ['required', 'ip'],
            'busca' => ['nullable', 'string', 'max:80'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $lugar = $local->buscar($validated['ip']);
        $uf = $lugar['uf'] ?? null;
        $base = [
            'ip' => $validated['ip'],
            'uf' => $uf,
            'estado' => null,
            'cidade_ip' => $lugar['cidade'] ?? null,
            'motivo' => null,
            'total' => 0,
            'pagina' => 1,
            'paginas' => 1,
            'por_pagina' => self::POR_PAGINA_CIDADES,
            'cidades' => [],
        ];

        if ($uf === null) {
            $base['motivo'] = match (true) {
                ! $local->disponivel() => 'A base de localização de IP ainda não foi baixada no servidor.',
                $lugar === null => 'Este IP não aparece na base de localização.',
                $lugar['pais'] !== 'BR' => 'IP de fora do Brasil ('.implode(', ', array_filter([$lugar['cidade'], $lugar['pais']])).').',
                default => 'A base não informa o estado deste IP.',
            };

            return response()->json($base);
        }

        $busca = trim((string) ($validated['busca'] ?? ''));
        $query = IbgeMunicipio::query()->where('uf', $uf)
            ->when($busca !== '', fn ($q) => $q->where('nome_normalizado', 'like', '%'.$this->like(IbgeMunicipio::normalizar($busca)).'%'));

        $total = (clone $query)->count();
        $paginas = max(1, (int) ceil($total / self::POR_PAGINA_CIDADES));
        $paginaAtual = min((int) ($validated['page'] ?? 1), $paginas);
        $cidadeIp = $lugar['cidade'] !== null ? IbgeMunicipio::normalizar($lugar['cidade']) : null;

        return response()->json([
            ...$base,
            'estado' => IbgeEstado::query()->where('sigla', $uf)->value('nome') ?? $lugar['estado'],
            'busca' => $busca,
            'total' => $total,
            'pagina' => $paginaAtual,
            'paginas' => $paginas,
            'cidades' => $query->orderBy('nome_normalizado')
                ->forPage($paginaAtual, self::POR_PAGINA_CIDADES)
                ->get(['id', 'nome', 'nome_normalizado'])
                ->map(fn (IbgeMunicipio $m) => [
                    'ibge' => (int) $m->id,
                    'nome' => $m->nome,
                    'do_ip' => $m->nome_normalizado === $cidadeIp,
                ])
                ->values(),
        ]);
    }

    /**
     * Cookies do visitante no período (registrados só com o OK, lista
     * permitida em Cookies::COOKIES_REGISTRAVEIS): cada nome/valor uma vez,
     * com em quantas visitas apareceu e quando foi visto pela última vez.
     * Dois cookies de visitante no mesmo IP (casa, 4G) aparecem os dois.
     * Lê o mesmo conjunto do histórico (sem o limite de linhas), e filtra
     * de novo pela lista permitida caso a lista tenha encolhido.
     *
     * @return array<int, array{nome: string, valor: string, visitas: int, ultimo: string}>
     */
    private function cookiesDoVisitante(Builder $query): array
    {
        $achados = [];

        (clone $query)->whereNotNull('cookies')
            ->select(['id', 'cookies', 'created_at'])
            ->orderBy('created_at')->orderBy('id')
            ->chunk(500, function ($visitas) use (&$achados) {
                foreach ($visitas as $v) {
                    foreach ((array) $v->cookies as $nome => $valor) {
                        if (! is_string($nome) || ! is_scalar($valor) || ! Cookies::registravel($nome)) {
                            continue;
                        }
                        $chave = $nome."\0".$valor;
                        $achados[$chave] ??= ['nome' => $nome, 'valor' => (string) $valor, 'visitas' => 0, 'ultimo' => ''];
                        $achados[$chave]['visitas']++;
                        $achados[$chave]['ultimo'] = $v->created_at?->format('d/m/Y H:i:s') ?? '';
                    }
                }
            });

        $lista = array_values($achados);
        usort($lista, fn ($a, $b) => [$a['nome'], $a['valor']] <=> [$b['nome'], $b['valor']]);

        return $lista;
    }

    /**
     * A lixeira (decisão do Lira, 12/10/2026): apaga TODAS as visitas
     * daquele IP (ou do visitor_id, se o IP foi anonimizado) dentro do
     * período do filtro, e nada fora dele. Não olha os outros filtros
     * (página, equipe/robô): o que o diálogo conta é o que sai. Fica
     * registrado na auditoria quem apagou.
     */
    public function apagar(Request $request): RedirectResponse
    {
        $validated = $this->validarVisitante($request);
        [$de, $ate, $fim] = $this->periodo($validated);

        $query = $this->doVisitante(
            $this->doSite($this->site($request))->where('created_at', '>=', $de)->where('created_at', '<', $fim),
            $validated,
        );

        $apagadas = DB::transaction(fn () => (clone $query)->delete());

        $alvo = isset($validated['ip']) ? 'IP '.$validated['ip'] : 'visitante anonimizado '.$validated['visitor_id'];
        $dados = [
            'ip' => $validated['ip'] ?? null,
            'visitor_id' => isset($validated['ip']) ? null : $validated['visitor_id'],
            'de' => $de->toDateString(),
            'ate' => $ate->toDateString(),
            'apagadas' => $apagadas,
        ];

        AuditLog::query()->create([
            'user_id' => $request->user()?->id,
            'action' => AuditLog::ACTION_DELETE,
            'entity' => 'SiteVisit',
            'entity_id' => null,
            'old_values' => $dados,
            'new_values' => ['ip_de_quem_apagou' => $request->ip()],
            'created_at' => now(),
        ]);
        Log::info('Visitas ao site apagadas pelo admin', [...$dados, 'user_id' => $request->user()?->id]);

        return back()->with('success', sprintf(
            '%s %s do %s apagada%s (%s a %s).',
            number_format($apagadas, 0, ',', '.'),
            $apagadas === 1 ? 'visita' : 'visitas',
            $alvo,
            $apagadas === 1 ? '' : 's',
            $de->format('d/m'),
            $ate->format('d/m'),
        ));
    }

    /**
     * @param  array<string, mixed>  $extras
     * @return array<string, mixed>
     */
    private function validarVisitante(Request $request, array $extras = []): array
    {
        return $request->validate([
            'de' => ['required', 'date_format:Y-m-d'],
            'ate' => ['required', 'date_format:Y-m-d'],
            'ip' => ['nullable', 'required_without:visitor_id', 'ip'],
            'visitor_id' => ['nullable', 'required_without:ip', 'string', 'max:64'],
            ...$extras,
        ]);
    }

    /** IP exato; sem IP (anonimizada), as linhas sem IP daquele visitor_id. */
    private function doVisitante(Builder $query, array $validated): Builder
    {
        return isset($validated['ip'])
            ? $query->where('ip', $validated['ip'])
            : $query->whereNull('ip')->where('visitor_id', $validated['visitor_id']);
    }

    /**
     * Quantas linhas a lixeira de cada visitante da página apagaria: todas
     * as do período, sem os outros filtros. Uma consulta para a página toda.
     *
     * @return array<string, int>
     */
    private function contarApagaveis(string $site, Collection $linhas, Carbon $de, Carbon $fim): array
    {
        if ($linhas->isEmpty()) {
            return [];
        }

        $ips = $linhas->pluck('ip')->filter()->unique()->values()->all();
        $anonimos = $linhas->whereNull('ip')->pluck('anonimo')->filter()->unique()->values()->all();

        return $this->doSite($site)->toBase()
            ->where('created_at', '>=', $de)
            ->where('created_at', '<', $fim)
            ->where(fn ($q) => $q
                ->whereIn('ip', $ips)
                ->orWhere(fn ($s) => $s->whereNull('ip')->whereIn('visitor_id', $anonimos)))
            ->selectRaw('ip, MIN('.self::CHAVE_ANONIMO.') as anonimo, COUNT(*) as total')
            ->groupBy('ip', DB::raw(self::CHAVE_ANONIMO))
            ->get()
            ->mapWithKeys(fn ($l) => [($l->ip ?? 'v:'.$l->anonimo) => (int) $l->total])
            ->all();
    }

    /**
     * Período do filtro (padrão hoje), no máximo MAX_DIAS. $fim é o dia
     * seguinte ao "até", para comparar com created_at.
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: Carbon, 1: Carbon, 2: Carbon}
     */
    private function periodo(array $validated): array
    {
        $hoje = Carbon::today();
        $de = isset($validated['de']) ? Carbon::createFromFormat('!Y-m-d', $validated['de']) : $hoje->copy();
        $ate = isset($validated['ate']) ? Carbon::createFromFormat('!Y-m-d', $validated['ate']) : $de->copy();
        if ($ate->lessThan($de)) {
            [$de, $ate] = [$ate, $de];
        }
        if ($de->diffInDays($ate) > self::MAX_DIAS - 1) {
            $de = $ate->copy()->subDays(self::MAX_DIAS - 1);
        }

        return [$de, $ate, $ate->copy()->addDay()];
    }

    /** @return array<int, int> */
    private function equipe(): array
    {
        return User::query()->whereIn('role', User::STAFF_ROLES)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Tira da consulta as linhas dos visitantes que o painel não conta
     * (equipe no período e robô no dia). visitantesPorDia devolve, para
     * cada visitante fora da conta, os pares visitor_id/ip daquele dia; o
     * mesmo par num dia é sempre o mesmo visitante.
     */
    private function tirarEquipeERobos(Builder $query, Builder $periodo): void
    {
        // Robô da Meta gravado antes de TrackSiteVisit::REDES_DA_META (25/10):
        // cada visita vem de um IPv6 diferente, a regra por visitante não pega.
        $query->where(fn (Builder $q) => $q->whereNull('site_visits.ip')->orWhere('site_visits.ip', 'not like', '2a03:2880:%'));

        $porVisitante = SiteVisit::visitantesPorDia($periodo, $this->equipe());
        $ficam = SiteVisit::soDeFora($porVisitante)
            ->map(fn ($l) => $l->dia.'|'.$l->visitante)
            ->flip();

        /** @var Collection<string, Collection<int, array{0: string, 1: ?string}>> $foraPorDia */
        $foraPorDia = $porVisitante
            ->reject(fn ($l) => $ficam->has($l->dia.'|'.$l->visitante))
            ->groupBy('dia')
            ->map(fn (Collection $doDia) => $doDia->flatMap(fn ($l) => $l->origens)->unique()->values());

        if ($foraPorDia->isEmpty()) {
            return;
        }

        $query->whereNot(function (Builder $q) use ($foraPorDia) {
            foreach ($foraPorDia as $dia => $origens) {
                $inicio = Carbon::createFromFormat('!Y-m-d', $dia);
                $q->orWhere(function (Builder $doDia) use ($inicio, $origens) {
                    $doDia->where('created_at', '>=', $inicio)
                        ->where('created_at', '<', $inicio->copy()->addDay())
                        ->where(function (Builder $pares) use ($origens) {
                            foreach ($origens->groupBy(fn ($par) => (string) $par[1]) as $origensDoIp) {
                                $ipDoPar = $origensDoIp->first()[1];
                                $pares->orWhere(fn (Builder $par) => $par
                                    ->whereIn('visitor_id', $origensDoIp->pluck(0)->unique()->values()->all())
                                    ->when($ipDoPar === null,
                                        fn (Builder $w) => $w->whereNull('ip'),
                                        fn (Builder $w) => $w->where('ip', $ipDoPar)));
                            }
                        });
                });
            }
        });
    }

    /**
     * Site da tela (2026-11-08): Visitas Kazakora não passa nada e lê o site
     * da loja; Visitas FerraKora/Beauty Kora usam esta mesma tela com o site
     * na rota (defaults('site', ...)) e só leem site_visits.site = esse site.
     */
    private function site(Request $request): string
    {
        $site = (string) ($request->route('site') ?? SiteVisit::SITE_LOJA);
        abort_unless($site === SiteVisit::SITE_LOJA || array_key_exists($site, SiteVisit::OUTROS_SITES), 404);

        return $site;
    }

    /**
     * Comprador de cada linha da lista que não tem ninguém logado (pedido
     * 2026-12-30, caso do pedido 4637): desde 24/10 o checkout cria a conta
     * sem logar, e a visita ficava "Não" mesmo de quem comprou. A linha vira
     * cliente quando um dos cookies dela (visitor_id) abriu a tela de status
     * de um pedido; ver compradoresPeloCookie.
     *
     * @return array<string, array{nome: string, pedido: int}>
     */
    private function compradoresDaPagina(Builder $query, Collection $linhas, string $site): array
    {
        $semLogin = $linhas->whereNull('user_id');
        if ($semLogin->isEmpty()) {
            return [];
        }

        $ips = $semLogin->pluck('ip')->filter()->values()->all();
        $anonimos = $semLogin->whereNull('ip')->pluck('anonimo')->filter()->values()->all();

        $cookies = $query->toBase()
            ->where(fn ($q) => $q->whereIn('site_visits.ip', $ips)
                ->orWhere(fn ($s) => $s->whereNull('site_visits.ip')->whereIn('site_visits.visitor_id', $anonimos)))
            ->whereNotNull('site_visits.visitor_id')
            ->distinct()
            ->get(['site_visits.ip', 'site_visits.visitor_id']);

        $doCookie = $this->compradoresPeloCookie($site, $cookies->pluck('visitor_id')->all());
        if ($doCookie === []) {
            return [];
        }

        $porLinha = [];
        foreach ($cookies as $c) {
            $chave = $c->ip ?? 'v:'.$c->visitor_id;
            $comprador = $doCookie[$c->visitor_id] ?? null;
            // Mais de um comprador no mesmo IP: fica o pedido mais novo.
            if ($comprador !== null && ($comprador['pedido'] > ($porLinha[$chave]['pedido'] ?? 0))) {
                $porLinha[$chave] = $comprador;
            }
        }

        return $porLinha;
    }

    /**
     * Cookie (visitor_id) → quem comprou com ele. Prova: o rastreador só grava
     * resposta 200, e /finalizacao/{pedido}/status só responde 200 ao dono do
     * pedido (CheckoutController::podeAcompanhar: logado ou o pedido na
     * sessão do convidado). Vale para qualquer dia: o mesmo cookie voltando
     * depois continua sendo o cliente. Com mais de um pedido, o mais novo.
     *
     * @param  array<int, string|null>  $visitorIds
     * @return array<string, array{nome: string, pedido: int}>
     */
    private function compradoresPeloCookie(string $site, array $visitorIds): array
    {
        $visitorIds = array_values(array_unique(array_filter($visitorIds)));
        if ($visitorIds === []) {
            return [];
        }

        $pedidoDoCookie = [];
        foreach (array_chunk($visitorIds, 500) as $lote) {
            $this->doSite($site)
                ->whereIn('visitor_id', $lote)
                ->where('path', 'like', '/finalizacao/%/status')
                ->toBase()
                ->get(['visitor_id', 'path'])
                ->each(function ($v) use (&$pedidoDoCookie) {
                    if (preg_match('#^/finalizacao/(\d+)/status$#', (string) $v->path, $m) && (int) $m[1] > ($pedidoDoCookie[$v->visitor_id] ?? 0)) {
                        $pedidoDoCookie[$v->visitor_id] = (int) $m[1];
                    }
                });
        }
        if ($pedidoDoCookie === []) {
            return [];
        }

        $pedidos = Order::query()
            ->whereIn('id', array_values(array_unique($pedidoDoCookie)))
            ->whereNotNull('user_id')
            ->pluck('user_id', 'id');
        $usuarios = User::query()->whereIn('id', $pedidos->unique()->values()->all())->get(['id', 'name'])->keyBy('id');

        $compradores = [];
        foreach ($pedidoDoCookie as $cookie => $pedido) {
            $usuario = $usuarios[$pedidos[$pedido] ?? 0] ?? null;
            if ($usuario !== null) {
                $compradores[$cookie] = ['nome' => $usuario->name ?: 'Cliente', 'pedido' => $pedido];
            }
        }

        return $compradores;
    }

    private function doSite(string $site): Builder
    {
        return SiteVisit::query()->where('site_visits.site', $site);
    }

    /** Endereço público para o link das páginas: a loja usa app.url; os outros, o 1º domínio de services.{site}.origens. */
    private function enderecoDoSite(string $site): string
    {
        if ($site === SiteVisit::SITE_LOJA) {
            return rtrim((string) config('app.url'), '/');
        }

        return 'https://'.trim(explode(',', (string) config("services.{$site}.origens"))[0]);
    }

    private function like(string $texto): string
    {
        return addcslashes($texto, '\\%_');
    }

    /**
     * Opções do filtro de origem (Interno fica de fora: quase todo
     * visitante tem página interna).
     *
     * @return array<string, string>
     */
    private static function filtrosDeOrigem(): array
    {
        return collect(OrigemVisita::ROTULOS)->except('interno')->all();
    }

    /**
     * Visitantes (IP; sem IP, visitor_id) que chegaram pela origem no
     * período: têm ao menos uma visita com essa chave. "Sem dado" = alguma
     * visita antiga sem origem.
     */
    private function chegouPor(Builder $query, Builder $periodo, string $origem): void
    {
        $comOrigem = fn (): Builder => (clone $periodo)->when($origem === OrigemVisita::SEM_DADO,
            fn (Builder $q) => $q->whereNull('origem'),
            fn (Builder $q) => $q->where('origem', $origem));

        $query->where(fn (Builder $q) => $q
            ->whereIn('ip', $comOrigem()->whereNotNull('ip')->select('ip'))
            ->orWhere(fn (Builder $s) => $s->whereNull('ip')
                ->whereIn('visitor_id', $comOrigem()->whereNull('ip')->select('visitor_id'))));
    }

    /**
     * Origem de entrada de cada visitante da página: a primeira visita do
     * período (com os filtros) que não é navegação interna. Sem nenhuma e
     * com visita antiga sem origem = "Sem dado"; só páginas internas =
     * "Interno". "outras" = as demais origens do período.
     *
     * @return array<string, array{chave: string, rotulo: string, outras: array<int, string>}>
     */
    private function origensDeEntrada(Builder $query, Collection $linhas): array
    {
        if ($linhas->isEmpty()) {
            return [];
        }

        $ips = $linhas->pluck('ip')->filter()->unique()->values()->all();
        $anonimos = $linhas->whereNull('ip')->pluck('anonimo')->filter()->unique()->values()->all();

        $visitas = $query->toBase()
            ->where(fn ($q) => $q
                ->whereIn('ip', $ips)
                ->orWhere(fn ($s) => $s->whereNull('ip')->whereIn('visitor_id', $anonimos)))
            ->where(fn ($q) => $q->whereNull('origem')->orWhere('origem', '!=', 'interno'))
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['ip', 'visitor_id', 'origem', 'referer', 'utm_source', 'utm_medium'])
            ->each(fn ($v) => $v->origem = self::chave($v))
            ->reject(fn ($v) => $v->origem === 'interno');

        return $visitas
            ->groupBy(fn ($v) => $v->ip ?? 'v:'.$v->visitor_id)
            ->map(function (Collection $doVisitante) {
                $conhecidas = $doVisitante->whereNotNull('origem');
                $rotulos = $conhecidas
                    ->map(fn ($v) => OrigemVisita::rotulo($v->origem, $v->referer, $v->utm_source))
                    ->unique()
                    ->values();

                if ($rotulos->isEmpty()) {
                    return ['chave' => OrigemVisita::SEM_DADO, 'rotulo' => OrigemVisita::rotulo(null), 'outras' => []];
                }

                return ['chave' => $conhecidas->first()->origem, 'rotulo' => $rotulos->first(), 'outras' => $rotulos->slice(1)->values()->all()];
            })
            ->all();
    }

    /** Página de produto: /produtos/<slug> na loja, /produto/<slug> nos outros sites. */
    private static function prefixoDeProduto(string $site): string
    {
        return $site === SiteVisit::SITE_LOJA ? '/produtos/' : '/produto/';
    }

    private static function rotaDeProduto(string $site, string $path): bool
    {
        return str_starts_with($path, self::prefixoDeProduto($site)) && strlen($path) > strlen(self::prefixoDeProduto($site));
    }

    /**
     * Visitantes da página que abriram alguma página de produto no período
     * (com os filtros). Vale também para visita antiga, sem valor gravado.
     *
     * @return array<string, true>
     */
    private function abriramProduto(Builder $query, Collection $linhas, string $site): array
    {
        if ($linhas->isEmpty()) {
            return [];
        }

        $ips = $linhas->pluck('ip')->filter()->unique()->values()->all();
        $anonimos = $linhas->whereNull('ip')->pluck('anonimo')->filter()->unique()->values()->all();

        return $query->toBase()
            ->where(fn ($q) => $q
                ->whereIn('ip', $ips)
                ->orWhere(fn ($s) => $s->whereNull('ip')->whereIn('visitor_id', $anonimos)))
            ->where('path', 'like', self::prefixoDeProduto($site).'_%')
            ->selectRaw('ip, MIN('.self::CHAVE_ANONIMO.') as anonimo')
            ->groupBy('ip', DB::raw(self::CHAVE_ANONIMO))
            ->get()
            ->mapWithKeys(fn ($l) => [($l->ip ?? 'v:'.$l->anonimo) => true])
            ->all();
    }

    /**
     * Coluna Valor: para cada visitante da página, o último produto aberto
     * no período (com os filtros) com o preço que a página mostrou, e os
     * outros produtos que ele viu (cada página uma vez, com o preço da
     * última vez). Visitante que não abriu produto fica de fora.
     *
     * @return array<string, array{path: string, valor: float, outros: array<int, array{path: string, valor: float}>, mais: int}>
     */
    private function produtosVistos(Builder $query, Collection $linhas): array
    {
        if ($linhas->isEmpty()) {
            return [];
        }

        $ips = $linhas->pluck('ip')->filter()->unique()->values()->all();
        $anonimos = $linhas->whereNull('ip')->pluck('anonimo')->filter()->unique()->values()->all();

        return $query->toBase()
            ->where(fn ($q) => $q
                ->whereIn('ip', $ips)
                ->orWhere(fn ($s) => $s->whereNull('ip')->whereIn('visitor_id', $anonimos)))
            ->whereNotNull('preco_visto')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['ip', 'visitor_id', 'path', 'preco_visto'])
            ->groupBy(fn ($v) => $v->ip ?? 'v:'.$v->visitor_id)
            ->map(function (Collection $doVisitante) {
                $produtos = $doVisitante->unique('path')->values()
                    ->map(fn ($v) => ['path' => $v->path, 'valor' => (float) $v->preco_visto]);

                return [
                    ...$produtos->first(),
                    'outros' => $produtos->slice(1, self::MAX_PRODUTOS_VISTOS)->values()->all(),
                    'mais' => max(0, $produtos->count() - 1),
                ];
            })
            ->all();
    }

    /**
     * Chave gravada; visita sem chave mas com Referer/UTM (gravada entre a
     * migration e o deploy do código) é classificada na hora. Sem nada: null.
     */
    private static function chave(object $v): ?string
    {
        if ($v->origem !== null || ($v->referer === null && $v->utm_source === null)) {
            return $v->origem;
        }

        return OrigemVisita::classificar($v->referer, ['utm_source' => $v->utm_source, 'utm_medium' => $v->utm_medium]);
    }

    /**
     * Origem de uma visita para o olho.
     *
     * @return array<string, ?string>
     */
    private function origemDaVisita(SiteVisit $v): array
    {
        $chave = self::chave($v);

        return [
            'chave' => $chave ?? OrigemVisita::SEM_DADO,
            'rotulo' => OrigemVisita::rotulo($chave, $v->referer, $v->utm_source),
            // Marca "Orgânico" no histórico de origem (pedido do Lira 28/11/2026).
            'organico' => OrigemVisita::organico($chave, $v->utm_medium),
            'referer' => $v->referer,
            'utm_source' => $v->utm_source,
            'utm_medium' => $v->utm_medium,
            'utm_campaign' => $v->utm_campaign,
            'click_id_param' => $v->click_id_param,
            'click_id' => $v->click_id,
        ];
    }

    /** "Chrome · Android". Sem o OK de cookies o navegador não é gravado. */
    private function navegador(?string $userAgent): ?string
    {
        if ($userAgent === null || $userAgent === '') {
            return null;
        }

        $navegador = match (true) {
            (bool) preg_match('/Edg(e|A|iOS)?\//', $userAgent) => 'Edge',
            (bool) preg_match('/OPR\/|Opera/', $userAgent) => 'Opera',
            (bool) preg_match('/SamsungBrowser/', $userAgent) => 'Samsung Internet',
            (bool) preg_match('/Instagram/', $userAgent) => 'Instagram',
            (bool) preg_match('/FBAN|FBAV/', $userAgent) => 'Facebook',
            (bool) preg_match('/Firefox|FxiOS/', $userAgent) => 'Firefox',
            (bool) preg_match('/Chrome|CriOS/', $userAgent) => 'Chrome',
            (bool) preg_match('/Safari/', $userAgent) => 'Safari',
            default => 'Outro',
        };

        $sistema = match (true) {
            (bool) preg_match('/Android/', $userAgent) => 'Android',
            (bool) preg_match('/iPhone|iPad|iPod/', $userAgent) => 'iOS',
            (bool) preg_match('/Windows/', $userAgent) => 'Windows',
            (bool) preg_match('/Mac OS X|Macintosh/', $userAgent) => 'macOS',
            (bool) preg_match('/CrOS/', $userAgent) => 'ChromeOS',
            (bool) preg_match('/Linux/', $userAgent) => 'Linux',
            default => null,
        };

        return $sistema ? $navegador.' · '.$sistema : $navegador;
    }
}
