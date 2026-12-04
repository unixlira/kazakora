<?php

namespace App\Modules\Cart\Support;

use App\Modules\Cart\Models\CartSnapshot;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Models\User;
use App\Support\CheckoutSeguro;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Str;

class CartManager
{
    private const SESSION_KEY = 'cart';

    /**
     * Carrinho salvo no aparelho (pedido 2026-12-04, "o usuário coloca no
     * carrinho sem estar logado e quando volta está lá"). A sessão dura 2 h
     * sem uso; o cookie abaixo guarda por 60 dias um código aleatório (não o
     * id do registro) que aponta para o cart_snapshots.token. Sessão nova com
     * o carrinho vazio recupera os itens por ele (RestaurarCarrinhoSalvo).
     * Cookie estritamente necessário: só serve para o carrinho funcionar.
     */
    public const COOKIE = 'kazakora_carrinho';

    public const COOKIE_DIAS = 60;

    /**
     * Mesmo código do cookie, para a requisição que acabou de criá-lo e para o
     * seguro.kazakora.com (vai na passagem, CheckoutSeguro): lá não há o cookie
     * e o pedido feito precisa apagar o carrinho salvo.
     */
    public const SESSION_TOKEN = 'carrinho_token';

    /** A sessão já olhou o carrinho salvo do aparelho (uma consulta por sessão). */
    private const SESSION_CONFERIDO = 'carrinho_salvo_conferido';

    /**
     * Compra direta (pedido 2026-10-11): "Comprar" na página do produto leva
     * à finalização SÓ com aquele item, sem colocar no carrinho nem levar
     * junto o que já estava nele. Enquanto existir, a finalização enxerga
     * só ela (raw()); o carrinho de verdade fica intocado.
     */
    private const COMPRA_DIRETA = 'compra_direta';

    public function iniciarCompraDireta(int $productId, int $quantity): void
    {
        $quantity = max(1, $quantity);
        $this->session->put(self::COMPRA_DIRETA, [$productId => $quantity]);

        // Carrinho salvo (pedido do Lira 2026-12-04): o "Comprar" também
        // guarda o produto no carrinho, para quem desistir e voltar depois.
        // A finalização continua só com ele (raw() enxerga a compra direta).
        // Produto que já estava lá fica com a maior quantidade, sem somar.
        $items = $this->session->get(self::SESSION_KEY, []);
        $items[$productId] = max($items[$productId] ?? 0, $quantity);
        $this->save($items);
    }

    public function encerrarCompraDireta(): void
    {
        $this->session->forget(self::COMPRA_DIRETA);
    }

    /**
     * "Alterar itens do carrinho" no meio de uma compra direta (bug 2026-10-22:
     * o carrinho abria vazio). O item que estava na finalização passa para o
     * carrinho de verdade, junto com o que já havia nele. Produto que já
     * estava lá fica com a maior das duas quantidades, sem somar em dobro.
     */
    public function levarCompraDiretaParaCarrinho(): void
    {
        $direta = $this->session->get(self::COMPRA_DIRETA);

        if (empty($direta)) {
            return;
        }

        $this->encerrarCompraDireta();
        $items = $this->raw();

        foreach ($direta as $productId => $quantity) {
            $items[$productId] = max($items[$productId] ?? 0, $quantity);
        }

        $this->save($items);
    }

    public function emCompraDireta(): bool
    {
        return ! empty($this->session->get(self::COMPRA_DIRETA));
    }

    /** Itens do carrinho de verdade (ícone do topo), mesmo durante uma compra direta. */
    public function quantidadeNoCarrinho(): int
    {
        return array_sum($this->session->get(self::SESSION_KEY, []));
    }

    public function __construct(private readonly Session $session)
    {
    }

    public function add(int $productId, int $quantity): void
    {
        $this->encerrarCompraDireta();
        $items = $this->raw();
        $items[$productId] = ($items[$productId] ?? 0) + $quantity;
        $this->save($items);
    }

    public function update(int $productId, int $quantity): void
    {
        $this->encerrarCompraDireta();
        $items = $this->raw();

        if ($quantity < 1) {
            unset($items[$productId]);
        } else {
            $items[$productId] = $quantity;
        }

        $this->save($items);
    }

    /**
     * +/− do resumo do checkout (pedido 2026-10-23, modelo Yampi): muda a
     * quantidade sem tirar o cliente da compra direta, se ele estiver nela
     * (update() encerraria a compra direta e mexeria no carrinho de verdade).
     * Nunca tira o item: o mínimo é 1. Produto fora da finalização é ignorado.
     */
    public function alterarNaFinalizacao(int $productId, int $quantity): void
    {
        $quantity = max(1, $quantity);

        if ($direta = $this->session->get(self::COMPRA_DIRETA)) {
            if (isset($direta[$productId])) {
                $direta[$productId] = $quantity;
                $this->session->put(self::COMPRA_DIRETA, $direta);
            }

            return;
        }

        $items = $this->raw();
        if (isset($items[$productId])) {
            $items[$productId] = $quantity;
            $this->save($items);
        }
    }

