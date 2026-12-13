<?php

namespace App\Modules\Admin\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Admin\Support\BuscaDePedidos;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Marketplace\Support\OrderImportService;
use App\Modules\Checkout\Models\OrderFulfillmentEvent;
use App\Modules\Checkout\Models\PagamentoRecusado;
use App\Modules\Checkout\Support\CancelamentoDoPedido;
use App\Modules\Checkout\Support\EnderecoDoPedido;
use App\Modules\Checkout\Support\FreteEmbutido;
use App\Modules\Checkout\Support\MotivoRecusaMercadoPago;
use App\Modules\Checkout\Support\SituacaoDoPagamento;
use App\Modules\Financeiro\Support\GruposDeCanais;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Inventory\Models\StockMovement;
use App\Modules\Inventory\Support\StockManager;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Support\CustoDoFrete;
use App\Modules\Marketplace\Support\LabelFetchService;
use App\Modules\Marketplace\Support\TipoDeEnvio;
use App\Notifications\OrderStatusUpdated;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class OrderController extends Controller
{
    private const STATUSES = [
        Order::STATUS_PENDING,
        Order::STATUS_PAID,
        Order::STATUS_SHIPPED,
        Order::STATUS_COMPLETED,
        Order::STATUS_CANCELLED,
    ];

    /**
     * Status do banco que cada opção do filtro traz. "Pendente" (pending)
     * inclui awaiting_payment, que no admin também aparece como "Pendente"
     * (statusLabels.js, Lira 2026-10-16). Só o filtro da listagem; o banco e
     * a validação da troca de status continuam com os valores originais.
     */
    private const STATUS_DO_FILTRO = [
        Order::STATUS_PENDING => [Order::STATUS_PENDING, Order::STATUS_AWAITING_PAYMENT],
    ];

    /** @return list<string> */
    private static function statusDoFiltro(string $status): array
    {
        return self::STATUS_DO_FILTRO[$status] ?? [$status];
    }

    private const CHANNELS = [
        Order::ORIGIN_STORE,
        Order::ORIGIN_MERCADO_LIVRE,
        Order::ORIGIN_SHOPEE,
        Order::ORIGIN_TIKTOK_SHOP,
        Order::ORIGIN_AMAZON,
    ];

    public function index(Request $request): Response
    {
        // Filtro "Marketplace" (2026-10-16): um select só, no lugar dos antigos
        // "Site" e "Marketplace". Links antigos (?origin= e ?site=ferrakora)
        // continuam caindo no canal certo.
        $marketplace = (string) ($request->query('marketplace') ?? $request->query('origin') ?? $request->query('site') ?? '');
        if (! array_key_exists($marketplace, Order::MARKETPLACES)) {
            $marketplace = '';
        }

        $grupo = (string) $request->query('grupo', '');
        $grupo = array_key_exists($grupo, GruposDeCanais::SLUGS) ? $grupo : '';

        $de = $this->dataDoFiltro($request->query('de'));
        $ate = $this->dataDoFiltro($request->query('ate'));
        $busca = BuscaDePedidos::normalizar(is_string($request->query('search')) ? $request->query('search') : '');

        $orders = Order::query()
            ->nonPurchaseReturn()
            // Relações latestOfMany não podem usar seleção parcial de colunas
            // aqui: o Laravel monta subqueries que também carregam order_id, e
            // o MySQL rejeita com "Column 'order_id' is ambiguous". Isso já
            // havia sido confirmado em latestEmailLog e se repetiu em
            // latestCorreiosPrePostagem depois da coluna Correios entrar na
            // listagem.
            // Coluna "Nota" (Lira 2026-10-16): só a nota fiscal, com status,
            // série/número e o motivo quando a SEFAZ rejeita. O e-mail saiu
            // da listagem (continua no detalhe do pedido), então o
            // latestEmailLog não é mais carregado aqui.
            ->with([
                'user:id,name,email',
                'invoice:id,order_id,status,serie,numero,motivo_rejeicao',
                'latestCorreiosPrePostagem',
                'melhorEnvioEnvio',
                // Tipo de envio (Flex, Mercado Envios, Full...) na coluna Envios.
                'channelShipment:id,order_id,channel,shipping_method',
            ])
            ->withCount('items')
            // 'loja' = só kazakora.com; FerraKora/Beauty Kora pelo site_origem;
            // marketplaces pelo origin (TikTok Shop e Amazon via Bling inclusive).
            ->when($marketplace !== '', fn ($query) => Order::filtrarCanal($query, $marketplace))
            // "Ver todos" do card de últimos pedidos (25/11/2026): o grupo
            // inteiro (ex.: ?grupo=ecommerces = os três sites).
            ->when($marketplace === '' && $grupo !== '', fn ($query) => Order::filtrarCanal($query, GruposDeCanais::canais($grupo)))
            ->when(in_array($request->query('status'), self::STATUSES, true), fn ($query) => $query->whereIn('status', self::statusDoFiltro($request->query('status'))))
            ->when($de, fn ($query) => $query->where('created_at', '>=', $de->copy()->startOfDay()))
            ->when($ate, fn ($query) => $query->where('created_at', '<=', $ate->copy()->endOfDay()))
            // Busca (2026-10-16): regras em BuscaDePedidos. Fica num where
            // agrupado, então não anula marketplace, status e período.
            ->when($busca !== '', fn ($query) => BuscaDePedidos::aplicar($query, $busca))
            ->latest()
            ->latest('id')
            ->paginate(50)
            ->withQueryString()
            // Mesma tradução do KoraSync (TipoDeEnvio): o selo da listagem
            // diz como a caixa sai, não só o canal (2026-10-16).
            ->through(function (Order $order) {
                $envio = TipoDeEnvio::doPedido($order);
                $order->setAttribute('shipping_type', $envio['tipo']);
                $order->setAttribute('shipping_type_label', $envio['label']);
                $order->setAttribute('shipping_type_short', $envio['curto']);
                // Selo "Chega ter., 15/12" na coluna Envios (11/12/2026).
                $order->setAttribute('entrega_prometida', \App\Modules\Checkout\Support\EntregaPrometida::paraTela($order));
                $order->unsetRelation('channelShipment');

                return $order;
            });

        return Inertia::render('Admin/Orders/Index', [
            'orders' => $orders,
            'statuses' => self::STATUSES,
            'marketplaces' => collect(Order::MARKETPLACES)
                ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
                ->values(),
            'filters' => [
                'marketplace' => $marketplace,
                'status' => in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : '',
                'search' => $busca,
                'de' => $de?->toDateString(),
                'ate' => $ate?->toDateString(),
                'grupo' => $grupo,
            ],
        ]);
    }

    private function dataDoFiltro(mixed $valor): ?Carbon
    {
        if (! is_string($valor) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $valor)) {
            return null;
        }

        try {
            return Carbon::createFromFormat('Y-m-d', $valor);
        } catch (Throwable) {
            return null;
        }
    }

    public function show(Order $order, CancelamentoDoPedido $cancelamento): Response
    {
        $order->load(['items.product:id,sku,name,variation,price,discount_percentage,discount_amount,stock,is_active', 'user:id,name,email,phone,cpf', 'invoice', 'channelShipment', 'latestCorreiosPrePostagem'])
            ->loadSum('items as units_count', 'quantity');

        $selectedProductIds = $order->items
            ->pluck('product_id')
            ->filter()
            ->unique()
            ->values();

        $products = Product::query()
            ->select('id', 'sku', 'name', 'price', 'discount_percentage', 'discount_amount', 'stock', 'is_active')
            ->where(function ($query) use ($selectedProductIds) {
                $query->where('is_active', true);

                if ($selectedProductIds->isNotEmpty()) {
                    $query->orWhereIn('id', $selectedProductIds);
                }
            })
            ->orderBy('name')
            ->get()
            ->map(fn (Product $product) => [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => $product->name,
                'stock' => $product->stock,
                'is_active' => $product->is_active,
                'final_price' => $product->final_price,
            ]);

        return Inertia::render('Admin/Orders/Show', [
            'order' => $order,
            'products' => $products,
            'statuses' => self::STATUSES,
            'invoiceGenerationLogs' => $order->invoiceGenerationLogs,
            'emailLogs' => $order->emailLogs,
            'fulfillmentEvents' => OrderFulfillmentEvent::compactar($order->fulfillmentEvents)[0]->values(),
            'packingVideos' => $order->packingVideos()->get()->map->paraTela()->values(),
            'operationStatement' => $this->operationStatement($order),
            'detalhe' => $this->detalheCompleto($order),
            // Origem da venda (T0.3, 04/12/2026): campanha e anúncio das UTMs.
            'origemDaVenda' => $this->origemDaVenda($order),
            // Avaliação feita pelo link do pedido e o próprio link (pedido do Lira 07/12/2026).
            'avaliacaoDoPedido' => $this->avaliacaoDoPedido($order),
            'cancelamento' => $cancelamento->previa($order),
            // Rastreio internacional completo (dropshipping, 28/11/2026).
            'rastreioInternacional' => \App\Modules\Checkout\Rastreio\TraducaoDoRastreio::paraAdmin($order->rastreioInternacional),
            'rastreioInternacionalLigado' => app(\App\Modules\Checkout\Rastreio\RastreiosInternacionais::class)->ligado(),
            'auditLogs' => AuditLog::query()
                ->where('entity', class_basename(Order::class))
                ->where('entity_id', $order->id)
                ->with('user:id,name')
                ->latest('created_at')
                ->get(),
        ]);
    }

    /**
     * Notas que o cliente deu aos produtos e à loja pelo link do pedido, e o link de
     * avaliação (assinado, 30 dias) para mandar de novo. Só pedido do site tem link;
     * avaliação de marketplace não fica ligada ao pedido.
     *
     * @return array<string, mixed>|null
     */
    private function avaliacaoDoPedido(Order $order): ?array
    {
        if ($order->origin !== Order::ORIGIN_STORE) {
            return null;
        }

        $produtos = \App\Modules\Catalog\Models\Review::query()
            ->where('order_id', $order->id)
            ->with('product:id,name')
            ->withCount('images')
            ->orderBy('id')
            ->get()
            ->map(fn ($r) => [
                'id' => $r->id,
                'produto' => $r->product?->name,
                'nota' => (int) $r->rating,
                'comentario' => $r->comment,
                'fotos' => (int) $r->images_count,
                'quando' => $r->created_at,
            ])->values();

        $loja = \App\Modules\Catalog\Models\AvaliacaoLoja::query()->where('order_id', $order->id)->first();

        return [
            'produtos' => $produtos,
            'loja' => $loja ? [
                'nota_loja' => $loja->nota_loja,
                'nota_atendimento' => $loja->nota_atendimento,
                'comentario' => $loja->comentario,
            ] : null,
            'pedido_enviado_em' => $order->pedido_avaliacao_enviado_em,
            'link' => \App\Modules\Catalog\Support\PedidoDeAvaliacao::link($order),
        ];
    }

    /**
     * UTMs e fbclid gravados no pedido do site (UtmDoVisitante). Null quando
     * o pedido não tem origem nenhuma (antigo, marketplace, entrada direta).
     *
     * @return array<string, mixed>|null
     */
    private function origemDaVenda(Order $order): ?array
    {
        $origem = [
            'campanha' => $order->utm_campaign,
            'anuncio' => $order->utm_content,
            'fonte' => $order->utm_source,
            'meio' => $order->utm_medium,
            'termo' => $order->utm_term,
            'fbclid' => $order->fbclid,
            'capturado_em' => $order->utm_capturado_em?->toIso8601String(),
        ];

        return collect($origem)->except('capturado_em')->filter()->isEmpty() ? null : $origem;
    }

    public function update(Request $request, Order $order, CancelamentoDoPedido $cancelamento): RedirectResponse
    {
        // 'origin' opcional (sometimes|nullable) — pedido explícito
        // 2026-08-21 (pedido #559, importado errado como "loja"/site em vez
        // do canal certo): corrige um erro de digitação/seleção na hora de
        // importar, sem mexer em mais nada do pedido. NÃO recria
        // ChannelShipment/Invoice nem dispara nenhum job automático (esses
        // só disparam na criação/transição pra pago de verdade, ver
        // OrderImportService) — é só a correção do dado em si; se o pedido
        // corrigido precisar do pipeline automático de verdade (etiqueta,
        // nota), isso é responsabilidade de outra ação (ex.: reimportar).
        $validated = $request->validate([
            'status' => ['required', Rule::in(self::STATUSES)],
            'origin' => ['sometimes', 'nullable', Rule::in(self::CHANNELS)],
        ]);

        $previousStatus = $order->status;
        $statusChanged = $previousStatus !== $validated['status'];
        $originChanged = array_key_exists('origin', $validated) && $validated['origin'] !== null && $validated['origin'] !== $order->origin;

        if ($originChanged) {
            // Mesma trava única (origin, external_order_id) que
            // OrderImportService usa pra não duplicar pedido — corrigir o
            // canal pra um que já tem outro pedido de verdade com esse
            // mesmo external_order_id seria uma colisão de dados, não uma
            // correção.
            $conflict = Order::query()
                ->where('origin', $validated['origin'])
                ->where('external_order_id', $order->external_order_id)
                ->whereKeyNot($order->id)
                ->exists();

            if ($order->external_order_id && $conflict) {
                return back()->with('error', 'Já existe outro pedido com esse mesmo ID externo nesse canal — não é possível trocar pra ele.');
            }
        }

        // Nunca grava origin=null — 'nullable' na validação acima é só pra
        // aceitar o campo ausente/vazio sem 422 quando só o status está
        // sendo trocado (ver template, o mesmo form manda os dois campos
        // juntos, mas outros chamadores futuros do PATCH podem mandar só
        // status).
        $order->update($originChanged ? $validated : ['status' => $validated['status']]);

        if ($statusChanged && $order->user) {
            $order->user->notify(new OrderStatusUpdated($order));
        }

        $warnings = [];

        if ($statusChanged && $validated['status'] === Order::STATUS_CANCELLED) {
            $warnings = $cancelamento->efeitos($order, $previousStatus);
        }

        $message = $originChanged ? 'Status e canal do pedido atualizados.' : 'Status do pedido atualizado.';
        $response = back()->with('success', $message);

        return $warnings ? $response->with('warning', implode(' ', $warnings)) : $response;
    }

    /**
     * Botão "Cancelar pedido" (2026-10-17): mesmo efeito da troca de status
     * para cancelado (nota, estorno, estoque, e-mail ao cliente do site),
     * com motivo obrigatório e quem cancelou. Ver CancelamentoDoPedido.
     */
    public function cancel(Request $request, Order $order, CancelamentoDoPedido $cancelamento): RedirectResponse
    {
        $validated = $request->validate([
            'motivo' => ['required', 'string', 'min:5', 'max:500'],
        ], [
            'motivo.required' => 'Escreva o motivo do cancelamento.',
            'motivo.min' => 'Escreva o motivo do cancelamento (mínimo 5 letras).',
        ]);

        $resultado = $cancelamento->cancelar($order, $validated['motivo'], Auth::id());

        if (! $resultado['ok']) {
            return back()->with('error', $resultado['erro']);
        }

        // O modal da tela mostra cada etapa (nota, estorno, estoque, pedido);
        // o que falhou aparece lá, não num aviso solto (pedido #3205).
        return back()->with('cancelamento', [
            'ok' => $resultado['avisos'] === [],
            'etapas' => $resultado['etapas'],
        ]);
    }

    /**
     * Botão "Reenviar estorno" (Lira, 2026-10-18, pedido #3219): pedido
     * cancelado cujo estorno o Mercado Pago/Stripe recusou. Tenta de novo
     * na hora, com a mesma chave fixa por pagamento (dois cliques não
     * viram dois estornos) e fica no histórico de quem pediu.
     */
    /**
     * Liga ou desliga a marcação de amostra. Pedido de amostra continua na
     * fila de separação e etiqueta, mas não conta como venda: fica fora do
     * faturamento, da contagem de vendas e do lucro (Order::vendaEfetiva()).
     * Pedido do Lira em 12/11/2026 (#4108, amostra grátis do TikTok).
     */
    public function amostra(Order $order): RedirectResponse
    {
        $era = $order->amostra_em;
        $order->forceFill(['amostra_em' => $era ? null : now()])->save();

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => $era ? 'pedido.amostra_desmarcada' : 'pedido.amostra_marcada',
            'entity' => class_basename(Order::class),
            'entity_id' => $order->id,
            'old_values' => ['amostra_em' => $era],
            'new_values' => ['amostra_em' => $order->amostra_em],
            'created_at' => now(),
        ]);

        return back()->with('success', $era
            ? 'Pedido voltou a contar como venda.'
            : 'Pedido marcado como amostra: não conta no faturamento nem nas vendas.');
    }

    /**
     * Corrigir o endereço de entrega (Lira, 2026-11-17, #4246): grava na
     * linha do tempo o que a cliente digitou e o endereço novo, e guarda o
     * original no pedido na primeira alteração (EnderecoDoPedido).
     */
    public function updateEndereco(Request $request, Order $order, EnderecoDoPedido $endereco): RedirectResponse
    {
        $validated = $request->validate([
            'shipping_recipient_name' => ['nullable', 'string', 'max:255'],
            'shipping_zip' => ['required', 'string', 'max:9'],
            'shipping_street' => ['required', 'string', 'max:255'],
            'shipping_number' => ['required', 'string', 'max:20'],
            'shipping_complement' => ['nullable', 'string', 'max:255'],
            'shipping_neighborhood' => ['required', 'string', 'max:255'],
            'shipping_city' => ['required', 'string', 'max:255'],
            'shipping_state' => ['required', 'string', 'size:2'],
            'motivo' => ['nullable', 'string', 'max:300'],
        ]);

        $motivo = $validated['motivo'] ?? null;
        unset($validated['motivo']);

        if (! $endereco->alterar($order, $validated, $motivo, $request->user())) {
            return back()->with('success', 'O endereço já estava assim: nada mudou.');
        }

        return back()->with('success', 'Endereço de entrega alterado. O endereço que a cliente digitou ficou no histórico do pedido.');
    }

    public function reenviarEstorno(Order $order, CancelamentoDoPedido $cancelamento): RedirectResponse
    {
        $pendente = $cancelamento->estornoPendente($order);

        if ($pendente === null) {
            return back()->with('error', $order->status === Order::STATUS_CANCELLED
                ? 'Nada a estornar: nenhum pagamento deste pedido segue cobrado.'
                : 'Só dá para reenviar o estorno de pedido cancelado.');
        }

        $trava = Cache::lock("reenviar-estorno-{$order->id}", 120);

        if (! $trava->get()) {
            return back()->with('error', 'O estorno deste pedido já está sendo enviado. Aguarde e recarregue a página.');
        }

        try {
            $resultado = $cancelamento->estornar($order);
        } finally {
            $trava->release();
        }

        AuditLog::create([
            'user_id' => Auth::id(),
            'action' => 'pedido.reenviar_estorno',
            'entity' => class_basename(Order::class),
            'entity_id' => $order->id,
            'old_values' => $pendente,
            'new_values' => ['ok' => $resultado['ok'], 'texto' => $resultado['texto']],
            'created_at' => now(),
        ]);

        return $resultado['ok']
            ? back()->with('success', $resultado['texto'])
            : back()->with('error', ($resultado['aviso'] ?? $resultado['texto']).' O pagamento segue cobrado.');
    }

    public function updateItems(Request $request, Order $order, StockManager $stock): RedirectResponse
    {
        $order->loadMissing(['items', 'invoice']);

        if (in_array($order->invoice?->status, ['signed', 'sent', 'authorized'], true)) {
            return back()->with('error', 'Este pedido já tem NF-e assinada/enviada/autorizada. Para não deixar nota e pedido divergentes, os itens não foram alterados.');
        }

        // BUG REAL 2026-09-29: sem trava de status, editar itens de um
        // pedido cancelado (estoque já devolvido por restoreStockIfNeeded)
        // ou que já nasceu cancelado (nunca debitou — ver OrderImportService)
        // movia estoque de novo, sobre unidades que este pedido não segura
        // mais. Só pedido pago, com o estoque ainda debitado, tem o que
        // corrigir aqui. Rechecado dentro da transação, com lock, abaixo.
        $itemsEditableError = 'Só dá pra corrigir itens de pedido pago com o estoque ainda debitado — este pedido está cancelado/enviado ou já teve o estoque devolvido. Os itens não foram alterados.';

        if (! $this->itemsAreEditable($order)) {
            return back()->with('error', $itemsEditableError);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1'],
            'items.*.id' => ['required', 'integer', 'distinct'],
            'items.*.product_id' => ['required', 'integer', Rule::exists('products', 'id')->whereNull('deleted_at')],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999'],
        ]);

        $currentItemIds = $order->items->pluck('id')->sort()->values()->all();
        $submittedItemIds = collect($validated['items'])->pluck('id')->sort()->values()->all();

        if ($currentItemIds !== $submittedItemIds) {
            return back()->with('error', 'A lista de itens mudou enquanto você editava. Recarregue o pedido e tente novamente.');
        }

        $edited = DB::transaction(function () use ($order, $validated, $stock) {
            // Mesmo check de cima, agora com o pedido travado — um
            // cancelamento chegando (webhook/varredura) entre a validação e
            // aqui devolveria o estoque e esta edição mexeria nele de novo.
            $lockedOrder = Order::query()->whereKey($order->id)->lockForUpdate()->first();

            if (! $lockedOrder || ! $this->itemsAreEditable($lockedOrder)) {
                return false;
            }

            $items = $order->items()->lockForUpdate()->get()->keyBy('id');
            $oldValues = $items->map(fn ($item) => [
                'id' => $item->id,
                'product_id' => $item->product_id,
                'product_name' => $item->product_name,
                'quantity' => $item->quantity,
                'subtotal' => $item->subtotal,
            ])->values()->all();

            $newValues = [];
            $newSubtotal = 0.0;

            foreach ($validated['items'] as $row) {
                $item = $items->get($row['id']);
                $product = Product::query()->whereKey($row['product_id'])->firstOrFail();
                $oldProductId = $item->product_id ? (int) $item->product_id : null;
                $newProductId = (int) $product->id;
                $oldQuantity = (int) $item->quantity;
                $newQuantity = (int) $row['quantity'];

                if ($oldProductId && $oldProductId !== $newProductId) {
                    $oldProduct = Product::query()->whereKey($oldProductId)->first();
                    if ($oldProduct) {
                        $stock->adjust($oldProduct, $oldQuantity, StockMovement::TYPE_ADJUSTMENT, reason: "Correção do pedido #{$order->id}: produto trocado no admin", reference: $order);
                    }
                }

                if ($oldProductId === $newProductId) {
                    $stockDelta = $oldQuantity - $newQuantity;
                    if ($stockDelta !== 0) {
                        $stock->adjust($product, $stockDelta, StockMovement::TYPE_ADJUSTMENT, reason: "Correção do pedido #{$order->id}: quantidade ajustada no admin", reference: $order);
                    }
                } else {
                    $stock->adjust($product, -$newQuantity, StockMovement::TYPE_ADJUSTMENT, reason: "Correção do pedido #{$order->id}: produto trocado no admin", reference: $order);
                }

                $unitPrice = (float) ($item->product_price ?: $product->unitPriceForQuantity($newQuantity));
                $lineSubtotal = round($unitPrice * $newQuantity, 2);

                // Mesmo produto em pedido de canal: mantém o título do
                // anúncio gravado na importação (não o name de vitrine).
                $nomeDoItem = $oldProductId === $newProductId
                    && $order->origin !== Order::ORIGIN_STORE
                    && ! OrderImportService::nomeProvisorio($item->product_name)
                        ? $item->product_name
                        : $product->nomeParaPedido();

                $item->update([
                    'product_id' => $product->id,
                    'product_name' => $nomeDoItem,
                    'product_price' => $unitPrice,
                    'quantity' => $newQuantity,
                    'subtotal' => $lineSubtotal,
                ]);

                $newSubtotal += $lineSubtotal;
                $newValues[] = [
                    'id' => $item->id,
                    'product_id' => $product->id,
                    'product_name' => $nomeDoItem,
                    'quantity' => $newQuantity,
                    'subtotal' => $lineSubtotal,
                ];
            }

            $shippingCost = (float) ($order->shipping_cost ?? 0);
            $discountAmount = (float) ($order->discount_amount ?? 0);

            $order->update([
                'subtotal' => round($newSubtotal, 2),
                'total' => round(max(0, $newSubtotal + $shippingCost - $discountAmount), 2),
            ]);

            AuditLog::create([
                'user_id' => Auth::id(),
                'action' => AuditLog::ACTION_UPDATE,
                'entity' => class_basename(Order::class),
                'entity_id' => $order->id,
                'old_values' => ['items' => $oldValues],
                'new_values' => ['items' => $newValues],
                'created_at' => now(),
            ]);

            return true;
        });

        if (! $edited) {
            return back()->with('error', $itemsEditableError);
        }

        return back()->with('success', 'Itens do pedido atualizados. Produto, quantidade, totais e estoque local foram corrigidos.');
    }

    /**
     * Ver updateItems() — BUG REAL 2026-09-29: só pedido pago com o estoque
     * ainda debitado (stock_restored_at nulo) pode ter itens corrigidos.
     */
    private function itemsAreEditable(Order $order): bool
    {
        return $order->status === Order::STATUS_PAID && $order->stock_restored_at === null;
    }

    /**
     * Botão "Verificar etiqueta agora" (Admin/Orders/Show) — pedido explícito
     * 2026-08-13: usuário voltando repetidas vezes pedindo pra destravar
     * etiqueta de pedido parado (Shopee, depois Mercado Livre) porque não
     * tinha nenhum jeito de checar/forçar isso sozinho pelo painel — só via
     * intervenção manual direto no servidor. Reaproveita o MESMO serviço
     * que CheckShipmentLabelJob usa nos bastidores (LabelFetchService::
     * attempt(), seguro pra chamar quantas vezes quiser: se o canal ainda
     * não liberou, só devolve "não pronta" sem side-effect nenhum; se já
     * tem PrintJob, o firstOrCreate() de dentro de attempt() não duplica).
     * Chama síncrono, direto do clique, pro usuário ver o resultado real na
     * hora — a mesma pergunta "por que não imprimiu" agora tem resposta
     * própria na tela, sem precisar pedir pra alguém investigar no servidor.
     */
    public function checkLabel(Order $order): RedirectResponse
    {
        $order->loadMissing('channelShipment');
        $shipment = $order->channelShipment;

        if (! $shipment) {
            return back()->with('error', 'Este pedido não tem envio de canal registrado — nada pra verificar.');
        }

        if (in_array($shipment->status, [ChannelShipment::STATUS_LABEL_READY, ChannelShipment::STATUS_LABEL_DOWNLOADED], true)) {
            return back()->with('success', 'A etiqueta já está pronta e guardada — ela sai na impressora quando o operador concluir a separação no KoraSync (desde 2026-09-06 nada imprime sozinho).');
        }

        // 2026-08-31: geração automática de etiqueta pro TikTok Shop via
        // Bling exige plano pago (R$200/mês) que o usuário decidiu não
        // contratar — envio desse canal agora é resolvido manualmente
        // direto no painel do TikTok. Esse botão consultando o Bling às
        // vezes encontra um rastreio que só existe porque o próprio usuário
        // já tratou o envio manual lá, e reimprime por cima aqui (pedido
        // #1132, mesmo dia — etiqueta duplicada sem necessidade). Bloqueado
        // até essa decisão mudar.
        if ($shipment->channel === MarketplaceAccount::CHANNEL_TIKTOK_SHOP) {
            return back()->with('error', 'TikTok Shop: etiqueta é tratada manualmente direto no painel do TikTok (geração automática via Bling exige plano pago). Esse botão fica desligado pra esse canal pra não duplicar etiqueta.');
        }

        // Venda do site (pedido do Lira 25/11/2026): a etiqueta não vem de marketplace, é comprada
        // pela loja no Melhor Envio. Se a compra falhou antes (ex.: sem saldo na carteira), o botão
        // tenta comprar de novo agora, em vez de só procurar uma etiqueta que ainda não existe.
        // Pedido que saiu pela J3 (rastreio dela no envio) nunca compra
        // etiqueta do Melhor Envio por cima: a cotação do checkout continua
        // gravada e seriam dois fretes pagos.
        if ($shipment->channel === Order::ORIGIN_STORE && blank($shipment->j3_tracking_number)) {
            $melhorEnvio = app(\App\Modules\Marketplace\Support\MelhorEnvioAutoShipping::class);
            $envio = $melhorEnvio->doPedido($order);
            if ($envio && ! $melhorEnvio->geradaPara($order)) {
                try {
                    $melhorEnvio->confirm($order);
                } catch (\Throwable $e) {
                    return back()->with('error', 'Melhor Envio recusou a compra da etiqueta: '.\Illuminate\Support\Str::limit($e->getMessage(), 200).' O sistema continua tentando sozinho.');
                }
            }
        }

        $ready = app(LabelFetchService::class)->attempt($shipment);

        if ($ready) {
            return back()->with('success', 'Etiqueta ficou pronta agora e está guardada — imprime quando a separação for concluída no KoraSync.');
        }

        if ($shipment->channel === Order::ORIGIN_STORE) {
            return back()->with('error', 'A etiqueta desta venda do site ainda não ficou pronta (Melhor Envio, Correios ou J3, conforme o envio do pedido). O sistema continua tentando sozinho a cada poucos minutos.');
        }

        $canal = [
            MarketplaceAccount::CHANNEL_SHOPEE => 'Shopee',
            MarketplaceAccount::CHANNEL_MERCADO_LIVRE => 'Mercado Livre',
        ][$shipment->channel] ?? ucfirst(str_replace('_', ' ', $shipment->channel));

        return back()->with('error', "A {$canal} ainda não liberou a etiqueta desse envio. Isso é decidido do lado do canal, não dá pra forçar — o sistema continua tentando sozinho automaticamente.");
    }

    /**
     * Pedido explícito 2026-08-21: reimprimir uma etiqueta já pronta direto
     * pelo navegador do admin, sem depender do KoraSync — feito no dia em
     * que o agente local ficou preso (job já visto antes fica pra sempre
     * marcado localmente, mesmo reaberto no servidor, ver
     * QueueEngine.SyncFromServerAsync no repo do KoraSync) e nenhum jeito
     * de reimprimir na hora existia. `inline` (não `attachment`, ver
     * InvoiceController::danfe()) — abre o PDF direto no visualizador do
     * navegador, pronto pra Ctrl+P, sem precisar baixar e abrir manual.
     * Serve o arquivo exatamente como está — não gera nada novo, não
     * consulta o canal (isso é o que checkLabel() acima já faz).
     */
    public function printLabel(Order $order, Request $request): HttpResponse
    {
        $order->loadMissing('channelShipment');
        $shipment = $order->channelShipment;

        abort_unless($shipment?->label_path && Storage::disk('local')->exists($shipment->label_path), 404, 'Etiqueta ainda não foi baixada pra este pedido.');

        $caminho = $shipment->label_path;

        // ?original=1 devolve as 2 folhas originais do canal, guardadas
        // junto quando a etiqueta combinada do Mercado Livre é usada (ver
        // LabelFetchService). Serve pra quando a combinada rasgar, borrar
        // ou o leitor recusar: reimprime o formato de sempre sem consultar
        // o canal de novo. Caminho por convenção, sufixo "-original".
        if ($request->boolean('original')) {
            $alternativo = preg_replace('/\.pdf$/', '-original.pdf', $caminho);

            if ($alternativo !== $caminho && Storage::disk('local')->exists($alternativo)) {
                $caminho = $alternativo;
            } elseif (str_ends_with((string) $shipment->raw_label_path, '.pdf') && Storage::disk('local')->exists($shipment->raw_label_path)) {
                // Melhor Envio (2026-11-14): a etiqueta como veio dele, sem o
                // logo da loja, fica no arquivo bruto do envio.
                $caminho = $shipment->raw_label_path;
            }
        }

        return response(Storage::disk('local')->get($caminho), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"etiqueta-pedido-{$order->id}.pdf\"",
        ]);
    }

    /**
     * Botão "Corrigir etiquetas de hoje" (Admin/Orders/Index) — pedido
     * explícito 2026-08-21, urgente: várias etiquetas de Mercado Livre e
     * Shopee do dia foram baixadas/marcadas como prontas ENQUANTO o layout
     * combinado ainda tinha bugs (versão deitada errada, depois desligada
     * de vez). checkLabel() (ver acima) não resolve isso sozinho — ele nem
     * tenta de novo quando o shipment já está STATUS_LABEL_READY/
     * _DOWNLOADED, então essas etiquetas ficavam presas com o PDF antigo
     * pra sempre. Este botão substitui o comando de tinker manual que seria
     * necessário: busca de novo no canal (idempotente, mesmo método que
     * checkLabel() usa) e REGRAVA label_path com o código corrigido, pra
     * TODOS os envios de Mercado Livre/Shopee com etiqueta pronta HOJE —
     * depois é só usar "Reimprimir etiqueta" em cada pedido normalmente.
     * Síncrono de propósito (mesmo racional de checkLabel()): usuário
     * precisa ver o resultado (quantos corrigiram, quantos falharam) na
     * hora, sem esperar fila.
     */
    public function fixTodaysLabels(): RedirectResponse
    {
        $shipments = ChannelShipment::query()
            ->whereIn('channel', [MarketplaceAccount::CHANNEL_MERCADO_LIVRE, MarketplaceAccount::CHANNEL_SHOPEE])
            ->whereIn('status', [ChannelShipment::STATUS_LABEL_READY, ChannelShipment::STATUS_LABEL_DOWNLOADED])
            ->whereDate('label_ready_at', today())
            ->with('order')
            ->get();

        if ($shipments->isEmpty()) {
            return back()->with('success', 'Nenhuma etiqueta de hoje pra corrigir — todas já estão com o layout atual, ou nenhuma foi gerada ainda hoje.');
        }

        $fixed = 0;
        $failed = [];

        foreach ($shipments as $shipment) {
            try {
                if (app(LabelFetchService::class)->attempt($shipment)) {
                    $fixed++;
                } else {
                    $failed[] = $shipment->order_id;
                }
            } catch (Throwable $exception) {
                Log::warning('admin.orders.fix_todays_labels_failed', [
                    'shipment_id' => $shipment->id,
                    'order_id' => $shipment->order_id,
                    'message' => $exception->getMessage(),
                ]);
                $failed[] = $shipment->order_id;
            }
        }

        $message = "{$fixed} etiqueta(s) corrigida(s) — já pode reimprimir cada pedido normalmente.";

        if ($failed !== []) {
            $message .= ' Falharam: pedido(s) #'.implode(', #', $failed).' (veja o log pra detalhe).';

            return back()->with('warning', $message);
        }

        return back()->with('success', $message);
    }

    /**
     * Extrato financeiro daquele pedido específico.
     *
     * Quando existe extrato importado do marketplace, ele é a fonte de verdade:
     * mostra subtotal anunciado, quanto o cliente pagou, descontos bancados pela
     * plataforma/vendedor, taxas, frete, recebido/a receber e lucro usando custo
     * cadastrado no KazaKora. Quando ainda não existe extrato (ex.: Amazon por
     * enquanto), cai para a visão parcial do pedido local + taxa real/manual se
     * ela existir, sem inventar valor liquidado.
     */
    /**
     * Tudo o que o pedido tem, para a tela de detalhe do admin (pedido do
     * Lira 2026-10-16: o detalhe é o ponto central de validação e
     * atendimento). Só dado que já existe no banco; o que não foi gravado
     * (ex.: parcelas do cartão) não aparece.
     *
     * @return array<string, mixed>
     */
    private function detalheCompleto(Order $order): array
    {
        $order->loadMissing(['payments', 'marketplaceClaims', 'correiosPrePostagens', 'ferrakoraCliente']);

        $envio = TipoDeEnvio::doPedido($order);
        $invoice = $order->invoice;
        $shipment = $order->channelShipment;
        $pre = $order->latestCorreiosPrePostagem;
        $cliente = $order->user ?? $order->ferrakoraCliente;
        $rastreio = $order->trackingCode();

        $devolucoes = $invoice?->chave_acesso
            ? Invoice::query()
                ->whereHas('order', fn ($query) => $query->where('origin', Order::ORIGIN_SALES_RETURN_INVOICE)->where('fiscal_referenced_nfe_key', $invoice->chave_acesso))
                ->orderBy('id')
                ->get(['id', 'numero', 'serie', 'status', 'valor_total', 'autorizada_em'])
                ->map(fn (Invoice $nota) => [
                    'id' => $nota->id,
                    'numero' => $nota->numero,
                    'serie' => $nota->serie,
                    'status' => $nota->status,
                    'valor_total' => $nota->valor_total,
                    'autorizada_em' => $nota->autorizada_em,
                ])
                ->values()
            : collect();

        $mercadoPago = Schema::hasTable('mercado_pago_pagamentos')
            ? \App\Modules\Financeiro\Models\MercadoPagoPagamento::query()
                ->where('order_id', $order->id)
                ->orderBy('data_criacao')
                ->get(['mp_payment_id', 'data_criacao', 'data_aprovacao', 'data_liberacao', 'status', 'status_detalhe', 'tipo_operacao', 'canal', 'meio_pagamento', 'valor', 'liquido', 'reembolsado'])
            : collect();

        $tentativasRecusadas = $order->origin === Order::ORIGIN_STORE && Schema::hasTable('pagamentos_recusados')
            ? PagamentoRecusado::query()->antesDoPedido($order)->limit(20)->get()
            : collect();

        $pack = $order->channel_pack_id
            ? Order::query()
                ->where('origin', $order->origin)
                ->where('channel_pack_id', $order->channel_pack_id)
                ->whereKeyNot($order->id)
                ->orderBy('id')
                ->get(['id', 'external_order_id', 'status', 'total'])
            : collect();

        return [
            'cliente' => [
                'nome' => $cliente?->name ?? $order->shipping_name,
                'documento' => $order->buyer_document ?: $cliente?->cpf,
                'inscricao_estadual' => $order->buyer_state_registration,
                'email' => $order->shipping_email ?: $cliente?->email,
                'telefone' => $order->shipping_phone ?: $cliente?->phone,
                'whatsapp' => $order->shipping_whatsapp,
                // Resposta aos botões da confirmação do pedido no WhatsApp.
                'whatsapp_confirmacao' => $order->whatsapp_confirmacao,
                'whatsapp_confirmacao_em' => $order->whatsapp_confirmacao_em?->format('d/m/Y H:i'),
                // Botão "Não Recebi" do aviso de pedido entregue.
                'whatsapp_nao_recebi_em' => $order->whatsapp_nao_recebi_em?->format('d/m/Y H:i'),
                'apelido_no_canal' => $order->channel_buyer_nickname,
                'conta' => $order->user ? 'KazaKora' : ($order->ferrakoraCliente ? 'FerraKora' : null),
            ],
            'endereco' => [
                'destinatario' => $order->shipping_recipient_name ?: $order->shipping_name,
                'rua' => $order->shipping_street,
                'numero' => $order->shipping_number,
                'complemento' => $order->shipping_complement,
                'bairro' => $order->shipping_neighborhood,
                'cidade' => $order->shipping_city,
                'uf' => $order->shipping_state,
                'cep' => $order->shipping_zip,
            ],
            // O que a cliente digitou, quando o endereço foi alterado depois (2026-11-17).
            'endereco_digitado' => $order->endereco_digitado,
            'amostra_em' => $order->amostra_em,
            'canal' => [
                'origin' => $order->origin,
                'site' => Order::ROTULOS_SITE[$order->site_origem] ?? null,
                'numero' => $order->numero,
                'pedido_no_canal' => $order->external_order_id,
                'pack' => $order->channel_pack_id,
                'pedidos_do_pack' => $pack,
                'criado_em' => $order->created_at,
                'atualizado_em' => $order->updated_at,
                'embalado_em' => $order->packed_at,
                'pronto_para_coleta_em' => $order->ready_for_pickup_at,
                'coletado_em' => $order->collected_at,
                'em_disputa_desde' => $order->disputed_at,
            ],
            'itens' => $order->items->map(fn ($item) => [
                'id' => $item->id,
                'nome' => $item->product_name,
                'sku' => $item->product?->sku,
                'variacao' => $item->product?->variation,
                'anuncio_no_canal' => $item->external_item_id,
                'variacao_no_canal' => $item->external_model_id,
                'quantidade' => (int) $item->quantity,
                'preco' => (float) $item->product_price,
                'subtotal' => (float) $item->subtotal,
                'tipo' => $item->item_type,
                // "Compre 1, o 2º sai por R$ X" (LeveDois, 27/11/2026): registro da 2ª unidade.
                'leve2' => $item->leve2_unidades ? [
                    'unidades' => (int) $item->leve2_unidades,
                    'preco_normal' => (float) $item->leve2_preco_normal,
                    'preco' => (float) $item->leve2_preco,
                    'desconto' => (float) $item->leve2_desconto,
                ] : null,
            ])->values(),
            'valores' => [
                'subtotal' => (float) $order->subtotal,
                // Pedido do site com frete embutido: parte do subtotal que era
                // frete (null antes de 22/10 e nos marketplaces). Com TURBO,
                // shipping_cost é só o que o cliente pagou a mais pelo SEDEX.
                'frete_embutido' => $order->frete_embutido_amount !== null ? (float) $order->frete_embutido_amount : null,
                'turbo' => $order->shipping_carrier_name === FreteEmbutido::TURBO,
                'frete' => (float) $order->shipping_cost,
                // Quanto a loja paga de frete (2026-11-14): frete grátis para o cliente tem custo para a loja.
                'frete_custo' => CustoDoFrete::doPedido($order),
                // Etiqueta do Melhor Envio guardada como veio dele (2026-11-14): botão "Etiqueta original".
                'etiqueta_original' => $order->origin === Order::ORIGIN_STORE
                    && $order->melhorEnvioEnvio !== null
                    && str_ends_with((string) $order->channelShipment?->raw_label_path, '.pdf'),
                'cupom' => $order->coupon_code,
                // discount_amount já soma Pix e desconto da plataforma (mesma
                // conta da área do cliente, CheckoutController::showOrder).
                'desconto_cupom' => round((float) $order->discount_amount - (float) $order->pix_discount_amount - (float) $order->desconto_plataforma_amount, 2),
                'desconto_pix' => (float) $order->pix_discount_amount,
                'desconto_plataforma' => (float) $order->desconto_plataforma_amount,
                'desconto_total' => (float) $order->discount_amount,
                'total' => (float) $order->total,
            ],
            // Resumo para bater o olho: pago, aguardando ou Pix gerado e não
            // pago que cancelou por prazo vencido (2026-10-20).
            'situacao_pagamento' => SituacaoDoPagamento::doPedido($order),
            'pagamentos' => $order->payments->sortBy('id')->map(fn ($pagamento) => [
                'id' => $pagamento->id,
                'provedor' => $pagamento->provider,
                'meio' => $pagamento->method_type,
                'status' => $pagamento->status,
                'valor' => (float) $pagamento->amount,
                'transacao' => $pagamento->mercadopago_payment_id ?? $pagamento->stripe_payment_intent_id,
                'pedido_no_provedor' => $pagamento->mercadopago_order_id,
                'boleto_url' => \App\Modules\Checkout\Support\BoletoComMarca::url($pagamento),
                'expira_em' => $pagamento->expira_em,
                'motivo_recusa' => $pagamento->motivo_recusa,
                'motivo_recusa_texto' => MotivoRecusaMercadoPago::texto($pagamento->motivo_recusa),
                'criado_em' => $pagamento->created_at,
                'atualizado_em' => $pagamento->updated_at,
            ])->values(),
            // Cartão recusado na hora de pagar desfaz o pedido; as tentativas
            // do mesmo cliente nas 24 h antes deste pedido aparecem aqui.
            'tentativas_recusadas' => $tentativasRecusadas->map(fn (PagamentoRecusado $tentativa) => [
                'id' => $tentativa->id,
                'meio' => $tentativa->metodo,
                'valor' => (float) $tentativa->valor,
                'motivo_recusa' => $tentativa->motivo_recusa,
                'motivo_recusa_texto' => MotivoRecusaMercadoPago::texto($tentativa->motivo_recusa) ?? 'Motivo não informado pelo Mercado Pago',
                'transacao' => $tentativa->mercadopago_payment_id,
                'pedido_no_provedor' => $tentativa->mercadopago_order_id,
                'em' => $tentativa->created_at,
            ])->values(),
            'mercado_pago' => $mercadoPago->map(fn ($mp) => [
                'transacao' => $mp->mp_payment_id,
                'status' => $mp->status,
                'status_detalhe' => $mp->status_detalhe,
                'tipo_operacao' => $mp->tipo_operacao,
                'meio' => $mp->meio_pagamento,
                'valor' => (float) $mp->valor,
                'liquido' => (float) $mp->liquido,
                'reembolsado' => (float) $mp->reembolsado,
                'criado_em' => $mp->data_criacao,
                'aprovado_em' => $mp->data_aprovacao,
                'liberado_em' => $mp->data_liberacao,
            ])->values(),
            'nota' => $invoice ? [
                'id' => $invoice->id,
                'status' => $invoice->status,
                'numero' => $invoice->numero,
                'serie' => $invoice->serie,
                'chave' => $invoice->chave_acesso,
                'valor_total' => $invoice->valor_total,
                'protocolo' => $invoice->protocolo_autorizacao,
                'autorizada_em' => $invoice->autorizada_em,
                'motivo_rejeicao' => $invoice->motivo_rejeicao,
                'cancelada_em' => $invoice->cancelada_em,
                'motivo_cancelamento' => $invoice->motivo_cancelamento,
                'tem_danfe' => (bool) $invoice->danfe_path,
                'tem_xml' => (bool) $invoice->xml_path,
            ] : null,
            'devolucao' => [
                'estornado_em' => $order->estornado_em,
                'estorno_origem' => $order->estorno_origem,
                'estoque_devolvido_em' => $order->stock_restored_at,
                'notas_de_devolucao' => $devolucoes,
                'reclamacoes' => $order->marketplaceClaims->map(fn ($claim) => [
                    'id' => $claim->id,
                    'numero' => $claim->external_claim_id,
                    'tipo' => $claim->type,
                    'etapa' => $claim->stage,
                    'status' => $claim->status,
                    'resolucao' => $claim->resolution,
                    'aberta_em' => $claim->claim_created_at,
                    'atualizada_em' => $claim->claim_updated_at,
                ])->values(),
                'devolvido_pelo_canal_em' => $shipment?->channel_returned_at,
                'resolucao' => $shipment?->return_resolution,
                'resolvida_em' => $shipment?->return_resolved_at,
                'observacao' => $shipment?->return_note,
            ],
            // Data que o cliente viu no checkout (pedido do Lira 11/12/2026).
            'entrega_prometida' => \App\Modules\Checkout\Support\EntregaPrometida::paraTela($order),
            'envio' => [
                'tipo' => $envio['tipo'],
                'label' => $envio['label'],
                'curto' => $envio['curto'],
                'transportadora' => $order->shipping_carrier_name,
                'servico' => $pre?->service_label,
                'metodo_no_canal' => $shipment?->shipping_method,
                'rastreio' => $rastreio,
                'rastreio_url' => \App\Support\LinkRastreio::url($rastreio),
                'rastreio_cliente_url' => route('rastreio.ver', $order->trackingRef()),
                'canal' => $shipment ? [
                    'id_no_canal' => $shipment->external_shipment_id,
                    'status' => $shipment->status,
                    'status_no_canal' => $shipment->channel_status,
                    'substatus_no_canal' => $shipment->channel_substatus,
                    'confirmado_em' => $shipment->confirmed_at,
                    'etiqueta_pronta_em' => $shipment->label_ready_at,
                    'agendado_para' => $shipment->scheduled_for,
                    'entrega_prometida' => $shipment->promised_delivery_on,
                    'enviado_em' => $shipment->channel_shipped_at,
                    'primeira_tentativa_em' => $shipment->channel_first_visit_at,
                    'entregue_em' => $shipment->channel_delivered_at,
                    'nao_entregue_em' => $shipment->channel_not_delivered_at,
                    'cancelado_em' => $shipment->channel_cancelled_at,
                    'consultado_em' => $shipment->channel_status_checked_at,
                ] : null,
                'pre_postagens' => $order->correiosPrePostagens->map(fn ($item) => [
                    'id' => $item->id,
                    'devolucao' => (bool) $item->devolucao,
                    'status' => $item->status,
                    'servico' => $item->service_label,
                    'codigo_servico' => $item->service_code,
                    'codigo_objeto' => $item->codigo_objeto,
                    'id_correios' => $item->correios_id,
                    'qr_payload' => $item->qr_payload,
                    'valor_postagem' => $item->postage_price !== null ? (float) $item->postage_price : null,
                    'peso_gramas' => $item->weight_grams,
                    'formato' => $item->dimension_format,
                    'altura' => $item->dimension_height,
                    'largura' => $item->dimension_width,
                    'comprimento' => $item->dimension_length,
                    'diametro' => $item->dimension_diameter,
                    'erro' => $item->error_message,
                    'criada_em' => $item->created_at,
                ])->values(),
            ],
        ];
    }

    private function operationStatement(Order $order): array
    {
        $cost = DB::table('order_items as oi')
            ->leftJoin('products as p', 'p.id', '=', 'oi.product_id')
            ->where('oi.order_id', $order->id)
            ->selectRaw('COALESCE(SUM(COALESCE(oi.quantity * p.cost_price, oi.manual_cost_price, 0)), 0) as product_cost,
                SUM(CASE WHEN oi.id IS NOT NULL AND COALESCE(oi.manual_cost_price, p.cost_price) IS NULL THEN 1 ELSE 0 END) as cost_missing_items')
            ->first();

        $productCost = round((float) ($cost?->product_cost ?? 0), 2);
        $costMissingItems = (int) ($cost?->cost_missing_items ?? 0);

        $rows = collect();

        if ($order->external_order_id && Schema::hasTable('marketplace_settlement_details')) {
            $rows = DB::table('marketplace_settlement_details')
                ->where('channel', $order->origin)
                ->where('external_order_id', $order->external_order_id)
                ->where('transaction_type', 'Pedido')
                ->orderBy('external_sku_id')
                ->get();
        }

        if ($rows->isNotEmpty()) {
            $payout = round((float) $rows->sum('payout_amount'), 2);
            $productNetSales = round((float) $rows->sum('product_net_sales'), 2);

            return [
                'source' => 'settlement',
                'sourceLabel' => 'Extrato real do marketplace',
                'hasSettlement' => true,
                'isComplete' => $costMissingItems === 0,
                'summary' => [
                    'orderSubtotal' => round((float) $order->subtotal, 2),
                    'orderTotal' => round((float) $order->total, 2),
                    'advertisedSubtotal' => round((float) $rows->sum('item_subtotal_before_discounts'), 2),
                    'customerPayment' => round((float) $rows->sum('customer_payment'), 2),
                    'productNetSales' => $productNetSales,
                    'payoutAmount' => $payout,
                    'paidPayoutAmount' => round((float) $rows->where('status', 'Pagos')->sum('payout_amount'), 2),
                    'pendingPayoutAmount' => round((float) $rows->where('status', '<>', 'Pagos')->sum('payout_amount'), 2),
                    'sellerDiscounts' => round(abs((float) $rows->sum('seller_discounts')), 2),
                    'platformProductDiscounts' => round(abs((float) $rows->sum('platform_product_discounts')), 2),
                    'platformCouponDiscounts' => round(abs((float) $rows->sum('platform_coupon_discounts')), 2),
                    'platformShippingDiscounts' => round(abs((float) $rows->sum('platform_shipping_discounts')), 2),
                    'netShippingImpact' => round((float) $rows->sum('net_shipping_cost'), 2),
                    'platformFeesTaxes' => round(abs((float) $rows->sum('platform_fees_taxes')), 2),
                    'affiliateCommissions' => round(abs((float) $rows->sum('affiliate_commissions')), 2),
                    'gmvMaxAdFee' => round(abs((float) $rows->sum('gmv_max_ad_fee')), 2),
                    'productCost' => $productCost,
                    'costMissingItems' => $costMissingItems,
                    'grossProfitKnown' => round($productNetSales - $productCost, 2),
                    'netProfitKnown' => round($payout - $productCost, 2),
                ],
                'lines' => $rows->map(fn ($row) => [
                    'skuId' => $row->external_sku_id,
                    'skuName' => $row->sku_name,
                    'productName' => $row->product_name,
                    'quantity' => (int) $row->quantity,
                    'advertisedSubtotal' => round((float) $row->item_subtotal_before_discounts, 2),
                    'customerPayment' => round((float) $row->customer_payment, 2),
                    'productNetSales' => round((float) $row->product_net_sales, 2),
                    'payoutAmount' => round((float) $row->payout_amount, 2),
                    'status' => $row->status,
                ])->values()->all(),
            ];
        }

        $fee = DB::table('order_channel_fees')
            ->where('order_id', $order->id)
            ->where('channel', $order->origin)
            ->first();

        $gross = round((float) ($fee?->gross_amount ?? $order->subtotal), 2);
        $feeAmount = $fee ? round(abs((float) $fee->fee_amount), 2) : null;
        $payout = $feeAmount === null ? null : round($gross - $feeAmount, 2);

        return [
            'source' => $fee ? 'channel_fee' : 'local_order',
            'sourceLabel' => $fee ? 'Pedido local + taxa do canal' : 'Pedido local sem extrato importado',
            'hasSettlement' => false,
            'isComplete' => $fee !== null && $costMissingItems === 0,
            'summary' => [
                'orderSubtotal' => round((float) $order->subtotal, 2),
                'orderTotal' => round((float) $order->total, 2),
                'advertisedSubtotal' => round((float) $order->subtotal, 2),
                'customerPayment' => round((float) $order->total, 2),
                'productNetSales' => $gross,
                'payoutAmount' => $payout,
                'paidPayoutAmount' => null,
                'pendingPayoutAmount' => null,
                'sellerDiscounts' => round(abs((float) $order->discount_amount), 2),
                'platformProductDiscounts' => 0.0,
                'platformCouponDiscounts' => 0.0,
                'platformShippingDiscounts' => 0.0,
                'netShippingImpact' => 0.0,
                'platformFeesTaxes' => $feeAmount,
                'affiliateCommissions' => 0.0,
                'gmvMaxAdFee' => 0.0,
                'productCost' => $productCost,
                'costMissingItems' => $costMissingItems,
                'grossProfitKnown' => round($gross - $productCost, 2),
                'netProfitKnown' => $payout === null ? null : round($payout - $productCost, 2),
            ],
            'lines' => [],
        ];
    }

    /** Vídeo da embalagem: toca no navegador (com Range) ou baixa com ?baixar=1. */
    public function packingVideo(Request $request, Order $order, \App\Modules\Checkout\Models\OrderPackingVideo $packingVideo): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        abort_unless($packingVideo->order_id === $order->id, 404);
        $disco = \Illuminate\Support\Facades\Storage::disk('local');
        abort_unless($disco->exists($packingVideo->path), 404, 'Vídeo não encontrado (pode ter passado dos 90 dias).');

        $nome = "embalagem-pedido-{$order->id}.".pathinfo($packingVideo->path, PATHINFO_EXTENSION);

        return $request->boolean('baixar')
            ? response()->download($disco->path($packingVideo->path), $nome)
            : response()->file($disco->path($packingVideo->path), ['Content-Type' => str_ends_with($packingVideo->path, '.mp4') ? 'video/mp4' : 'video/webm']);
    }
}
