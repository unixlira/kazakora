<?php

namespace App\Modules\Marketplace\Drivers;

use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\MarketplaceSkuAlias;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Modules\Marketplace\Support\LabelProcessingService;
use App\Modules\Marketplace\Support\MagaluEstoqueSync;
use App\Services\Magalu\Exceptions\MagaluException;
use App\Services\Magalu\MagaluClient;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Magalu pela API direta (16/12/2026): os pedidos não chegavam pelo Bling.
 * Docs: https://developers.magalu.com/docs/apis/orders/overview
 *
 * - Pedido: a unidade de trabalho na Magalu é a ENTREGA (delivery). O
 *   número do pedido (order.code, o "LU-..." do portal sem o "LU-") vira
 *   external_order_id; o id da entrega vira external_shipment_id.
 * - Nota: emitida por nós (GenerateInvoiceJob), enviada à Magalu em
 *   POST /seller/v1/deliveries/{id}/invoices com o XML autorizado.
 * - Etiqueta: Magalu Entregas (Agência Magalu), POST
 *   /seller/v1/logistics/shipping-labels em PDF. Só sai depois da nota.
 */
class MagaluDriver extends AbstractMarketplaceDriver
{
    public function __construct(private readonly MagaluClient $client) {}

    public function channel(): string
    {
        return MarketplaceAccount::CHANNEL_MAGALU;
    }

    public function publishProduct(Product $product, ProductChannelListing $listing): string
    {
        throw new RuntimeException('Publicação de produto na Magalu ainda não implementada.');
    }

    /** Estoque real do KZ no SKU do anúncio (MagaluEstoqueSync). */
    public function updateStock(Product $product, ProductChannelListing $listing): void
    {
        $this->ensureConfigured();

        if (! $listing->external_id) {
            throw new RuntimeException('Anúncio Magalu sem SKU para atualizar estoque.');
        }

        app(MagaluEstoqueSync::class)->enviar($listing->external_id, max(0, (int) $product->stock));
    }

    public function unpublishProduct(ProductChannelListing $listing): void
    {
        throw new RuntimeException('Despublicação na Magalu ainda não implementada.');
    }

    /** SKU do anúncio igual ao SKU do catálogo (sem diferenciar caixa/espaço). */
    public function autoImportProduct(string $externalId, int $quantitySold = 0, ?string $externalModelId = null): ?Product
    {
        $listing = ProductChannelListing::query()->where('channel', $this->channel())->where('external_id', $externalId)->first();

        if ($listing) {
            return $listing->product;
        }

        // SKU de variação cadastrado à parte (ex.: TUYA-INTER-B-3 -> #200).
        if ($alias = MarketplaceSkuAlias::produto($this->channel(), $externalId)) {
            return $alias;
        }

        $product = Product::query()->whereRaw('UPPER(TRIM(sku)) = ?', [mb_strtoupper(trim($externalId))])->first();

        if (! $product) {
            return null;
        }

        try {
            ProductChannelListing::query()->firstOrCreate(
                ['channel' => $this->channel(), 'external_id' => $externalId],
                ['product_id' => $product->id, 'is_enabled' => true, 'status' => ProductChannelListing::STATUS_PUBLISHED, 'last_synced_at' => now()],
            );
        } catch (UniqueConstraintViolationException) {
        }

        return $product;
    }

    /** $externalOrderId: número do pedido (com ou sem "LU-") ou o id da entrega. */
    public function importOrder(string $externalOrderId): array
    {
        $this->ensureConfigured();

        $entrega = $this->entrega($externalOrderId);
        $codigo = (string) ($entrega['order']['code'] ?? $entrega['code'] ?? '');
        $pedido = null;

        try {
            $pedido = $codigo !== '' ? ($this->client->get('/seller/v1/orders', ['code' => $codigo])['results'][0] ?? null) : null;
        } catch (Throwable $exception) {
            Log::warning('magalu.pedido_sem_comissao', ['code' => $codigo, 'message' => $exception->getMessage()]);
        }

        return self::normalizar($entrega, $pedido);
    }

