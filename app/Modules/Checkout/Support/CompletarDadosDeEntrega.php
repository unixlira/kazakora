<?php

namespace App\Modules\Checkout\Support;

use App\Models\User;
use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Auth\Mail\WelcomeEmail;
use App\Modules\Checkout\Http\Controllers\CheckoutController;
use App\Modules\Checkout\Jobs\CotarFreteDoPedidoJob;
use App\Modules\Checkout\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Checkout "pagamento primeiro" (V2 experimental, pedido do Lira 15/12/2026):
 * o pedido já pago recebe nome, WhatsApp, e-mail e endereço. Grava no pedido
 * e na conta, tira a marca "aguardando dados de entrega" e só então libera o
 * fluxo normal: NF-e (que puxa a etiqueta e a fila do KoraSync), WhatsApp de
 * pedido aprovado, transportadora do Melhor Envio e o e-mail de boas-vindas
 * da conta nova. Duas chamadas ao mesmo tempo liberam uma vez só (trava).
 */
class CompletarDadosDeEntrega
{
    public function __construct(private readonly OrderPaymentFinalizer $finalizer)
    {
    }

    /**
     * @param  array{nome: string, telefone: string, email: string, cep: string, numero: string, complemento?: ?string, rua: string, bairro: string, cidade: string, uf: string}  $dados
     */
    public function completar(Order $order, array $dados): Order
    {
        $liberado = false;
        $senhaNova = null;

        $order = DB::transaction(function () use ($order, $dados, &$liberado, &$senhaNova) {
            $travado = Order::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if (! $travado->aguardandoDadosDeEntrega()) {
                return $travado;
            }

            $cep = preg_replace('/\D/', '', $dados['cep']);
            $cepFormatado = substr($cep, 0, 5).'-'.substr($cep, 5);
            $entrega = [
                'recipient_name' => $dados['nome'],
                'phone' => $dados['telefone'],
                'zip' => $cepFormatado,
                'street' => $dados['rua'],
                'number' => $dados['numero'],
                'complement' => filled($dados['complemento'] ?? null) ? $dados['complemento'] : null,
                'neighborhood' => $dados['bairro'],
                'city' => $dados['cidade'],
                'state' => mb_strtoupper($dados['uf']),
            ];

            $user = $travado->user;
            $address = null;
            if ($user) {
                $address = $user->addresses()->create([...$entrega, 'is_default' => $user->addresses()->count() === 0]);
                $this->atualizarConta($user, $dados, (bool) $travado->conta_nova_pagamento_primeiro);
            }

            $travado->forceFill([
                'address_id' => $address?->id,
                'shipping_name' => $entrega['recipient_name'],
                'shipping_phone' => $entrega['phone'],
                'shipping_email' => $dados['email'],
                'shipping_zip' => $entrega['zip'],
                'shipping_street' => $entrega['street'],
                'shipping_number' => $entrega['number'],
                'shipping_complement' => $entrega['complement'],
                'shipping_neighborhood' => $entrega['neighborhood'],
                'shipping_city' => $entrega['city'],
                'shipping_state' => $entrega['state'],
                'aguardando_dados_entrega_desde' => null,
                'dados_entrega_completos_em' => now(),
                'diferenca_frete_absorvida' => $this->diferencaAbsorvida($travado, $cep),
            ])->save();

            if ($travado->conta_nova_pagamento_primeiro && $user) {
                // A senha temporária da conta nova sai agora, com o nome certo.
                $senhaNova = Str::password(10, symbols: false);
                $user->forceFill(['password' => Hash::make($senhaNova), 'deve_trocar_senha' => true])->save();
            }

            $liberado = true;

            return $travado;
        });

        if (! $liberado) {
            return $order;
        }

        Log::info('checkout.pagamento_primeiro.dados_completos', ['order_id' => $order->id, 'diferenca_frete_absorvida' => $order->diferenca_frete_absorvida]);

        // Fluxo normal a partir daqui: nota (→ etiqueta → KoraSync) e WhatsApp de pedido aprovado.
        $this->finalizer->liberarExpedicao($order);
        if (! $order->entrega_em_maos) {
            rescue(fn () => CotarFreteDoPedidoJob::dispatch($order->id), report: true);
        }

        if ($senhaNova && $order->user) {
            $user = $order->user;
            rescue(fn () => Mail::to($user->email)->send(new WelcomeEmail($user, $senhaNova)), report: true);
            rescue(fn () => $user->notify(new \App\Notifications\Cliente\SenhaTemporariaEnviada), report: false);
        }

        rescue(fn () => app(AlertasAdmin::class)->resolver(AlertasAdmin::PEDIDO_SEM_DADOS_ENTREGA, self::chaveDoAlerta($order)), report: false);

        return $order;
    }

