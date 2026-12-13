<?php

use App\Http\Middleware\AuthenticateKoraFlex;
use App\Http\Middleware\BloquearIndexacaoForaDoDominio;
use App\Http\Middleware\AuthenticatePrintAgent;
use App\Http\Middleware\EnsureApiPartnerIsActive;
use App\Http\Middleware\EnsureHasPermission;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\EnsureUserIsStaff;
use App\Http\Middleware\ExpireStaleSession;
use App\Http\Middleware\GuardarCupomDaUrl;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\LogApiRequest;
use App\Http\Middleware\PreventBrowserCaching;
use App\Http\Middleware\TrackSiteVisit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Exceptions\InvalidSignatureException;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Laravel\Sanctum\Http\Middleware\CheckForAnyAbility;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // API dos apps de vendas (2026-11-19), fora de /api/* por causa do CORS.
        then: function () {
            \Illuminate\Support\Facades\Route::middleware('api')->prefix('api-apps-vendas')
                ->group(base_path('routes/apps_vendas.php'));
            // Funil dos infoprodutos e mapa de cliques (2026-11-19), fora de /api/* pelo mesmo motivo.
            \Illuminate\Support\Facades\Route::middleware('api')->prefix('api-infoprodutos')
                ->group(base_path('routes/infoprodutos.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Laravel defaults this to route('login'); the route was renamed to
        // 'entrar' as part of translating every route name to pt-BR.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('kora-zap', 'kora-zap/*') ? url('/kora-zap/entrar') : route('entrar'));
        $middleware->web(prepend: [\App\Http\Middleware\KoraZapContext::class]);

        // O site passa pelo Cloudflare: sem isso, $request->ip() era sempre
        // o IP do Cloudflare (site_visits, cookies, contato, rate limit).
        // Confia só nas faixas oficiais (cloudflare.com/ips) e só no
        // X-Forwarded-For; quem chama a VPS direto não consegue forjar o IP.
        // Proto/Host ficam de fora de propósito (ver shopee.push_url).
        $middleware->trustProxies(
            at: [
                '173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22',
                '141.101.64.0/18', '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20',
                '197.234.240.0/22', '198.41.128.0/17', '162.158.0.0/15', '104.16.0.0/13',
                '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
                '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32',
                '2405:8100::/32', '2a06:98c0::/29', '2c0f:f248::/32',
            ],
            headers: Request::HEADER_X_FORWARDED_FOR,
        );

        // _fbc criado pelo servidor (Cookies::criarFbc) tem que sair legível para o Pixel.
        // _gcl_aw (Cookies::criarGclAw, 2026-11-19) idem, para a tag do Google Ads.
        $middleware->encryptCookies(except: ['_fbc', '_fbp', '_gcl_aw']);

        $middleware->web(append: [
            // Antes do Inertia: os preços da loja já saem com o frete (2026-10-12).
            \App\Http\Middleware\AtivarFreteEmbutido::class,
            // Carrinho salvo no aparelho (2026-12-04): antes do Inertia contar os itens.
            \App\Http\Middleware\RestaurarCarrinhoSalvo::class,
            HandleInertiaRequests::class,
            TrackSiteVisit::class,
            // Lugar aproximado do IP por sessão, base do frete pela localização (2026-10-24).
            \App\Http\Middleware\RegistrarGeoDoVisitante::class,
            PreventBrowserCaching::class,
            ExpireStaleSession::class,
            GuardarCupomDaUrl::class,
            // Depois do cupom da URL: ele já entra no rascunho que a passagem leva.
            \App\Http\Middleware\RedirecionarCheckoutSeguro::class,
            BloquearIndexacaoForaDoDominio::class,
        ]);

        // Site da requisição nas rotas /api/ferrakora/* e /api/beautykora/*
        // (Ofertas Relâmpago por empresa, 2026-10-14). A loja KazaKora é
        // definida no AtivarFreteEmbutido, junto com o frete.
        $middleware->api(append: [
            \App\Http\Middleware\DefinirSiteAtual::class,
        ]);

        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
            'staff' => EnsureUserIsStaff::class,
            'permission' => EnsureHasPermission::class,
            'print.agent' => AuthenticatePrintAgent::class,
            'koraflex' => AuthenticateKoraFlex::class,
            'vids' => \App\Http\Middleware\AuthenticateVids::class,
            'log.api' => LogApiRequest::class,
            // Sanctum 4.x parou de registrar esses alias sozinho (era
            // automático em versões antigas) — confirmado lendo o
            // SanctumServiceProvider da versão instalada (^4.3). Sem isso,
            // qualquer rota com `abilities:...` explodia com "Target class
            // [abilities] does not exist" em vez de simplesmente barrar
            // quem não tem a ability certa.
            'abilities' => CheckAbilities::class,
            'ability' => CheckForAnyAbility::class,
            'api.partner.active' => EnsureApiPartnerIsActive::class,
            // Um contador por rota (27/11/2026): o padrão do Laravel somava todas as
            // rotas do mesmo IP e o "Finalizar" do checkout voltava 429. Ver LimitePorRota.
            'throttle' => \App\Http\Middleware\LimitePorRota::class,
        ]);

        // log.api precisa rodar POR FORA do auth pra registrar os 401/403
        // da API pública (ver LogApiRequest). Só listar ele primeiro na
        // rota não basta: o Laravel reordena os middlewares pela lista de
        // prioridade, e o SubstituteBindings do grupo 'api' puxava o
        // Authenticate pra frente do log — token inválido nunca entrava na
        // trilha de auditoria.
        $middleware->prependToPriorityList(
            before: \Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests::class,
            prepend: LogApiRequest::class,
        );

        // The 'api' group has no session/CSRF middleware to begin with, but the
        // webhook is listed explicitly so it stays exempt even if it's ever
        // moved under the 'web' group.
        $middleware->validateCsrfTokens(except: [
            'api/mercadolivre/webhook',
            'api/stripe/webhook',
            'api/mercadopago/webhook',
            'api/shopee/webhook',
            'api/webhooks/whatsapp',
            'api/webhooks/17track',
            'api/whatsapp/webhook',
            'api/bling/webhook',
            // sendBeacon não manda o X-XSRF-TOKEN; a rota só grava contagem
            // anônima, confere Origin/Sec-Fetch-Site e tem limite por minuto
            // (CheckoutEventosController, 2026-10-23).
            'finalizacao/eventos',
            // Saída da newsletter com 1 clique (RFC 8058): o Gmail/Yahoo manda
            // POST sem token; a rota só descadastra o dono do token.
            'newsletter/sair/*',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || ($request->expectsJson() && ($request->is('blog/*') || $request->is('admin/editorial/*') || $request->is('newsletter'))),
        );

        // Pedido 2026-10-18: visitante deslogado que bate numa página restrita
        // vai para o login (e volta para a mesma página depois de entrar) em
        // vez de ver o "403 Proibido". Quem está logado e não tem permissão
        // continua vendo o 403. Link assinado vencido (InvalidSignatureException)
        // e chamadas JSON/API ficam como estão.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request) {
            if ($e->getStatusCode() !== 403
                || $e instanceof InvalidSignatureException
                || $request->expectsJson()
                || $request->is('api/*')
                || $request->user() !== null) {
                return null;
            }

            return redirect()->guest(route('entrar'));
        });
    })->create();
