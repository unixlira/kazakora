<?php

namespace App\Modules\Auth\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\Auth\Http\Requests\LoginRequest;
use App\Modules\Auth\Support\CodigoLoginAdmin;
use App\Modules\Catalog\Support\ModalAvaliacao;
use App\Modules\Inventory\Support\LowStockAlertService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class AuthenticatedSessionController extends Controller
{
    /** Endereços da loja onde o nginx devolve 404 para /admin (sites-enabled/kazakora). */
    private const HOSTS_SEM_PAINEL = ['kazakora.com', 'www.kazakora.com'];

    /** Onde o painel mora (mesmo endereço do link Painel Admin da loja). */
    private const PAINEL_URL = 'https://painel.kazakora.com';

    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'authPrefix' => request()->is('kora-zap/*') ? '/kora-zap' : '',
            'canResetPassword' => true,
            // Quem chega pelo app de celular das conversas (/admin/app/whatsapp)
            // já vem com "Lembrar de mim" marcado (29/11/2026).
            'lembrarPadrao' => str_contains((string) session('url.intended'), '/admin/app/'),
        ]);
    }

    public function store(LoginRequest $request, LowStockAlertService $lowStockAlert, CodigoLoginAdmin $codigoLogin): HttpResponse
    {
        $user = $request->validarCredenciais();

        // Login em 2 fatores do admin (auditoria 2026-11-25): senha certa de
        // quem entra no painel ainda não abre a sessão; vai um código por
        // e-mail e a sessão só abre em CodigoLoginController. Cliente segue direto.
        if ($user instanceof User && $codigoLogin->exigePara($user, $request)) {
            $request->session()->regenerate();
            $request->session()->put(CodigoLoginController::SESSAO, [
                'user_id' => $user->getKey(),
                'remember' => $request->boolean('remember'),
                'em' => now()->getTimestamp(),
            ]);

            CodigoLoginController::enviarCodigo($codigoLogin, $user, 'email');

            return redirect()->to($request->is('kora-zap/*') ? '/kora-zap/entrar/codigo' : route('entrar.codigo'));
        }

        Auth::guard('web')->login($user, $request->boolean('remember'));

        $request->session()->regenerate();

        return $this->concluirLogin($request, $user, $lowStockAlert);
    }

    /**
     * Para onde vai quem acabou de entrar (senha, ou senha + código do admin).
     */
    public function concluirLogin(Request $request, User $user, LowStockAlertService $lowStockAlert): HttpResponse
    {
        $isAdmin = $user->role === User::ROLE_ADMIN;
        if ($request->is('kora-zap/*')) {
            $intended = (string) $request->session()->pull('url.intended', '/kora-zap');
            $parts = parse_url($intended);
            $path = $parts['path'] ?? '';
            $safe = $parts !== false && !isset($parts['user'], $parts['pass'])
                && (!isset($parts['host']) || ($parts['host'] === $request->getHost() && ($parts['scheme'] ?? '') === $request->getScheme() && ($parts['port'] ?? $request->getPort()) === $request->getPort()))
                // Só a tela do app. Endereço de API (conversas/atualizacoes),
                // sw.js ou manifesto guardado como "intended" quando a sessão
                // expirou levava o login a uma resposta que não é página
                // Inertia, e o iPhone mostrava "erro de Inertia" (05/12/2026).
                && ($path === '/kora-zap' || $path === '/kora-zap/')
                && !str_contains($path, '..') && !str_contains($intended, '\\');
            return redirect()->to($safe ? $path.(isset($parts['query']) ? '?'.$parts['query'] : '') : '/kora-zap');
        }

        // Correção 2026-10-22: em kazakora.com o nginx bloqueia /admin (404),
        // o painel mora em painel.kazakora.com. Admin que entra pela loja vai
        // para o painel já logado: a sessão é presa ao endereço
        // (SESSION_DOMAIN=null), então ele leva um link assinado de uso único
        // que abre a sessão lá (entrarNoPainel).
        $painelNesteEndereco = ! in_array($request->getHost(), self::HOSTS_SEM_PAINEL, true);

        if ($isAdmin && ! $painelNesteEndereco) {
            $request->session()->forget('url.intended');

            $link = URL::temporarySignedRoute('entrar.painel', now()->addMinute(), ['user' => $user->id], absolute: false);

            // Login é POST do Inertia: endereço de outro domínio só com location().
            return Inertia::location(self::PAINEL_URL.$link);
        }

        // Modal "Avalie sua compra" (2026-10-23): só cliente, na loja.
        if (! $isAdmin) {
            ModalAvaliacao::ativar($request->session());
        }

        if ($isAdmin) {
            $this->alertarEstoqueBaixo($request, $user, $lowStockAlert);
        }

        // Correção 2026-08-20: o modal de estoque baixo só existe dentro do
        // AdminLayout agora (antes vazava pra loja também). Sem URL
        // "intended" salva, admin cai direto no painel — senão o flash
        // de estoque baixo nunca teria layout pra aparecer.
        $default = $isAdmin ? route('admin.painel') : route('catalogo.inicio');

        return redirect()->intended($default);
    }

    /**
     * Abre no painel a sessão do admin que entrou pela loja. Link assinado,
     * vale 1 minuto e uma vez só.
     */
    public function entrarNoPainel(Request $request, User $user, LowStockAlertService $lowStockAlert): RedirectResponse
    {
        $usado = ! Cache::add('entrar-painel:'.hash('sha256', (string) $request->query('signature')), true, now()->addMinutes(2));

        abort_if($usado || $user->role !== User::ROLE_ADMIN, 403);

        if (! Auth::check() || Auth::id() !== $user->id) {
            Auth::guard('web')->login($user);
            $request->session()->regenerate();
            $this->alertarEstoqueBaixo($request, $user, $lowStockAlert);
        }

        return redirect()->route('admin.painel');
    }

    /**
     * Estoque baixo no login, só pra admin (pedido 2026-08-16): vira aviso no
     * sino de notificações. O modal que abria ao entrar no painel saiu a
     * pedido do Lira em 2026-11-10; a notificação continua.
     */
    private function alertarEstoqueBaixo(Request $request, User $user, LowStockAlertService $lowStockAlert): void
    {
        $lowStockAlert->checkAndNotify($user);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->to($request->is('kora-zap/*') ? '/kora-zap/entrar' : route('catalogo.inicio'));
    }
}