    /** Link assinado para completar os dados (lembretes por e-mail e WhatsApp). */
    public static function linkAssinado(Order $order): string
    {
        return URL::temporarySignedRoute('finalizacao.v2.dados', now()->addDays(30), ['order' => $order->id]);
    }

    /** WhatsApp da loja com a mensagem pronta (a Manuela começa, o Lira resolve). */
    public static function linkDoSuporte(Order $order): string
    {
        $mensagem = "Olá! Preciso de ajuda para informar os dados de entrega do pedido {$order->numero}.";

        return rtrim((string) config('loja.empresa.whatsapp_link'), '/').'?text='.rawurlencode($mensagem);
    }

    public static function chaveDoAlerta(Order $order): string
    {
        return 'pedido:'.$order->id;
    }

    /** Nome provisório da conta nova vira o nome digitado; telefone e e-mail só completam o que faltava. */
    private function atualizarConta(User $user, array $dados, bool $contaNova): void
    {
        $mudar = [];
        if ($contaNova || CheckoutController::ehNomeProvisorio($user->name)) {
            $mudar['name'] = $dados['nome'];
        }
        if (blank($user->phone)) {
            $mudar['phone'] = $dados['telefone'];
        }
        // Conta que acabou de nascer neste pedido: o e-mail corrigido no passo 2 vale para ela,
        // se não for de outra conta.
        if ($contaNova && mb_strtolower($user->email) !== mb_strtolower($dados['email'])
            && ! User::withTrashed()->where('email', $dados['email'])->whereKeyNot($user->id)->exists()) {
            $mudar['email'] = $dados['email'];
        }

        if ($mudar !== []) {
            $user->forceFill($mudar)->save();
        }
    }

    /**
     * Quanto a loja absorveu por ter cobrado o preço da página (sem CEP):
     * o que o checkout atual cobraria com este CEP (itens no preço do CEP +
     * diferença de frete − desconto de vários itens) menos o que foi cobrado
     * pelos mesmos itens. Positivo = a loja pagou a diferença; negativo = o
     * CEP sairia mais barato. Só relatório, nunca cobrado. Não derruba nada.
     */
    private function diferencaAbsorvida(Order $order, string $cep): ?float
    {
        return rescue(function () use ($order, $cep) {
            $frete = app(FreteEmbutido::class);
            $frete->usarCep($cep);

            $itens = $order->items()->with('product.quantityDiscounts')->whereNull('order_bump_id')->get()
                ->filter(fn ($item) => $item->product !== null && (int) $item->quantity > 0);
            if ($itens->isEmpty()) {
                return null;
            }

            $cobrado = (float) $itens->sum('subtotal');
            $carrinho = $itens->map(fn ($item) => [
                'product' => $item->product,
                'quantity' => (int) $item->quantity,
                'subtotal' => round($item->product->unitPriceForQuantity((int) $item->quantity) * (int) $item->quantity, 2),
            ])->values();

            $comCep = (float) $carrinho->sum('subtotal');
            $diferencaFrete = $frete->ligado() ? (float) $frete->diferencaDoCarrinho($carrinho)['diferenca'] : 0.0;
            $plataformaComCep = $frete->ligado() ? (float) ($frete->entregaDoCarrinho($carrinho)['desconto_plataforma'] ?? 0) : 0.0;

            return round(($comCep + $diferencaFrete - $plataformaComCep) - ($cobrado - (float) $order->desconto_plataforma_amount), 2);
        }, null, false);
    }
}
