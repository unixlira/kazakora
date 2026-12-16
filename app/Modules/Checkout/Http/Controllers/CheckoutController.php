<?php

namespace App\Modules\Checkout\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rules\CpfValido;
use App\Modules\Analytics\Models\CheckoutEvento;
use App\Modules\Auth\Mail\WelcomeEmail;
use App\Modules\Cart\Support\CartManager;
use App\Modules\Catalog\Models\LivroDigital;
use App\Modules\Catalog\Models\LivroDownloadToken;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Models\Review;
use App\Modules\Catalog\Support\PromocoesDoProduto;
use App\Modules\Checkout\Jobs\CotarFreteDoPedidoJob;
use App\Modules\Checkout\Models\Address;
use App\Modules\Checkout\Models\Coupon;
use App\Modules\Checkout\Support\LeveDois;
use App\Modules\Checkout\Support\LeveJunto;
use App\Modules\Checkout\Support\LeveJuntoMudouException;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Checkout\Services\FreightQuoteService;
use App\Modules\Checkout\Support\AvaliacoesDoCheckout;
use App\Modules\Checkout\Support\BoletoComMarca;
use App\Modules\Checkout\Support\BoletoMercadoPago;
use App\Modules\Checkout\Support\CancelamentoDoPedido;
use App\Modules\Checkout\Support\CartStockChangedException;
use App\Modules\Checkout\Support\CupomEsgotadoException;
use App\Modules\Checkout\Support\DiaDeEntrega;
use App\Modules\Checkout\Support\EntregaExpressa;
use App\Modules\Checkout\Support\EntregasDaLoja;
use App\Modules\Checkout\Support\CompletarEnderecoPeloCep;
use App\Modules\Checkout\Support\BlackFriday;
use App\Modules\Checkout\Support\FreteEmbutido;
use App\Modules\Checkout\Support\PrazoDoFornecedor;
use App\Modules\Checkout\Support\PrazoPorCep;
use App\Modules\Checkout\Support\GuestEmailAlreadyExistsException;
use App\Modules\Checkout\Support\LeadsDoCheckout;
use App\Modules\Checkout\Support\CheckoutVariante;
use App\Modules\Checkout\Support\CompletarDadosDeEntrega;
use App\Modules\Checkout\Support\OrderPaymentFinalizer;
use App\Modules\Checkout\Jobs\EnviarEventoMetaJob;
use App\Services\Meta\ConversoesMeta;
use App\Modules\Analytics\Support\UtmDoVisitante;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Support\StockManager;
use App\Modules\Operacional\Models\ShippingMethod;
use App\Services\MercadoPago\Exceptions\MercadoPagoException;
use App\Services\MercadoPago\AntifraudeMercadoPago;
use App\Services\MercadoPago\Exceptions\PagamentoRecusadoException;
use App\Services\MercadoPago\MercadoPagoPaymentService;
use App\Services\Stripe\StripePaymentService;
use App\Support\DescontoPix;
use App\Support\PaymentGateway;
use App\Support\Privacidade\Cookies;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Stripe\Exception\ApiErrorException;

class CheckoutController extends Controller
{
    // Pública para a Black Friday automática (BlackFriday::aplicarNoRascunho) usar o mesmo rascunho.
    public const SESSION_KEY = 'checkout_draft';

    /**
     * Sem login automático (pedido do Lira 2026-10-24): o convidado ganha a
     * conta e os e-mails, mas não entra nela. Os pedidos que ele criou neste
     * navegador ficam aqui, para acompanhar o pagamento (status, 2ª parte,
     * confirmação) sem sessão logada. Para ver a conta, entra em /entrar.
     */
    private const SESSION_PEDIDOS_CONVIDADO = 'checkout_pedidos_convidado';

    private const PEDIDOS_CONVIDADO_MAX = 10;

    /** Checkout padrão: 2 = tela única (pedido 2026-10-10); 1 = antigo em 2 etapas. */
    private const CHECKOUT_VERSION = 2;

    /** event_id do InitiateCheckout da Meta para o carrinho atual (2026-11-24). */
    private const SESSION_META_IC = 'meta_initiate_checkout';

    private const MSG_EMAIL_EM_USO = 'Este e-mail já está em uso. Entre na sua conta para continuar.';

    private const MSG_CPF_EM_USO = 'Este CPF já está em uso em outra conta. Entre nessa conta para continuar.';

    /**
     * Checkout pagamento primeiro (V2 experimental, 15/12/2026): o POST de
     * /finalizacao/v2/pagamento marca a requisição com este atributo e
     * reaproveita o processarPagamento() inteiro (preço, cupom, Pix, "Leve
     * junto", antifraude, repetição segura). Só muda: o pedido nasce sem
     * endereço e com aguardando_dados_entrega_desde, e as telas são as da V2.
     */
    private const ATRIBUTO_PAGAMENTO_PRIMEIRO = 'checkout_pagamento_primeiro';

    /** Nome da conta criada no Pix da V2 antes de o cliente dizer o nome (troca ao completar os dados). */
    public const NOME_PROVISORIO = 'Cliente KazaKora';

    /** O cadastro normaliza a caixa do nome ("Cliente Kazakora"): compara sem caixa. */
    public static function ehNomeProvisorio(?string $nome): bool
    {
        return mb_strtolower(trim((string) $nome)) === mb_strtolower(self::NOME_PROVISORIO);
    }

    /** shipping_carrier_name do pedido com a Entrega Expressa por motoboy (Grande SP). */
    public const MOTOBOY = 'Motoboy (Entrega Expressa)';

    public function __construct(
        private readonly CartManager $cart,
        private readonly StockManager $stock,
        private readonly StripePaymentService $stripe,
        private readonly MercadoPagoPaymentService $mercadoPago,
        private readonly OrderPaymentFinalizer $finalizer,
        private readonly FreightQuoteService $freight,
    ) {
    }

    public function delivery(Request $request): RedirectResponse|Response
    {
        if ($this->usesCheckoutV2($request)) {
            if ($this->cart->items()->isEmpty()) {
                return redirect()->route('carrinho.ver');
            }

            // Teste A/B do checkout pagamento primeiro (CHECKOUT_V2_PERCENTUAL,
            // desligado por padrão): o sorteado para a V2 vai para lá, salvo se
            // clicou "prefere preencher os dados primeiro?" (?dados_primeiro=1).
            CheckoutVariante::abriuAtual($request);
            if (CheckoutVariante::deveIrParaV2($request)) {
                return redirect()->to($this->enderecoDaV2($request));
            }

            return Inertia::render('Checkout/CheckoutV2', $this->checkoutV2Props($request));
        }

        $user = $request->user();

        return Inertia::render('Checkout/Delivery', [
            'items' => $this->cart->items(),
            'total' => $this->cart->total(),
            'productsDiscount' => $this->productsDiscount(),
            'addresses' => $user ? $user->addresses : [],
            'shippingMethods' => ShippingMethod::query()->where('is_active', true)->orderBy('price')->get(['id', 'name', 'estimated_days', 'price']),
            'guest' => $user ? null : ['name' => '', 'email' => '', 'cpf' => ''],
            'draft' => session(self::SESSION_KEY),
        ]);
    }

    /**
     * Cotação de frete ao vivo (Melhor Envio) pro CEP informado — chamada
     * via JS assim que o CEP de entrega é preenchido. Nunca falha "alto":
     * FreightQuoteService já devolve lista vazia se não for possível cotar,
     * e o front cai de volta pras formas de envio estáticas nesse caso.
     */
    public function quoteFreight(Request $request, EntregaExpressa $entregaExpressa): JsonResponse
    {
        $data = $request->validate(['zip' => ['required', 'string']]);

        $cartItems = $this->cart->items();
        // Produto com prazo do fornecedor no carrinho: sem entrega expressa (28/11/2026).
        $expressa = PrazoDoFornecedor::doCarrinho($cartItems) ? null : $entregaExpressa->consultar($data['zip']);

        if ($cartItems->isEmpty()) {
            return response()->json(['quotes' => [], 'entrega_expressa' => $expressa]);
        }

        return response()->json([
            'quotes' => $this->freight->quote($cartItems, $data['zip']),
            'entrega_expressa' => $expressa,
        ]);
    }

    /**
     * Frete grátis com o frete embutido (pedido 2026-10-12): o checkout chama
     * isto quando o CEP de entrega muda. Guarda o CEP (o preço dos produtos
     * passa a ter o frete exato para ele) e devolve itens, subtotal e cupom
     * recalculados, a entrega FULL (Grande SP) ou a opção TURBO (SEDEX, com o
     * valor a mais e quantos dias chega antes).
     */
    public function entregaGratis(Request $request, EntregaExpressa $entregaExpressa, FreteEmbutido $frete): JsonResponse
    {
        $cep = preg_replace('/\D/', '', (string) $request->query('cep'));

        if (strlen($cep) !== 8) {
            return response()->json(['message' => 'Informe um CEP com 8 números.'], 422);
        }

        $this->guardarCep($request, $cep);
        $frete->usarCep($cep);

        $cartItems = $this->cart->items();
        $subtotal = round($cartItems->sum('subtotal'), 2);
        [$coupon] = $this->cupomDoRascunho($request->session()->get(self::SESSION_KEY) ?? [], $subtotal, $request->user());
        // Prazo do fornecedor (28/11/2026): carrinho com produto do fornecedor
        // (ex.: AliExpress) promete só o prazo dele, o maior entre os itens; sem
        // Entrega Rápida, Expressa ou motoboy.
        $fornecedor = PrazoDoFornecedor::doCarrinho($cartItems);
        $expressa = $fornecedor ? null : $entregaExpressa->consultar($cep);
        $entrega = $frete->entregaDoCarrinho($cartItems);

        return response()->json([
            'items' => $cartItems,
            'subtotal' => $subtotal,
            'discount_amount' => $coupon ? $coupon->descontoDosItens($cartItems) : 0,
            'pix_depois_do_cupom' => (bool) $coupon?->pixDepoisDoCupom(),
            'entrega_expressa' => $expressa,
            'prazo' => $fornecedor ? $fornecedor['max'] : ($expressa ? null : $entrega['prazo']),
            'prazo_fornecedor' => app(PrazoDoFornecedor::class)->paraTela($fornecedor),
            // Vários itens numa caixa só: o frete real sai menor que o somado no preço.
            'desconto_plataforma' => $entrega['desconto_plataforma'],
            // Na área FULL o TURBO também aparece (pedido 2026-10-23), sem o
            // "dias antes", que compara com o PAC.
            // Com o preço fixo da navegação, o SEDEX cobra só o que passa do embutido.
            'turbo' => $turbo = $fornecedor ? null : FreteEmbutido::expressaPeloEmbutido($entrega, $expressa ? FreteEmbutido::turboNoFull($entrega['turbo']) : $entrega['turbo']),
            // Frete do CEP acima do que já está no preço (pedido do Lira 2026-11-24):
            // vira a linha "Frete" do resumo; 0 = grátis, sem aviso.
            'diferenca_frete' => $entrega['diferenca'] ?? 0.0,
            'embutido_fixo' => $entrega['embutido'] ?? 0.0,
            'pac_real' => $entrega['pac_real'] ?? 0.0,
            // Entrega Rápida / Entrega Expressa com "Chega ..." (pedido do Lira
            // 2026-11-24): os nomes que o cliente vê, sem Full, Flex ou Turbo.
            // Motoboy pelo excedente: valor menos o frete que já está no preço.
            'motoboy' => $motoboy = $fornecedor ? null : $entregaExpressa->motoboyGrandeSp($cep, (float) ($entrega['embutido'] ?? 0)),
            'entregas' => app(EntregasDaLoja::class)->opcoes($cep, $expressa, ['prazo' => $entrega['prazo'], 'turbo' => $turbo], $motoboy, fornecedor: $fornecedor),
            // "Leve junto" (15/12/2026) com o preço deste CEP (nunca acima do preço da loja).
            'order_bump' => rescue(fn () => LeveJunto::paraCheckout($cartItems), null, false),
        ]);
    }

    /** CEP escolhido pelo cliente: sessão + cookie necessário de 1 ano (frete embutido). */
    private function guardarCep(Request $request, string $cep): void
    {
        $request->session()->put('frete_embutido.cep', $cep);
        cookie()->queue(cookie((string) config('frete_embutido.cookie'), $cep, 60 * 24 * 365, null, null, null, true, false, 'lax'));
    }

    /** CEP do endereço de entrega do rascunho do checkout (endereço salvo ou novo). */
    private function cepDoRascunho(Request $request, array $draft): ?string
    {
        if (! empty($draft['address_id']) && $request->user()) {
            return $request->user()->addresses()->whereKey($draft['address_id'])->value('zip');
        }

        return $draft['new_address']['zip'] ?? null;
    }

    /**
     * Prazo pelo CEP na página do produto (pedido 2026-10-09): só diz se o
     * CEP tem entrega expressa ("Receba hoje até as 21h" / "Receba amanhã").
     * Fora da área, entrega_expressa vem null e a tela mostra o prazo normal.
     */
    public function deliveryEstimate(Request $request, PrazoPorCep $prazoPorCep): JsonResponse
    {
        $cep = preg_replace('/\D/', '', (string) $request->query('cep'));

        if (strlen($cep) !== 8) {
            return response()->json(['message' => 'Informe um CEP com 8 números.'], 422);
        }

        // Frete embutido (2026-10-12): o CEP digitado no produto passa a valer
        // para o preço em toda a loja.
        $this->guardarCep($request, $cep);
        app(FreteEmbutido::class)->usarCep($cep);

        $produto = Product::query()->with('fiscalData')->find((int) $request->query('produto'));
        $prazo = $prazoPorCep->consultar($cep, $produto);

        // Rua do CEP e opção TURBO na página do produto (pedido 2026-10-23):
        // mesmo TURBO do checkout (SEDEX pela diferença), também no Full.
        // Prazo do grátis e TURBO saem da mesma conta do checkout
        // (entregaGratis), para a quantidade escolhida na página.
        $viaCep = app(CompletarEnderecoPeloCep::class)->buscar($cep);
        $quantidade = max(1, min(99, (int) $request->query('quantidade', 1)));
        $entrega = $produto
            ? rescue(fn () => app(FreteEmbutido::class)->entregaDoCarrinho(collect([['product' => $produto, 'quantity' => $quantidade]])), null, false)
            : null;
        // Prazo do fornecedor (28/11/2026): nada de Turbo, motoboy ou "Receba SEGUNDA".
        $fornecedor = $prazo['fornecedor'] ?? null;
        $turbo = $fornecedor ? null : ($entrega['turbo'] ?? null);
        if (! empty($turbo['prazo'])) {
            $turbo['mensagem'] = app(DiaDeEntrega::class)->fraseCorreios((int) $turbo['prazo']);
        }

        $opcoes = PrazoPorCep::opcoes($prazo, $entrega);

        // Fora da Grande SP o grátis sai pelo PAC (pedido do Lira 2026-10-24): a tela
        // mostra o prazo real do CEP ("Receba em até 10 dias úteis" no Maranhão), não
        // a frase do Flex. Grande SP = CEP 01000-000 a 09999-999 (capital e as 38
        // cidades da região metropolitana).
        $grandeSp = (int) $cep >= 1000000 && (int) $cep <= 9999999;
        $gratis = collect($opcoes)->first(fn (array $opcao) => in_array($opcao['tipo'], ['flex', 'padrao'], true));
        $pac = ! $grandeSp && ! $prazo['entrega_expressa'] && $gratis
            ? ['ate' => $gratis['ate'], 'de' => $gratis['de'] ?? null, 'mensagem' => 'Receba '.PrazoPorCep::textoFaixa(['de' => $gratis['de'] ?? $gratis['ate'], 'ate' => $gratis['ate']])]
            : null;
        $prazoFornecedor = app(PrazoDoFornecedor::class)->paraTela($fornecedor);
        if ($prazoFornecedor) {
            $pac = ['ate' => $prazoFornecedor['max'], 'mensagem' => $prazoFornecedor['chega']];
        }

        return response()->json([
            'final_price' => $produto?->final_price,
            'preco_de' => $produto?->preco_de,
            'preco_sem_oferta' => $produto?->preco_sem_oferta,
            ...$prazo,
            'endereco' => $viaCep ? [
                'rua' => trim((string) ($viaCep['logradouro'] ?? '')),
                'bairro' => trim((string) ($viaCep['bairro'] ?? '')),
                'cidade' => trim((string) ($viaCep['localidade'] ?? '')),
                'uf' => strtoupper(trim((string) ($viaCep['uf'] ?? ''))),
            ] : null,
            'prazo_gratis' => $fornecedor ? $fornecedor['max'] : ($entrega['prazo'] ?? null),
            'prazo_fornecedor' => $prazoFornecedor,
            // Prazo em dia de verdade (pedido do Lira 2026-10-24): sábado à noite,
            // domingo e feriado não prometem "1 dia", dizem "a partir de TERÇA". Na
            // área do Full o grátis sai pelo Full: mesmo dia dele ("Receba SEGUNDA").
            'flex_mensagem' => $prazoFornecedor['chega'] ?? $prazo['entrega_expressa']['mensagem'] ?? app(DiaDeEntrega::class)->fraseFlex(),
            'pac' => $pac,
            'turbo' => $turbo,
            'opcoes' => $opcoes,
            // Entrega Expressa por motoboy (pedido do Lira 2026-11-24): toda a Grande
            // SP em horário comercial, com preço configurado; fora dela, SEDEX
            // pela diferença. "entregas" traz as opções com os nomes do cliente.
            'motoboy' => $motoboy = $fornecedor ? null : app(EntregaExpressa::class)->motoboyGrandeSp($cep, (float) ($entrega['embutido'] ?? 0)),
            'entregas' => app(EntregasDaLoja::class)->opcoes($cep, $prazo['entrega_expressa'], $entrega ? ['prazo' => $entrega['prazo'] ?? null, 'turbo' => $turbo] : null, $motoboy, fornecedor: $fornecedor),
            'fim_de_semana' => app(EntregaExpressa::class)->fimDeSemana(),
        ]);
    }

