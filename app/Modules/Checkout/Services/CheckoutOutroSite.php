<?php

namespace App\Modules\Checkout\Services;

use App\Models\User;
use App\Modules\Auth\Mail\WelcomeEmail;
use App\Modules\Catalog\Models\Product;
use App\Modules\Catalog\Services\CatalogoOutroSite;
use App\Modules\Checkout\Jobs\CotarFreteDoPedidoJob;
use App\Modules\Checkout\Mail\PixAguardandoPagamento;
use App\Modules\Checkout\Models\Coupon;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\Payment;
use App\Modules\Checkout\Support\AvaliacoesDoCheckout;
use App\Modules\Checkout\Support\BoletoMercadoPago;
use App\Modules\Checkout\Support\CartStockChangedException;
use App\Modules\Checkout\Support\EntregaExpressa;
use App\Modules\Checkout\Support\FreteEmbutido;
use App\Support\FreteProvedor;
use App\Modules\Checkout\Support\OrderPaymentFinalizer;
use App\Modules\Checkout\Support\PrazoPorCep;
use App\Modules\Checkout\Support\ParcelasCartao;
use App\Modules\FerraKora\Services\PrecoMudouException;
use App\Support\SiteAtual;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Support\StockManager;
use App\Modules\Operacional\Models\ShippingMethod;
use App\Services\MercadoPago\CredenciaisCheckout;
use App\Services\MercadoPago\AntifraudeMercadoPago;
use App\Services\MercadoPago\Exceptions\PagamentoRecusadoException;
use App\Services\MercadoPago\MercadoPagoPaymentService;
use App\Support\CupomAutomatico;
use App\Support\DescontoPix;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Checkout próprio do FerraKora (pedido do Lira 2026-10-14): o site manda os
 * itens, o cliente, o endereço e a forma de pagamento; aqui saem o pedido e a
 * cobrança no Mercado Pago, com as mesmas contas do checkout da KazaKora
 * (CheckoutController::storePayment): preço com o frete embutido do CEP de
 * entrega, frete grátis, desconto da caixa única e desconto no Pix.
 *
 * O pedido é da KazaKora (origin "loja", nota, expedição e margem iguais) e
 * leva site_origem do site. Sem sessão nem login: o site acompanha o
 * pagamento pelo token devolvido na criação (token()).
 *
 * Base comum do FerraKora e do Beauty Kora (2026-10-14): cada site diz o
 * site_origem, a tabela dos produtos publicados e o nome mostrado ao cliente.
 * Entrega igual à do checkout da KazaKora: FULL na Grande SP (EntregaExpressa)
 * ou grátis com a opção TURBO (SEDEX pela diferença, FreteEmbutido).
 *
 * Cupom (Beauty Kora, pedido do Lira 2026-10-14): os mesmos cupons e regras
 * do checkout da KazaKora (Coupon::motivoInvalido), sem sessão: o site manda
 * o código no resumo e no pedido, e aqui ele é conferido de novo nos dois.
 *
 * Cliente separado (FerraKora, pedido do Lira 2026-10-15): o site que devolve
 * false em contaNaKazaKora() não cria User nem endereço na KazaKora; o pedido
 * sai com user_id nulo, CPF em buyer_document e e-mail em shipping_email, e
 * o site liga o pedido à conta dele em clienteDoSite().
 */
abstract class CheckoutOutroSite
{
    public function __construct(
        private readonly MercadoPagoPaymentService $mercadoPago,
        private readonly StockManager $stock,
        private readonly OrderPaymentFinalizer $finalizer,
    ) {}

    /** Order::SITE_* gravado em orders.site_origem. */
    abstract public function site(): string;

    /** Model (product_id, ativo) dos produtos publicados no site. */
    abstract protected function modeloPublicado(): string;

    /** Nome do site nas mensagens ao cliente. */
    abstract protected function nomeDoSite(): string;

    /** O comprador vira conta (User) da KazaKora? */
    protected function contaNaKazaKora(): bool
    {
        return true;
    }

    /**
     * Site com cliente separado: colunas do pedido que ligam à conta (e ao
     * endereço) do site.
     *
     * @param  array{name: string, email: string, cpf: string, phone: string}  $cliente
     * @param  array<string, mixed>  $entrega  endereço + recipient_name e phone
     * @return array<string, mixed>
     */
    protected function clienteDoSite(array $cliente, array $entrega): array
    {
        return [];
    }

    /**
     * Acréscimo do site sobre o preço do anúncio, por produto pai (0.05 = 5%),
     * o mesmo que o catálogo do site soma (CatalogoOutroSite::acrescimo()).
     *
     * @param  array<int, int>  $paiIds
     * @return array<int, float>
     */
    protected function acrescimos(array $paiIds): array
    {
        return [];
    }

