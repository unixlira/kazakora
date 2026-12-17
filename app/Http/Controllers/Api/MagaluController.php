<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Magalu\Exceptions\MagaluException;
use App\Services\Magalu\MagaluAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** OAuth do ID Magalu: ver MagaluAuthService. */
class MagaluController extends Controller
{
    /** Endereços sem /admin (o nginx devolve 404): o painel mora em painel.kazakora.com. */
    private const HOSTS_SEM_PAINEL = ['kazakora.com', 'www.kazakora.com'];

    public function __construct(private readonly MagaluAuthService $auth) {}

    public function redirectToAuth(): RedirectResponse
    {
        try {
            return redirect()->away($this->auth->getAuthorizationUrl());
        } catch (MagaluException $exception) {
            return redirect('/admin/integracoes')->with('error', $exception->getMessage());
        }
    }

    public function callback(Request $request): RedirectResponse|Response
    {
        if (! $request->filled('code')) {
            return $this->voltar($request, 'error', 'A Magalu não devolveu o código de autorização: '.$request->query('error_description', $request->query('error', 'sem detalhe')));
        }

        try {
            $this->auth->handleCallback((string) $request->query('code'), $request->query('state'));
        } catch (MagaluException $exception) {
            return $this->voltar($request, 'error', $exception->getMessage());
        }

        return $this->voltar($request, 'success', 'Magalu conectada pela API direta.');
    }

    /**
     * O redirect_uri cadastrado no ID Magalu é kazakora.com, onde /admin dá
     * 404 e a sessão do painel não existe (mesmo caso do Melhor Envio,
     * #3978). Sucesso volta para o card no painel; erro mostra o motivo
     * numa página simples, já que o flash não atravessa de domínio.
     */
    private function voltar(Request $request, string $tipo, string $mensagem): RedirectResponse|Response
    {
        if (! in_array($request->getHost(), self::HOSTS_SEM_PAINEL, true)) {
            return redirect('/admin/integracoes')->with($tipo, $mensagem);
        }

        $painel = rtrim((string) config('services.webpush.painel_url', 'https://painel.kazakora.com'), '/').'/admin/integracoes';

        if ($tipo === 'success') {
            return redirect()->away($painel.'?magalu=conectada');
        }

        return response(
            '<!DOCTYPE html><html lang="pt-BR"><meta charset="utf-8"><title>Magalu não conectada</title>'
            .'<body style="font-family:sans-serif;max-width:560px;margin:60px auto;padding:0 16px">'
            .'<h1>Magalu não conectada</h1><p>'.e($mensagem).'</p>'
            .'<p><a href="'.e($painel).'">Voltar para Integrações no painel</a></p></body></html>',
            422,
        );
    }
}
