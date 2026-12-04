<?php

namespace App\Http\Middleware;

use App\Modules\Analytics\Models\SiteVisit;
use App\Modules\Analytics\Support\LocalizacaoDaVisita;
use App\Modules\Analytics\Support\OrigemVisita;
use App\Modules\Analytics\Support\PrecoVisto;
use App\Modules\Analytics\Support\UtmDoVisitante;
use App\Modules\Analytics\Support\VisitaIgnorada;
use App\Support\Privacidade\Cookies;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Registro de visitas da loja. Desde 2026-10-10 segue o aviso de cookies
 * (docs/privacidade-e-cookies.md):
 *
 * - Sempre: IP, data/hora e página — é o registro de acesso que o Marco
 *   Civil da Internet (Lei 12.965/2014, art. 15) obriga a loja a guardar
 *   por 6 meses.
 * - Sempre, desde 2026-10-25: cookie de visitante (kazakora_visitor) criado
 *   no primeiro acesso (Cookies::garantirVisitante), para o histórico de
 *   páginas do visitante existir desde a entrada no site.
 * - Com o OK: navegador completo e
 *   os cookies permitidos do visitante (Cookies::COOKIES_REGISTRAVEIS,
 *   coluna site_visits.cookies, pedido 2026-10-12). Sem o OK a coluna
 *   cookies fica vazia.
 * - Em todos: origem (UTM), aparelho (celular/tablet/computador) e o site
 *   de onde veio sem o "?..." (pode ter dado pessoal).
 * - Em todos: a origem classificada (OrigemVisita: Instagram, Google Ads,
 *   Direto, Interno...) e o nome do parâmetro de clique (fbclid, gclid...).
 *   O valor do clique só com o OK (pedido 2026-10-12), menos o fbclid, gravado
 *   sempre desde 2026-11-02 (pedido do Lira: sem a faixa de cookies, 111 de 124
 *   visitas vindas da Meta ficavam sem o valor).
 *
 * - Contagem de visitantes (painel e Indicadores, pedido 2026-10-11): o
 *   cookie kazakora_visitor é o visitante; sem o OK, um por IP no dia, e o
 *   IP que deu OK no dia entra no cookie (SiteVisit::visitantesPorDia). A
 *   página do OK conta (registrarOk).
 *
 * - Em todos: latitude, longitude e CEP aproximados do IP, da Cloudflare
 *   (LocalizacaoDaVisita, pedido 2026-10-24).
 *
 * - Em todos, desde 2026-11-12: o preço que a página de produto mostrou ao
 *   abrir e o frete que estava dentro dele (site_visits.preco_visto e
 *   frete_visto, regra em PrecoVisto). Não é dado pessoal.
 *
 * - Desde 2026-11-26 (pedido do Lira, "limpa isso"): robô não é gravado
 *   (BOT_PATTERN, rede da Meta e do Google) e a visita da equipe logada, do
 *   navegador da equipe, dos IPs da lista e da casa da equipe é gravada com
 *   site_visits.ignorada = motivo e não conta (VisitaIgnorada).
 *
 * Depois de 6 meses o IP, o navegador e a localização são apagados
 * (privacidade:limpar).
 */
class TrackSiteVisit
{
    /**
     * Robôs e programas que não são navegador (pedido 2026-10-12: curl,
     * scanners e monitores entravam como visita "Direto"). Ampliado em
     * 26/11/2026 (pedido do Lira, "limpa isso"): prévias de link, robôs de
     * IA e SEO, Playwright/Puppeteer, monitores e a auditoria do Pixel
     * (KazaKoraPixelAudit). Sem propriedade Unicode: o PCRE da produção é o 10.39.
     */
    public const BOT_PATTERN = '/bot|crawl|spider|slurp|preview|facebookexternalhit|facebookexternalua|facebookcatalog|meta-external|externalads|mediapartners|google-inspectiontool|googleother|google-read-aloud|google-safety|apis-google|feedfetcher|whatsapp|curl|wget|python|go-http|java\/|okhttp|axios|node-fetch|libwww|httpclient|guzzle|headless|phantomjs|selenium|playwright|puppeteer|scan|censys|zgrab|lighthouse|pagespeed|gtmetrix|uptime|pingdom|statuscake|site24x7|monitor|checkly|newrelic|datadog|pixelaudit|ahrefs|semrush|mj12|bytespider|petalbot|yandex|baidu|gptbot|chatgpt|claude|anthropic|perplexity|ccbot|amazonbot|applebot|dataforseo|screaming frog|embedly|vkshare|ia_archiver/i';