    /**
     * Itens com o preço do CEP de entrega (ou da região do visitante, sem CEP)
     * e o acréscimo do site. Só variações de produto publicado no site.
     *
     * @param  array<int, array{variante: string, quantidade: int}>  $pedidos
     * @return Collection<int, array{product: Product, quantity: int, preco_unitario: float, subtotal: float}>
     */
    public function itens(array $pedidos, ?string $cep, bool $travar = false): Collection
    {
        $frete = app(FreteEmbutido::class);
        $frete->ligar();
        $frete->usarCep($cep);
        // Oferta Relâmpago deste site (2026-10-14): o mesmo preço que o card mostrou.
        app(SiteAtual::class)->definir($this->site());

        $quantidades = [];
        foreach ($pedidos as $i => $pedido) {
            $id = (int) Str::after((string) $pedido['variante'], 'kzv-');
            if (! str_starts_with((string) $pedido['variante'], 'kzv-') || $id < 1) {
                throw ValidationException::withMessages(["itens.{$i}.variante" => 'Produto inválido.']);
            }
            $quantidades[$id] = ($quantidades[$id] ?? 0) + (int) $pedido['quantidade'];
        }

        $produtos = Product::query()
            ->whereIn('id', array_keys($quantidades))
            ->where('is_active', true)
            ->with('quantityDiscounts', 'images', 'parent.images')
            ->when($travar, fn ($q) => $q->lockForUpdate())
            ->get()
            ->keyBy('id');

        $publicados = $this->modeloPublicado()::query()
            ->where('ativo', true)
            ->whereIn('product_id', $produtos->map(fn (Product $p) => $p->parent_product_id ?? $p->id))
            ->pluck('product_id')
            ->all();
        $acrescimos = $this->acrescimos($publicados);

        $semEstoque = [];
        $itens = collect();

        foreach ($quantidades as $id => $quantidade) {
            $produto = $produtos->get($id);

            if (! $produto || ! in_array($produto->parent_product_id ?? $produto->id, $publicados, true)) {
                throw ValidationException::withMessages(['itens' => 'Este produto não está mais à venda no '.$this->nomeDoSite().'.']);
            }

            if ($produto->stock < $quantidade) {
                $semEstoque[] = $produto->name;

                continue;
            }

            $unitario = CatalogoOutroSite::comAcrescimo(
                $produto,
                $produto->unitPriceForQuantity($quantidade),
                $acrescimos[$produto->parent_product_id ?? $produto->id] ?? 0.0,
            );

            $itens->push([
                'product' => $produto,
                'quantity' => $quantidade,
                'preco_unitario' => $unitario,
                'subtotal' => round($unitario * $quantidade, 2),
            ]);
        }

        if ($semEstoque !== []) {
            throw new CartStockChangedException($semEstoque);
        }

        return $itens;
    }