    public function remove(int $productId): void
    {
        $this->encerrarCompraDireta();
        $items = $this->raw();
        unset($items[$productId]);
        $this->save($items);
    }

    /**
     * Pedido feito: sai do carrinho (e do carrinho salvo) só o que foi
     * comprado. Na compra direta, o item dela; no carrinho, tudo o que estava
     * nele. Sobrou item: continua guardado. Vazio: registro e cookie somem.
     */
    public function clear(): void
    {
        $comprados = array_keys($this->raw());
        $this->encerrarCompraDireta();

        $items = array_diff_key($this->session->get(self::SESSION_KEY, []), array_flip($comprados));

        if (empty($items)) {
            $this->session->forget(self::SESSION_KEY);
            $this->esquecerCarrinhoSalvo();

            return;
        }

        $this->save($items);
    }

    public function items(): Collection
    {
        return $this->itensDe($this->raw());
    }

    /** @param  array<int|string, int>  $raw  produto => quantidade */
    private function itensDe(array $raw): Collection
    {
        if (empty($raw)) {
            return collect();
        }

        return Product::query()
            ->whereIn('id', array_keys($raw))
            ->with('quantityDiscounts', 'images')
            ->get()
            ->map(fn (Product $product) => [
                'product' => $product,
                'quantity' => $quantity = min($raw[$product->id], $product->stock),
                'subtotal' => round($product->unitPriceForQuantity($quantity) * $quantity, 2),
            ]);
    }

    public function count(): int
    {
        return array_sum($this->raw());
    }

    public function total(): float
    {
        return round($this->items()->sum('subtotal'), 2);
    }

    private function raw(): array
    {
        if ($direta = $this->session->get(self::COMPRA_DIRETA)) {
            return $direta;
        }

        return $this->session->get(self::SESSION_KEY, []);
    }

    private function save(array $items): void
    {
        $this->session->put(self::SESSION_KEY, $items);
        $this->syncSnapshot($items);
    }

    /**
     * Espelha o carrinho numa tabela própria só pra visibilidade agregada
     * (dashboard admin) — a sessão continua sendo a fonte de verdade real do
     * carrinho. Sem item = sem registro, então "existe snapshot" já significa
     * "carrinho ativo", sem precisar de outro filtro no lado de quem lê.
     */
    private function syncSnapshot(array $items): void
    {
        if (empty($items)) {
            // Esvaziou o carrinho: registro e cookie do aparelho saem juntos.
            $this->esquecerCarrinhoSalvo();

            return;
        }

        $email = Auth::user()?->email;
        $token = $this->tokenDoAparelho(criar: true);

        // O registro do aparelho vale mais que o da sessão: depois do login
        // (id da sessão trocado) ou de uma sessão nova, continua o mesmo carrinho.
        $snapshot = CartSnapshot::where('token', $token)->first()
            ?? CartSnapshot::where('session_id', $this->session->getId())->first()
            ?? new CartSnapshot;

        $snapshot->fill([
            'session_id' => $this->session->getId(),
            'token' => $token,
            'items_count' => array_sum($items),
            'total' => round($this->itensDe($items)->sum('subtotal'), 2),
            // Carrinho abandonado (pedido 2026-10-10): o que tem dentro e
            // quando mexeu por último. Mexeu = os lembretes recomeçam.
            'itens' => $items,
            'ultima_atividade_em' => now(),
            'lembretes_enviados' => 0,
            'ultimo_lembrete_em' => null,
            // Saiu da conta: o carrinho continua do mesmo dono (não zera o user_id).
            ...(Auth::id() ? ['user_id' => Auth::id()] : []),
            ...($email ? ['email' => $email] : []),
        ])->save();

        CartSnapshot::query()
            ->where('session_id', $snapshot->session_id)
            ->whereKeyNot($snapshot->id)
            ->delete();

        $this->renovarCookie($token);
        $this->descartarCarrinhosAntigos($snapshot);
    }