    public function storeDelivery(Request $request): RedirectResponse|JsonResponse
    {
        // Checkout v2 (pedido 2026-10-10): a tela única grava a entrega por
        // fetch (JSON) e logo em seguida cria o pagamento — sem trocar de
        // página. Erros voltam como 422 com os mesmos campos.
        if ($this->wantsJsonDelivery($request)) {
            return $this->storeDeliveryJson($request);
        }

        // Todo erro nesta ação redireciona explicitamente pra tela de
        // entrega (nunca back()) — back() depende de _previous.url, que
        // reflete a última página GET vista nesta sessão e pode estar
        // apontando pra qualquer lugar (inclusive um endpoint JSON-only como
        // /finalizacao/frete) se o usuário navegou entre abas ou ficou
        // muito tempo na tela. Já causou a tela "trava"/mostra JSON cru.
        if ($this->cart->items()->isEmpty()) {
            return redirect()->route('finalizacao.entrega')->withErrors(['cart' => 'Seu carrinho está vazio.']);
        }

        // address_id só existe no payload de um usuário autenticado (o
        // formulário de convidado nunca manda esse campo) — se ele veio mas
        // $request->user() é null, a sessão expirou/foi perdida entre o
        // carregamento da página e o envio do formulário. Sem esse guard,
        // isso cai nas regras de "guest" abaixo (todas ausentes) e o usuário
        // só vê a mesma tela de novo, sem entender por quê.
        if (! $request->user() && $request->filled('address_id')) {
            Log::warning('checkout.storeDelivery.session_lost_mid_flow', [
                'session_id' => $request->session()->getId(),
            ]);

            return redirect()->route('finalizacao.entrega')->withErrors(['session' => 'Sua sessão expirou. Faça login novamente para continuar.']);
        }

        $rules = [
            'shipping_method_id' => [
                'required',
                function ($attribute, $value, $fail): void {
                    // IDs de cotação ao vivo (Melhor Envio "me:", Correios
                    // "correios:") são confirmados depois — se o front não
                    // mandou os detalhes junto (shipping_quote), o backend
                    // reconsulta a API sozinho logo abaixo, em vez de
                    // recusar aqui. Só um ID estático (numérico, de
                    // shipping_methods) precisa já existir de verdade nesse
                    // ponto.
                    if (! $this->isLiveQuoteId((string) $value) && ! ShippingMethod::whereKey($value)->exists()) {
                        $fail('Forma de envio inválida.');
                    }
                },
            ],
            'shipping_quote' => ['nullable', 'array'],
            'turbo' => ['nullable', 'boolean'],
            'motoboy' => ['nullable', 'boolean'],
            'shipping_quote.name' => ['required_with:shipping_quote', 'string', 'max:255'],
            'shipping_quote.carrier_name' => ['nullable', 'string', 'max:255'],
            'shipping_quote.price' => ['required_with:shipping_quote', 'numeric', 'min:0'],
            'shipping_quote.estimated_days' => ['nullable', 'integer', 'min:0'],
            'address_id' => ['nullable', 'integer'],
            'new_address' => ['nullable', 'required_without:address_id', 'array'],
            'new_address.label' => ['nullable', 'string', 'max:60'],
            'new_address.recipient_name' => ['required_without:address_id', 'string', 'max:255'],
            // Celular: vem do campo "Celular" lá em cima; sem ele, usa o do
            // cadastro (BUG REAL 2026-10-10: a mensagem não dizia o que faltava).
            'new_address.phone' => ['required_without:address_id', 'nullable', 'string', 'max:20'],
            'new_address.zip' => ['required_without:address_id', 'string', 'max:9'],
            'new_address.street' => ['required_without:address_id', 'string', 'max:255'],
            'new_address.number' => ['required_without:address_id', 'string', 'max:20'],
            'new_address.complement' => ['nullable', 'string', 'max:255'],
            'new_address.neighborhood' => ['required_without:address_id', 'string', 'max:255'],
            'new_address.city' => ['required_without:address_id', 'string', 'max:255'],
            'new_address.state' => ['required_without:address_id', 'string', 'size:2'],
        ];

        if (! $request->user()) {
            $rules['guest'] = ['required', 'array'];
            // Nome completo com mais de 10 caracteres (pedido 2026-10-10).
            if (is_array($request->input('guest')) && is_string($request->input('guest.name'))) {
                $request->merge(['guest' => array_merge($request->input('guest'), ['name' => trim($request->input('guest.name'))])]);
            }
            // Nome e e-mail de verdade (Lira 01/12/2026: "A aaaaaaaaa" / "a@gmail.com"): App\Support\DadosReais.
            $rules['guest.name'] = ['required', 'string', 'min:11', 'max:255', function ($atributo, $valor, $falhar) {
                if (! \App\Support\DadosReais::nome($valor)) {
                    $falhar('Digite seu nome e sobrenome de verdade, só com letras.');
                }
            }];
            $rules['guest.email'] = ['required', 'email', 'max:255', function ($atributo, $valor, $falhar) {
                if (! \App\Support\DadosReais::email($valor)) {
                    $falhar('Confira seu e-mail: é nele que chegam a nota e o rastreio.');
                }
            }];
            $rules['guest.cpf'] = ['required', 'string', 'max:14', new CpfValido];
            $rules['guest.phone'] = ['nullable', 'string', 'max:20'];
        }

        // Cliente logado com CPF vazio ou inválido no cadastro (pedido
        // 2026-10-11: o admin com CPF de mentira travava o Pix no Mercado
        // Pago com "Invalid user identification number"): pede aqui e grava.
        if ($request->user() && ! CpfValido::valido((string) $request->user()->cpf)) {
            $rules['cpf'] = ['required', 'string', 'max:14', new CpfValido];
        }

        // Rua/bairro/cidade/UF vazios: completa pelo CEP antes de validar.
        if (is_array($request->input('new_address'))) {
            $request->merge(['new_address' => app(\App\Modules\Checkout\Support\CompletarEnderecoPeloCep::class)->completar($request->input('new_address'))]);
        }

        if (is_array($request->input('new_address')) && blank($request->input('new_address.phone'))) {
            $request->merge(['new_address' => array_merge($request->input('new_address'), [
                'phone' => $request->user()?->phone ?: $request->input('guest.phone'),
            ])]);
        }

        // Celular (pedido 4562, 26/11/2026): "+55 11 99123-4567" vira "(11) 99123-4567"; nunca corta, DDD tem que existir.
        foreach (['guest', 'new_address'] as $grupo) {
            if (is_array($request->input($grupo)) && filled($request->input($grupo.'.phone'))) {
                $request->merge([$grupo => array_merge($request->input($grupo), [
                    'phone' => \App\Modules\Checkout\Support\CelularDoCheckout::formatar((string) $request->input($grupo.'.phone')),
                ])]);
            }
        }
        $celularValido = function (string $atributo, mixed $valor, \Closure $falhar) {
            if (is_string($valor) && ($erro = \App\Modules\Checkout\Support\CelularDoCheckout::erro($valor))) {
                $falhar($erro);
            }
        };
        $rules['new_address.phone'][] = $celularValido;
        if (isset($rules['guest.phone'])) {
            $rules['guest.phone'][] = $celularValido;
        }

        $validator = Validator::make($request->all(), $rules, [
            'new_address.phone.required_without' => 'Informe seu celular com DDD no campo "Celular" acima.',
            'new_address.*.required_without' => 'Informe :attribute.',
            'new_address.state.size' => 'A UF tem 2 letras (ex.: SP).',
            'guest.name.required' => 'Digite seu nome completo.',
            'guest.cpf.required' => 'Digite seu CPF.',
            'cpf.required' => 'Digite seu CPF.',
            'guest.name.min' => 'Digite seu nome completo (nome e sobrenome, com mais de 10 caracteres).',
        ]);

        $validator->setAttributeNames([
            'new_address.recipient_name' => 'o nome de quem recebe',
            'new_address.zip' => 'o CEP',
            'new_address.street' => 'a rua',
            'new_address.number' => 'o número',
            'new_address.neighborhood' => 'o bairro',
            'new_address.city' => 'a cidade',
            'new_address.state' => 'a UF',
            'guest.email' => 'e-mail',
            'guest.phone' => 'celular',
        ]);

        if ($validator->fails()) {
            return redirect()->route('finalizacao.entrega')->withErrors($validator)->withInput();
        }

        $data = $validator->validated();

        if (isset($data['cpf'])) {
            if (User::cpfEmUso($data['cpf'], $request->user()->id)) {
                return redirect()->route('finalizacao.entrega')->withErrors(['cpf' => self::MSG_CPF_EM_USO]);
            }

            $request->user()->forceFill(['cpf' => preg_replace('/\D/', '', $data['cpf'])])->save();
            unset($data['cpf']);
        }

        if ($request->user() && ! empty($data['address_id'])) {
            // find, não findOrFail: endereço apagado ou de rascunho antigo
            // virava uma página 404 no meio da compra.
            $address = $request->user()->addresses()->find($data['address_id']);

            if (! $address) {
                return redirect()->route('finalizacao.entrega')->withErrors(['address_id' => 'Esse endereço não está mais na sua conta. Escolha outro ou cadastre um novo.']);
            }
        }

        // CPF já cadastrado não trava mais (2026-10-24): a compra vai para a
        // conta dona do CPF. Só avisa o que não dá para vincular (conta apagada
        // ou e-mail de outra conta), em vez de estourar o índice único (500).
        if (! $request->user() && $emUso = $this->dadosEmUso($data['guest'])) {
            return redirect()->route('finalizacao.entrega')->withErrors($emUso);
        }

        // Reforço server-side: se o ID é de cotação ao vivo mas o front não
        // mandou (ou mandou incompleto) o shipping_quote — por qualquer
        // motivo do lado do navegador — recotamos aqui em vez de recusar.
        // Não depende de o front nunca dessincronizar os dois campos.
        if ($this->isLiveQuoteId((string) $data['shipping_method_id']) && empty($data['shipping_quote'])) {
            $zip = $data['new_address']['zip'] ?? ($address ?? null)?->zip;
            $quotes = $zip ? $this->freight->quote($this->cart->items(), $zip) : [];
            $match = collect($quotes)->firstWhere('id', $data['shipping_method_id']);

            if (! $match) {
                return redirect()->route('finalizacao.entrega')->withErrors(['shipping_method_id' => 'Não foi possível confirmar essa forma de envio agora. Selecione novamente e tente de novo.']);
            }

            $data['shipping_quote'] = [
                'name' => $match['name'],
                'carrier_name' => $match['carrier_name'],
                'price' => $match['price'],
                'estimated_days' => $match['estimated_days'],
            ];
        }

        // Frete embutido: o preço dos produtos passa a ser o do CEP de entrega.
        $cepEntrega = $data['new_address']['zip'] ?? ($address ?? null)?->zip;
        if ($cepEntrega) {
            $this->guardarCep($request, preg_replace('/\D/', '', (string) $cepEntrega));
        }
        $data['turbo'] = (bool) ($data['turbo'] ?? false);
        $data['motoboy'] = (bool) ($data['motoboy'] ?? false);

        // Cupom aplicado antes de preencher a entrega (checkout v2) não pode
        // se perder quando o rascunho é regravado.
        if ($coupon = $request->session()->get(self::SESSION_KEY.'.coupon_code')) {
            $data['coupon_code'] = $coupon;
        }
        // Black Friday automática (2026-11-24): as marcas "entrou sozinho" e "cliente tirou" também ficam.
        foreach ([BlackFriday::AUTO, BlackFriday::REMOVIDO] as $marca) {
            if ($request->session()->get(self::SESSION_KEY.'.'.$marca)) {
                $data[$marca] = true;
            }
        }

        $request->session()->put(self::SESSION_KEY, $data);
        // Visitante: guarda o e-mail no carrinho para o lembrete de carrinho abandonado.
        if (! $request->user() && ! empty($data['guest']['email'])) {
            rescue(fn () => $this->cart->lembrarEmail($data['guest']['email']), null, false);
        }
        // Carrinho abandonado (pedido 2026-10-24): o lead chega em "pagamento".
        // registrar() nunca lança erro; só loga, sem dado pessoal.
        app(LeadsDoCheckout::class)->registrar($request, [
            'nome' => $data['guest']['name'] ?? null,
            'email' => $data['guest']['email'] ?? null,
            'cpf' => $data['guest']['cpf'] ?? null,
            'telefone' => $data['guest']['phone'] ?? ($data['new_address']['phone'] ?? null),
        ], \App\Modules\Checkout\Models\LeadCheckout::ETAPA_PAGAMENTO);
        // Grava a sessão já aqui (em vez de esperar a fase terminate() do
        // kernel) — sob PHP-FPM com fastcgi_finish_request, a resposta do
        // redirect pode chegar ao navegador antes do terminate() rodar, e o
        // Inertia segue o redirect rápido o bastante pra ler a sessão antes
        // da escrita ter sido persistida (bounce de volta pra "entrega").
        $request->session()->save();

        return redirect()->route('finalizacao.pagamento');
    }

    public function payment(Request $request): RedirectResponse|Response
    {
        $draft = $request->session()->get(self::SESSION_KEY);

        if (! $draft || $this->cart->items()->isEmpty()
            || ($this->usesCheckoutV2($request) && empty($draft['shipping_method_id']))) {
            return redirect()->route('finalizacao.entrega');
        }

        if ($request->user() && $resumable = $this->resumePendingOrder($request->user())) {
            return $this->renderConfirmingPayment($draft, ...$resumable);
        }

        if ($this->usesCheckoutV2($request)) {
            return Inertia::render('Checkout/CheckoutV2', $this->checkoutV2Props($request));
        }

        return Inertia::render('Checkout/Payment', $this->paymentProps($draft));
    }

    public function applyCoupon(Request $request): RedirectResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:60']]);
        $destino = $this->usesCheckoutV2($request) ? 'finalizacao.entrega' : 'finalizacao.pagamento';
        $resultado = $this->validarCupom($request, $data['code']);

        if (isset($resultado['erro'])) {
            return redirect()->route($destino)->withErrors(['code' => $resultado['erro']]);
        }