    /**
     * Valores da compra, em reais. desconto_pix só vale pagando tudo no Pix,
     * sobre o total do pedido, frete pago (TURBO, Loggi) incluído (pedido do Lira
     * 2026-10-14; na KazaKora o Pix não desconta do frete). Entrega como no checkout da KazaKora: FULL na Grande SP
     * (com TURBO também, pedido 2026-10-23); fora dela grátis ou TURBO (SEDEX),
     * cobrando só a diferença, sempre recalculada aqui.
     *
     * Opções de entrega (pedido do Lira em 2026-10-14, "Correios ou Loggi"):
     * o preço dos produtos da KazaKora já paga o frete da caixa pelo Correios
     * do contrato (PAC ou SEDEX, o mais barato), então os Correios saem
     * grátis; a Loggi (Melhor Envio) cobra só o que passar desse frete, e sai
     * grátis quando é mais barata. $frete é o id da opção (full, correios,
     * turbo ou me:ID); sem ele, ou se ela sumiu, vale a primeira (a grátis).
     *
     * Cupom: sai dos produtos antes do Pix, como na KazaKora; o Pix desconta
     * do que sobrou.
     *
     * @return array{subtotal: float, desconto_plataforma: float, desconto_cupom: float, desconto_pix: float, desconto_pix_percentual: float, frete: float, total: float, total_pix: float, prazo: ?int, full: ?array, turbo: ?array, turbo_escolhido: bool, opcoes: list<array<string, mixed>>, escolhida: array<string, mixed>}
     */
    public function valores(Collection $itens, ?string $cep = null, ?string $frete = null, ?Coupon $cupom = null): array
    {
        $subtotal = round($itens->sum('subtotal'), 2);
        $entrega = app(FreteEmbutido::class)->entregaDoCarrinho($itens);
        $full = $cep ? app(EntregaExpressa::class)->consultar($cep) : null;
        // Preço único (26/11/2026): o item fica com o frete da região da navegação; o que o
        // CEP de entrega pede a mais é cobrado na entrega, como na KazaKora.
        $opcaoTurbo = FreteEmbutido::expressaPeloEmbutido($entrega, $full ? FreteEmbutido::turboNoFull($entrega['turbo']) : $entrega['turbo']);
        $opcoes = $this->opcoesDeEntrega($entrega, $full, $opcaoTurbo, $cep, $subtotal);
        $escolhida = collect($opcoes)->firstWhere('id', $frete) ?? $opcoes[0];
        $valorDoFrete = round((float) $escolhida['preco'], 2);
        $plataforma = (float) $entrega['desconto_plataforma'];
        $descontoCupom = $cupom ? $cupom->discountFor(self::subtotalParaCupom($itens, $cupom)) : 0.0;
        $total = round(max(0, $subtotal - $plataforma - $descontoCupom) + $valorDoFrete, 2);
        $pixPercentual = $this->percentualPix($itens, $cupom);
        // Desde 2026-10-24 o Pix desconta do valor antes do cupom (3% do
        // BEMVINDO + 2% do Pix = 5%), sem passar do total.
        $pix = DescontoPix::descontoSobreCupom($subtotal - $plataforma + $valorDoFrete, $descontoCupom, $pixPercentual);

        return [
            'subtotal' => $subtotal,
            'desconto_plataforma' => $plataforma,
            'desconto_cupom' => $descontoCupom,
            'desconto_pix' => $pix,
            'desconto_pix_percentual' => $pixPercentual,
            'frete' => $valorDoFrete,
            'total' => $total,
            'total_pix' => round($total - $pix, 2),
            'prazo' => $full ? null : $entrega['prazo'],
            'full' => $full,
            'turbo' => $opcaoTurbo,
            'turbo_escolhido' => $escolhida['id'] === 'turbo',
            'opcoes' => $opcoes,
            'escolhida' => $escolhida,
        ];
    }

    /**
     * % do desconto no Pix do carrinho: o "Desconto Checkout" dos itens
     * (DescontoPix). O site pode tirar o Pix (Beauty Kora, 29/12/2026).
     */
    protected function percentualPix(Collection $itens, ?Coupon $cupom): float
    {
        return DescontoPix::percentualDosItens($itens);
    }

    /**
     * FULL (Grande SP), Correios grátis, TURBO e as da Melhor Envio
     * (frete_embutido.transportadoras_melhor_envio), em reais a mais.
     *
     * @return list<array{id: string, transportadora: string, servico: string, preco: float, prazo: ?int, mensagem?: string, dias_a_menos?: ?int}>
     */
    private function opcoesDeEntrega(array $entrega, ?array $full, ?array $turbo, ?string $cep, float $subtotal): array
    {
        $opcoes = [];
        // Frete do CEP acima do que já está no preço dos itens (0 = grátis).
        $diferenca = round((float) ($entrega['diferenca'] ?? 0), 2);
        if ($full) {
            $opcoes[] = ['id' => 'full', 'transportadora' => 'Full', 'servico' => 'Entrega expressa', 'preco' => 0.0, 'prazo' => null, 'mensagem' => $full['mensagem'], 'local' => $full['local']];
        }
        // Melhor Envio (2026-11-09): a transportadora sai na etiqueta (a mais
        // barata ou a do TURBO), então a tela não promete Correios. O id
        // 'correios' fica pelo contrato com os sites.
        $melhorEnvio = FreteProvedor::melhorEnvio();
        $opcoes[] = $melhorEnvio
            ? ['id' => 'correios', 'transportadora' => 'Entrega', 'servico' => $diferenca > 0 ? 'padrão' : 'grátis', 'preco' => $diferenca, 'prazo' => $entrega['prazo'], 'faixa' => PrazoPorCep::faixa($entrega['prazo'] ?? null)]
            : ['id' => 'correios', 'transportadora' => 'Correios', 'servico' => mb_strtoupper($entrega['servico'] ?? 'pac'), 'preco' => $diferenca, 'prazo' => $entrega['prazo'], 'faixa' => PrazoPorCep::faixa($entrega['prazo'] ?? null)];
        if ($turbo) {
            $opcoes[] = ['id' => 'turbo', 'transportadora' => $melhorEnvio ? 'Entrega' : 'Correios', 'servico' => $melhorEnvio ? 'rápida' : 'SEDEX', 'preco' => round((float) $turbo['preco'], 2), 'prazo' => $turbo['prazo'], 'dias_a_menos' => $turbo['dias_a_menos']];
        }

        // Transportadoras extras pagas comparam com o custo dos Correios; com
        // o Melhor Envio a grátis já é a mais barata e o TURBO a rápida.
        if ($melhorEnvio) {
            return $opcoes;
        }

        // A transportadora cobra só o que passa do frete que o preço dos itens já paga.
        $custo = isset($entrega['custo']) ? (float) ($entrega['embutido'] ?? $entrega['custo']) : null;
        if ($cep && $custo !== null && ! empty($entrega['peso_g'])) {
            $teto = (float) config('frete_embutido.turbo_max', 60);
            foreach (app(TransportadorasMelhorEnvio::class)->cotar($cep, (int) $entrega['peso_g'], $subtotal) as $cotacao) {
                $aMais = round(max(0, $cotacao['preco'] - $custo), 2);
                if ($aMais <= $teto) {
                    $opcoes[] = ['id' => $cotacao['id'], 'transportadora' => $cotacao['transportadora'], 'servico' => $cotacao['servico'], 'preco' => $aMais, 'prazo' => $cotacao['prazo']];
                }
            }
        }

        // URGENTE da FerraKora (pedido do Lira 2026-11-08): motoboy de R$ 39,00,
        // entrega em até 3 horas, na mesma área e horário do motoboy da KazaKora
        // (EntregaExpressa::motoboy). Só no checkout da FerraKora.
        if ($this->site() === Order::SITE_FERRAKORA && ($motoboy = app(EntregaExpressa::class)->motoboy($cep))) {
            $opcoes[] = ['id' => 'urgente', 'transportadora' => 'Motoboy', 'servico' => 'URGENTE', 'preco' => round((float) $motoboy['preco'], 2), 'prazo' => null, 'mensagem' => 'Entrega em até 3 horas'];
        }

        return $opcoes;
    }