    /**
     * Sessão nova com o carrinho vazio (sessão expirou, navegador fechado,
     * saiu da conta): devolve os itens guardados no registro do aparelho.
     * Só produto à venda na KazaKora e com estoque, quantidade até o estoque,
     * sem o que a pessoa já comprou depois de mexer no carrinho. Preço é
     * sempre o do catálogo na hora (o registro só guarda produto e quantidade).
     * Compra direta nunca vira carrinho salvo.
     */
    public function restaurarDoAparelho(): void
    {
        if ($this->session->get(self::SESSION_CONFERIDO)) {
            return;
        }

        $this->session->put(self::SESSION_CONFERIDO, true);

        if (! empty($this->session->get(self::SESSION_KEY)) || $this->emCompraDireta()) {
            return;
        }

        $token = $this->tokenDoCookie();
        if (! $token) {
            return;
        }

        $salvo = CartSnapshot::where('token', $token)->first();

        if (! $salvo || ($salvo->ultima_atividade_em && $salvo->ultima_atividade_em->lt(now()->subDays(self::COOKIE_DIAS)))) {
            $salvo?->delete();
            Cookie::queue(Cookie::forget(self::COOKIE));

            return;
        }

        $items = $this->itensAindaAVenda($salvo->itens ?? [], $salvo);

        if (empty($items)) {
            $salvo->delete();
            Cookie::queue(Cookie::forget(self::COOKIE));

            return;
        }

        $this->session->put(self::SESSION_KEY, $items);
        $this->session->put(self::SESSION_TOKEN, $token);

        // A sessão é outra; o carrinho e a sequência de lembretes, os mesmos.
        CartSnapshot::query()->where('session_id', $this->session->getId())->whereKeyNot($salvo->id)->delete();
        $salvo->forceFill([
            'session_id' => $this->session->getId(),
            'itens' => $items,
            'items_count' => array_sum($items),
            'total' => round($this->itensDe($items)->sum('subtotal'), 2),
        ])->save();

        $this->renovarCookie($token);
    }

    /**
     * Entrou na conta (login, cadastro, "lembrar de mim"): o carrinho deste
     * aparelho junta com o carrinho salvo da conta (outro aparelho, outra
     * visita). Produto nos dois fica com a MAIOR quantidade, sem somar: quase
     * sempre é o mesmo carrinho visto de dois lugares, e somar dobraria o
     * pedido. Depois fica um carrinho só por cliente (descartarCarrinhosAntigos).
     */
    public function juntarComCarrinhoDaConta(User $user): void
    {
        // Login do checkout seguro (passagem): a compra em andamento segue com
        // o carrinho que a passagem levou; juntar aqui mexeria nele no meio.
        if (CheckoutSeguro::noSeguro(request()) || request()->filled(CheckoutSeguro::PARAMETRO)) {
            return;
        }

        // O carrinho salvo deste aparelho entra antes, senão a junção o perderia.
        $this->restaurarDoAparelho();

        $token = $this->tokenDoAparelho(criar: false);

        $daConta = CartSnapshot::query()
            ->where('user_id', $user->id)
            ->where('session_id', '!=', $this->session->getId())
            ->when($token, fn ($q) => $q->where(fn ($q) => $q->whereNull('token')->orWhere('token', '!=', $token)))
            ->orderBy('ultima_atividade_em')
            ->get();

        $atual = $this->session->get(self::SESSION_KEY, []);

        if ($daConta->isEmpty()) {
            // Carrinho de visitante neste aparelho: passa a ser da conta.
            if (! empty($atual)) {
                $this->save($atual);
            }

            return;
        }

        $items = $atual;
        foreach ($daConta as $salvo) {
            foreach ($this->itensAindaAVenda($salvo->itens ?? [], $salvo) as $productId => $quantity) {
                $items[$productId] = max($items[$productId] ?? 0, $quantity);
            }
        }

        if (empty($items)) {
            return;
        }

        $this->session->put(self::SESSION_KEY, $items);
        $this->syncSnapshot($items);
    }

    /**
     * @param  array<int|string, int|string>  $itens
     * @return array<int, int>
     */
    private function itensAindaAVenda(array $itens, CartSnapshot $salvo): array
    {
        if (empty($itens)) {
            return [];
        }

        $comprados = $this->compradosDepois($salvo);
        $produtos = Product::query()->whereIn('id', array_keys($itens))->get()->keyBy('id');
        $items = [];

        foreach ($itens as $productId => $quantity) {
            $produto = $produtos->get((int) $productId);

            if (! $produto || ! $produto->naKazaKora() || $produto->stock < 1 || in_array((int) $productId, $comprados, true)) {
                continue;
            }

            $items[(int) $productId] = max(1, min((int) $quantity, (int) $produto->stock));
        }

        return $items;
    }