    /**
     * Comissão e tarifa da Magalu para a auditoria (order_channel_fees).
     *
     * Conferido em 16/12/2026 (#5919 e #5920): a comissão do pedido é a da
     * entrega + R$ 5,00 — a tarifa fixa por venda. Com mais de uma entrega
     * no pedido não dá para dividir a tarifa, então só a comissão da entrega.
     * O repasse real não vem na API de pedidos: fica nulo.
     *
     * @return array{0: float, 1: array<string, mixed>}|null
     */
    private static function taxas(array $e, ?array $pedido, callable $valor): ?array
    {
        if (! isset($e['amounts']['commission'])) {
            return null;
        }

        $comissao = $valor($e['amounts']['commission']);
        $umaEntrega = $pedido && count($pedido['deliveries'] ?? []) === 1;
        $total = $umaEntrega && isset($pedido['amounts']['commission']) ? max($comissao, $valor($pedido['amounts']['commission'])) : $comissao;

        return [$total, [
            'commission_fee' => $comissao,
            'service_fee' => round($total - $comissao, 2),
            'shipping_fee' => 0.0,
            'seller_discount' => $valor($e['amounts']['discount'] ?? null),
            'platform_discount' => 0.0,
            'payout_amount' => null,
            'breakdown' => array_filter([
                'comissao_entrega' => $comissao,
                'tarifa_fixa' => round($total - $comissao, 2),
                'imposto_informado' => $valor($e['amounts']['tax'] ?? null),
            ], fn ($v) => $v != 0),
        ]];
    }

    /**
     * @param  array<string, mixed>  $e  entrega da API (GET /seller/v1/deliveries)
     * @return array<string, mixed>
     */
    public static function normalizar(array $e, ?array $pedido = null): array
    {
        $valor = fn (?array $v) => $v ? round(((int) ($v['total'] ?? $v['value'] ?? 0)) / max(1, (int) ($v['normalizer'] ?? 100)), 2) : 0.0;
        $destino = $e['shipping']['recipient'] ?? [];
        $end = $destino['address'] ?? [];
        $items = [];
        $subtotal = 0.0;

        foreach ($e['items'] ?? [] as $item) {
            $qtd = (int) ($item['quantity'] ?? 0);
            $sku = (string) ($item['info']['sku'] ?? '');

            if ($sku === '' || $qtd < 1) {
                continue;
            }

            $unit = $valor($item['unit_price'] ?? null);
            $subtotal += $unit * $qtd;
            $items[] = ['external_id' => $sku, 'external_name' => $item['info']['name'] ?? null, 'quantity' => $qtd, 'unit_price' => $unit];
        }

        $complemento = trim(implode(' - ', array_filter([$end['complement'] ?? null, isset($end['reference']) ? 'Ref: '.$end['reference'] : null])));

        return [
            'external_order_id' => (string) ($e['order']['code'] ?? $e['code']),
            'status' => self::mapOrderStatus((string) ($e['status'] ?? '')),
            'subtotal' => round($subtotal, 2),
            'shipping_cost' => $valor($e['amounts']['freight'] ?? null),
            'discount_amount' => $valor($e['amounts']['discount'] ?? null),
            'total' => $valor($e['amounts'] ?? null),
            'buyer_name' => $destino['name'] ?? 'Comprador Magalu',
            'buyer_document' => preg_replace('/\D/', '', (string) ($destino['document_number'] ?? '')) ?: null,
            'buyer_email' => null,
            'buyer_phone' => null,
            'shipping_zip' => preg_replace('/\D/', '', (string) ($end['zipcode'] ?? '')) ?: '00000000',
            'shipping_street' => $end['street'] ?? 'Não informado',
            'shipping_number' => $end['number'] ?? 'S/N',
            'shipping_complement' => $complemento !== '' ? mb_substr($complemento, 0, 120) : null,
            'shipping_neighborhood' => $end['district'] ?? 'Não informado',
            'shipping_city' => $end['city'] ?? 'Não informado',
            // A Magalu manda a UF como o cliente digitou ("Rs"); a NF-e só aceita "RS".
            'shipping_state' => mb_strtoupper(trim((string) ($end['state'] ?? ''))) ?: 'SP',
            'external_shipment_id' => (string) $e['id'],
            'placed_at' => isset($e['purchased_at']) ? Carbon::parse($e['purchased_at'])->setTimezone(config('app.timezone')) : null,
            'items' => $items,
            ...(($taxas = self::taxas($e, $pedido, $valor)) ? ['marketplace_fee' => $taxas[0], 'marketplace_fee_breakdown' => $taxas[1]] : []),
        ];
    }