    /** Opção de entrega pedida pelo site: frete (id) ou o antigo turbo=true. */
    public static function freteEscolhido(array $dados): ?string
    {
        return ($dados['frete'] ?? null) ?: (! empty($dados['turbo']) ? 'turbo' : null);
    }

    /**
     * Cupom pedido pelo site, conferido com as regras da KazaKora (ativo,
     * validade, mínimo, limite de usos, um por cliente pelo e-mail). Sem
     * código, sem cupom: desde 2026-10-24 (2º pedido do dia) o BEMVINDO não
     * entra mais sozinho, o site oferece no pop-up (resumo.cupom_boas_vindas).
     *
     * @return array{0: ?Coupon, 1: ?string} [cupom que vale, motivo de não valer]
     */
    public function cupom(?string $codigo, Collection $itens, ?string $email = null): array
    {
        if (blank($codigo)) {
            return [null, null];
        }

        $email = filled($email) ? trim($email) : null;
        $cupom = Coupon::buscar($codigo);
        // Cupom só da KazaKora (BLACKFRIDAY, 2026-11-06) não existe para a FerraKora nem a Beauty Kora.
        if (! $cupom || $cupom->so_kazakora) {
            return [null, 'Cupom não encontrado. Confira o código.'];
        }

        $conta = $email ? User::query()->where('email', $email)->first() : null;
        if ($motivo = $cupom->motivoInvalido(round($itens->sum('subtotal'), 2), $conta, $email)) {
            return [null, $motivo];
        }
        if ($itens->isNotEmpty() && self::subtotalParaCupom($itens) <= 0) {
            return [null, 'Cupons não valem para produtos da Oferta do Dia: eles já estão com o menor preço.'];
        }
        if ($itens->isNotEmpty() && self::subtotalParaCupom($itens, $cupom) <= 0) {
            return [null, 'Este cupom não vale para os produtos do seu carrinho.'];
        }

        return [$cupom, null];
    }

    /**
     * Cupom que o pop-up de boas-vindas oferece (BEMVINDO, config
     * loja.cupom_automatico) quando ele vale para os itens e o e-mail.
     *
     * @return array{codigo: string, descricao: string}|null
     */
    private function cupomBoasVindas(Collection $itens, ?string $email): ?array
    {
        if ($itens->isEmpty() || self::subtotalParaCupom($itens) <= 0) {
            return null;
        }
        $email = filled($email) ? trim($email) : null;
        $conta = $email ? User::query()->where('email', $email)->first() : null;
        $cupom = CupomAutomatico::para(round($itens->sum('subtotal'), 2), $conta, $email);

        return $cupom ? ['codigo' => $cupom->code, 'descricao' => $cupom->descricaoDesconto()] : null;
    }

    /** Base do cupom, como na KazaKora: o carrinho sem os produtos da Oferta do Dia nem da Relâmpago (2026-10-14). */
    private static function subtotalParaCupom(Collection $itens, ?Coupon $cupom = null): float
    {
        return Coupon::baseDosItens($itens, $cupom);
    }