    /**
     * Produtos de pedido pago (pago, enviado, entregue) do dono do carrinho
     * feito depois da última mexida: não voltam para o carrinho (o Pix pago
     * fora do site não passa pelo clear() desta sessão).
     *
     * @return list<int>
     */
    private function compradosDepois(CartSnapshot $salvo): array
    {
        if (! $salvo->user_id && ! $salvo->email) {
            return [];
        }

        return Order::query()
            ->whereIn('status', Order::STATUS_DE_VENDA)
            ->when($salvo->ultima_atividade_em, fn ($q) => $q->where('created_at', '>=', $salvo->ultima_atividade_em))
            ->where(fn ($q) => $q
                ->when($salvo->user_id, fn ($q) => $q->orWhere('user_id', $salvo->user_id))
                ->when($salvo->email, fn ($q) => $q->orWhere('shipping_email', $salvo->email)))
            ->with('items:id,order_id,product_id')
            ->get()
            ->flatMap(fn (Order $order) => $order->items->pluck('product_id'))
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /** Compra concluída ou carrinho esvaziado: some o registro e o cookie do aparelho. */
    private function esquecerCarrinhoSalvo(): void
    {
        $token = $this->tokenDoAparelho(criar: false);

        CartSnapshot::query()
            ->where('session_id', $this->session->getId())
            ->when($token, fn ($q) => $q->orWhere('token', $token))
            ->delete();

        $this->session->forget(self::SESSION_TOKEN);

        if ($token) {
            Cookie::queue(Cookie::forget(self::COOKIE));
        }
    }

    private function tokenDoAparelho(bool $criar): ?string
    {
        $token = $this->session->get(self::SESSION_TOKEN) ?: $this->tokenDoCookie();

        if (! $token && $criar) {
            $token = Str::random(40);
        }

        if ($token) {
            $this->session->put(self::SESSION_TOKEN, $token);
        }

        return $token;
    }

    private function tokenDoCookie(): ?string
    {
        $valor = request()->cookie(self::COOKIE);

        return is_string($valor) && preg_match('/^[A-Za-z0-9]{40}$/', $valor) ? $valor : null;
    }

    private function renovarCookie(string $token): void
    {
        // No seguro.* o código anda na sessão (passagem); o cookie é o da loja.
        if (CheckoutSeguro::noSeguro(request())) {
            return;
        }

        $secure = config('session.secure') ?? request()->isSecure();

        Cookie::queue(Cookie::make(
            self::COOKIE,
            $token,
            self::COOKIE_DIAS * 24 * 60,
            '/',
            config('session.domain'),
            (bool) $secure,
            true,
            false,
            'lax',
        ));
    }

    /**
     * Link do e-mail de carrinho abandonado: devolve os produtos daquele
     * carrinho para a sessão atual (outro aparelho, sessão expirada) sem
     * mexer no que já estiver aqui, e herda o e-mail e a contagem de
     * lembretes — a sequência não recomeça do zero.
     */
    public function restaurar(CartSnapshot $antigo): void
    {
        $this->encerrarCompraDireta();
        $items = $this->raw();
        $ativos = Product::query()->whereIn('id', array_keys($antigo->itens ?? []))->where('is_active', true)->pluck('id')->all();

        foreach ($antigo->itens ?? [] as $productId => $quantity) {
            if (in_array((int) $productId, $ativos, true) && ! isset($items[$productId])) {
                $items[$productId] = (int) $quantity;
            }
        }

        if (empty($items)) {
            return;
        }

        $herdado = [
            'email' => $antigo->email,
            'lembretes_enviados' => $antigo->lembretes_enviados,
            'ultimo_lembrete_em' => $antigo->ultimo_lembrete_em,
            'lembretes_parados' => $antigo->lembretes_parados,
        ];

        $this->save($items);

        $atual = CartSnapshot::where('session_id', $this->session->getId())->first();
        $atual?->forceFill([...$herdado, 'email' => $atual->email ?? $herdado['email']])->save();

        if ($atual && $atual->id !== $antigo->id) {
            $antigo->delete();
        }
    }

    /**
     * Visitante digitou o e-mail no checkout: o carrinho dele passa a poder
     * receber os lembretes de carrinho abandonado.
     */
    public function lembrarEmail(string $email): void
    {
        $snapshot = CartSnapshot::where('session_id', $this->session->getId())->first();

        if ($snapshot) {
            $snapshot->forceFill(['email' => mb_strtolower(trim($email))])->save();
            $this->descartarCarrinhosAntigos($snapshot);
        }
    }

    /** Um carrinho por cliente: o de outra sessão (antes de entrar na conta, outro aparelho) sai. */
    private function descartarCarrinhosAntigos(CartSnapshot $snapshot): void
    {
        if (! $snapshot->email && ! $snapshot->user_id) {
            return;
        }

        CartSnapshot::query()
            ->where('id', '!=', $snapshot->id)
            ->where(fn ($query) => $query
                ->when($snapshot->email, fn ($q) => $q->orWhere('email', $snapshot->email))
                ->when($snapshot->user_id, fn ($q) => $q->orWhere('user_id', $snapshot->user_id)))
            ->delete();
    }
}