    /** Status da entrega na Magalu. */
    public static function mapOrderStatus(string $status): string
    {
        return match ($status) {
            'approved', 'invoiced' => Order::STATUS_PAID,
            'shipped' => Order::STATUS_SHIPPED,
            'delivered', 'finished' => Order::STATUS_COMPLETED,
            'cancelled', 'canceled' => Order::STATUS_CANCELLED,
            default => Order::STATUS_AWAITING_PAYMENT,
        };
    }

    /** NF-e autorizada (nossa) vai para a entrega na Magalu. */
    public function submitInvoice(Order $order, Invoice $invoice): array
    {
        $this->ensureConfigured();

        if (! $invoice->xml_path || ! Storage::disk('local')->exists($invoice->xml_path)) {
            throw new RuntimeException("Pedido #{$order->id}: XML autorizado da NF-e não encontrado para enviar à Magalu.");
        }

        $xml = Storage::disk('local')->get($invoice->xml_path);
        $entrega = $this->entrega($this->deliveryId($order));

        $jaLa = collect($entrega['invoices'] ?? [])->firstWhere('key', $invoice->chave_acesso);

        if ($jaLa && ($jaLa['status'] ?? '') !== 'invalid') {
            return ['status' => 'sent', 'external_reference' => $invoice->chave_acesso, 'response' => ['info' => 'NF-e já está na Magalu ('.($jaLa['status'] ?? '?').').']];
        }

        preg_match('#<emit>.*?<CNPJ>(\d{14})</CNPJ>#s', $xml, $cnpj);
        preg_match('#<vNF>([\d.]+)</vNF>#', $xml, $vnf);

        $resposta = $this->client->post('/seller/v1/deliveries/'.$entrega['id'].'/invoices', [
            'amount' => (int) round(((float) ($vnf[1] ?? $order->total)) * 100),
            'channel' => ['id' => $entrega['order']['channel']['id'] ?? 'Magalu-Mktplace', 'extras' => (object) []],
            'issued_at' => ($invoice->autorizada_em ?? now())->format('Y-m-d\TH:i:s'),
            'issuer' => $cnpj[1] ?? preg_replace('/\D/', '', (string) config('loja.empresa.cnpj')),
            'key' => $invoice->chave_acesso,
            'xml' => $xml,
        ]);

        if (($resposta['status'] ?? null) === 'invalid') {
            return ['status' => 'error', 'external_reference' => $invoice->chave_acesso, 'response' => ['error' => 'A Magalu marcou a NF-e como inválida.'] + $resposta];
        }

        return ['status' => 'sent', 'external_reference' => $invoice->chave_acesso, 'response' => $resposta];
    }

    /** Magalu Entregas: a etiqueta gera o rastreio. Sem nota ainda, fica pendente. */
    public function confirmShipping(Order $order): array
    {
        $this->ensureConfigured();

        $etiqueta = $this->gerarEtiqueta($order);

        return [
            'external_shipment_id' => $etiqueta['delivery_id'] ?? null,
            'tracking_code' => $etiqueta['tracking'] ?? null,
            'shipping_method' => 'Magalu Entregas (Agência Magalu)',
            'status' => $etiqueta ? 'confirmed' : 'pending',
        ];
    }