    /** Resumo para a tela do checkout (preços em centavos, como o catálogo). */
    public function resumo(array $pedidos, ?string $cep, ?string $frete = null, ?string $codigoCupom = null, ?string $email = null): array
    {
        $itens = $this->itens($pedidos, $cep);
        [$cupom, $cupomErro] = $this->cupom($codigoCupom, $itens, $email);
        $valores = $this->valores($itens, $cep, $frete, $cupom);

        return [
            'itens' => $itens->map(fn (array $item) => [
                'variante' => 'kzv-'.$item['product']->id,
                'nome' => $item['product']->name,
                'imagem' => $item['product']->images->first()?->url ?? $item['product']->parent?->images->first()?->url,
                'quantidade' => $item['quantity'],
                'estoque' => (int) $item['product']->stock,
                'preco_unitario' => self::centavos($item['subtotal'] / $item['quantity']),
                'subtotal' => self::centavos($item['subtotal']),
            ])->values()->all(),
            'subtotal' => self::centavos($valores['subtotal']),
            'desconto_plataforma' => self::centavos($valores['desconto_plataforma']),
            // Cupom que vale (código, "10% de desconto" e valor) ou o motivo de não valer.
            'cupom' => $cupom ? [
                'codigo' => $cupom->code,
                'descricao' => $cupom->descricaoDesconto(),
                'desconto' => self::centavos($valores['desconto_cupom']),
            ] : null,
            'cupom_erro' => $cupomErro,
            // Pop-up de boas-vindas do site (2026-10-24): o BEMVINDO quando vale para este carrinho.
            'cupom_boas_vindas' => $cupom ? null : $this->cupomBoasVindas($itens, $email),
            'desconto_cupom' => self::centavos($valores['desconto_cupom']),
            'desconto_pix' => self::centavos($valores['desconto_pix']),
            'desconto_pix_percentual' => $valores['desconto_pix_percentual'],
            'boleto_dias_vencimento' => (int) config('loja.boleto_dias_vencimento', 3),
            'frete' => self::centavos($valores['frete']),
            'prazo_dias' => $valores['prazo'],
            // FULL (Grande SP): {tipo, mensagem "Receba hoje até as 21h", local}.
            // TURBO: preço a mais (centavos), prazo e quantos dias chega antes.
            'entrega' => [
                'full' => $valores['full'],
                'turbo' => $valores['turbo'] ? [
                    'preco' => self::centavos((float) $valores['turbo']['preco']),
                    'prazo_dias' => $valores['turbo']['prazo'],
                    'dias_a_menos' => $valores['turbo']['dias_a_menos'],
                ] : null,
                'turbo_escolhido' => $valores['turbo_escolhido'],
                // Todas as opções (Correios, Loggi...), preço a mais em centavos.
                'opcoes' => array_map(fn (array $opcao) => ['preco' => self::centavos($opcao['preco'])] + $opcao, $valores['opcoes']),
                'escolhida' => $valores['escolhida']['id'],
            ],
            'total' => self::centavos($valores['total']),
            'total_pix' => self::centavos($valores['total_pix']),
            'mercadopago_public_key' => CredenciaisCheckout::publicKey(),
            // Taxas do cartão do Mercado Pago (30/11/2026): "até 12x de" com os juros reais.
            'parcelamento' => ParcelasCartao::tabela(),
            // Carrossel de avaliações (2026-10-24), igual ao checkout da loja;
            // nome oculto vira só "Cliente" (o site não é a KazaKora).
            'avaliacoes' => array_map(
                fn (array $avaliacao) => ['nome' => $avaliacao['nome'] === 'Cliente KazaKora' ? 'Cliente' : $avaliacao['nome']] + $avaliacao,
                app(AvaliacoesDoCheckout::class)->paraProdutos(
                    $itens->map(fn (array $item) => $item['product']->id),
                    $this->modeloPublicado()::query()->where('ativo', true)->select('product_id'),
                ),
            ),
        ];
    }

