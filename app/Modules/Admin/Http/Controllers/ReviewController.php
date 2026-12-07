<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Models\Review;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * CRUD de avaliações no admin (pedido explícito 2026-08-16) — lista/vê/edita
 * tanto avaliações reais do site quanto as importadas dos marketplaces
 * (ver ReviewImportService). Diferente do storefront público, o admin PODE
 * ver de qual canal cada uma veio (->makeVisible) — é justamente pra dar
 * esse controle interno que a tela existe; a regra de "não identificar a
 * plataforma" é só pro público, ver Review::$hidden.
 */
class ReviewController extends Controller
{
    /**
     * Abas da tela (pedido do Lira 07/12/2026: "uma tela de avaliações do site e dos pedidos").
     * Abre em "site": quem avaliou pela página do produto (conta do site) ou pelo link
     * do pedido. "marketplaces" são as avaliações dos nossos pedidos na Shopee/ML/TikTok/
     * Amazon; "importadas" são as copiadas de outras lojas ou sem origem.
     */
    public const ORIGENS = ['site', 'marketplaces', 'importadas', 'todas'];

    private const CANAIS_MARKETPLACE = ['shopee', 'mercado_livre', 'tiktok_shop', 'amazon'];

    private function filtrarOrigem(Builder $query, string $origem): Builder
    {
        $doSite = fn (Builder $q) => $q->whereNotNull('order_id')->orWhereNotNull('user_id');

        return match ($origem) {
            'site' => $query->where($doSite),
            'marketplaces' => $query->whereIn('channel', self::CANAIS_MARKETPLACE)->whereNull('order_id')->whereNull('user_id'),
            'importadas' => $query->whereNull('order_id')->whereNull('user_id')
                ->where(fn (Builder $q) => $q->whereNull('channel')->orWhereNotIn('channel', self::CANAIS_MARKETPLACE)),
            default => $query,
        };
    }

    public function index(Request $request): Response
    {
        $origem = in_array($request->query('origem'), self::ORIGENS, true) ? $request->query('origem') : 'site';

        $reviews = $this->filtrarOrigem(Review::query(), $origem)
            ->with(['product:id,name,slug', 'user:id,name'])
            ->withCount('images')
            ->latest()
            ->get()
            ->makeVisible(['channel', 'external_id', 'order_id']);

        $contagem = collect(self::ORIGENS)->mapWithKeys(fn (string $o) => [$o => $this->filtrarOrigem(Review::query(), $o)->count()]);

        return Inertia::render('Admin/Reviews/Index', [
            'reviews' => $reviews,
            'origem' => $origem,
            'contagemOrigem' => $contagem,
        ]);
    }

    public function show(Review $review): Response
    {
        $review->load(['product:id,name,slug', 'user:id,name', 'images']);
        $review->makeVisible(['channel', 'external_id']);

        return Inertia::render('Admin/Reviews/Show', [
            'review' => $review,
        ]);
    }

    public function edit(Review $review): Response
    {
        $review->load(['product:id,name,slug', 'user:id,name', 'images']);
        $review->makeVisible(['channel', 'external_id']);

        return Inertia::render('Admin/Reviews/Edit', [
            'review' => $review,
        ]);
    }

    public function update(Request $request, Review $review): RedirectResponse
    {
        $validated = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'reviewer_name' => ['nullable', 'string', 'max:255'],
        ]);

        // reviewer_name só se aplica quando não há usuário real vinculado
        // (avaliação importada) — editar o nome de uma avaliação do site
        // não faria sentido, ela sempre mostra review.user.name.
        if ($review->user_id) {
            unset($validated['reviewer_name']);
        }

        $review->update($validated);

        return redirect()->route('admin.avaliacoes.listar')->with('success', 'Avaliação atualizada.');
    }

    public function destroy(Review $review): RedirectResponse
    {
        $review->delete();

        return back()->with('success', 'Avaliação removida.');
    }
}
