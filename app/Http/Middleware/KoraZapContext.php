<?php
namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Runs before cookie/session middleware; never changes other hosts or prefixes. */
class KoraZapContext
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!$request->is('kora-zap', 'kora-zap/*')) return $next($request);
        if (parse_url($request->server('REQUEST_URI'), PHP_URL_PATH) === '/kora-zap' && $request->isMethod('GET')) {
            return new \Symfony\Component\HttpFoundation\RedirectResponse($request->getSchemeAndHttpHost().'/kora-zap/'.($request->getQueryString() ? '?'.$request->getQueryString() : ''), 308);
        }
        // Arquivos de apoio (manifesto, worker, ícones) não são tela. O Safari
        // os pede levando o cookie da sessão, e o Laravel guardava o endereço
        // como "página anterior"; o login errado voltava (back()) para o
        // manifesto e o iPhone mostrava "erro de Inertia" com o JSON (05/12/2026).
        // Marcado como XHR, o StartSession não guarda o endereço.
        if ($request->is('kora-zap/manifest.webmanifest', 'kora-zap/sw.js', 'kora-zap/icons/*', 'kora-zap/build/*')) {
            $request->headers->set('X-Requested-With', 'XMLHttpRequest');
        }
        $previous = config('session');
        config(['session.domain' => null, 'session.secure' => true, 'session.http_only' => true, 'session.same_site' => 'lax']);
        try {
            $response = $next($request);
            if (in_array($response->getStatusCode(), [301,302,303,307,308,409], true)) {
                $header = $response->getStatusCode() === 409 ? 'X-Inertia-Location' : 'Location';
                $location = $response->headers->get($header);
                if ($location === url('/entrar') || $location === url('/entrar/codigo')) {
                    $response->headers->set($header, url('/kora-zap'.parse_url($location, PHP_URL_PATH)));
                }
            }
            $response->headers->set('Cache-Control', 'no-store, private');
            $response->headers->set('Permissions-Policy', 'microphone=(self)');
            return $response;
        } finally {
            config(['session' => $previous]);
        }
    }
}