    /**
     * Cria o pedido e a cobrança. Estoque e preço são conferidos sob lock;
     * se o total mudou desde a tela (total_esperado, em centavos), nada é
     * gravado e o site recebe o resumo novo.
     *
     * @return array{order: Order, mp: array<string, mixed>}
     */
    public function criarPedido(array $dados, array $localizacao): array
    {
        $metodo = $dados['pagamento']['metodo'];
        $endereco = $dados['endereco'];

        return DB::transaction(function () use ($dados, $metodo, $endereco, $localizacao) {
            $itens = $this->itens($dados['itens'], $endereco['zip'], travar: true);
            // Trava a linha do cupom antes de conferir o limite de usos.
            Coupon::travar($dados['cupom'] ?? null);
            // Cupom que deixou de valer entre a tela e o pagamento: avisa, não cobra diferente.
            [$cupom, $cupomErro] = $this->cupom($dados['cupom'] ?? null, $itens, $dados['cliente']['email']);
            if ($cupomErro) {
                throw ValidationException::withMessages(['cupom' => $cupomErro.' O desconto foi removido: confira o total e finalize de novo.']);
            }
            $valores = $this->valores($itens, $endereco['zip'], self::freteEscolhido($dados), $cupom);
            if (! empty($dados['frete']) && $valores['escolhida']['id'] !== $dados['frete']) {
                // A opção da tela não existe mais (cotação mudou): não troca calado.
                throw new PrecoMudouException();
            }
            $pixDiscount = $metodo === Payment::METHOD_PIX ? $valores['desconto_pix'] : 0.0;
            $total = round($valores['total'] - $pixDiscount, 2);

            if (self::centavos($total) !== (int) $dados['total_esperado']) {
                throw new PrecoMudouException();
            }

            $cpf = preg_replace('/\D/', '', $dados['cliente']['cpf']);
            $user = $this->contaNaKazaKora() ? $this->cliente($dados['cliente']) : null;
            $entrega = [...$endereco, 'recipient_name' => $dados['cliente']['name'], 'phone' => $dados['cliente']['phone']];
            $doSite = $user ? [] : [
                ...$this->clienteDoSite($dados['cliente'], $entrega),
                'buyer_document' => $cpf,
                'shipping_email' => mb_strtolower(trim($dados['cliente']['email'])),
            ];
            $address = $user
                ? $user->addresses()->create([...$entrega, 'is_default' => $user->addresses()->count() === 0])
                : (object) [...$entrega, 'complement' => $entrega['complement'] ?? null];
            $pagador = $user
                ? ['nome' => $user->name, 'email' => $user->email, 'cpf' => (string) $user->cpf]
                : ['nome' => $dados['cliente']['name'], 'email' => $doSite['shipping_email'], 'cpf' => $cpf];
            $escolhida = $valores['escolhida'];
            $frete = in_array($escolhida['id'], ['full', 'correios'], true) ? ShippingMethod::freteGratis() : null;
            $transportadora = match (true) {
                $frete !== null => $frete->name,
                $escolhida['id'] === 'turbo' => FreteEmbutido::TURBO,
                default => trim("{$escolhida['transportadora']} {$escolhida['servico']}"),
            };

            $order = Order::create([
                'user_id' => $user?->id,
                ...$doSite,
                'site_origem' => $this->site(),
                'external_order_id' => Order::gerarNumeroDaLoja(),
                'status' => Order::STATUS_AWAITING_PAYMENT,
                'shipping_method_id' => $frete?->id,
                'shipping_carrier_name' => $transportadora,
                'shipping_name' => $address->recipient_name,
                'shipping_phone' => $address->phone,
                'shipping_zip' => $address->zip,
                'shipping_street' => $address->street,
                'shipping_number' => $address->number,
                'shipping_complement' => $address->complement,
                'shipping_neighborhood' => $address->neighborhood,
                'shipping_city' => $address->city,
                'shipping_state' => $address->state,
                ...$localizacao,
                'subtotal' => $valores['subtotal'],
                'shipping_cost' => $valores['frete'],
                'coupon_code' => $cupom?->code,
                // Desconto total do pedido (vDesc da NF-e): cupom + Pix + plataforma.
                'discount_amount' => round($valores['desconto_cupom'] + $pixDiscount + $valores['desconto_plataforma'], 2),
                'pix_discount_amount' => $pixDiscount,
                'desconto_plataforma_amount' => $valores['desconto_plataforma'],
                'total' => $total,
            ]);

            foreach ($itens as $item) {
                $order->items()->create([
                    'product_id' => $item['product']->id,
                    'product_name' => $item['product']->nomeParaPedido(),
                    'product_price' => $item['preco_unitario'],
                    'quantity' => $item['quantity'],
                    'subtotal' => $item['subtotal'],
                ]);

                $this->stock->adjust($item['product'], -$item['quantity'], StockMovement::TYPE_SALE, reason: "Pedido #{$order->id}", reference: $order);
            }

            // Transportadora do Melhor Envio escolhida no pedido, como no checkout da
            // KazaKora (2026-11-14: pedido da FerraKora ficava sem transportadora e
            // sem o custo do frete, e o admin não mostrava a mais barata).
            CotarFreteDoPedidoJob::dispatch($order->id)->afterCommit();

            if ($metodo === Payment::METHOD_PIX) {
                $mp = $this->mercadoPago->createPixPayment($total, $this->pagador($pagador, $order), "order-{$order->id}-payment-1", "order:{$order->id}:payment:1");

                Payment::create([
                    'order_id' => $order->id,
                    'provider' => Payment::PROVIDER_MERCADOPAGO,
                    'mercadopago_payment_id' => (string) $mp['id'],
                    'method_type' => Payment::METHOD_PIX,
                    'amount' => $total,
                    'status' => Payment::STATUS_REQUIRES_CONFIRMATION,
                ]);

                DB::afterCommit(fn () => $this->enviarEmailDoPix($pagador['email'], $order, $mp, $total));

                return ['order' => $order, 'mp' => $mp];
            }

            // Boleto (padronização dos 3 sites, 2026-10-14): igual ao da
            // KazaKora, sem desconto do Pix; quem confirma é a varredura
            // mercadopago:conferir-boletos.
            if ($metodo === Payment::METHOD_BOLETO) {
                $mp = app(BoletoMercadoPago::class)->gerar($order, $user, $this->pagador($pagador, $order), $total);

                return ['order' => $order, 'mp' => $mp];
            }

            $cartao = $dados['pagamento'];
            $mp = $this->mercadoPago->createOrder(AntifraudeMercadoPago::aplicar([
                'type' => 'online',
                'processing_mode' => 'automatic',
                'capture_mode' => 'automatic',
                'external_reference' => "order-{$order->id}-payment-1",
                // Duas casas ("200.10"), como no exemplo da API de Orders.
                'total_amount' => number_format($total, 2, '.', ''),
                'payer' => $this->pagador($pagador),
                'transactions' => ['payments' => [[
                    'amount' => number_format($total, 2, '.', ''),
                    'payment_method' => [
                        'id' => $cartao['mp_payment_method_id'],
                        'type' => 'credit_card',
                        'token' => $cartao['mp_card_token'],
                        'installments' => (int) $cartao['mp_card_installments'],
                    ],
                ]]],
            ], $order, $total), "order:{$order->id}:payment:1");
            $pagamento = $mp['transactions']['payments'][0] ?? [];

            if (in_array($pagamento['status'] ?? null, ['failed', 'rejected'], true)) {
                // Rollback: sem pedido, sem baixa de estoque, sem conta nova.
                throw new PagamentoRecusadoException($order, $user, Payment::METHOD_CARD, $total, $mp, $pagamento);
            }

            Payment::create([
                'order_id' => $order->id,
                'provider' => Payment::PROVIDER_MERCADOPAGO,
                'mercadopago_order_id' => (string) $mp['id'],
                'mercadopago_payment_id' => isset($pagamento['id']) ? (string) $pagamento['id'] : null,
                'method_type' => Payment::METHOD_CARD,
                'amount' => $total,
                'status' => ($pagamento['status'] ?? null) === 'processed' ? Payment::STATUS_CAPTURED : Payment::STATUS_REQUIRES_CONFIRMATION,
            ]);

            DB::afterCommit(fn () => $this->finalizer->finalize($order->fresh(['payments'])));

            return ['order' => $order, 'mp' => $mp];
        });
    }