    /**
     * Rede da própria Meta (pedido 2026-10-25): o robô que confere os anúncios
     * navega com cara de celular (Chrome Android, iPhone) e entrava como
     * visita "Interno" (112 linhas em 25/10). Cliente de verdade nunca sai
     * daqui: o navegador do app do Facebook usa a internet do celular.
     */
    public const REDES_DA_META = [
        '2a03:2880::/32', '31.13.24.0/21', '31.13.64.0/18', '66.220.144.0/20', '69.63.176.0/20',
        '69.171.224.0/19', '157.240.0.0/16', '173.252.64.0/18', '129.134.0.0/16',
    ];

    /** Sessão: fbclid do anúncio, para o _fbc sair mesmo se o aceite vier depois, no checkout. */
    public const SESSAO_FBCLID = 'meta_fbclid';

    /** Sessão: gclid do anúncio do Google, para o _gcl_aw sair no aceite (2026-11-19). */
    public const SESSAO_GCLID = 'google_gclid';

    public function handle(Request $request, Closure $next): Response
    {
        // O cookie de visitante nasce antes da página, para o resto da
        // requisição (geolocalização, lead, checkout) já usar o mesmo código.
        if ($request->isMethod('get') && $this->paginaDaLoja($request)) {
            rescue(fn () => Cookies::garantirVisitante($request), null, false);
            rescue(fn () => self::guardarFbclid($request), null, false);
            rescue(fn () => self::guardarGclid($request), null, false);
            // Origem da venda (T0.3, 04/12/2026): UTMs e fbclid por 30 dias, gravados no pedido.
            rescue(fn () => UtmDoVisitante::guardar($request), null, false);
        }

        $response = $next($request);

        if ($this->shouldTrack($request, $response)) {
            rescue(fn () => $this->registrar($request), null, false);
        }

        return $response;
    }

    private function registrar(Request $request): void
    {
        $consentiu = Cookies::aceitou($request);
        $visitorId = Cookies::visitante($request);

        $referer = $request->headers->get('referer');

        self::gravar($request, $visitorId, $consentiu, self::caminho($request->path(), $request->query()), $this->origem($referer), [
            'utm_source' => $this->utm($request, 'utm_source', 80),
            'utm_medium' => $this->utm($request, 'utm_medium', 80),
            'utm_campaign' => $this->utm($request, 'utm_campaign', 120),
        ], $referer, OrigemVisita::clickId($request->query()));
    }

    /**
     * Clique de anúncio da Meta (?fbclid=): guarda na sessão com a hora do
     * clique. O Pixel só cria o _fbc se carregar nesta página; com o aceite
     * em 3 s, quem clica em Comprar antes perdia o vínculo com o anúncio
     * (2026-10-25). Cookies::registrarAceite cria o _fbc com isto, e a
     * passagem do checkout seguro leva junto.
     */
    private static function guardarFbclid(Request $request): void
    {
        $fbclid = $request->query('fbclid');

        if (is_string($fbclid) && preg_match('/^[A-Za-z0-9_\-]{10,500}$/', $fbclid) === 1) {
            $request->session()->put(self::SESSAO_FBCLID, ['valor' => $fbclid, 'em' => (int) floor(microtime(true) * 1000)]);
        }
    }

    /**
     * Clique de anúncio do Google (?gclid=, 2026-11-19): mesma ideia do
     * fbclid. A tag do Google Ads (Shared/tagGoogle.js) só carrega depois do
     * aceite, que pode vir só no Finalizar pedido; sem isto a compra perdia o
     * vínculo com o clique. Cookies::registrarAceite cria o _gcl_aw com isto.
     * Fica só na sessão (servidor), nenhum cookie novo antes do aceite.
     */
    private static function guardarGclid(Request $request): void
    {
        $gclid = $request->query('gclid');

        if (is_string($gclid) && preg_match('/^[A-Za-z0-9_\-]{10,300}$/', $gclid) === 1) {
            $request->session()->put(self::SESSAO_GCLID, ['valor' => $gclid, 'em' => time()]);
        }
    }