        return redirect()->route($destino)->with('success', 'Cupom aplicado!');
    }

    /**
     * Cupom no checkout v2 (pedido 2026-10-10): aplica por JSON e a tela
     * atualiza o total na hora, sem recarregar.
     */
    public function applyCouponJson(Request $request): JsonResponse
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:60']], ['code.required' => 'Digite o código do cupom.']);
        $resultado = $this->validarCupom($request, $data['code']);

        if (isset($resultado['erro'])) {
            return response()->json(['message' => $resultado['erro'], 'errors' => ['code' => [$resultado['erro']]]], 422);
        }

        return response()->json($resultado);
    }

    public function removeCouponJson(Request $request): JsonResponse
    {
        $draft = $request->session()->get(self::SESSION_KEY, []);
        // Black Friday automática (2026-11-24): tirou o BLACKFRIDAY, ele não volta sozinho;
        // a faixa do checkout oferece o botão para aplicar de novo.
        if (BlackFriday::cupom() && Coupon::normalizar($draft['coupon_code'] ?? '') === BlackFriday::cupom()->code) {
            $draft[BlackFriday::REMOVIDO] = true;
        }
        unset($draft['coupon_code'], $draft[BlackFriday::AUTO]);
        $request->session()->put(self::SESSION_KEY, $draft);

        return response()->json(['ok' => true]);
    }

    /**
     * Busca o cupom, confere as regras (ativo, validade, mínimo, limite de
     * usos, 1 por cliente) e grava no rascunho do checkout.
     *
     * @return array{erro?: string, code?: string, discount_type?: string, discount_value?: float, discount_amount?: float, descricao?: string}
     */
    private function validarCupom(Request $request, string $codigo): array
    {
        $coupon = Coupon::buscar($codigo);
        if (! $coupon) {
            return ['erro' => 'Cupom não encontrado. Confira o código.'];
        }

        $draft = $request->session()->get(self::SESSION_KEY, []);
        $cartItems = $this->cart->items();
        $subtotal = round($cartItems->sum('subtotal'), 2);
        if ($motivo = $coupon->motivoInvalido($subtotal, $request->user(), ...$this->identidadeDoRascunho($draft, $request->user()))) {
            return ['erro' => $motivo];
        }
        if ($subtotal > 0 && $this->subtotalParaCupom($cartItems) <= 0) {
            return ['erro' => 'Cupons não valem para produtos da Oferta do Dia — eles já estão com o menor preço.'];
        }
        if ($subtotal > 0 && $this->subtotalParaCupom($cartItems, $coupon) <= 0) {
            return ['erro' => 'Este cupom não vale para os produtos do seu carrinho.'];
        }
        // Cupom da 2ª unidade (LeveDois, 27/11/2026): precisa de 2 unidades do mesmo produto da promoção.
        if ($coupon->segunda_unidade && $coupon->descontoDosItens($cartItems) <= 0) {
            // Mensagem que diz o que fazer (Lira 01/12/2026): o cupom é válido, falta algo no carrinho.
            $daPromocao = $cartItems->first(fn ($item) => ($produto = data_get($item, 'product')) instanceof \App\Modules\Catalog\Models\Product
                && ! $produto->emOferta() && \App\Modules\Checkout\Support\LeveDois::precoSegunda($produto) !== null);
            if ($daPromocao && (int) data_get($daPromocao, 'quantity') < 2) {
                return ['erro' => 'O cupom '.$coupon->code.' é do Leve 2: adicione mais 1 unidade e o 2º sai por R$ '
                    .number_format(\App\Modules\Checkout\Support\LeveDois::precoSegunda(data_get($daPromocao, 'product')), 2, ',', '.').'.'];
            }

            return ['erro' => 'O cupom '.$coupon->code.' é do Leve 2 e os produtos do seu carrinho não entram na promoção de hoje.'];
        }

        // Cupom único: o digitado fica no lugar do que estava (não acumula).
        $draft['coupon_code'] = $coupon->code;
        unset($draft[BlackFriday::AUTO], $draft[BlackFriday::REMOVIDO]);
        $request->session()->put(self::SESSION_KEY, $draft);

        return [
            'code' => $coupon->code,
            'discount_type' => $coupon->discount_type,
            'discount_value' => (float) $coupon->discount_value,
            'discount_amount' => $coupon->descontoDosItens($cartItems),
            'descricao' => $coupon->descricaoDesconto(),
            'pix_depois_do_cupom' => $coupon->pixDepoisDoCupom(),
        ];
    }

    /**
     * Base do cupom: o carrinho sem os produtos da Oferta do Dia (pedido
     * 2026-10-10) nem da Oferta Relâmpago (2026-10-14) — a conta de "sem prejuízo" da oferta não tem espaço pra
     * mais um desconto em cima.
     */
    private function subtotalParaCupom($cartItems, ?Coupon $coupon = null): float
    {
        // Cupom de produtos escolhidos (2026-11-11): só esses entram na base.
        return Coupon::baseDosItens($cartItems, $coupon);
    }

    /**
     * Cupom guardado no rascunho, conferido de novo com o carrinho atual.
     *
     * @return array{0: ?Coupon, 1: ?string} [cupom que vale, motivo de não valer]
     */
    private function cupomDoRascunho(array $draft, float $subtotal, ?User $user): array
    {
        if (empty($draft['coupon_code'])) {
            return [null, null];
        }

        $coupon = Coupon::buscar($draft['coupon_code']);
        if (! $coupon) {
            return [null, 'Este cupom não existe mais.'];
        }

        $motivo = $coupon->motivoInvalido($subtotal, $user, ...$this->identidadeDoRascunho($draft, $user));

        return $motivo ? [null, $motivo] : [$coupon, null];
    }

    /**
     * E-mail, CPF e celular de quem compra, para o cupom de uso único por
     * pessoa (2026-10-25): os da conta logada e os digitados no checkout.
     *
     * @return array{email: ?string, cpf: ?string, telefone: ?string}
     */
    private function identidadeDoRascunho(array $draft, ?User $user): array
    {
        return [
            'email' => $user?->email ?? ($draft['guest']['email'] ?? null),
            'cpf' => $user?->cpf ?? ($draft['guest']['cpf'] ?? null),
            'telefone' => $draft['guest']['phone'] ?? ($draft['new_address']['phone'] ?? $user?->phone),
        ];
    }

    /**
     * Cria o pedido (status awaiting_payment) e o(s) PaymentIntent(s). Cartão
     * primeiro (captura manual, cancelável); Pix/boleto sempre por último —
     * eles não têm fase de "autorizado sem capturar" no Stripe, então só são
     * criados depois que a parte com cartão já autorizou com segurança.
     */
    /**
     * "Finalizar" com repetição segura (pedido do Lira em 27/11/2026, depois
     * da cliente Bernardete: "perder venda é inaceitável"). A tela repete
     * sozinha até 6 vezes quando a rede ou o servidor falham, sempre com a
     * mesma chave de tentativa. Aqui a chave garante que a repetição nunca
     * cobra duas vezes: se a tentativa já criou o pedido, devolve a mesma
     * tela (mesmo QR do Pix, mesmo cartão aprovado); se ainda está rodando,
     * responde 409 e a tela espera e tenta de novo.
     */
    public function storePayment(Request $request): RedirectResponse|Response
    {
        $chave = self::chaveDaTentativa($request);
        if (! $chave) {
            return $this->processarPagamento($request);
        }

        if ($feito = Cache::get($chave)) {
            return $this->respostaDaTentativa($request, $feito);
        }

        $trava = Cache::lock($chave.':trava', 120);
        if (! $trava->get()) {
            abort(409, 'Pagamento desta tentativa ainda em andamento.');
        }

        try {
            // Outra requisição da mesma tentativa pode ter terminado enquanto esta esperava.
            if ($feito = Cache::get($chave)) {
                return $this->respostaDaTentativa($request, $feito);
            }

            return $this->processarPagamento($request);
        } finally {
            $trava->release();
        }
    }

    private static function chaveDaTentativa(Request $request): ?string
    {
        // Só a chave aleatória da tela (UUID): a sessão do convidado é renovada
        // quando o pedido nasce, então não pode entrar na chave.
        $tentativa = preg_replace('/[^A-Za-z0-9-]/', '', (string) $request->input('tentativa', ''));

        return strlen($tentativa) < 16 ? null : 'checkout:tentativa:'.sha1(mb_substr($tentativa, 0, 64));
    }

    /** Guarda o que a tentativa criou, para a repetição devolver a mesma tela. */
    private function guardarTentativa(Request $request, Order $order, array $methods, mixed $paymentResult): void
    {
        if ($chave = self::chaveDaTentativa($request)) {
            Cache::put($chave, [
                'order_id' => $order->id,
                'metodo' => $methods[0],
                'segundo' => $methods[1] ?? null,
                'mp' => is_array($paymentResult) ? $paymentResult : null,
            ], now()->addMinutes(30));
        }
    }

    private function respostaDaTentativa(Request $request, array $feito): RedirectResponse|Response
    {
        $order = Order::query()->find($feito['order_id']);
        if (! $order) {
            return redirect()->route('finalizacao.entrega');
        }
        $draft = $request->session()->get(self::SESSION_KEY) ?? [];
        Log::info('checkout.tentativa_repetida', ['order_id' => $order->id, 'metodo' => $feito['metodo']]);

        if (is_array($feito['mp'])) {
            return match ($feito['metodo']) {
                Payment::METHOD_PIX => $this->renderConfirmingMercadoPagoPix($draft, $order, $feito['mp']),
                Payment::METHOD_BOLETO => $this->renderBoletoGerado($draft, $order, $feito['mp']),
                default => $this->renderConfirmingMercadoPagoCard($draft, $order, $feito['segundo']),
            };
        }

        return redirect()->route('finalizacao.confirmacao', $order);
    }

    /**
     * A tela desistiu depois das 6 tentativas (ou o banco não respondeu):
     * avisa o Lira no WhatsApp e no sino do admin, com o que deu errado.
     */
    public function pagamentoFalhou(Request $request): \Illuminate\Http\JsonResponse
    {
        $dados = $request->validate([
            'status' => ['nullable', 'integer', 'between:0,599'],
            'tentativas' => ['nullable', 'integer', 'between:0,20'],
            'metodo' => ['nullable', 'string', 'max:20'],
            'etapa' => ['nullable', 'string', 'max:30'],
        ]);
        $draft = $request->session()->get(self::SESSION_KEY) ?? [];
        $cliente = $request->user()?->name ?? ($draft['guest']['name'] ?? 'visitante');
        $telefone = $request->user()?->phone ?? ($draft['guest']['phone'] ?? '');
        $total = round((float) $this->cart->items()->sum('subtotal'), 2);
        $motivo = sprintf('%s (%s) não conseguiu finalizar: %s respondeu %s depois de %d tentativas automáticas, %s, carrinho R$ %s.',
            $cliente, $telefone ?: 'sem telefone', $dados['etapa'] ?? 'pagamento', ($dados['status'] ?? 0) ?: 'sem conexão',
            (int) ($dados['tentativas'] ?? 0), $dados['metodo'] ?? '?', number_format($total, 2, ',', '.'));

        Log::error('checkout.pagamento_bloqueado', $dados + ['cliente' => $cliente, 'telefone' => $telefone, 'total' => $total]);
        rescue(fn () => app(\App\Modules\Financeiro\Support\AlertaColetaFinanceira::class)
            ->avisar('CHECKOUT, venda travada', $motivo, 'checkout:'.sha1($request->session()->getId()), 10), report: false);

        return response()->json(['ok' => true]);
    }

    private function processarPagamento(Request $request): RedirectResponse|Response
    {
        $draft = $request->session()->get(self::SESSION_KEY);

        if (! $draft) {
            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.entrega'));
        }

        // CPF inválido nunca chega no Mercado Pago (ele recusa o Pix): volta
        // pra entrega pedindo o CPF certo.
        if ($request->user() && ! CpfValido::valido((string) $request->user()->cpf)) {
            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.entrega'))->withErrors(['cpf' => 'O CPF do seu cadastro está inválido. Digite o CPF correto para pagar.']);
        }

        // Trava contra duplo clique/retry: se já existe um pedido aguardando
        // pagamento com uma parcela ainda viva no Stripe, reaproveita em vez
        // de criar um pedido/cobrança novo pro mesmo carrinho.
        if ($request->user() && $resumable = $this->resumePendingOrder($request->user())) {
            return $this->renderConfirmingPayment($draft, ...$resumable);
        }

        $paymentValidator = Validator::make($request->all(), [
            // Boleto (pedido 2026-10-14): só pelo Mercado Pago e só como
            // forma única — nunca dividido com cartão (ver abaixo).
            'payment_method' => ['required', config('loja.boleto_ativo') ? 'in:card,pix,boleto' : 'in:card,pix'],
            'split' => ['boolean'],
            // "different:payment_method" só faz sentido quando split está
            // ativo — sem isso, o valor padrão do front (payment_method_secondary
            // sempre mandado, mesmo sem split) rejeitava qualquer compra só de
            // Pix, já que o padrão de payment_method_secondary também é "pix".
            'payment_method_secondary' => [
                'nullable',
                'in:card,pix',
                Rule::requiredIf(fn () => $request->boolean('split')),
                Rule::when($request->boolean('split'), ['different:payment_method']),
            ],
            'split_percentage' => ['required_if:split,true', 'nullable', 'integer', 'min:1', 'max:99'],
            'terms_accepted' => ['accepted'],
        ]);

        if ($paymentValidator->fails()) {
            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors($paymentValidator)->withInput();
        }

        $data = $paymentValidator->validated();
        $isBoleto = $data['payment_method'] === Payment::METHOD_BOLETO;

        if ($isBoleto && ($data['split'] ?? false)) {
            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors(['payment' => 'O boleto não pode ser dividido com outra forma de pagamento.'])->withInput();
        }

        if ($isBoleto && PaymentGateway::active() !== PaymentGateway::MERCADOPAGO) {
            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors(['payment' => 'Boleto indisponível no momento. Escolha Pix ou cartão.'])->withInput();
        }

        // Frete embutido: o pedido sai com o frete do CEP de entrega.
        app(FreteEmbutido::class)->usarCep($this->cepDoRascunho($request, $draft));

        $cartItems = $this->cart->items();

        if ($cartItems->isEmpty()) {
            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.entrega'))->withErrors(['cart' => 'Seu carrinho está vazio.']);
        }

        // Gateway ativo decide tudo (não é mais só o Pix) — cartão vai pro
        // Mercado Pago via token do Card Payment Brick, gerado no front-end
        // antes deste POST (o backend nunca vê o número do cartão, igual
        // ao Stripe Elements). Split sempre tem cartão como parte 1
        // (sortMethodsSafely), então qualquer split com MP ativo também
        // precisa do token.
        $useMercadoPago = PaymentGateway::active() === PaymentGateway::MERCADOPAGO;
        $includesCard = $data['payment_method'] === Payment::METHOD_CARD || ($data['split'] ?? false);

        if ($useMercadoPago && $includesCard) {
            $cardValidator = Validator::make($request->all(), [
                'mp_card_token' => ['required', 'string'],
                // Parcelas: o Brick só oferece de 1 a 12 (maxInstallments).
                'mp_card_installments' => ['required', 'integer', 'min:1', 'max:12'],
                'mp_payment_method_id' => ['required', 'string'],
                // O Brick manda o emissor como texto, mas número não pode
                // derrubar o pagamento: o servidor nem usa esse campo.
                'mp_issuer_id' => ['nullable'],
            ], [
                'mp_card_installments.*' => 'Escolha em quantas parcelas pagar no cartão.',
                'mp_card_token.required' => 'Confira os dados do cartão.',
                'mp_payment_method_id.required' => 'Confira os dados do cartão.',
            ]);

            if ($cardValidator->fails()) {
                return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors($cardValidator)->withInput();
            }

            $data = [...$data, ...$cardValidator->validated()];
        }

        if ($useMercadoPago && ! $this->mercadoPago->isConfigured()) {
            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors(['payment' => 'Pagamento ainda não está disponível — aguarde a configuração do Mercado Pago.']);
        }

        if (! $useMercadoPago && ! $this->stripe->isConfigured()) {
            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors(['payment' => 'Pagamento ainda não está disponível — aguarde a configuração do Stripe.']);
        }

        $shipping = $this->resolveShipping($draft, $cartItems, $this->cepDoRascunho($request, $draft));
        $subtotal = round($cartItems->sum('subtotal'), 2);
        [$coupon, $motivoCupom] = $this->cupomDoRascunho($draft, $subtotal, $request->user());
        // Black Friday automática acabou com o checkout aberto: o cupom que entrou sozinho sai.
        if (BlackFriday::venceuNoRascunho($draft)) {
            unset($draft[BlackFriday::AUTO]);
            $motivoCupom = 'A Cyber Monday terminou em '.BlackFriday::ateTexto().'.';
        }
        if ($motivoCupom) {
            // Cupom deixou de valer entre aplicar e pagar (expirou, esgotou...):
            // tira do rascunho e avisa, em vez de cobrar diferente do que a tela mostrou.
            unset($draft['coupon_code']);
            $request->session()->put(self::SESSION_KEY, $draft);

            return redirect()->route($this->rotaDeVolta($request, $this->usesCheckoutV2($request) ? 'finalizacao.entrega' : 'finalizacao.pagamento'))
                ->withErrors(['code' => $motivoCupom.' O desconto foi removido — confira o total e finalize de novo.']);
        }
        // Cupom da 2ª unidade (LeveDois, 27/11/2026): o registro por item vai no pedido.
        // Sem par elegível (a quantidade baixou depois de aplicar), o pedido sai sem o cupom.
        $leveDois = [];
        if ($coupon?->segunda_unidade) {
            ['total' => $discount, 'itens' => $leveDois] = LeveDois::conta($cartItems);
            if ($discount <= 0) {
                $coupon = null;
                $discount = 0;
            }
        } else {
            $discount = $coupon ? $coupon->descontoDosItens($cartItems) : 0;
        }
        // Cupom de entrega em mãos (27/11/2026): o Lira entrega pessoalmente,
        // então não há frete a cobrar nem etiqueta a gerar.
        $emMaos = (bool) $coupon?->entrega_em_maos;
        if ($emMaos) {
            $shipping['cost'] = 0.0;
            $shipping['carrier_name'] = Order::ENTREGA_EM_MAOS;
        }
        // Frete embutido com vários itens numa caixa só (2026-10-12).
        $descontoPlataforma = app(FreteEmbutido::class)->ligado()
            ? app(FreteEmbutido::class)->entregaDoCarrinho($cartItems)['desconto_plataforma']
            : 0.0;

        // "Leve junto" (order bump, 15/12/2026): só id e quantidade vêm da
        // tela; o preço é sempre o do servidor (LeveJunto). Fica fora do
        // cupom, do desconto do Pix e do desconto da plataforma, e não cobra
        // frete. Marcado e não vale mais = volta sem criar pedido nem cobrança.
        try {
            $leveJunto = LeveJunto::escolha($cartItems, $request->input('leve_junto'), $request->input('leve_junto_quantidade'), $request->input('leve_junto_total'));
        } catch (LeveJuntoMudouException $exception) {
            Log::warning('checkout.leve_junto_recusado', ['bump' => $request->input('leve_junto'), 'quantidade' => $request->input('leve_junto_quantidade'), 'total_tela' => $request->input('leve_junto_total')]);

            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors(['payment' => $exception->getMessage()]);
        }
        $valorLeveJunto = $leveJunto['total'] ?? 0.0;

        $methods = $data['split'] ?? false
            ? $this->sortMethodsSafely([$data['payment_method'], $data['payment_method_secondary']])
            : [$data['payment_method']];

        // Desconto no Pix (pedido 2026-10-09): só pagando 100% no Pix, sobre os
        // produtos (com desconto por quantidade), nunca no frete.
        // Percentual = "Desconto Checkout (%)" de cada produto (2026-10-18).
        // Desde 2026-10-24 sobre o valor ANTES do cupom: 3% do BEMVINDO + 2%
        // do Pix = 5% (nunca passa do que sobrou depois do cupom).
        $pixDiscount = $methods === [Payment::METHOD_PIX]
            ? DescontoPix::descontoSobreCupom($subtotal - $descontoPlataforma, $discount, DescontoPix::percentualDosItens($cartItems), (bool) $coupon?->pixDepoisDoCupom())
            : 0.0;
        // O "Leve junto" soma pelo preço fechado, sem nenhum desconto em cima.
        $subtotalDoPedido = round($subtotal + $valorLeveJunto, 2);
        $total = round($subtotalDoPedido - $discount - $descontoPlataforma - $pixDiscount + $shipping['cost'], 2);

        // Aceite dos termos, da privacidade e dos cookies (2026-10-24): é a
        // frase abaixo do "Finalizar pedido", no lugar do aviso flutuante.
        // Vem antes do pedido para o rastreio da Meta já enxergar o aceite.
        rescue(fn () => Cookies::registrarAceite($request));

        $visitante = ! $request->user();
        $pagamentoPrimeiro = $this->ehPagamentoPrimeiro($request);
        // Medição do checkout (2026-10-23) e carrinho abandonado (2026-10-24):
        // código do visitante e ID da sessão lidos antes de criar o pedido.
        $visitanteMedicao = CheckoutEvento::visitante($request);
        $sessaoDoLead = $request->session()->getId();

        try {
            [$order, $paymentResult] = DB::transaction(function () use ($request, $draft, $cartItems, $shipping, $subtotalDoPedido, $coupon, $discount, $descontoPlataforma, $pixDiscount, $total, $methods, $data, $useMercadoPago, $emMaos, $leveDois, $leveJunto, $pagamentoPrimeiro) {
                // BUG REAL 2026-09-29: trava/valida o estoque ANTES de criar
                // conta de convidado, pedido ou qualquer cobrança — ver
                // lockProductsForCart().
                $lockedProducts = $this->lockProductsForCart($cartItems);
                $produtoLeveJunto = $leveJunto ? $this->travarLeveJunto($leveJunto) : null;

                // Limite de usos do cupom conferido de novo sob trava da linha
                // (2026-10-16): sem isso, dois pagamentos ao mesmo tempo
                // passavam juntos pelo limite.
                if ($coupon && Coupon::travar($coupon->code)?->esgotado()) {
                    throw new CupomEsgotadoException();
                }

                // Checkout pagamento primeiro (V2): a conta nova nasce sem e-mail de
                // boas-vindas (o nome ainda pode faltar); ele sai com os dados de entrega.
                $user = $request->user() ?? $this->createGuestAccount($draft['guest'], boasVindasAgora: ! $pagamentoPrimeiro);

                // V2: sem endereço ainda. Ele chega depois do pagamento (CompletarDadosDeEntrega).
                $address = match (true) {
                    $pagamentoPrimeiro => null,
                    ! empty($draft['address_id']) => $user->addresses()->findOrFail($draft['address_id']),
                    default => $user->addresses()->create([...$draft['new_address'], 'is_default' => $user->addresses()->count() === 0]),
                };

                // Uso único por pessoa (2026-10-25) conferido de novo com a
                // conta já resolvida: o convidado com CPF de conta antiga cai
                // nela aqui, mesmo tendo digitado outro e-mail.
                if ($coupon?->one_per_customer && $coupon->jaUsadoPor($user, $user->email, $user->cpf ?? ($draft['guest']['cpf'] ?? null), $address?->phone ?? $user->phone)) {
                    throw new CupomEsgotadoException(Coupon::MSG_JA_USOU);
                }

                $order = Order::create([
                    'user_id' => $user->id,
                    // Convidado que caiu numa conta com outro CPF (e-mail já
                    // cadastrado, 02/12/2026): a NF-e sai no CPF digitado.
                    'buyer_document' => $this->cpfDigitadoDiferente($request, $draft, $user),
                    // Endereço salvo de onde veio a entrega: trava a exclusão
                    // dele em "Meu Perfil" (pedido 2026-10-14).
                    'address_id' => $address?->id,
                    // Número do pedido no formato da Shopee (pedido 2026-10-11).
                    'external_order_id' => Order::gerarNumeroDaLoja(),
                    'status' => Order::STATUS_AWAITING_PAYMENT,
                    'shipping_method_id' => $shipping['method_id'],
                    'shipping_carrier_name' => $shipping['carrier_name'],
                    ...($address ? [
                        'shipping_name' => $address->recipient_name,
                        'shipping_phone' => $address->phone,
                        'shipping_zip' => $address->zip,
                        'shipping_street' => $address->street,
                        'shipping_number' => $address->number,
                        'shipping_complement' => $address->complement,
                        'shipping_neighborhood' => $address->neighborhood,
                        'shipping_city' => $address->city,
                        'shipping_state' => $address->state,
                    ] : $this->entregaAindaSemDados($user)),
                    // Teste A/B do checkout pagamento primeiro (CheckoutVariante).
                    'checkout_variante' => $pagamentoPrimeiro ? CheckoutVariante::PAGAMENTO_PRIMEIRO : CheckoutVariante::daSessao($request),
                    'aguardando_dados_entrega_desde' => $pagamentoPrimeiro ? now() : null,
                    'conta_nova_pagamento_primeiro' => $pagamentoPrimeiro && ! $request->user() && $user->wasRecentlyCreated,
                    ...$this->localizacaoDoVisitante($request),
                    // Para o Purchase da API de Conversões da Meta quando o
                    // pagamento aprovar (2026-10-18): só com o OK de cookies.
                    'meta_rastreio' => app(ConversoesMeta::class)->rastreioDoPedido($request),
                    // Origem da venda (T0.3, 04/12/2026): UTMs e fbclid dos últimos 30 dias.
                    ...UtmDoVisitante::paraPedido($request),
                    // Com o "Leve junto" (15/12/2026): soma dos itens do pedido.
                    'subtotal' => $subtotalDoPedido,
                    'shipping_cost' => $shipping['cost'],
                    'coupon_code' => $coupon?->code,
                    'entrega_em_maos' => $emMaos,
                    // discount_amount é o desconto TOTAL do pedido (vDesc da
                    // NF-e, financeiro, devolução) — cupom + Pix + plataforma;
                    // Pix e plataforma ficam também à parte.
                    'discount_amount' => round($discount + $pixDiscount + $descontoPlataforma, 2),
                    'pix_discount_amount' => $pixDiscount,
                    'desconto_plataforma_amount' => $descontoPlataforma,
                    'total' => $total,
                ]);

                $this->createOrderItems($order, $cartItems, $lockedProducts, $coupon ? $leveDois : []);
                if ($leveJunto && $produtoLeveJunto) {
                    $this->criarItemLeveJunto($order, $produtoLeveJunto, $leveJunto);
                }
                $this->garantirLivrosDigitais($order);
                // Transportadora do Melhor Envio fica escolhida no pedido e a
                // etiqueta sai com ela (pedido do Lira em 2026-11-03).
                // Entrega em mãos não tem frete para cotar.
                // Pagamento primeiro: sem CEP ainda, cota quando o endereço chegar.
                if (! $emMaos && ! $pagamentoPrimeiro) {
                    CotarFreteDoPedidoJob::dispatch($order->id)->afterCommit();
                }

                $primaryMethod = $methods[0];
                $isSplit = count($methods) > 1;
                $primaryAmount = $isSplit
                    ? round($total * ($data['split_percentage'] / 100), 2)
                    : $total;

                // Boleto (pedido 2026-10-14): parcela única, API de Payments
                // clássica como o Pix. O Mercado Pago exige o endereço do
                // pagador; vai o de entrega deste pedido.
                if ($useMercadoPago && $primaryMethod === Payment::METHOD_BOLETO) {
                    $mpPayment = app(BoletoMercadoPago::class)->gerar($order, $user, $this->mercadoPagoPayer($user, pix: $order), $primaryAmount);

                    return [$order, $mpPayment];
                }

                // Pix (sempre a única parcela — split sempre tem cartão como
                // parte 1, ver sortMethodsSafely) vai pela API de Payments
                // clássica, não Orders — ver MercadoPagoPaymentService.
                if ($useMercadoPago && $primaryMethod === Payment::METHOD_PIX) {
                    $mpPayment = $this->mercadoPago->createPixPayment(
                        $primaryAmount,
                        $this->mercadoPagoPayer($user, pix: $order),
                        "order-{$order->id}-payment-1",
                        "order:{$order->id}:payment:1",
                    );

                    // E-mail do Pix pela KazaKora, depois de gravado o pedido.
                    DB::afterCommit(fn () => $this->enviarEmailDoPix($user, $order, $mpPayment, $primaryAmount));

                    Payment::create([
                        'order_id' => $order->id,
                        'provider' => Payment::PROVIDER_MERCADOPAGO,
                        'mercadopago_payment_id' => (string) $mpPayment['id'],
                        'method_type' => $primaryMethod,
                        'amount' => $primaryAmount,
                        'status' => Payment::STATUS_REQUIRES_CONFIRMATION,
                    ]);

                    return [$order, $mpPayment];
                }

                if ($useMercadoPago) {
                    $mpOrder = $this->mercadoPago->createOrder(
                        AntifraudeMercadoPago::aplicar($this->mercadoPagoOrderPayload($primaryAmount, $user, $data, ! $isSplit, "order-{$order->id}-payment-1", $pagamentoPrimeiro ? ($order->buyer_document ?: null) : null), $order, $primaryAmount),
                        "order:{$order->id}:payment:1",
                    );
                    $mpOrderPayment = $mpOrder['transactions']['payments'][0] ?? [];

                    if (in_array($mpOrderPayment['status'] ?? null, ['failed', 'rejected'], true)) {
                        throw new PagamentoRecusadoException($order, $user, $primaryMethod, $primaryAmount, $mpOrder, $mpOrderPayment);
                    }

                    Payment::create([
                        'order_id' => $order->id,
                        'provider' => Payment::PROVIDER_MERCADOPAGO,
                        'mercadopago_order_id' => (string) $mpOrder['id'],
                        'mercadopago_payment_id' => isset($mpOrderPayment['id']) ? (string) $mpOrderPayment['id'] : null,
                        'method_type' => $primaryMethod,
                        'amount' => $primaryAmount,
                        'status' => $this->mercadoPagoLocalStatus($mpOrderPayment),
                    ]);

                    return [$order, $mpOrder];
                }

                $intent = $this->stripe->createIntent(
                    $primaryMethod,
                    $primaryAmount,
                    ['order_id' => $order->id],
                    "order:{$order->id}:payment:1",
                );

                Payment::create([
                    'order_id' => $order->id,
                    'provider' => Payment::PROVIDER_STRIPE,
                    'stripe_payment_intent_id' => $intent->id,
                    'method_type' => $primaryMethod,
                    'amount' => $primaryAmount,
                    'status' => Payment::STATUS_REQUIRES_CONFIRMATION,
                ]);

                return [$order, $intent];
            });
        } catch (LeveJuntoMudouException $exception) {
            // Estoque do "Leve junto" acabou entre a tela e o pagamento: rollback, nada cobrado.
            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors(['payment' => $exception->getMessage()]);
        } catch (CupomEsgotadoException $exception) {
            // Rollback: nenhum pedido nem cobrança criados.
            unset($draft['coupon_code']);
            $request->session()->put(self::SESSION_KEY, $draft);

            return redirect()->route($this->rotaDeVolta($request, $this->usesCheckoutV2($request) ? 'finalizacao.entrega' : 'finalizacao.pagamento'))
                ->withErrors(['code' => $exception->getMessage().' O desconto foi removido — confira o total e finalize de novo.']);
        } catch (CartStockChangedException $exception) {
            // BUG REAL 2026-09-29: transação já fez rollback — nenhum
            // pedido/cobrança criado. Cliente revisa o carrinho (que já
            // mostra a quantidade limitada ao estoque atual).
            Log::warning('checkout.storePayment.stock_changed', ['products' => $exception->productNames]);

            return redirect()->route('carrinho.ver')->withErrors(['cart' => $exception->getMessage()]);
        } catch (GuestEmailAlreadyExistsException|UniqueConstraintViolationException) {
            // E-mail ou CPF cadastrado entre a entrega e o pagamento (ou duas
            // abas ao mesmo tempo): nada foi gravado, volta com o aviso.
            $emUso = $visitante && isset($draft['guest']) ? $this->dadosEmUso($draft['guest']) : [];

            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.entrega'))->withErrors($emUso ?: ['guest.email' => 'Este CPF ou e-mail já estão em uso. Entre na sua conta para continuar.']);
        } catch (ApiErrorException $exception) {
            // Erro real da API do Stripe (ex: método de pagamento não
            // ativado no dashboard, credencial inválida, instabilidade) —
            // sem isso, essa exceção subia sem tratamento e virava uma 500
            // crua, sem nenhum feedback pro cliente no checkout.
            Log::channel('stripe')->error('stripe.checkout.payment_intent_failed', [
                'payment_method' => $data['payment_method'],
                'message' => $exception->getMessage(),
            ]);

            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors(['payment' => 'Não foi possível iniciar o pagamento agora. Tente novamente em instantes ou escolha outra forma de pagamento.']);
        } catch (MercadoPagoException $exception) {
            // Cartão recusado: o pedido foi desfeito, a tentativa fica guardada
            // para o motivo aparecer no pedido que o cliente fizer depois.
            if ($exception instanceof PagamentoRecusadoException) {
                rescue(fn () => $exception->registrar());
            }

            Log::channel('mercadopago')->error('mercadopago.checkout.payment_failed', [
                'payment_method' => $data['payment_method'],
                'message' => $exception->getMessage(),
                'context' => $exception->context(),
            ]);

            // Achado real 2026-08-06: $exception->getMessage() aqui é o
            // texto CRU devolvido pela API do Mercado Pago
            // (MercadoPagoPaymentService::handleResponse() usa
            // $response->json('message') direto), não uma mensagem pensada
            // pra cliente — coisas como nome de parâmetro interno ou motivo
            // técnico de rejeição iam parar na tela de checkout de qualquer
            // comprador. Log já guarda o texto real pra investigação; só a
            // mensagem genérica (mesma do catch do Stripe acima) vai pro
            // cliente agora.
            // CPF recusado pelo Mercado Pago (código 2067): diz o motivo.
            if (str_contains(strtolower($exception->getMessage()), 'identification')) {
                return redirect()->route($this->rotaDeVolta($request, 'finalizacao.entrega'))->withErrors(['cpf' => 'O Mercado Pago recusou o CPF informado. Confira o CPF e tente de novo.']);
            }

            // Cartão recusado (2026-11-10): a frase genérica fazia o cliente
            // desistir (08/11, "high_risk" duas vezes e saiu). Diz que foi o
            // cartão e oferece o Pix, que não passa por esse antifraude.
            // Desde 2026-11-24 diz o motivo (CVV, validade, limite...).
            if ($exception instanceof PagamentoRecusadoException) {
                return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors(['payment' => $exception->mensagemCliente()]);
            }

            return redirect()->route($this->rotaDeVolta($request, 'finalizacao.pagamento'))->withErrors(['payment' => 'Não foi possível iniciar o pagamento agora. Tente novamente em instantes ou escolha outra forma de pagamento.']);
        }

        if ($visitante) {
            $this->lembrarPedidoDoConvidado($request, $order);
        }

        CheckoutEvento::pedidoCriado($request, $visitanteMedicao, $order->user_id);
        app(LeadsDoCheckout::class)->converter($order, $sessaoDoLead);
        $this->guardarTentativa($request, $order, $methods, $paymentResult);

        if ($useMercadoPago) {
            if ($methods[0] === Payment::METHOD_BOLETO) {
                // O pedido está feito; o pagamento chega em dias. Carrinho e
                // rascunho saem agora (no Pix só saem quando o QR é pago).
                $this->cart->clear();
                $request->session()->forget(self::SESSION_KEY);

                return $this->renderBoletoGerado($draft, $order, $paymentResult);
            }

            if ($methods[0] === Payment::METHOD_PIX) {
                return $this->renderConfirmingMercadoPagoPix($draft, $order, $paymentResult);
            }

            // Cartão via MP já resolve na hora (aprovado/autorizado), sem
            // etapa de confirmação no front-end como o Stripe exige — se
            // for a única parcela, já está indo pro polling normal (mesmo
            // mecanismo do Pix). Se for split, ainda falta criar o Pix da
            // segunda parcela — o front-end chama proxima-parte sozinho,
            // sem esperar nenhuma ação do cliente (não há nada pra
            // confirmar do lado dele nessa etapa).
            return $this->renderConfirmingMercadoPagoCard($draft, $order, count($methods) > 1 ? $methods[1] : null);
        }

        return $this->renderConfirmingPayment($draft, $order, $paymentResult, $methods[0], count($methods) > 1 ? $methods[1] : null);
    }

    /**
     * Chamado pelo front-end depois que a primeira parte (cartão) confirmou
     * com segurança — só então criamos a parte irreversível (Pix/boleto).
     * Com Mercado Pago ativo essa segunda parte é sempre Pix (cartão é
     * sempre a parte 1, ver sortMethodsSafely()) e não precisa de nenhuma
     * confirmação do cliente pra ser chamada — o front-end dispara isso
     * sozinho assim que a parte 1 resolve, sem esperar clique nenhum.
     */
    public function storeSecondPayment(Request $request, Order $order): Response
    {
        abort_unless($this->podeAcompanhar($request, $order), 403);

        $data = $request->validate([
            'method_type' => ['required', 'in:card,pix'],
        ]);

        $alreadyPaid = $order->payments()->sum('amount');
        $remaining = round((float) $order->total - (float) $alreadyPaid, 2);
        $draft = $request->session()->get(self::SESSION_KEY, []);

        if (PaymentGateway::active() === PaymentGateway::MERCADOPAGO) {
            // Sempre Pix (cartão é sempre a parte 1, ver sortMethodsSafely)
            // — API de Payments clássica, ver createPixPayment().
            try {
                $mpPayment = $this->mercadoPago->createPixPayment(
                    $remaining,
                    $this->mercadoPagoPayer($order->user, pix: $order),
                    "order-{$order->id}-payment-2",
                    "order:{$order->id}:payment:2",
                );
                $this->enviarEmailDoPix($order->user, $order, $mpPayment, $remaining);
            } catch (MercadoPagoException $exception) {
                Log::channel('mercadopago')->error('mercadopago.checkout.second_payment_failed', [
                    'order_id' => $order->id,
                    'message' => $exception->getMessage(),
                    'context' => $exception->context(),
                ]);

                return $this->renderConfirmingMercadoPagoCard($draft, $order);
            }

            Payment::create([
                'order_id' => $order->id,
                'provider' => Payment::PROVIDER_MERCADOPAGO,
                'mercadopago_payment_id' => (string) $mpPayment['id'],
                'method_type' => $data['method_type'],
                'amount' => $remaining,
                'status' => Payment::STATUS_REQUIRES_CONFIRMATION,
            ]);

            return $this->renderConfirmingMercadoPagoPix($draft, $order, $mpPayment);
        }

        $intent = $this->stripe->createIntent(
            $data['method_type'],
            $remaining,
            ['order_id' => $order->id],
            "order:{$order->id}:payment:2",
        );

        Payment::create([
            'order_id' => $order->id,
            'provider' => Payment::PROVIDER_STRIPE,
            'stripe_payment_intent_id' => $intent->id,
            'method_type' => $data['method_type'],
            'amount' => $remaining,
            'status' => Payment::STATUS_REQUIRES_CONFIRMATION,
        ]);

        return $this->renderConfirmingPayment($draft, $order, $intent, $data['method_type']);
    }

    /**
     * Chamado pelo front-end em polling (a cada poucos segundos) enquanto o
     * modal de "processando pagamento" estiver aberto. Reverifica direto com
     * o Stripe (nunca confia só no que o front-end diz), finaliza o pedido
     * via OrderPaymentFinalizer — a mesma fonte da verdade que o webhook usa
     * — e só esta rota limpa o carrinho (é a única com acesso à sessão real
     * do cliente; o webhook não tem sessão nenhuma).
     */
    public function status(Request $request, Order $order): JsonResponse
    {
        abort_unless($this->podeAcompanhar($request, $order), 403);

        foreach ($order->payments as $payment) {
            if ($payment->status !== Payment::STATUS_REQUIRES_CONFIRMATION) {
                continue;
            }

            if ($payment->provider === Payment::PROVIDER_MERCADOPAGO && $payment->mercadopago_order_id) {
                // Cartão — API de Orders.
                $mpOrder = $this->mercadoPago->retrieveOrder($payment->mercadopago_order_id);
                $mpPayment = $mpOrder['transactions']['payments'][0] ?? [];

                if (in_array($mpPayment['status'] ?? null, ['failed', 'rejected', 'cancelled'], true)) {
                    $payment->recusar($mpPayment);
                    $this->finalizer->cancelSiblingsAfterFailure($order->fresh(['payments']), $payment);
                } else {
                    $localStatus = $this->mercadoPagoLocalStatus($mpPayment);

                    if ($localStatus !== Payment::STATUS_REQUIRES_CONFIRMATION) {
                        $payment->update(['status' => $localStatus]);
                    }
                }

                continue;
            }

            if ($payment->provider === Payment::PROVIDER_MERCADOPAGO) {
                // Pix — API de Payments clássica, vocabulário de status
                // diferente (approved/pending/rejected/cancelled).
                $mpPayment = $this->mercadoPago->retrievePayment($payment->mercadopago_payment_id);

                if ($mpPayment['status'] === 'approved') {
                    $payment->update(['status' => Payment::STATUS_CAPTURED]);
                } elseif (in_array($mpPayment['status'], ['cancelled', 'rejected'], true)) {
                    $payment->recusar($mpPayment);
                    $this->finalizer->cancelSiblingsAfterFailure($order->fresh(['payments']), $payment);
                }

                continue;
            }

            $intent = $this->stripe->retrieve($payment->stripe_payment_intent_id);

            if (in_array($intent->status, ['requires_capture', 'succeeded'], true)) {
                $payment->update(['status' => Payment::STATUS_AUTHORIZED]);
            } elseif ($intent->status === 'canceled') {
                $payment->update(['status' => Payment::STATUS_CANCELED]);
                $this->finalizer->cancelSiblingsAfterFailure($order->fresh(['payments']), $payment);
            }
        }

        $wasPaid = $order->status === Order::STATUS_PAID;

        if ($this->finalizer->finalize($order->fresh(['payments'])) && ! $wasPaid) {
            $this->cart->clear();
            $request->session()->forget(self::SESSION_KEY);
        }

        $order->refresh();

        $pago = $order->status === Order::STATUS_PAID;

        return response()->json([
            'status' => $order->status,
            // Checkout pagamento primeiro (V2): pago sem endereço vai para "Seus dados e entrega".
            'redirect' => $pago ? ($order->aguardandoDadosDeEntrega() ? route('finalizacao.v2.dados', $order) : route('finalizacao.confirmacao', $order)) : null,
            // Purchase do Pixel no modal de pagamento aprovado (2026-10-18), com o
            // mesmo event_id do servidor (EnviarPurchaseMetaJob).
            'meta_purchase' => $pago && ConversoesMeta::pedidoDaLoja($order) ? [
                'event_id' => ConversoesMeta::eventIdDoPurchase($order),
                'dados' => ConversoesMeta::dadosDoPurchase($order),
            ] : null,
            // Conversão "Compra" do Google Ads (2026-11-19): só com aceite de cookies.
            'google_compra' => \App\Support\GoogleAds::compra($order, $request),
        ]);
    }

    public function confirmation(Request $request, Order $order): Response|RedirectResponse
    {
        abort_unless($this->podeAcompanhar($request, $order), 403);

        // Checkout pagamento primeiro (V2): sem os dados de entrega, a "confirmação" é o formulário deles.
        if ($order->aguardandoDadosDeEntrega() && $order->status === Order::STATUS_PAID) {
            return redirect()->route('finalizacao.v2.dados', $order);
        }

        $pago = $order->status === Order::STATUS_PAID && ConversoesMeta::pedidoDaLoja($order);

        return Inertia::render('Checkout/Confirmation', [
            'order' => $order->load('items')->append('numero'),
            'metaPurchase' => $pago ? [
                'event_id' => ConversoesMeta::eventIdDoPurchase($order),
                'dados' => ConversoesMeta::dadosDoPurchase($order),
            ] : null,
            'googleCompra' => \App\Support\GoogleAds::compra($order, $request),
        ]);
    }

    /** Minhas Compras (pedido 2026-10-11): cards com as fotos dos produtos empilhadas. */
    public function myOrders(Request $request): Response
    {
        $orders = $request->user()->orders()
            // Pix gerado e nunca pago não é compra (só polui a lista).
            // Boleto dentro do prazo aparece (2026-10-14): é compra, só falta pagar.
            ->where(fn ($q) => $q->where('status', '!=', Order::STATUS_AWAITING_PAYMENT)
                ->orWhereHas('payments', fn ($p) => $p
                    ->where('method_type', Payment::METHOD_BOLETO)
                    ->where('status', Payment::STATUS_REQUIRES_CONFIRMATION)))
            ->with(['items.product.images' => fn ($q) => $q->orderByDesc('is_primary')->orderBy('position')])
            ->latest()->paginate(10)
            ->through(fn (Order $order) => [
                'id' => $order->id,
                'numero' => $order->numero,
                'tracking_ref' => $order->trackingRef(),
                'status' => $order->status,
                'total' => (float) $order->total,
                'criado_em' => $order->created_at?->toIso8601String(),
                'quantidade' => (int) $order->items->sum('quantity'),
                'itens' => $order->items->map(fn ($item) => [
                    'nome' => $item->product_name,
                    'quantidade' => (int) $item->quantity,
                    'imagem' => $item->product?->images->first()?->thumb_url,
                ])->values(),
            ]);

        return Inertia::render('Checkout/MyOrders', ['orders' => $orders]);
    }

    /** Detalhe da compra com tudo para o cliente e o chat de suporte (pedido 2026-10-11). */
    public function showOrder(Request $request, Order $order, CancelamentoDoPedido $cancelamento): Response
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        $order->load(['items.product.images' => fn ($q) => $q->orderByDesc('is_primary')->orderBy('position'), 'invoice', 'payments', 'channelShipment', 'latestCorreiosPrePostagem']);
        $pagamento = $order->payments->sortByDesc('id')->first();
        $nota = $order->invoice?->status === \App\Modules\Fiscal\Models\Invoice::STATUS_AUTHORIZED ? $order->invoice : null;

        return Inertia::render('Checkout/OrderDetail', [
            'pedido' => [
                'id' => $order->id,
                'numero' => $order->numero,
                'status' => $order->status,
                'criado_em' => $order->created_at?->toIso8601String(),
                'etapas' => $order->etapas(),
                // Botão "Cancelar pedido" (2026-10-17). Desde 2026-11-17, com
                // o pacote já postado, o mesmo botão vira solicitação para a
                // equipe (postado = true) e a pendente aparece embaixo dele.
                'cancelamento' => $order->status === Order::STATUS_CANCELLED ? null : [
                    'pode' => ($bloqueio = $cancelamento->bloqueioDoCliente($order)) === null,
                    'bloqueio' => $bloqueio,
                    'postado' => $bloqueio === null && $cancelamento->postagemParaOCliente($order) !== null,
                    'solicitacao' => ($pendente = app(\App\Modules\Suporte\Services\SolicitacoesDeCancelamento::class)->pendenteDoPedido($order))
                        ? ['status' => $pendente->status, 'em' => $pendente->solicitado_em?->toIso8601String()]
                        : null,
                    'estorno' => $order->payments->contains(fn ($pagamento) => in_array($pagamento->status, [\App\Modules\Checkout\Models\Payment::STATUS_CAPTURED, \App\Modules\Checkout\Models\Payment::STATUS_AUTHORIZED], true)),
                ],
                'itens' => $order->items->map(fn ($item) => [
                    'nome' => $item->product_name,
                    'quantidade' => (int) $item->quantity,
                    'preco' => (float) $item->product_price,
                    'subtotal' => (float) $item->subtotal,
                    'imagem' => $item->product?->images->first()?->thumb_url,
                    'slug' => $item->product?->slug,
                ])->values(),
                'valores' => [
                    'subtotal' => (float) $order->subtotal,
                    'frete' => (float) $order->shipping_cost,
                    'desconto_cupom' => round((float) $order->discount_amount - (float) $order->pix_discount_amount - (float) $order->desconto_plataforma_amount, 2),
                    'desconto_pix' => (float) $order->pix_discount_amount,
                    'desconto_plataforma' => (float) $order->desconto_plataforma_amount,
                    'total' => (float) $order->total,
                ],
                'pagamento' => $pagamento ? [
                    'metodo' => $pagamento->method_type,
                    'status' => $pagamento->status,
                    'valor' => (float) $pagamento->amount,
                    'provedor' => $pagamento->provider,
                    'transacao' => $pagamento->mercadopago_payment_id ?? $pagamento->mercadopago_order_id ?? $pagamento->stripe_payment_intent_id,
                    'pago_em' => $pagamento->updated_at?->toIso8601String(),
                    'boleto' => $pagamento->boletoPendente() ? [
                        'linha_digitavel' => $pagamento->boleto_linha_digitavel,
                        'url' => BoletoComMarca::url($pagamento),
                        'vencimento' => $pagamento->expira_em?->toIso8601String(),
                    ] : null,
                ] : null,
                'nota' => $nota ? [
                    'numero' => $nota->numero,
                    'serie' => $nota->serie,
                    'chave' => $nota->chave_acesso,
                    'emitida_em' => ($nota->autorizada_em ?? $nota->updated_at)?->toIso8601String(),
                    'pdf' => $nota->danfe_path ? route('pedidos.nota.cliente', [$order, 'pdf']) : null,
                    'xml' => $nota->xml_path ? route('pedidos.nota.cliente', [$order, 'xml']) : null,
                ] : null,
                // Livros digitais da Promoção PDFs ganhos na compra (2026-10-21):
                // o link só funciona com o pedido pago.
                'livros' => [
                    'liberados' => LivroDigital::pedidoLiberado($order),
                    // Link com token de uso único (2026-10-22): gasto, a página
                    // mostra a data do download no lugar do botão.
                    'itens' => LivroDigital::doPedido($order)->map(function (LivroDigital $livro) use ($order) {
                        $acesso = $livro->tokenDoPedido($order);

                        return [
                            'titulo' => $livro->titulo,
                            'capa' => $livro->capa_url,
                            'url' => $acesso->esgotado() ? null : $acesso->url(),
                            'baixado_em' => $acesso->usado_em?->toIso8601String(),
                        ];
                    })->values(),
                ],
                'entrega' => [
                    'nome' => $order->shipping_name,
                    'endereco' => trim($order->shipping_street.', '.$order->shipping_number.($order->shipping_complement ? ' - '.$order->shipping_complement : '')),
                    'bairro_cidade' => trim($order->shipping_neighborhood.' - '.$order->shipping_city.'/'.$order->shipping_state, ' -/'),
                    'cep' => $order->shipping_zip,
                    'transportadora' => $order->transportadoraParaCliente(),
                    'codigo_rastreio' => \App\Support\LinkRastreio::codigo($order->trackingCode()),
                    'rastreio_url' => route('rastreio.ver', $order->trackingRef()),
                ],
            ],
        ]);
    }

    /**
     * Cliente cancela a própria compra (2026-10-17). Mesmo cancelamento do
     * admin: nota, estorno, estoque e e-mail "Seu pedido foi cancelado".
     */
    public function cancelOrder(Request $request, Order $order, CancelamentoDoPedido $cancelamento): RedirectResponse
    {
        abort_unless($order->user_id === $request->user()->id, 403);

        $validated = $request->validate([
            'motivo' => ['required', 'string', 'min:3', 'max:300'],
        ], [
            'motivo.required' => 'Conte para a gente o motivo do cancelamento.',
            'motivo.min' => 'Conte para a gente o motivo do cancelamento.',
        ]);

        $resultado = $cancelamento->solicitarPeloCliente($order, $request->user(), $validated['motivo']);

        if (! $resultado['ok']) {
            return back()->with('error', $resultado['erro']);
        }

        // Já postado (2026-11-17): nada foi cancelado, a equipe responde no chat.
        if ($resultado['solicitacao']) {
            return back()->with('success', $resultado['mensagem']);
        }

        return back()->with('success', 'Recebemos o seu pedido de cancelamento e ele já está sendo processado. Assim que terminar, enviamos a confirmação para o seu e-mail.');
    }

    /** Nota fiscal do próprio pedido (PDF ou XML) para o cliente. */
    public function notaDoCliente(Request $request, Order $order, string $tipo): \Symfony\Component\HttpFoundation\Response
    {
        abort_unless($order->user_id === $request->user()->id, 403);
        $order->loadMissing('invoice');
        $caminho = $tipo === 'xml' ? $order->invoice?->xml_path : $order->invoice?->danfe_path;
        abort_unless($order->invoice?->status === \App\Modules\Fiscal\Models\Invoice::STATUS_AUTHORIZED && $caminho && Storage::disk('local')->exists($caminho), 404);

        return response(Storage::disk('local')->get($caminho), 200, [
            'Content-Type' => $tipo === 'xml' ? 'application/xml' : 'application/pdf',
            'Content-Disposition' => 'attachment; filename="nota-fiscal-'.$order->numero.'.'.($tipo === 'xml' ? 'xml' : 'pdf').'"',
        ]);
    }

    /**
     * Livro digital ganho no pedido (pedido 2026-10-21). Desde 2026-10-22 o
     * link do e-mail e da página do pedido tem um token único gravado no
     * banco (LivroDownloadToken): abre sem login, só com o livro gravado no
     * pedido e o pedido pago. Cada abertura conta uma tentativa; o PDF só sai
     * depois do "Concordar e baixar", uma vez só.
     */
    public function livroDoPedido(Request $request, string $token): \Symfony\Component\HttpFoundation\Response
    {
        $acesso = $this->tokenDoLivro($token);

        if ($bloqueio = $this->bloqueioDoLivro($acesso->order, $acesso->livro)) {
            return $bloqueio;
        }

        if (! $acesso->registrarTentativa()) {
            return $this->linkDoLivroEsgotado($request, $acesso);
        }

        return Inertia::render('Checkout/LivroTermos', [
            'livro' => ['titulo' => $acesso->livro->titulo, 'capa' => $acesso->livro->capa_url],
            'pedido' => $acesso->order->numero ?? $acesso->order->id,
            'aceitarUrl' => route('livros.download.aceitar', $acesso->token),
            'csrfToken' => csrf_token(),
            'esgotado' => null,
        ])->toResponse($request);
    }

    /** "Concordar e baixar": gasta o token, registra o aceite dos termos e entrega o PDF. */
    public function aceitarLivroDoPedido(Request $request, string $token): \Symfony\Component\HttpFoundation\Response
    {
        $acesso = $this->tokenDoLivro($token);
        $order = $acesso->order;
        $livro = $acesso->livro;

        if ($bloqueio = $this->bloqueioDoLivro($order, $livro)) {
            return $bloqueio;
        }

        $request->validate(['aceite' => ['accepted']]);

        if (! $acesso->consumir((string) $request->ip())) {
            return $this->linkDoLivroEsgotado($request, $acesso);
        }

        $linha = fn () => DB::table(LivroDigital::TABELA_PEDIDO)->where('order_id', $order->id)->where('livro_digital_id', $livro->id);
        $linha()->update(['downloads' => DB::raw('downloads + 1'), 'ultimo_download_em' => now(), 'updated_at' => now()]);
        // Guarda o primeiro aceite (quando e de onde), prova se o PDF aparecer por aí.
        $linha()->whereNull('termos_aceitos_em')->update(['termos_aceitos_em' => now(), 'termos_aceitos_ip' => $request->ip()]);

        return Storage::disk('local')->download($livro->arquivo, $livro->nome_arquivo, ['Content-Type' => 'application/pdf']);
    }

    /** Link assinado dos primeiros e-mails (até 2026-10-22): segue para o link com token. */
    public function livroDoLinkAntigo(Order $order, LivroDigital $livro): RedirectResponse
    {
        abort_unless(DB::table(LivroDigital::TABELA_PEDIDO)->where('order_id', $order->id)->where('livro_digital_id', $livro->id)->exists(), 404);

        return redirect()->to($livro->urlDoPedido($order));
    }

    private function tokenDoLivro(string $token): LivroDownloadToken
    {
        $acesso = LivroDownloadToken::query()->with(['order', 'livro'])->where('token', $token)->first();

        abort_unless($acesso?->order && $acesso->livro, 404);

        return $acesso;
    }

    /** Link já usado, revogado ou aberto vezes demais: 410 com o motivo. */
    private function linkDoLivroEsgotado(Request $request, LivroDownloadToken $acesso): \Symfony\Component\HttpFoundation\Response
    {
        $motivo = match (true) {
            $acesso->usado_em !== null => 'Este link já foi usado para baixar o livro em '.$acesso->usado_em->timezone('America/Sao_Paulo')->format('d/m/Y \à\s H:i').'. Por segurança, cada link vale para um download só.',
            $acesso->revogado_em !== null => 'Este link foi substituído por um novo. Use o link mais recente que enviamos para você.',
            default => 'Este link foi aberto vezes demais e foi bloqueado por segurança.',
        };

        return Inertia::render('Checkout/LivroTermos', [
            'livro' => ['titulo' => $acesso->livro->titulo, 'capa' => $acesso->livro->capa_url],
            'pedido' => $acesso->order->numero ?? $acesso->order->id,
            'aceitarUrl' => '',
            'csrfToken' => '',
            'esgotado' => $motivo.' Se precisar baixar de novo, fale com a gente pelo atendimento do pedido.',
        ])->toResponse($request)->setStatusCode(410);
    }

    /** Livro que não é do pedido, pedido sem pagamento ou arquivo sumido. */
    private function bloqueioDoLivro(Order $order, LivroDigital $livro): ?\Symfony\Component\HttpFoundation\Response
    {
        $ganhou = DB::table(LivroDigital::TABELA_PEDIDO)->where('order_id', $order->id)->where('livro_digital_id', $livro->id)->exists();

        abort_unless($ganhou, 404);
        // Resposta direta, não abort(403): o 403 de visitante vira tela de login (bootstrap/app.php).
        if (! LivroDigital::pedidoLiberado($order)) {
            return response('O livro fica disponível para baixar assim que o pagamento do pedido for confirmado.', 403);
        }

        // PDF sumido (24/11/2026): avisa o Lira e não gasta o link; ele volta
        // a baixar assim que o PDF for reposto no admin.
        if (! $livro->arquivoExiste()) {
            \App\Modules\Catalog\Support\AvisoLivroDigital::arquivoAusente($livro, $order, 'link de download do cliente');

            return response('O arquivo deste livro está sendo atualizado. Seu link continua valendo: tente de novo mais tarde ou fale com a gente pelo atendimento do pedido.', 503);
        }

        return null;
    }

    /**
     * Encontra um pedido do usuário ainda aguardando pagamento com uma
     * parcela genuinamente viva no Stripe (não só no nosso banco — reverifica
     * de verdade). Usado tanto pra evitar criar um pedido duplicado num
     * duplo clique/retry quanto pra retomar a tela de confirmação se o
     * cliente atualizar a aba no meio do processamento.
     *
     * @return array{0: Order, 1: \Stripe\PaymentIntent, 2: string}|null
     */
    private function resumePendingOrder(User $user): ?array
    {
        $order = Order::query()
            ->where('user_id', $user->id)
            ->where('status', Order::STATUS_AWAITING_PAYMENT)
            ->with('payments')
            ->latest()
            ->first();

        if (! $order) {
            return null;
        }

        $pendingPayment = $order->payments->firstWhere('status', Payment::STATUS_REQUIRES_CONFIRMATION);

        if (! $pendingPayment) {
            return null;
        }

        if ($pendingPayment->provider === Payment::PROVIDER_MERCADOPAGO) {
            // Pix via Mercado Pago não usa Stripe Elements — não há nada
            // pra "retomar" no sentido desta função (client secret/Payment
            // Element); recarregar a página simplesmente reinicia a escolha
            // de método. O QR já emitido continua válido até expirar.
            return null;
        }

        try {
            $intent = $this->stripe->retrieve($pendingPayment->stripe_payment_intent_id);
        } catch (\Throwable) {
            return null;
        }

        if (! in_array($intent->status, ['requires_payment_method', 'requires_confirmation', 'requires_action'], true)) {
            return null;
        }

        return [$order, $intent, $pendingPayment->method_type];
    }

    /**
     * Pix via Mercado Pago já vem com o QR code pronto na criação — não
     * precisa de nenhuma etapa de confirmação no front-end (sem client
     * secret, sem SDK JS pra montar), só mostrar e começar o polling.
     */
    /** Pix é sempre a API de Payments clássica — ver MercadoPagoPaymentService::createPixPayment(). */
    /** "Seu Pix está pronto" com QR Code e copia-e-cola (pedido 2026-10-11). Falha de e-mail não trava o pagamento. */
    private function enviarEmailDoPix(User $user, Order $order, array $mpPayment, float $valor): void
    {
        $qr = $mpPayment['point_of_interaction']['transaction_data'] ?? [];

        if (empty($qr['qr_code'])) {
            return;
        }

        rescue(fn () => Mail::to($user->email)->send(new \App\Modules\Checkout\Mail\PixAguardandoPagamento(
            $order,
            $valor,
            (string) $qr['qr_code'],
            $qr['qr_code_base64'] ?? null,
            $mpPayment['date_of_expiration'] ?? null,
        )), null, false);
    }

    private function renderBoletoGerado(array $draft, Order $order, array $mpPayment): Response
    {
        return Inertia::render($this->paymentComponent(), [
            ...$this->paymentPropsFor($draft),
            'order' => $order->only('id', 'total', 'external_order_id'),
            'methodType' => Payment::METHOD_BOLETO,
            'mercadoPagoBoleto' => $this->boletoComLinkDaLoja($order, MercadoPagoPaymentService::dadosDoBoleto($mpPayment)),
        ]);
    }

    /** Botão do boleto na tela do checkout abre o PDF com o logo da loja (BoletoComMarca). */
    private function boletoComLinkDaLoja(Order $order, array $boleto): array
    {
        $payment = $order->payments()->where('method_type', Payment::METHOD_BOLETO)->latest('id')->first();

        return [...$boleto, 'pdfUrl' => ($payment ? BoletoComMarca::url($payment) : null) ?? $boleto['pdfUrl']];
    }

    private function renderConfirmingMercadoPagoPix(array $draft, Order $order, array $mpPayment): Response
    {
        $qr = $mpPayment['point_of_interaction']['transaction_data'] ?? [];

        return Inertia::render($this->paymentComponent(), [
            ...$this->paymentPropsFor($draft),
            'order' => $order->only('id', 'total', 'external_order_id'),
            'methodType' => Payment::METHOD_PIX,
            'mercadoPagoPix' => [
                'qrCode' => $qr['qr_code'] ?? null,
                'qrCodeBase64' => $qr['qr_code_base64'] ?? null,
                'expiresAt' => $mpPayment['date_of_expiration'] ?? null,
            ],
        ]);
    }

    /**
     * Cartão via MP já foi aprovado/autorizado de forma síncrona no
     * storePayment() — não existe "Payment Element" nem etapa de
     * confirmação aqui como no Stripe. Sem segunda parcela pendente, o
     * front-end só precisa começar o polling normal (mesmo endpoint que o
     * Pix usa) pra pegar a confirmação e liberar a tela de sucesso.
     */
    private function renderConfirmingMercadoPagoCard(array $draft, Order $order, ?string $pendingSecondMethod = null): Response
    {
        return Inertia::render($this->paymentComponent(), [
            ...$this->paymentPropsFor($draft),
            'order' => $order->only('id', 'total', 'external_order_id'),
            'methodType' => Payment::METHOD_CARD,
            'mercadoPagoCardConfirmed' => true,
            'pendingSecondMethod' => $pendingSecondMethod,
        ]);
    }

    /**
     * $user->cpf já está sempre preenchido nesse ponto (usuário autenticado
     * com CPF cadastrado, ou conta de convidado — createGuestAccount() seta
     * o CPF do formulário na criação) — não depende mais do draft da sessão,
     * o que permite reusar isto na segunda parcela de um split (onde o
     * draft pode já não fazer mais sentido consultar).
     *
     * @return array<string, mixed>
     */
    private function mercadoPagoPayer(User $user, ?Order $pix = null, ?string $cpf = null): array
    {
        // $cpf: CPF do titular do cartão digitado na V2 quando a compra caiu
        // numa conta com outro CPF (orders.buyer_document).
        $cpf = preg_replace('/\D/', '', $cpf ?: ($user->cpf ?? ''));
        // Conta do Pix da V2 ainda sem nome: o Mercado Pago não recebe o provisório.
        if (self::ehNomeProvisorio($user->name)) {
            return array_filter([
                'email' => $pix ? str_replace('{pedido}', (string) $pix->id, (string) config('loja.email_pagador_pix')) : $user->email,
                'identification' => $cpf ? ['type' => 'CPF', 'number' => $cpf] : null,
            ]);
        }
        $nameParts = preg_split('/\s+/', trim($user->name), 2);

        // Pix: e-mail nosso, para o Mercado Pago não escrever ao cliente
        // (pedido 2026-10-11). Quem avisa do Pix é a KazaKora.
        $email = $pix
            ? str_replace('{pedido}', (string) $pix->id, (string) config('loja.email_pagador_pix'))
            : $user->email;

        return array_filter([
            'email' => $email,
            'first_name' => $nameParts[0] ?? $user->name,
            'last_name' => $nameParts[1] ?? $nameParts[0] ?? $user->name,
            'identification' => $cpf ? ['type' => 'CPF', 'number' => $cpf] : null,
        ]);
    }

    /**
     * Monta o corpo de uma Order (Checkout Transparente) com uma única
     * transação — cartão e Pix só diferem no formato de payment_method.
     * $capture false autoriza sem capturar (dá pra cancelar sem tirar
     * dinheiro se a outra parte de um pagamento dividido falhar) — a API de
     * Orders controla isso em capture_mode no nível da order, não por
     * transação.
     */
    /**
     * Só cartão — Pix usa a API de Payments clássica (createPixPayment), não
     * a de Orders. "bank_transfer" (Pix) chegou a ser suportado aqui, mas a
     * API de Orders rejeita esse type nessa conta especificamente, então
     * essa função nunca mais recebe $method = pix na prática.
     */
    private function mercadoPagoOrderPayload(float $amount, User $user, array $data, bool $capture, string $externalReference, ?string $cpfDoTitular = null): array
    {
        // Valor em texto com duas casas ("607.20"), como no exemplo da API de
        // Orders; (string) 607.2 virava "607.2".
        $valor = number_format($amount, 2, '.', '');

        return [
            'type' => 'online',
            'processing_mode' => 'automatic',
            'capture_mode' => $capture ? 'automatic' : 'manual',
            'external_reference' => $externalReference,
            'total_amount' => $valor,
            'payer' => $this->mercadoPagoPayer($user, cpf: $cpfDoTitular),
            'transactions' => [
                'payments' => [[
                    'amount' => $valor,
                    'payment_method' => [
                        'id' => $data['mp_payment_method_id'],
                        'type' => 'credit_card',
                        'token' => $data['mp_card_token'],
                        'installments' => (int) $data['mp_card_installments'],
                    ],
                ]],
            ],
        ];
    }

    /**
     * Vocabulário real de status da API de Orders (confirmado testando
     * cartões de teste oficiais direto contra a API, não documentação —
     * "approved"/"authorized"/"rejected" da API de Payments antiga não
     * existem aqui):
     * - "processed" + status_detail "accredited" → pago/capturado de verdade.
     * - "action_required" + status_detail "waiting_capture" → autorizado,
     *   aguardando captura manual (parte 1 de um split).
     * - "action_required" + qualquer outro status_detail (ex:
     *   "waiting_transfer" do Pix) → ainda pendente de confirmação.
     * - "failed"/"rejected" → recusado (tratado antes de chegar aqui).
     */
    private function mercadoPagoLocalStatus(array $mpPayment): string
    {
        return match (true) {
            ($mpPayment['status'] ?? null) === 'processed' => Payment::STATUS_CAPTURED,
            ($mpPayment['status'] ?? null) === 'action_required' && ($mpPayment['status_detail'] ?? null) === 'waiting_capture' => Payment::STATUS_AUTHORIZED,
            default => Payment::STATUS_REQUIRES_CONFIRMATION,
        };
    }

    private function renderConfirmingPayment(array $draft, Order $order, \Stripe\PaymentIntent $intent, string $methodType, ?string $pendingSecondMethod = null): Response
    {
        return Inertia::render('Checkout/Payment', [
            ...$this->paymentProps($draft),
            'order' => $order->only('id', 'total', 'external_order_id'),
            'clientSecret' => $intent->client_secret,
            'stripeKey' => config('services.stripe.key'),
            'methodType' => $methodType,
            'pixExpiresAfterSeconds' => $methodType === Payment::METHOD_PIX ? StripePaymentService::PIX_EXPIRES_AFTER_SECONDS : null,
            'pendingSecondMethod' => $pendingSecondMethod,
        ]);
    }

    private function paymentProps(array $draft): array
    {
        $cep = $this->cepDoRascunho(request(), $draft);
        app(FreteEmbutido::class)->usarCep($cep);
        $cartItems = $this->cart->items();
        // Black Friday automática (2026-11-24): o BLACKFRIDAY entra sozinho ao abrir o checkout.
        BlackFriday::aplicarNoRascunho(request()->session(), $cartItems, request()->user());
        $draft = request()->session()->get(self::SESSION_KEY) ?? $draft;
        $subtotal = round($cartItems->sum('subtotal'), 2);
        $shippingCost = ! empty($draft['shipping_method_id']) ? $this->resolveShipping($draft, $cartItems, $cep)['cost'] : 0.0;
        [$coupon] = $this->cupomDoRascunho($draft, $subtotal, request()->user());
        $descontoCupom = $coupon ? $coupon->descontoDosItens($cartItems) : 0;
        $plataforma = app(FreteEmbutido::class)->ligado() ? app(FreteEmbutido::class)->entregaDoCarrinho($cartItems)['desconto_plataforma'] : 0.0;
        $discount = round($descontoCupom + $plataforma, 2);

        return [
            'items' => $cartItems,
            'subtotal' => $subtotal,
            'productsDiscount' => $this->productsDiscount(),
            'shippingCost' => $shippingCost,
            'couponCode' => $coupon?->code,
            'discountAmount' => $discount,
            'total' => round($subtotal - $discount + $shippingCost, 2),
            'originalTotal' => round($subtotal + $shippingCost, 2),
            // Pagando 100% no Pix (pedido 2026-10-09).
            'pixDiscountPercentage' => $pixPercentual = DescontoPix::percentualDosItens($cartItems),
            'boletoDiasVencimento' => (int) config('loja.boleto_dias_vencimento', 3),
            'boletoAtivo' => (bool) config('loja.boleto_ativo'),
            'pixDiscountAmount' => DescontoPix::descontoSobreCupom($subtotal - $plataforma, $descontoCupom, $pixPercentual, (bool) $coupon?->pixDepoisDoCupom()),
            'paymentGateway' => PaymentGateway::active(),
            'mercadoPagoPublicKey' => PaymentGateway::active() === PaymentGateway::MERCADOPAGO
                ? \App\Services\MercadoPago\CredenciaisCheckout::publicKey()
                : null,
        ];
    }

    private function productsDiscount(): float
    {
        $cartItems = $this->cart->items();
        $original = $cartItems->sum(fn ($item) => (float) $item['product']->price * $item['quantity']);
        $actual = $cartItems->sum('subtotal');

        return round($original - $actual, 2);
    }

    /**
     * BUG REAL 2026-09-29: o valor cobrado (subtotal/total) sai das
     * quantidades do carrinho lidas SEM lock; antes, createOrderItems() fazia
     * min(qtd, estoque) sob lock e pulava item zerado — dois compradores da
     * última unidade (ou venda de marketplace no meio do checkout) e o
     * segundo pagava cheio e recebia menos/nada (NF-e rejeitada: vProd !=
     * vNF). Agora trava os produtos logo no início da transação e, se
     * qualquer item seria reduzido/pulado (ou mudou de preço), aborta o
     * pedido inteiro — nada de conta de convidado, pedido ou cobrança.
     *
     * @return \Illuminate\Support\Collection<int, Product>
     */
    private function lockProductsForCart($cartItems)
    {
        $products = Product::query()
            ->whereIn('id', $cartItems->pluck('product.id'))
            ->with('quantityDiscounts')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');

        $changed = [];

        foreach ($cartItems as $item) {
            $product = $products->get($item['product']->id);

            // quantity < 1: CartManager::items() já limitou ao estoque (zerado)
            // na leitura — seguir criaria um pedido sem esse item (ou só com o
            // frete, se era o único), então também conta como "mudou".
            if (! $product || $item['quantity'] < 1 || $product->stock < $item['quantity']
                || round($product->unitPriceForQuantity($item['quantity']) * $item['quantity'], 2) !== round((float) $item['subtotal'], 2)) {
                $changed[] = $product?->name ?? $item['product']->name;
            }
        }

        if ($changed !== []) {
            throw new CartStockChangedException($changed);
        }

        return $products;
    }

    /**
     * @param  array<int, array{unidades: int, preco_normal: float, preco: float, desconto: float}>  $leveDois  LeveDois::conta()['itens'], por id do produto
     */
    private function createOrderItems(Order $order, $cartItems, $products, array $leveDois = []): void
    {
        $freteDoPedido = 0.0;

        foreach ($cartItems as $item) {
            $product = $products->get($item['product']->id);
            // Estoque já validado em lockProductsForCart() (ainda sob o
            // mesmo lock) — aqui a quantidade é exatamente a do carrinho.
            $quantity = $item['quantity'];

            if ($quantity < 1) {
                continue;
            }

            $unitPrice = $product->unitPriceForQuantity($quantity);
            // Parte do preço que é frete (0 fora do frete embutido), 2026-10-22.
            $frete = round($product->freteEmbutido(), 2);
            $freteDoPedido += $frete * $quantity;

            $order->items()->create([
                'product_id' => $product->id,
                'product_name' => $product->nomeParaPedido(),
                'product_price' => $unitPrice,
                'quantity' => $quantity,
                'subtotal' => round($unitPrice * $quantity, 2),
                'frete_embutido' => $frete,
                // "Compre 1, o 2º sai por R$ X" (27/11/2026): unidades pelo preço da 2ª,
                // preço normal da unidade, preço da promoção e desconto do cupom neste item.
                'leve2_unidades' => $leveDois[$product->id]['unidades'] ?? null,
                'leve2_preco_normal' => $leveDois[$product->id]['preco_normal'] ?? null,
                'leve2_preco' => $leveDois[$product->id]['preco'] ?? null,
                'leve2_desconto' => $leveDois[$product->id]['desconto'] ?? null,
            ]);

            $this->stock->adjust(
                $product,
                -$quantity,
                StockMovement::TYPE_SALE,
                reason: "Pedido #{$order->id}",
                reference: $order,
            );
        }

        $order->update(['frete_embutido_amount' => round($freteDoPedido, 2)]);
    }

    /**
     * "Leve junto" (15/12/2026): trava o produto da oferta junto com os do
     * carrinho e confere de novo, sob a trava, se ainda há estoque.
     *
     * @param  array{produto_id: int, quantidade: int}  $leveJunto
     */
    private function travarLeveJunto(array $leveJunto): Product
    {
        $produto = Product::query()->lockForUpdate()->find($leveJunto['produto_id']);

        if (! $produto || ! $produto->is_active || (int) $produto->stock < $leveJunto['quantidade']) {
            throw new LeveJuntoMudouException();
        }

        return $produto;
    }

    /**
     * Item do "Leve junto": order_item normal do produto (NF-e com os dados
     * fiscais dele, separação, peso da etiqueta, baixa de estoque), com o
     * preço do servidor e order_bump_id marcando a origem. Sem frete embutido:
     * vai na mesma caixa.
     *
     * @param  array{bump_id: int, quantidade: int, unitario: float, total: float}  $leveJunto
     */
    private function criarItemLeveJunto(Order $order, Product $produto, array $leveJunto): void
    {
        $order->items()->create([
            'product_id' => $produto->id,
            'product_name' => $produto->nomeParaPedido(),
            'product_price' => $leveJunto['unitario'],
            'quantity' => $leveJunto['quantidade'],
            'subtotal' => $leveJunto['total'],
            'frete_embutido' => 0,
            'order_bump_id' => $leveJunto['bump_id'],
        ]);

        $this->stock->adjust(
            $produto,
            -$leveJunto['quantidade'],
            StockMovement::TYPE_SALE,
            reason: "Pedido #{$order->id} (Leve junto)",
            reference: $order,
        );
    }

    /**
     * Livros digitais da Promoção PDFs (pedido 2026-10-21): grava no pedido os
     * que a página do produto mostrava agora, para o cliente baixar depois do
     * pagamento mesmo que a promoção mude. Falha aqui não derruba a compra
     * (o e-mail de confirmação tenta de novo).
     */
    private function garantirLivrosDigitais(Order $order): void
    {
        try {
            // fresh(): o Order::create não traz o origin, que vem do padrão do banco.
            LivroDigital::garantirParaPedido($order->fresh());
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * E-mail ou CPF do visitante que já pertencem a uma conta. A primeira
     * mensagem é a que aparece no alerta do topo do checkout.
     *
     * @return array<string, string>
     */
    /**
     * Só o que NÃO dá para vincular: CPF ou e-mail presos numa conta apagada
     * (pedido 2026-10-24: CPF ou e-mail já cadastrado deixou de travar; a
     * compra vai para a conta dona do CPF).
     *
     * E-mail de uma conta ativa com OUTRO CPF também não trava mais (Lira
     * 02/12/2026): o cliente que já comprou antes era barrado com "Este e-mail
     * já está em uso" só depois de preencher a entrega, e voltava ao passo 1.
     * Agora a compra entra na conta do e-mail (createGuestAccount) e o CPF
     * digitado vai para orders.buyer_document, que a NF-e usa primeiro.
     */
    private function dadosEmUso(array $guest): array
    {
        if (User::contaDoCpf($guest['cpf'] ?? null)) {
            return [];
        }

        $cpfPreso = User::cpfEmUso($guest['cpf'] ?? null);
        $dono = User::withTrashed()->where('email', trim((string) ($guest['email'] ?? '')))->first();
        $emailPreso = $dono && $dono->trashed();

        if ($emailPreso && $cpfPreso) {
            return ['guest.email' => 'Este CPF e este e-mail já estão em uso. Entre na sua conta para continuar.', 'guest.cpf' => self::MSG_CPF_EM_USO];
        }

        return array_filter([
            'guest.email' => $emailPreso ? self::MSG_EMAIL_EM_USO : null,
            'guest.cpf' => $cpfPreso ? self::MSG_CPF_EM_USO : null,
        ]);
    }

    /**
     * Latitude/longitude do IP de quem compra, dos cabeçalhos "visitor
     * location" da Cloudflare (pedido do Lira, 2026-10-12). Sem Cloudflare
     * ou com valor fora da faixa, grava nulo.
     *
     * @return array{visitante_latitude: ?float, visitante_longitude: ?float}
     */
    private function localizacaoDoVisitante(Request $request): array
    {
        $lat = $request->header('CF-IPLatitude');
        $lng = $request->header('CF-IPLongitude');

        if (! is_numeric($lat) || ! is_numeric($lng) || abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return ['visitante_latitude' => null, 'visitante_longitude' => null];
        }

        return ['visitante_latitude' => (float) $lat, 'visitante_longitude' => (float) $lng];
    }

    /** Dono logado do pedido, ou o convidado que criou o pedido neste navegador (sem login). */
    private function podeAcompanhar(Request $request, Order $order): bool
    {
        if ($user = $request->user()) {
            return $order->user_id === $user->id;
        }

        return in_array($order->id, (array) $request->session()->get(self::SESSION_PEDIDOS_CONVIDADO, []), true);
    }

    private function lembrarPedidoDoConvidado(Request $request, Order $order): void
    {
        $pedidos = (array) $request->session()->get(self::SESSION_PEDIDOS_CONVIDADO, []);
        $pedidos[] = $order->id;

        $request->session()->put(self::SESSION_PEDIDOS_CONVIDADO, array_slice(array_values(array_unique($pedidos)), -self::PEDIDOS_CONVIDADO_MAX));
    }

    /** CPF que o convidado digitou, quando é diferente do CPF da conta em que a compra entrou; senão nulo. */
    private function cpfDigitadoDiferente(Request $request, array $draft, User $user): ?string
    {
        if ($request->user()) {
            return null;
        }

        $digitado = preg_replace('/\D/', '', (string) ($draft['guest']['cpf'] ?? ''));

        return $digitado !== '' && $digitado !== preg_replace('/\D/', '', (string) $user->cpf) ? $digitado : null;
    }

    private function createGuestAccount(array $guest, bool $boasVindasAgora = true): User
    {
        if ($this->dadosEmUso($guest)) {
            throw new GuestEmailAlreadyExistsException();
        }

        // CPF já cadastrado (2026-10-24): a compra entra na conta existente, sem
        // mexer em nome, e-mail ou senha dela e sem abrir sessão. Só completa o
        // telefone se estiver vazio.
        if ($existente = User::contaDoCpf($guest['cpf'] ?? null)) {
            if (blank($existente->phone) && ! empty($guest['phone'])) {
                $existente->forceFill(['phone' => $guest['phone']])->save();
            }

            return $existente;
        }

        // E-mail de conta existente: a compra entra nela, sem mexer em nome,
        // e-mail ou senha. Sem CPF, o CPF informado completa o cadastro; com
        // outro CPF (02/12/2026), o cadastro fica como está e o CPF digitado
        // vai só para o pedido (buyer_document).
        if ($doEmail = User::where('email', trim((string) ($guest['email'] ?? '')))->first()) {
            if (preg_replace('/\D/', '', (string) $doEmail->cpf) === '') {
                $doEmail->forceFill(['cpf' => $guest['cpf']])->save();
            }
            if (blank($doEmail->phone) && ! empty($guest['phone'])) {
                $doEmail->forceFill(['phone' => $guest['phone']])->save();
            }

            return $doEmail;
        }

        // Pedido 2026-10-10: quem compra sem conta recebe uma senha
        // temporária no e-mail de boas-vindas (entra só com e-mail + essa
        // senha e troca no perfil). Quem se cadastra antes, com senha e
        // confirmação, não passa por aqui e não recebe senha nenhuma.
        $senhaTemporaria = Str::password(10, symbols: false);

        $user = User::create([
            'name' => $guest['name'],
            'email' => $guest['email'],
            'cpf' => $guest['cpf'],
            'phone' => $guest['phone'] ?? null,
            'password' => Hash::make($senhaTemporaria),
            'role' => User::ROLE_CUSTOMER,
        ]);
        // Senha temporária: a loja pede para trocar ao entrar (pedido 2026-10-10).
        $user->forceFill(['deve_trocar_senha' => true])->save();
        \App\Modules\Clientes\Support\HistoricoDoCliente::cadastroKazaKora($user, 'compra sem conta (senha temporária por e-mail)');

        // Sem Auth::login (pedido do Lira 2026-10-24): a conta nasce, mas o
        // cliente só entra nela fazendo login com a senha do e-mail.

        // Só depois do commit: se a cobrança falhar, a transação desfaz a
        // conta e nenhum e-mail com senha de conta inexistente sai.
        // Checkout pagamento primeiro (V2): a senha temporária sai com os dados
        // de entrega (CompletarDadosDeEntrega gera outra e manda o e-mail).
        if (! $boasVindasAgora) {
            return $user;
        }

        DB::afterCommit(function () use ($user, $senhaTemporaria) {
            rescue(fn () => Mail::to($user->email)->send(new WelcomeEmail($user, $senhaTemporaria)));
            // Aviso no sino: senha temporária enviada (2026-10-11).
            rescue(fn () => $user->notify(new \App\Notifications\Cliente\SenhaTemporariaEnviada));
        });

        return $user;
    }

    /**
     * @return array{method_id: ?int, carrier_name: ?string, cost: float}
     */
    private function resolveShipping(array $draft, $cartItems = null, ?string $cep = null): array
    {
        // Prazo do fornecedor (28/11/2026): carrinho com produto do fornecedor não
        // tem Entrega Expressa; motoboy/SEDEX vindos do navegador são ignorados.
        if ($cartItems && PrazoDoFornecedor::doCarrinho($cartItems)) {
            unset($draft['motoboy'], $draft['turbo']);
        }

        // Entrega Expressa por motoboy na Grande SP (pedido do Lira 2026-11-24):
        // área, horário e excedente (valor menos o frete já no preço) conferidos
        // aqui de novo, nunca o valor do navegador; fora da área, do horário ou
        // sem valor configurado, segue no grátis.
        if (! empty($draft['motoboy']) && $cartItems && $cep
            && ($motoboy = app(EntregaExpressa::class)->motoboyGrandeSp($cep, (float) (app(FreteEmbutido::class)->entregaDoCarrinho($cartItems)['embutido'] ?? 0)))) {
            return ['method_id' => null, 'carrier_name' => self::MOTOBOY, 'cost' => (float) $motoboy['preco']];
        }

        // TURBO (2026-10-12): SEDEX no lugar do grátis, cobrando só a diferença,
        // recalculada aqui (nunca o valor que veio do navegador).
        if (! empty($draft['turbo']) && $cartItems && $cep) {
            $turbo = FreteEmbutido::expressaPeloEmbutido(app(FreteEmbutido::class)->entregaDoCarrinho($cartItems));
            if ($turbo) {
                return ['method_id' => null, 'carrier_name' => FreteEmbutido::TURBO, 'cost' => (float) $turbo['preco']];
            }
        }

        if (! empty($draft['shipping_quote'])) {
            $quote = $draft['shipping_quote'];

            return [
                'method_id' => null,
                'carrier_name' => $quote['carrier_name'] ?? $quote['name'] ?? 'Frete',
                'cost' => (float) $quote['price'],
            ];
        }

        $shippingMethod = ShippingMethod::findOrFail($draft['shipping_method_id']);
        $cost = (float) $shippingMethod->price;

        // Frete grátis com o preço fixo da navegação (pedido do Lira 2026-11-24):
        // se o CEP de entrega pede mais frete que o já embutido no preço, a
        // diferença é cobrada aqui, a mesma que a tela mostrou na linha "Frete".
        if ($cost <= 0 && $cartItems && $cep) {
            $cost = app(FreteEmbutido::class)->diferencaDoCarrinho($cartItems)['diferenca'];
        }

        return [
            'method_id' => $shippingMethod->id,
            'carrier_name' => $shippingMethod->name,
            'cost' => $cost,
        ];
    }

    /**
     * IDs de cotação ao vivo (não de uma linha estática de shipping_methods)
     * — "me:" da Melhor Envio, "correios:" da API dos Correios (ver
     * FreightQuoteService/CorreiosFreightQuoteService).
     */
    private function isLiveQuoteId(string $value): bool
    {
        return str_starts_with($value, 'me:') || str_starts_with($value, 'correios:');
    }

    /**
     * Checkout v2 (pedido 2026-10-10): tela única de fechamento, sem topo e
     * rodapé da loja. ?v=1 volta pro checkout em 2 etapas (fica guardado na
     * sessão). Só com Mercado Pago — o v2 não tem o Payment Element do Stripe.
     */
    private function usesCheckoutV2(Request $request): bool
    {
        if (in_array($request->query('v'), ['1', '2'], true)) {
            $request->session()->put('checkout_version', (int) $request->query('v'));
        }

        $versao = (int) $request->session()->get('checkout_version', self::CHECKOUT_VERSION);

        return $versao === 2 && PaymentGateway::active() === PaymentGateway::MERCADOPAGO;
    }

    private function paymentComponent(): string
    {
        if ($this->ehPagamentoPrimeiro(request())) {
            return 'Checkout/PagamentoPrimeiro';
        }

        return $this->usesCheckoutV2(request()) ? 'Checkout/CheckoutV2' : 'Checkout/Payment';
    }

    /** Props do pagamento já com as do v2 quando ele está ativo. */
    private function paymentPropsFor(array $draft): array
    {
        if ($this->ehPagamentoPrimeiro(request())) {
            return $this->pagamentoPrimeiroProps(request());
        }

        return $this->usesCheckoutV2(request()) ? $this->checkoutV2Props(request()) : $this->paymentProps($draft);
    }

    /** @return array<string, mixed> */
    private function checkoutV2Props(Request $request): array
    {
        $user = $request->user();
        $draft = $request->session()->get(self::SESSION_KEY) ?? [];
        $ufReferencia = $this->ufReferencia($request);
        if ($cepDoRascunho = $this->cepDoRascunho($request, $draft)) {
            app(FreteEmbutido::class)->usarCep($cepDoRascunho);
        }
        $cartItems = $this->cart->items();
        // Black Friday automática (2026-11-24): o BLACKFRIDAY entra sozinho ao abrir o checkout
        // (link direto e carrinho recuperado também), salvo se o cliente tirou ou usa outro cupom.
        BlackFriday::aplicarNoRascunho($request->session(), $cartItems, $user);
        $draft = $request->session()->get(self::SESSION_KEY) ?? [];
        $subtotal = round($cartItems->sum('subtotal'), 2);
        [$coupon] = $this->cupomDoRascunho($draft, $subtotal, $user);
        // Visitas ao site (2026-11-12): a visita desta tela guarda o valor e os itens do checkout.
        \App\Modules\Analytics\Support\PrecoVisto::guardarCheckout($request, $cartItems);
        // Leads (15/11/2026): abrir o checkout já cria a linha, mesmo sem nada digitado.
        if ($request->isMethod('get') && $cartItems->isNotEmpty()) {
            app(\App\Modules\Checkout\Support\LeadsDigitados::class)->registrarAbertura($request);
        }

        return [
            'items' => $cartItems,
            'avaliacaoItens' => $this->avaliacaoDosItens($cartItems),
            'ufReferencia' => $ufReferencia,
            'subtotal' => $subtotal,
            'productsDiscount' => $this->productsDiscount(),
            'couponCode' => $coupon?->code,
            'discountAmount' => $coupon ? $coupon->descontoDosItens($cartItems) : 0,
            // Cupom da 2ª unidade (LeveDois): o Pix vale sobre o que sobra depois do cupom.
            'couponPixDepois' => (bool) $coupon?->pixDepoisDoCupom(),
            'pixDiscountPercentage' => DescontoPix::percentualDosItens($cartItems),
            'boletoDiasVencimento' => (int) config('loja.boleto_dias_vencimento', 3),
            'boletoAtivo' => (bool) config('loja.boleto_ativo'),
            // Livros de brinde como linha GRÁTIS no resumo do pedido (2026-10-21).
            'livrosBrinde' => PromocoesDoProduto::livrosDoCarrinho(
                Product::query()->whereIn('id', $cartItems->map(fn ($item) => data_get($item, 'product.id'))->filter()->unique())->get()
            ),
            // "Compre 1, o 2º sai por R$ X" como opção no resumo, depois do PDF (pedido do Lira 28/11/2026).
            'leveDoisOferta' => rescue(fn () => \App\Modules\Checkout\Support\LeveDois::paraCheckout($cartItems, $coupon?->code), null, false),
            // "Leve junto" (order bump, pedido do Lira 15/12/2026): cartão acima do "Finalizar pedido".
            'orderBump' => rescue(fn () => LeveJunto::paraCheckout($cartItems), null, false),
            'addresses' => $user ? $user->addresses : [],
            'shippingMethods' => [ShippingMethod::freteGratis()->only(['id', 'name', 'estimated_days', 'price'])],
            'customer' => $user ? $user->only('name', 'email', 'cpf', 'phone') : null,
            'draft' => $draft ?: null,
            'paymentGateway' => PaymentGateway::active(),
            'mercadoPagoPublicKey' => \App\Services\MercadoPago\CredenciaisCheckout::publicKey(),
            // Modelo Yampi (pedido 2026-10-23): carrossel de avaliações reais.
            'avaliacoesCarrossel' => fn () => app(AvaliacoesDoCheckout::class)->paraProdutos($cartItems->map(fn ($item) => data_get($item, 'product.id'))),
            // Faixa do cupom (BLACKFRIDAY, pedido 2026-11-06) no lugar do pop-up do BEMVINDO.
            'cupomFaixa' => fn () => $this->subtotalParaCupom($cartItems) <= 0 ? null : $this->cupomFaixa($subtotal, $user, $draft),
            // InitiateCheckout (2026-11-24): o event_id que o Pixel usa, o mesmo do servidor.
            'metaInitiateCheckout' => $this->initiateCheckoutNaMeta($request, $cartItems, $subtotal),
        ];
    }

    /**
     * InitiateCheckout na API de Conversões da Meta (pedido 2026-11-24).
     * O event_id fica na sessão enquanto o carrinho for o mesmo: recarregar a
     * tela (ou voltar do CEP) devolve o mesmo id ao Pixel e o servidor manda
     * uma vez só; a Meta junta os dois. Carrinho mudou = evento novo.
     * Servidor só com o OK de cookies (docs/privacidade-e-cookies.md); o
     * Pixel do navegador dispara para todos, como os outros eventos.
     *
     * @return array{event_id: string}|null
     */
    private function initiateCheckoutNaMeta(Request $request, $cartItems, float $subtotal): ?array
    {
        if ($cartItems->isEmpty()) {
            return null;
        }

        $assinatura = md5($cartItems->map(fn ($item) => data_get($item, 'product.id').'x'.data_get($item, 'quantity'))->sort()->implode(','));
        $guardado = (array) $request->session()->get(self::SESSION_META_IC, []);
        if (($guardado['assinatura'] ?? null) !== $assinatura || blank($guardado['event_id'] ?? null)) {
            $guardado = ['assinatura' => $assinatura, 'event_id' => 'ic-'.Str::uuid(), 'enviado' => false];
        }

        if ($request->isMethod('get') && ! $guardado['enviado']) {
            ConversoesMeta::semQuebrar(function () use ($request, $cartItems, $subtotal, &$guardado) {
                $conversoes = app(ConversoesMeta::class);
                if (! $conversoes->consentiu($request)) {
                    return;
                }
                EnviarEventoMetaJob::dispatch($conversoes->eventoInitiateCheckout($request, $cartItems, $subtotal, $guardado['event_id']));
                $guardado['enviado'] = true;
            });
        }

        $request->session()->put(self::SESSION_META_IC, $guardado);

        return ['event_id' => $guardado['event_id']];
    }

    /**
     * +/− de quantidade no resumo do checkout (pedido 2026-10-23, modelo
     * Yampi). Respeita a compra direta e o estoque; nunca tira o item.
     */
    public function updateItem(Request $request, int $product): JsonResponse
    {
        // Sem validate(): erro de validação aqui vira redirect e a tela de
        // fetch não segue redirect. Quantidade fora do intervalo é ajustada.
        $quantidade = (int) $request->input('quantity');
        if ($quantidade < 1) {
            return response()->json(['ok' => false, 'message' => 'Quantidade inválida.'], 422);
        }
        $this->cart->alterarNaFinalizacao($product, min($quantidade, 999));

        $item = $this->cart->items()->first(fn ($item) => (int) data_get($item, 'product.id') === $product);

        return response()->json(['ok' => (bool) $item, 'quantity' => $item['quantity'] ?? null]);
    }

    /**
     * Cupom da faixa do checkout da KazaKora (config loja.cupom_faixa,
     * BLACKFRIDAY de 5%, pedido 2026-11-06): no lugar do pop-up do BEMVINDO,
     * a faixa mostra o código com "Aplicar" (põe no campo e aplica no clique). Na Black Friday
     * automática (BlackFriday, 2026-11-24) o cupom já entra sozinho e a faixa só confirma.
     * Null (sem faixa) quando não há código, o cupom não existe ou não vale
     * para este carrinho e cliente. Nunca cria cupom.
     *
     * @return array{code: string, descricao: string}|null
     */
    private function cupomFaixa(float $subtotal, ?User $user, array $draft): ?array
    {
        $codigo = Coupon::normalizar((string) config('loja.cupom_faixa'));
        $coupon = $codigo !== '' ? Coupon::buscar($codigo) : null;

        if (! $coupon || $coupon->motivoInvalido($subtotal, $user, ...$this->identidadeDoRascunho($draft, $user))) {
            return null;
        }
        // Black Friday automática (2026-11-24): passou a data, a faixa some junto.
        if (BlackFriday::encerrada() && $coupon->code === Coupon::normalizar((string) config('loja.cupom_faixa'))) {
            return null;
        }

        // auto: a faixa diz "Cupom BLACKFRIDAY aplicado: 5% OFF" e, se o cliente tirou, mostra "Aplicar de novo".
        return [
            'code' => $coupon->code,
            'descricao' => $coupon->descricaoDesconto(),
            'rotulo' => BlackFriday::rotulo($coupon),
            'auto' => BlackFriday::cupom()?->code === $coupon->code,
        ];
    }

    /**
     * Estrelas do resumo do checkout (pedido 2026-10-21): média das avaliações
     * dos produtos do carrinho, cada um com o anúncio pai e as variações (mesma
     * regra da página do produto). Null quando nenhum tem avaliação.
     *
     * @return array{media: float, total: int}|null
     */
    private function avaliacaoDosItens(Collection $cartItems): ?array
    {
        $ids = $cartItems->map(fn ($item) => data_get($item, 'product.id'))->filter()->unique();
        if ($ids->isEmpty()) {
            return null;
        }

        $grupos = Product::query()->whereIn('id', $ids)->get(['id', 'parent_product_id'])
            ->map(fn (Product $product) => $product->parent_product_id ?: $product->id)
            ->unique()
            ->all();

        $avaliacao = Review::query()
            ->whereIn('product_id', Product::query()->whereIn('id', $grupos)->orWhereIn('parent_product_id', $grupos)->select('id'))
            ->selectRaw('avg(rating) as media, count(*) as total')
            ->first();

        if (! $avaliacao || (int) $avaliacao->total === 0) {
            return null;
        }

        return ['media' => round((float) $avaliacao->media, 1), 'total' => (int) $avaliacao->total];
    }

    /**
     * Estado da região em que o cliente navegou (CEP digitado ou IP), guardado
     * na sessão na 1ª vez que o checkout abre: o checkout troca o CEP do
     * cookie pelo da entrega, e o aviso de "outra região" precisa do original.
     */
    private function ufReferencia(Request $request): ?string
    {
        $chave = 'checkout.uf_referencia';
        if ($request->session()->has($chave)) {
            return $request->session()->get($chave) ?: null;
        }

        $uf = app(FreteEmbutido::class)->ufDaNavegacao();
        $request->session()->put($chave, $uf ?? '');

        return $uf;
    }

    private function wantsJsonDelivery(Request $request): bool
    {
        return $request->expectsJson() && ! $request->header('X-Inertia') && ! $request->attributes->get('checkout_v2_json');
    }

    /** Mesma regra do storeDelivery(), respondendo em JSON (checkout v2). */
    private function storeDeliveryJson(Request $request): JsonResponse
    {
        $request->attributes->set('checkout_v2_json', true);
        // No v2 o frete é sempre o grátis — ignora qualquer outro que venha.
        $request->merge(['shipping_method_id' => ShippingMethod::freteGratis()->id, 'shipping_quote' => null]);
        $response = $this->storeDelivery($request);
        $errors = $request->session()->get('errors');
        $request->session()->forget(['errors', '_old_input']);

        if ($errors && $errors->getBag('default')->isNotEmpty()) {
            return response()->json([
                'message' => $errors->getBag('default')->first(),
                'errors' => $errors->getBag('default')->toArray(),
            ], 422);
        }

        return response()->json(['ok' => $response instanceof RedirectResponse]);
    }

    // ---------------------------------------------------------------------
    // Checkout "pagamento primeiro" (V2 experimental, pedido do Lira 15/12/2026)
    // Passo 1: pagamento (Pix com CPF + e-mail; cartão no formulário do Mercado
    // Pago + e-mail). Passo 2: nome, WhatsApp, e-mail e endereço numa tela só.
    // O preço é o da página do produto (sem CEP, frete grátis padrão); a
    // diferença que o CEP daria fica no pedido só para relatório.
    // Ver docs/checkout-pagamento-primeiro.md.
    // ---------------------------------------------------------------------

    /** GET /finalizacao/v2 (e seguro.<loja>/pagamento/v2). */
    public function pagamentoPrimeiro(Request $request): RedirectResponse|Response
    {
        // Só com o Mercado Pago (Brick do cartão e Pix dele), como o checkout atual.
        if (PaymentGateway::active() !== PaymentGateway::MERCADOPAGO) {
            return redirect()->route('finalizacao.entrega');
        }

        if ($this->cart->items()->isEmpty()) {
            return redirect()->route('carrinho.ver');
        }

        CheckoutVariante::abriuPagamentoPrimeiro($request);
        $this->rascunhoSemEndereco($request);
        $this->marcarPagamentoPrimeiro($request);

        return Inertia::render('Checkout/PagamentoPrimeiro', $this->pagamentoPrimeiroProps($request));
    }

    /**
     * POST /finalizacao/v2/pagamento: confere CPF e e-mail, monta o rascunho
     * sem endereço e segue pelo mesmo storePayment() do checkout atual (mesma
     * chave de tentativa, mesmo preço, cupom, Pix, "Leve junto" e antifraude).
     */
    public function storePagamentoPrimeiro(Request $request): RedirectResponse|Response
    {
        $this->marcarPagamentoPrimeiro($request);

        if (PaymentGateway::active() !== PaymentGateway::MERCADOPAGO) {
            return redirect()->route('finalizacao.entrega');
        }

        if ($this->cart->items()->isEmpty()) {
            return redirect()->route('carrinho.ver')->withErrors(['cart' => 'Seu carrinho está vazio.']);
        }

        $user = $request->user();
        $precisaCpf = ! $user || ! CpfValido::valido((string) $user->cpf);
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }

        $validator = Validator::make($request->all(), [
            'payment_method' => ['required', 'in:card,pix'],
            'email' => [Rule::requiredIf(! $user), 'nullable', 'email', 'max:255', function ($atributo, $valor, $falhar) {
                if (filled($valor) && ! \App\Support\DadosReais::email($valor)) {
                    $falhar('Confira seu e-mail: é nele que chegam o comprovante e a nota.');
                }
            }],
            'cpf' => [Rule::requiredIf($precisaCpf), 'nullable', 'string', 'max:14', new CpfValido],
            // Nome impresso no cartão (Brick): só para pré-preencher o passo 2.
            'nome_cartao' => ['nullable', 'string', 'max:255'],
        ], [
            'email.required' => 'Digite seu e-mail para receber o comprovante.',
            'cpf.required' => 'Digite seu CPF.',
        ], ['email' => 'e-mail', 'cpf' => 'CPF']);

        if ($validator->fails()) {
            return redirect()->route('finalizacao.v2')->withErrors($validator)->withInput();
        }

        $dados = $validator->validated();
        $cpf = filled($dados['cpf'] ?? null) ? preg_replace('/\D/', '', $dados['cpf']) : null;

        if ($user && $precisaCpf) {
            if (User::cpfEmUso($cpf, $user->id)) {
                return redirect()->route('finalizacao.v2')->withErrors(['cpf' => self::MSG_CPF_EM_USO]);
            }
            $user->forceFill(['cpf' => $cpf])->save();
        }

        $draft = $this->rascunhoSemEndereco($request);
        $draft['shipping_method_id'] = ShippingMethod::freteGratis()->id;
        $draft['turbo'] = false;
        $draft['motoboy'] = false;

        if (! $user) {
            $guest = [
                'name' => $this->nomeDoCartao($dados['nome_cartao'] ?? null) ?? self::NOME_PROVISORIO,
                'email' => $dados['email'],
                'cpf' => $cpf,
                'phone' => null,
            ];
            if ($emUso = $this->dadosEmUso($guest)) {
                return redirect()->route('finalizacao.v2')->withErrors(collect($emUso)->mapWithKeys(fn ($msg, $campo) => [str_replace('guest.', '', $campo) => $msg])->all());
            }
            $draft['guest'] = $guest;
        }
        $request->session()->put(self::SESSION_KEY, $draft);

        if (! $user && ! empty($dados['email'])) {
            rescue(fn () => $this->cart->lembrarEmail($dados['email']), null, false);
        }
        app(LeadsDoCheckout::class)->registrar($request, [
            'nome' => self::ehNomeProvisorio($draft['guest']['name'] ?? null) ? null : ($draft['guest']['name'] ?? null),
            'email' => $dados['email'] ?? null,
            'cpf' => $cpf,
        ], \App\Modules\Checkout\Models\LeadCheckout::ETAPA_PAGAMENTO);

        return $this->storePayment($request);
    }

    /** GET /finalizacao/v2/{order}/dados: "Seus dados e entrega" (também pelo link assinado dos lembretes). */
    public function dadosDeEntrega(Request $request, Order $order): RedirectResponse|Response
    {
        if ($resposta = $this->acessoAosDados($request, $order)) {
            return $resposta;
        }

        $user = $order->user;
        $nome = $user && ! self::ehNomeProvisorio($user->name) ? $user->name : '';
        $order->loadMissing('items', 'payments');
        $metodo = optional($order->payments->firstWhere('status', Payment::STATUS_CAPTURED))->method_type;

        return Inertia::render('Checkout/PagamentoPrimeiroDados', [
            'order' => [
                'id' => $order->id,
                'numero' => $order->numero,
                'total' => (float) $order->total,
                'metodo' => $metodo,
                'itens' => $order->items->map(fn ($item) => [
                    'nome' => $item->product_name,
                    'quantidade' => (int) $item->quantity,
                ])->values(),
            ],
            'prefill' => [
                'nome' => $nome,
                'email' => $order->shipping_email ?: ($user?->email ?? ''),
                'telefone' => $order->shipping_phone ?: ($user?->phone ?? ''),
            ],
            'salvarUrl' => $request->hasValidSignature()
                ? \Illuminate\Support\Facades\URL::temporarySignedRoute('finalizacao.v2.dados.salvar', now()->addHours(6), ['order' => $order->id])
                : route('finalizacao.v2.dados.salvar', $order),
            'suporteWhatsapp' => CompletarDadosDeEntrega::linkDoSuporte($order),
        ]);
    }

    /** POST /finalizacao/v2/{order}/dados: grava tudo e libera NF-e, etiqueta e separação. */
    public function salvarDadosDeEntrega(Request $request, Order $order, CompletarDadosDeEntrega $completar): RedirectResponse|Response
    {
        if ($resposta = $this->acessoAosDados($request, $order)) {
            return $resposta;
        }

        // Rua/bairro/cidade/UF vazios: completa pelo CEP antes de validar.
        $endereco = app(CompletarEnderecoPeloCep::class)->completar([
            'zip' => (string) $request->input('cep'),
            'street' => (string) $request->input('rua'),
            'neighborhood' => (string) $request->input('bairro'),
            'city' => (string) $request->input('cidade'),
            'state' => (string) $request->input('uf'),
        ]);
        $request->merge([
            'nome' => trim((string) $request->input('nome')),
            'email' => mb_strtolower(trim((string) $request->input('email'))),
            'telefone' => filled($request->input('telefone')) ? \App\Modules\Checkout\Support\CelularDoCheckout::formatar((string) $request->input('telefone')) : null,
            'rua' => $endereco['street'] ?? null,
            'bairro' => $endereco['neighborhood'] ?? null,
            'cidade' => $endereco['city'] ?? null,
            'uf' => isset($endereco['state']) ? mb_strtoupper((string) $endereco['state']) : null,
        ]);

        $dados = $request->validate([
            'nome' => ['required', 'string', 'min:5', 'max:255', function ($atributo, $valor, $falhar) {
                if (! \App\Support\DadosReais::nome($valor)) {
                    $falhar('Digite seu nome e sobrenome de verdade, só com letras.');
                }
            }],
            'telefone' => ['required', 'string', 'max:20', function ($atributo, $valor, $falhar) {
                if ($erro = \App\Modules\Checkout\Support\CelularDoCheckout::erro((string) $valor)) {
                    $falhar($erro);
                }
            }],
            'email' => ['required', 'email', 'max:255', function ($atributo, $valor, $falhar) {
                if (! \App\Support\DadosReais::email($valor)) {
                    $falhar('Confira seu e-mail: é nele que chegam a nota e o rastreio.');
                }
            }],
            'cep' => ['required', 'string', 'max:9', function ($atributo, $valor, $falhar) {
                if (strlen(preg_replace('/\D/', '', (string) $valor)) !== 8) {
                    $falhar('Digite o CEP com 8 números.');
                }
            }],
            'numero' => ['required', 'string', 'max:20'],
            'complemento' => ['nullable', 'string', 'max:255'],
            'rua' => ['required', 'string', 'max:255'],
            'bairro' => ['required', 'string', 'max:255'],
            'cidade' => ['required', 'string', 'max:255'],
            'uf' => ['required', 'string', 'size:2'],
        ], [
            'nome.required' => 'Digite seu nome completo.',
            'telefone.required' => 'Digite seu WhatsApp com DDD.',
            'email.required' => 'Digite seu e-mail.',
            'cep.required' => 'Digite o CEP.',
            'numero.required' => 'Digite o número (ou "S/N").',
            'rua.required' => 'Não achamos a rua por esse CEP: digite a rua.',
            'bairro.required' => 'Digite o bairro.',
            'cidade.required' => 'Digite a cidade.',
            'uf.required' => 'Digite a UF.',
            'uf.size' => 'A UF tem 2 letras (ex.: SP).',
        ]);

        $order = $completar->completar($order, $dados);

        // Guarda o CEP para a próxima compra sair com o preço do CEP certo.
        $this->guardarCep($request, preg_replace('/\D/', '', $dados['cep']));
        $this->lembrarPedidoDoConvidado($request, $order);

        return redirect()->route('finalizacao.confirmacao', $order);
    }

    /** Quem pode ver/salvar os dados (dono, convidado deste navegador ou link assinado) e se ainda faltam. */
    private function acessoAosDados(Request $request, Order $order): ?RedirectResponse
    {
        $assinado = $request->hasValidSignature();
        abort_unless($assinado || $this->podeAcompanhar($request, $order), 403);

        if ($assinado && ! $request->user()) {
            $this->lembrarPedidoDoConvidado($request, $order);
        }

        if (! $order->aguardandoDadosDeEntrega()) {
            return $this->podeAcompanhar($request, $order)
                ? redirect()->route('finalizacao.confirmacao', $order)
                : redirect()->route('catalogo.inicio');
        }

        // Pix ainda não pago (ou cartão recusado): volta para o pagamento.
        if ($order->status !== Order::STATUS_PAID) {
            return redirect()->route('finalizacao.v2');
        }

        return null;
    }

    private function marcarPagamentoPrimeiro(Request $request): void
    {
        $request->attributes->set(self::ATRIBUTO_PAGAMENTO_PRIMEIRO, true);
    }

    private function ehPagamentoPrimeiro(Request $request): bool
    {
        return (bool) $request->attributes->get(self::ATRIBUTO_PAGAMENTO_PRIMEIRO);
    }

    /** Erro no pagamento da V2 volta para a V2; no checkout atual, para a rota de sempre. */
    private function rotaDeVolta(Request $request, string $rota): string
    {
        return $this->ehPagamentoPrimeiro($request) ? 'finalizacao.v2' : $rota;
    }

    /** /finalizacao/v2 no endereço em que a pessoa está (no seguro.* o caminho é /pagamento/v2). */
    private function enderecoDaV2(Request $request): string
    {
        $query = $request->query();
        unset($query['v'], $query['dados_primeiro']);
        $caminho = \App\Support\CheckoutSeguro::noSeguro($request) ? '/'.\App\Support\CheckoutSeguro::CAMINHO.'/v2' : route('finalizacao.v2', [], false);

        return $caminho.($query ? '?'.http_build_query($query) : '');
    }

    /**
     * Rascunho da V2: sem endereço, sem frete escolhido e sem TURBO/motoboy
     * (a V2 só tem o frete grátis). Cupom e marcas da Black Friday ficam.
     */
    private function rascunhoSemEndereco(Request $request): array
    {
        $draft = (array) $request->session()->get(self::SESSION_KEY, []);
        unset($draft['new_address'], $draft['address_id'], $draft['shipping_quote'], $draft['turbo'], $draft['motoboy']);
        $request->session()->put(self::SESSION_KEY, $draft);

        return $draft;
    }

    /** Campos de entrega do pedido que nasce na V2, antes de o cliente informar o endereço. */
    private function entregaAindaSemDados(User $user): array
    {
        $nome = self::ehNomeProvisorio($user->name) ? '' : (string) $user->name;

        return [
            'shipping_name' => $nome,
            'shipping_phone' => (string) ($user->phone ?? ''),
            'shipping_email' => $user->email,
            'shipping_zip' => '',
            'shipping_street' => '',
            'shipping_number' => '',
            'shipping_complement' => null,
            'shipping_neighborhood' => '',
            'shipping_city' => '',
            'shipping_state' => '',
        ];
    }

    /** "JOSE R LIRA" do cartão vira "Jose R Lira"; nome que não passa em DadosReais fica de fora. */
    private function nomeDoCartao(?string $nome): ?string
    {
        $nome = trim(preg_replace('/\s+/u', ' ', (string) $nome));
        if ($nome === '') {
            return null;
        }
        $nome = mb_convert_case(mb_strtolower($nome), MB_CASE_TITLE, 'UTF-8');

        return \App\Support\DadosReais::nome($nome) ? $nome : null;
    }

    /** @return array<string, mixed> */
    private function pagamentoPrimeiroProps(Request $request): array
    {
        $props = $this->checkoutV2Props($request);
        $cartItems = $this->cart->items();
        $frete = app(FreteEmbutido::class);

        return [
            'items' => $props['items'],
            'avaliacaoItens' => $props['avaliacaoItens'],
            'subtotal' => $props['subtotal'],
            'productsDiscount' => $props['productsDiscount'],
            'couponCode' => $props['couponCode'],
            'discountAmount' => $props['discountAmount'],
            'couponPixDepois' => $props['couponPixDepois'],
            'pixDiscountPercentage' => $props['pixDiscountPercentage'],
            // Desconto de vários itens numa caixa só (frete embutido), o mesmo do processarPagamento().
            'descontoPlataforma' => $frete->ligado() ? (float) ($frete->entregaDoCarrinho($cartItems)['desconto_plataforma'] ?? 0) : 0.0,
            'livrosBrinde' => $props['livrosBrinde'],
            'leveDoisOferta' => $props['leveDoisOferta'],
            'orderBump' => $props['orderBump'],
            'customer' => $props['customer'],
            'mercadoPagoPublicKey' => $props['mercadoPagoPublicKey'],
            'cupomFaixa' => $props['cupomFaixa'],
            'metaInitiateCheckout' => $props['metaInitiateCheckout'],
            // Link discreto "prefere preencher os dados primeiro?" para o checkout atual.
            'checkoutAtualUrl' => route('finalizacao.entrega', ['dados_primeiro' => 1], false),
        ];
    }

    private function sortMethodsSafely(array $methods): array
    {
        $rank = fn (string $method) => $method === Payment::METHOD_CARD ? 0 : 1;
        usort($methods, fn ($a, $b) => $rank($a) <=> $rank($b));

        return $methods;
    }
}
