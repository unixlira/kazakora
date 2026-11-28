<?php

namespace App\Modules\Cart\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Http\Middleware\TrackSiteVisit;
use App\Modules\Analytics\Models\CheckoutEvento;
use App\Modules\Cart\Models\CarrinhoAbandonadoSequencia;
use App\Modules\Cart\Models\CartSnapshot;
use App\Modules\Marketing\Support\ForaDoMarketing;
use App\Modules\WhatsApp\Support\WhatsAppNumeros;
use App\Support\SiteAtual;
use App\Modules\Cart\Support\CartManager;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Http\Controllers\CheckoutController;
use App\Modules\Checkout\Models\Coupon;
use App\Modules\Checkout\Support\BlackFriday;
use App\Modules\Checkout\Jobs\EnviarEventoMetaJob;
use App\Services\Meta\ConversoesMeta;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

class CartController extends Controller
{
    public function __construct(private readonly CartManager $cart)
    {
    }

    public function index(Request $request): Response
    {
        // Abriu o carrinho no meio de uma compra direta ("Alterar itens do
        // carrinho"): o item dela vai para o carrinho normal, não some.
        $this->cart->levarCompraDiretaParaCarrinho();

        $items = $this->cart->items();
        // Black Friday automática (2026-11-24): carrinho recuperado ou aberto já leva o BLACKFRIDAY.
        BlackFriday::aplicarNoRascunho($request->session(), $items, $request->user());

        return Inertia::render('Cart/Index', [
            'items' => $items,
            'total' => $this->cart->total(),
            'cupomBlackFriday' => $this->cupomBlackFriday($request, $items),
        ]);
    }

    /**
     * Linha "Cupom BLACKFRIDAY -R$ X" do carrinho, com a conta do checkout
     * (base sem Oferta do Dia/Relâmpago). Null quando o cupom do rascunho não
     * é o da Black Friday automática.
     *
     * @return array{code: string, valor: float}|null
     */
    private function cupomBlackFriday(Request $request, $items): ?array
    {
        $cupom = BlackFriday::cupom();
        $codigo = Coupon::normalizar($request->session()->get(CheckoutController::SESSION_KEY.'.coupon_code') ?? '');
        if (! $cupom || $codigo !== $cupom->code) {
            return null;
        }
        $valor = $cupom->discountFor(Coupon::baseDosItens($items, $cupom));

        return $valor > 0 ? ['code' => $cupom->code, 'valor' => $valor] : null;
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $product = Product::query()->findOrFail($data['product_id']);

        if (! $product->naKazaKora() || $product->stock < 1) {
            return back()->withErrors(['product_id' => 'Produto indisponível.']);
        }

        $quantidade = min($data['quantity'], $product->stock);
        $this->cart->add($product->id, $quantidade);
        // Black Friday automática (2026-11-24): o BLACKFRIDAY entra junto com o produto.
        BlackFriday::aplicarNoRascunho($request->session(), $this->cart->items(), $request->user());
        $this->addToCartNaMeta($request, $product, $quantidade);
        $this->registrarNoFunil($request, $product->id);

        return back()->with('success', 'Produto adicionado ao carrinho.');
    }