    /**
     * Reconsulta o Mercado Pago (nunca confia no navegador) e finaliza o
     * pedido pago pelo OrderPaymentFinalizer, a mesma fonte do webhook.
     */
    public function atualizarStatus(Order $order): Order
    {
        foreach ($order->payments as $payment) {
            if ($payment->status !== Payment::STATUS_REQUIRES_CONFIRMATION || $payment->provider !== Payment::PROVIDER_MERCADOPAGO) {
                continue;
            }

            if ($payment->mercadopago_order_id) {
                $mp = $this->mercadoPago->retrieveOrder($payment->mercadopago_order_id)['transactions']['payments'][0] ?? [];
                $status = match (true) {
                    in_array($mp['status'] ?? null, ['failed', 'rejected', 'cancelled'], true) => Payment::STATUS_CANCELED,
                    ($mp['status'] ?? null) === 'processed' => Payment::STATUS_CAPTURED,
                    default => null,
                };
            } else {
                $mp = $this->mercadoPago->retrievePayment($payment->mercadopago_payment_id);
                $status = match ($mp['status'] ?? null) {
                    'approved' => Payment::STATUS_CAPTURED,
                    'cancelled', 'rejected' => Payment::STATUS_CANCELED,
                    default => null,
                };
            }

            if ($status === Payment::STATUS_CANCELED) {
                $payment->recusar($mp);
            } elseif ($status) {
                $payment->update(['status' => $status]);
            }
            if ($status === Payment::STATUS_CANCELED) {
                $this->finalizer->cancelSiblingsAfterFailure($order->fresh(['payments']), $payment);
            }
        }

        $this->finalizer->finalize($order->fresh(['payments']));

        return $order->refresh();
    }