    /**
     * Visita contável da página em que o cliente deu OK (CookiesController):
     * sem ela, quem dá OK e sai sem abrir outra página nunca entra na conta.
     * Se a página já foi gravada há pouco (o cookie de visitante nasce no
     * primeiro acesso desde 25/10 e a faixa aceita sozinha em 3 s), só
     * completa aquela linha com o aceite: antes saíam duas visitas por entrada.
     */
    public static function registrarOk(Request $request, string $visitorId): void
    {
        $pagina = parse_url((string) $request->headers->get('referer'));
        $dominio = preg_replace('/^www\./', '', (string) parse_url((string) config('app.url'), PHP_URL_HOST));

        if (empty($pagina['host']) || ($dominio !== '' && preg_replace('/^www\./', '', $pagina['host']) !== $dominio)
            || str_starts_with($pagina['path'] ?? '/', '/admin') || self::naoENavegador($request)) {
            return;
        }

        $query = [];
        parse_str($pagina['query'] ?? '', $query);
        $utm = fn (string $campo, int $limite) => is_string($query[$campo] ?? null) && $query[$campo] !== '' ? Str::limit(strip_tags($query[$campo]), $limite, '') : null;

        $path = self::caminho($pagina['path'] ?? '/', $query);
        $recente = rescue(fn () => SiteVisit::query()->daLoja()
            ->where('visitor_id', $visitorId)
            ->where('path', Str::limit($path, 250, ''))
            ->where('created_at', '>=', now()->subMinutes(30))
            ->latest('id')
            ->first(), null, false);

        if ($recente) {
            $clique = OrigemVisita::clickId($query);
            $cookies = [...Cookies::doVisitante($request), Cookies::COOKIE_VISITANTE => $visitorId, Cookies::COOKIE_OK => Cookies::VERSAO];
            ksort($cookies);
            rescue(fn () => $recente->update([
                'consentiu' => true,
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'click_id' => $recente->click_id ?? $clique[1],
                'cookies' => $cookies,
            ]), null, false);

            return;
        }

        // O Referer aqui é a própria página da loja: sem UTM/clique, a origem é Interno.
        rescue(fn () => self::gravar($request, $visitorId, true, $path, null, [
            'utm_source' => $utm('utm_source', 80),
            'utm_medium' => $utm('utm_medium', 80),
            'utm_campaign' => $utm('utm_campaign', 120),
        ], (string) $request->headers->get('referer'), OrigemVisita::clickId($query), [
            // Estão sendo criados nesta mesma resposta (CookiesController).
            Cookies::COOKIE_VISITANTE => $visitorId,
            Cookies::COOKIE_OK => Cookies::VERSAO,
        ]), null, false);
    }

    /**
     * @param  array<string, ?string>  $utm
     * @param  ?string  $refererCompleto  Referer como veio, só para classificar a origem (não é gravado)
     * @param  array{0: ?string, 1: ?string}  $clique  [parâmetro, valor] de OrigemVisita::clickId
     * @param  array<string, string>  $cookiesNovos  cookies criados nesta resposta, ainda não enviados pelo navegador
     */
    private static function gravar(Request $request, string $visitorId, bool $consentiu, string $path, ?string $referer, array $utm, ?string $refererCompleto = null, array $clique = [null, null], array $cookiesNovos = []): void
    {
        $cookies = $consentiu ? [...Cookies::doVisitante($request), ...$cookiesNovos] : [];
        ksort($cookies);

        SiteVisit::create([
            'site' => SiteVisit::SITE_LOJA,
            'cookies' => $cookies === [] ? null : $cookies,
            'visitor_id' => $visitorId,
            'user_id' => $request->user()?->id,
            'path' => Str::limit('/'.ltrim($path, '/'), 250, ''),
            // Página de produto: o preço que ela mostrou ao abrir e o frete dentro dele (PrecoVisto, 2026-11-12).
            ...PrecoVisto::daRequisicao($request),
            'referer' => $referer,
            'user_agent' => $consentiu ? Str::limit((string) $request->userAgent(), 250, '') : null,
            'ip' => $request->ip(),
            ...LocalizacaoDaVisita::doRequest($request),
            ...$utm,
            'origem' => OrigemVisita::classificar($refererCompleto, $utm, $clique[0]),
            'click_id_param' => $clique[0],
            'click_id' => $consentiu || $clique[0] === 'fbclid' ? $clique[1] : null,
            'dispositivo' => self::dispositivo((string) $request->userAgent()),
            'consentiu' => $consentiu,
            // Equipe, IP da lista ou casa da equipe: grava marcada e não conta (VisitaIgnorada, 26/11/2026).
            'ignorada' => rescue(fn () => VisitaIgnorada::daRequisicao($request, $visitorId), null, false),
        ]);
    }

