<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Recaller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pedido explícito 2026-08-09: encerrar a sessão de verdade depois de 8h,
 * mesmo com atividade constante — SESSION_LIFETIME (config/session.php) por
 * si só é uma janela DESLIZANTE (renova a cada request), nunca expira
 * sozinha enquanto tiver uso; isso aqui é um teto absoluto contado a partir
 * do login, complementar ao [[PreventBrowserCaching]] (a causa raiz do bug
 * de "abre com JSON cru").
 *
 * `login_at` é gravado no listener do evento Login (AppServiceProvider) —
 * cobre login normal, "lembrar-me" e o login feito no código (cadastro),
 * todos disparam esse mesmo evento nativo do Laravel. Esse
 * middleware também inicializa `login_at` sozinho na primeira vez que vê
 * uma sessão autenticada sem essa marca (sessão de antes do recurso
 * existir) — evita derrubar todo mundo de uma vez no deploy.
 */
class ExpireStaleSession
{
    private const MAX_SESSION_HOURS = 8;

    public function handle(Request $request, Closure $next): Response
    {
        if (Auth::check()) {
            $loginAt = $request->session()->get('login_at');

            // Sessão de antes desse recurso existir (ou autenticada fora do
            // fluxo normal de login, ex.: actingAs() nos testes) não tem
            // login_at ainda — em vez de forçar logout às cegas, começa a
            // contar a partir de agora. O teto de 8h passa a valer de fato
            // a partir da próxima vez que a pessoa logar de verdade.
            if ($loginAt === null) {
                $request->session()->put('login_at', now()->timestamp);
            } elseif (now()->timestamp - $loginAt >= self::MAX_SESSION_HOURS * 3600) {
                // App de celular das conversas (29/11/2026): quem entrou com
                // "Lembrar de mim" NESTE aparelho não precisa logar de novo a
                // cada 8h. A exceção vale apenas neste request, com cookie
                // válido do mesmo usuário. Não renova login_at: a marca absoluta
                // do painel permanece vencida inclusive após uma chamada ao app.
                if ($this->appLembrado($request)) {
                    return $next($request);
                }

                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                return Inertia::location(route('entrar'));
            }
        }

        return $next($request);
    }

    public const CABECALHO_APP = 'X-Kora-App';

    private function appLembrado(Request $request): bool
    {
        $doApp = $request->is('kora-zap', 'kora-zap/*') || $request->is('admin/app/whatsapp') || $request->is('admin/app/whatsapp/*')
            || ($request->is('admin/whatsapp/conversas', 'admin/whatsapp/conversas/*')
                && $request->headers->get(self::CABECALHO_APP) === '1');
        if (! $doApp) {
            return false;
        }

        $guard = Auth::guard('web');
        $valor = $request->cookies->get($guard->getRecallerName());
        if (! is_string($valor) || $valor === '') {
            return false;
        }

        $recaller = new Recaller($valor);
        $user = $guard->user();
        $token = (string) $user?->getRememberToken();

        return $recaller->valid()
            && $token !== ''
            && (string) $recaller->id() === (string) $user->getAuthIdentifier()
            && hash_equals($token, (string) $recaller->token());
    }
}