    /** Token do acompanhamento do pedido no site (sem login). */
    public static function token(Order $order): string
    {
        return self::tokenDoPedido((string) $order->site_origem, (int) $order->id);
    }

    public static function tokenDoPedido(string $site, int $id): string
    {
        return hash_hmac('sha256', $site.'-pedido:'.$id, (string) config('app.key'));
    }

    public static function centavos(float $reais): int
    {
        return (int) round($reais * 100);
    }

    /**
     * Conta do cliente na KazaKora. Mesmo e-mail e mesmo CPF (ou conta sem
     * CPF) = mesma conta; e-mail ou CPF de outra conta = aviso. Conta nova
     * recebe a senha temporária no e-mail, como no checkout da loja.
     */
    private function cliente(array $cliente): User
    {
        $cpf = preg_replace('/\D/', '', $cliente['cpf']);
        // CPF já cadastrado (2026-10-24): a compra vai para a conta dona do CPF.
        if ($doCpf = User::contaDoCpf($cpf)) {
            if (blank($doCpf->phone)) {
                $doCpf->forceFill(['phone' => $cliente['phone']])->save();
            }

            return $doCpf;
        }

        $conta = User::withTrashed()->where('email', trim($cliente['email']))->first();

        if ($conta) {
            $cpfDaConta = preg_replace('/\D/', '', (string) $conta->cpf);
            if ($conta->trashed() || ($cpfDaConta !== '' && $cpfDaConta !== $cpf)) {
                throw ValidationException::withMessages(['cliente.email' => 'Este e-mail já tem cadastro na KazaKora com outro CPF. Confira o CPF ou use outro e-mail.']);
            }
            if ($cpfDaConta === '') {
                if (User::cpfEmUso($cpf, $conta->id)) {
                    throw ValidationException::withMessages(['cliente.cpf' => 'Este CPF já está em outra conta. Use o e-mail dessa conta.']);
                }
                $conta->forceFill(['cpf' => $cpf])->save();
            }
            if (blank($conta->phone)) {
                $conta->forceFill(['phone' => $cliente['phone']])->save();
            }

            return $conta;
        }

        if (User::cpfEmUso($cpf)) {
            throw ValidationException::withMessages(['cliente.cpf' => 'Este CPF já tem cadastro com outro e-mail. Use o e-mail da sua conta.']);
        }

        $senhaTemporaria = Str::password(10, symbols: false);
        $user = User::create([
            'name' => $cliente['name'],
            'email' => trim($cliente['email']),
            'cpf' => $cpf,
            'phone' => $cliente['phone'],
            'password' => Hash::make($senhaTemporaria),
            'role' => User::ROLE_CUSTOMER,
        ]);
        $user->forceFill(['deve_trocar_senha' => true])->save();

        // Beauty Kora (30/11/2026): o cliente já tem a conta do site; o "Bem-vindo
        // à KazaKora" com senha da KazaKora só confundia.
        if ($this->site() !== Order::SITE_BEAUTYKORA) {
            DB::afterCommit(function () use ($user, $senhaTemporaria) {
                rescue(fn () => Mail::to($user->email)->send(new WelcomeEmail($user, $senhaTemporaria)));
            });
        }

        return $user;
    }

    /** Igual ao checkout da loja: no Pix e no boleto vai o e-mail nosso, para o Mercado Pago não escrever ao cliente. */
    /** @param  array{nome: string, email: string, cpf: string}  $quem */
    private function pagador(array $quem, ?Order $pix = null): array
    {
        $partes = preg_split('/\s+/', trim($quem['nome']), 2);

        return array_filter([
            'email' => $pix ? str_replace('{pedido}', (string) $pix->id, (string) config('loja.email_pagador_pix')) : $quem['email'],
            'first_name' => $partes[0] ?? $quem['nome'],
            'last_name' => $partes[1] ?? $partes[0] ?? $quem['nome'],
            'identification' => ['type' => 'CPF', 'number' => preg_replace('/\D/', '', $quem['cpf'])],
        ]);
    }

    private function enviarEmailDoPix(string $email, Order $order, array $mp, float $valor): void
    {
        $qr = $mp['point_of_interaction']['transaction_data'] ?? [];

        if (empty($qr['qr_code'])) {
            return;
        }

        rescue(fn () => Mail::to($email)->send(new PixAguardandoPagamento($order, $valor, (string) $qr['qr_code'], $qr['qr_code_base64'] ?? null, $mp['date_of_expiration'] ?? null)), null, false);
    }
}