    /**
     * Caminho gravado (2026-11-20, tela Comportamento): o departamento e a
     * busca da vitrine são o "/" com ?categoria= / ?search=, e se perdiam no
     * Início. O departamento fica como "/?categoria=<slug>"; a busca vira
     * "/?busca", sem o que foi digitado.
     *
     * @param  array<string, mixed>  $query
     */
    public static function caminho(string $path, array $query): string
    {
        $path = '/'.ltrim($path, '/');
        if ($path !== '/') {
            return $path;
        }
        $categoria = $query['categoria'] ?? null;
        if (is_string($categoria) && preg_match('/^[a-z0-9-]{1,80}$/', $categoria) === 1) {
            return '/?categoria='.$categoria;
        }
        $busca = $query['search'] ?? null;

        return is_string($busca) && trim($busca) !== '' ? '/?busca' : '/';
    }

    /** Site de onde veio, sem o "?..." (busca, e-mail e afins ficam de fora). */
    private function origem(?string $referer): ?string
    {
        if (! $referer) {
            return null;
        }

        $partes = parse_url($referer);
        if (empty($partes['host'])) {
            return null;
        }

        return Str::limit(($partes['scheme'] ?? 'https').'://'.$partes['host'].($partes['path'] ?? ''), 250, '');
    }

    private function utm(Request $request, string $campo, int $limite): ?string
    {
        $valor = $request->query($campo);

        return is_string($valor) && $valor !== '' ? Str::limit(strip_tags($valor), $limite, '') : null;
    }

    public static function dispositivo(string $userAgent): string
    {
        return match (true) {
            (bool) preg_match('/ipad|tablet|kindle|playbook|silk/i', $userAgent) => 'tablet',
            (bool) preg_match('/mobi|android|iphone|ipod|opera mini|iemobile/i', $userAgent) => 'celular',
            default => 'computador',
        };
    }

    private function shouldTrack(Request $request, Response $response): bool
    {
        if (! $request->isMethod('get') || $response->getStatusCode() !== 200) {
            return false;
        }

        // Só o site da loja (pedido 2026-10-11: "é somente o kazakora.com,
        // não misturar com nenhuma plataforma"): acesso pelo IP, pelo
        // homolog ou por outro domínio apontado pra cá não conta.
        if (! $this->paginaDaLoja($request)) {
            return false;
        }

        return ! $request->headers->has('X-Inertia-Partial-Component');
    }

    /** Página da loja aberta por navegador: domínio da loja, fora do admin e dos arquivos. */
    private function paginaDaLoja(Request $request): bool
    {
        if (! self::dominioDaLoja($request)) {
            return false;
        }

        if ($request->is('admin*') || $request->is('build/*') || $request->is('storage/*')) {
            return false;
        }

        return ! self::naoENavegador($request);
    }

    /** A requisição veio pelo domínio da loja (APP_URL), não pelo IP nem por outro domínio. */
    public static function dominioDaLoja(Request $request): bool
    {
        $dominio = preg_replace('/^www\./', '', (string) parse_url((string) config('app.url'), PHP_URL_HOST));

        // O checkout em seguro.<loja> (2026-10-23) também é o site da loja.
        $host = preg_replace('/^(www|seguro)\./', '', $request->getHost());

        return $dominio === '' || $host === $dominio;
    }

    /**
     * Todo navegador de verdade se apresenta como "Mozilla/..." e, quando
     * manda Referer http(s), manda com caminho ("https://site.com/"). Referer
     * sem caminho ("http://kazakora.com") é robô fingindo que veio da loja.
     */
    public static function naoENavegador(Request $request): bool
    {
        $userAgent = (string) $request->userAgent();

        if (! str_starts_with($userAgent, 'Mozilla/') || preg_match(self::BOT_PATTERN, $userAgent) === 1) {
            return true;
        }

        if (VisitaIgnorada::redeDeRobo($request->ip())) {
            return true;
        }

        $referer = (string) $request->headers->get('referer');

        return preg_match('#^https?://[^/?\#]+$#i', $referer) === 1;
    }
}