    public function update(Request $request, int $product): RedirectResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0'],
        ]);

        $this->cart->update($product, $data['quantity']);

        return back();
    }

    public function destroy(int $product): RedirectResponse
    {
        $this->cart->remove($product);

        return back();
    }

    /** Botão "Finalizar minha compra" do e-mail de carrinho abandonado. */
    public function recuperar(int $carrinho): RedirectResponse
    {
        $snapshot = CartSnapshot::find($carrinho);

        if (! $snapshot) {
            return redirect()->route('carrinho.ver')->with('warning', 'Esse carrinho não existe mais — talvez você já tenha finalizado a compra.');
        }

        $this->cart->restaurar($snapshot);

        return redirect()->route('carrinho.ver');
    }

    /** "Não quero mais receber lembretes deste carrinho". */
    public function pararLembretes(int $carrinho): RedirectResponse
    {
        CartSnapshot::query()->whereKey($carrinho)->update(['lembretes_parados' => true]);

        return redirect()->route('catalogo.inicio')->with('success', 'Pronto! Não vamos mais mandar lembretes desse carrinho.');
    }

    /**
     * "Não quero mais receber" do e-mail da sequência de carrinho abandonado
     * (2026-11-21): tira o e-mail do marketing por e-mail (carrinho, Caderno,
     * cupons). O WhatsApp tem o próprio botão Sair.
     */
    public function pararSequencia(int $registro, ForaDoMarketing $foraDoMarketing): RedirectResponse
    {
        $carrinho = CarrinhoAbandonadoSequencia::find($registro);

        if ($carrinho) {
            // Link do e-mail: sai só do marketing por e-mail; o WhatsApp segue (28/11/2026).
            $foraDoMarketing->sairDoEmail($carrinho->email, ForaDoMarketing::ORIGEM_EMAIL_CARRINHO);
            if (! $carrinho->fresh()->parado && $foraDoMarketing->saiuDeTodosOsCanais($carrinho->email, $carrinho->telefone)) {
                $carrinho->parar(CarrinhoAbandonadoSequencia::PAROU_PEDIU);
            }
        }

        if ($carrinho?->site === SiteAtual::FERRAKORA) {
            return redirect()->away(WhatsAppNumeros::site(WhatsAppNumeros::FERRAKORA));
        }

        return redirect()->route('catalogo.inicio')->with('success', 'Pronto! Você não vai mais receber nossas mensagens de ofertas.');
    }

    /**
     * "Comprar" na página do produto (pedido 2026-10-11): vai direto para a
     * finalização só com este item, sem mexer no carrinho.
     */
    public function comprarAgora(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $product = Product::query()->naKazaKora()->findOrFail($data['product_id']);

        if ($product->stock < 1) {
            return back()->withErrors(['cart' => 'Produto esgotado.']);
        }

        $quantidade = min($data['quantity'], $product->stock);
        $this->cart->iniciarCompraDireta($product->id, $quantidade);
        $this->addToCartNaMeta($request, $product, $quantidade);
        $this->registrarNoFunil($request, $product->id);

        return redirect()->route('finalizacao.entrega');
    }

    /**
     * Funil da tela Comportamento (2026-11-20): quem pôs o produto no carrinho
     * ou clicou em COMPRAR AGORA. Só o visitante, o aparelho e o id do
     * produto (docs/privacidade-e-cookies.md); nunca quebra a compra.
     */
    private function registrarNoFunil(Request $request, int $produtoId): void
    {
        rescue(function () use ($request, $produtoId) {
            if (! TrackSiteVisit::dominioDaLoja($request) || TrackSiteVisit::naoENavegador($request)) {
                return;
            }
            CheckoutEvento::create([
                'visitor_id' => CheckoutEvento::visitante($request),
                'user_id' => $request->user()?->id,
                'evento' => CheckoutEvento::PRODUTO_CARRINHO,
                'campo' => (string) $produtoId,
                'dispositivo' => TrackSiteVisit::dispositivo((string) $request->userAgent()),
            ]);
        }, null, false);
    }

    /**
     * AddToCart na API de Conversões da Meta (pedido 2026-10-18), com o
     * event_id que o front mandou ao Pixel (meta_event_id), para a Meta
     * desduplicar. Só com o OK de cookies; na fila, sem atrasar a resposta.
     */
    private function addToCartNaMeta(Request $request, Product $product, int $quantidade): void
    {
        ConversoesMeta::semQuebrar(function () use ($request, $product, $quantidade) {
            $conversoes = app(ConversoesMeta::class);
            if (! $conversoes->consentiu($request)) {
                return;
            }

            $eventId = ConversoesMeta::eventIdValido($request->input('meta_event_id')) ?? (string) Str::uuid();
            EnviarEventoMetaJob::dispatch($conversoes->eventoAddToCart($request, $product, $quantidade, $eventId));
        });
    }
}
