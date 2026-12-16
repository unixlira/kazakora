<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Magalu\Exceptions\MagaluException;
use App\Services\Magalu\MagaluAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** OAuth do ID Magalu: ver MagaluAuthService. */
class MagaluController extends Controller
{
    public function __construct(private readonly MagaluAuthService $auth) {}

    public function redirectToAuth(): RedirectResponse
    {
        try {
            return redirect()->away($this->auth->getAuthorizationUrl());
        } catch (MagaluException $exception) {
            return redirect('/admin/integracoes')->with('error', $exception->getMessage());
        }
    }

    public function callback(Request $request): RedirectResponse
    {
        if (! $request->filled('code')) {
            return redirect('/admin/integracoes')->with('error', 'A Magalu não devolveu o código de autorização: '.$request->query('error_description', $request->query('error', 'sem detalhe')));
        }

        try {
            $this->auth->handleCallback((string) $request->query('code'), $request->query('state'));
        } catch (MagaluException $exception) {
            return redirect('/admin/integracoes')->with('error', $exception->getMessage());
        }

        return redirect('/admin/integracoes')->with('success', 'Magalu conectada pela API direta.');
    }
}