    public function fetchLabel(Order $order): array
    {
        $etiqueta = $this->gerarEtiqueta($order);

        if (! $etiqueta) {
            return ['ready' => false, 'contents' => null, 'content_type' => null];
        }

        $pdf = Http::timeout(30)->get($etiqueta['url']);

        if (! $pdf->successful()) {
            return ['ready' => false, 'contents' => null, 'content_type' => null];
        }

        // A4 com a etiqueta no canto + DANFE na 2ª folha: na térmica vai só o quadro 10x15.
        return [
            'ready' => true,
            'contents' => app(LabelProcessingService::class)->recortarEtiquetaMagaluA4($pdf->body()),
            'original' => $pdf->body(),
            'content_type' => 'application/pdf',
        ];
    }

    /**
     * @return array{url: string, tracking: ?string, delivery_id: string}|null null = Magalu ainda não libera (falta a nota)
     */
    private function gerarEtiqueta(Order $order): ?array
    {
        $deliveryId = $this->deliveryId($order);
        // O canal da etiqueta é o UUID que só vem na consulta da entrega pelo
        // id (a listagem traz "Magalu-Mktplace", que dá DELIVERY_NOT_FOUND).
        $canal = $this->client->get('/seller/v1/deliveries/'.$deliveryId)['order']['channel']['id'] ?? 'Magalu-Mktplace';

        try {
            $resposta = $this->client->post('/seller/v1/logistics/shipping-labels', [
                'channel' => ['id' => $canal, 'extras' => (object) []],
                'deliveries' => [['id' => $deliveryId]],
                'label' => ['format' => 'pdf', 'type' => 'full'],
            ]);
        } catch (MagaluException $exception) {
            if (in_array($exception->getCode(), [400, 404, 409, 422], true)) {
                return null;
            }

            throw $exception;
        }

        $url = $resposta['label']['signed_url'] ?? null;

        return $url ? ['url' => $url, 'tracking' => $resposta['deliveries'][0]['tracking']['code'] ?? null, 'delivery_id' => $deliveryId] : null;
    }

    /** Id da entrega na Magalu: o gravado no envio do pedido ou, sem ele, achado pelo número. */
    private function deliveryId(Order $order): string
    {
        $gravado = ChannelShipment::query()->where('order_id', $order->id)->whereNotNull('external_shipment_id')->latest('id')->value('external_shipment_id');

        if ($gravado && preg_match('/^[0-9a-f-]{36}$/i', $gravado)) {
            return $gravado;
        }

        return (string) $this->entrega((string) $order->external_order_id)['id'];
    }

    /** Entrega pelo id, pelo número do pedido ou pelo "LU-...". */
    public function entrega(string $ref): array
    {
        $ref = preg_replace('/^LU-/i', '', trim($ref));

        if (preg_match('/^[0-9a-f-]{36}$/i', $ref)) {
            return $this->client->get('/seller/v1/deliveries/'.$ref);
        }

        foreach ($this->entregasRecentes() as $e) {
            if ((string) ($e['order']['code'] ?? '') === $ref || preg_replace('/-\d+$/', '', preg_replace('/^LU-/i', '', (string) ($e['code'] ?? ''))) === $ref) {
                // A listagem não traz a comissão nem o canal da etiqueta: o detalhe traz.
                return isset($e['id']) ? $this->client->get('/seller/v1/deliveries/'.$e['id']) : $e;
            }
        }

        throw new RuntimeException("Pedido {$ref} não encontrado na Magalu.");
    }

    /** @return array<int, array<string, mixed>> */
    public function entregasRecentes(int $paginas = 4): array
    {
        return Cache::remember('magalu.entregas_recentes', now()->addMinute(), function () use ($paginas) {
            $todas = [];

            for ($p = 0; $p < $paginas; $p++) {
                $r = $this->client->get('/seller/v1/deliveries', ['_limit' => 50, '_offset' => $p * 50, '_sort' => 'purchased_at:desc']);
                $lote = $r['results'] ?? [];
                $todas = array_merge($todas, $lote);

                if (count($lote) < 50) {
                    break;
                }
            }

            return $todas;
        });
    }
}
