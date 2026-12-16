<?php

namespace App\Modules\Marketplace\Drivers;

use App\Modules\Catalog\Support\ComposicaoKit;
use App\Modules\Marketplace\Support\VariacaoDoItem;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Fiscal\Models\Invoice;
use App\Modules\Marketplace\Models\ChannelShipment;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Modules\Marketplace\Support\CorreiosAutoShipping;
use App\Modules\Marketplace\Support\CorreiosLabelPdf;
use App\Modules\Marketplace\Support\EtiquetaMelhorEnvioComMarca;
use App\Modules\Marketplace\Support\EtiquetaOcr;
use App\Modules\Admin\Support\AlertasAdmin;
use App\Modules\Marketplace\Support\FreteMaisBarato;
use App\Modules\Marketplace\Support\J3FlexLabel;
use App\Modules\Marketplace\Support\LabelProcessingService;
use App\Modules\Marketplace\Support\MelhorEnvioAutoShipping;
use App\Modules\Marketplace\Support\PackageDataResolver;
use App\Support\FreteProvedor;
use App\Support\SiteAtual;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Envio dos pedidos do SITE (origin=loja): a mesma pré-postagem automática
 * dos Correios da Amazon (CorreiosAutoShipping), com a chave da NF-e.
 *
 * ACHADO REAL 2026-10-17 (#3205, primeiro pedido pago do site): a nota saiu,
 * mas nada gerava etiqueta — não havia envio nem PrintJob, e o KoraSync
 * ficava esperando pra sempre. Agora a nota autorizada dispara
 * ConfirmChannelShippingJob (ver GenerateInvoiceJob) e o pedido segue o
 * caminho de qualquer canal: ChannelShipment → CheckShipmentLabelJob →
 * LabelFetchService → fila do KoraSync.
 *
 * J3 (decisão do Lira em 11/12/2026): pedido da KazaKora com entrega na
 * cidade de São Paulo/SP e CEP atendido pela J3 sai pela J3, com a etiqueta
 * dela, em vez do Melhor Envio/Correios. FerraKora e Beauty Kora não. Ver
 * J3FlexLabel::atendeSite().
 *
 * Melhor Envio (2026-11-03): com o Melhor Envio conectado em Logística
 * (App\Support\FreteProvedor), o pedido da KazaKora fora da J3 sai com a
 * etiqueta do Melhor Envio (MelhorEnvioAutoShipping) em vez da pré-postagem
 * dos Correios. Pedido que já tem uma das duas continua nela (nunca dois
 * fretes pagos). FerraKora e Beauty Kora seguem nos Correios.
 *
 * Só ENVIO: o site não é marketplace. Fica fora de
 * MarketplaceDriverManager::channels() (publicar produto, importar pedido,
 * avaliações), e o resto do contrato lança.
 */
class LojaShippingDriver implements MarketplaceChannelDriver
{
    public const METODO_J3 = 'J3 Flex';

    /** Limites de caixa dos Correios (PAC/SEDEX), em cm. */
    public const CORREIOS_MAIOR_LADO_CM = 100;

    public const CORREIOS_SOMA_LADOS_CM = 200;

    public function channel(): string
    {
        return Order::ORIGIN_STORE;
    }

    public function isConfigured(): bool
    {
        return true;
    }

    public function confirmShipping(Order $order): array
    {
        // Checkout pagamento primeiro (V2, 15/12/2026): sem endereço não cria
        // pedido na J3, pré-postagem nos Correios nem etiqueta no Melhor Envio.
        if ($order->aguardandoDadosDeEntrega()) {
            throw new \RuntimeException("Pedido #{$order->id} aguardando os dados de entrega do cliente: a etiqueta sai quando o endereço for preenchido.");
        }

        $j3 = app(J3FlexLabel::class);

        // Já está na J3 (tentativa anterior OU pedido avulso feito à mão no
        // painel da J3 com o rastreio colado no envio): reaproveita o
        // rastreio e não chama a J3. Nunca cria um segundo pedido lá (cada
        // um é cobrado) nem abre Correios/Melhor Envio por cima.
        $naJ3 = ChannelShipment::query()->where('order_id', $order->id)->where('channel', Order::ORIGIN_STORE)->whereNotNull('j3_tracking_number')->first();

        if ($naJ3) {
            if ($naJ3->j3_custo_frete === null) {
                $naJ3->forceFill(['j3_custo_frete' => J3FlexLabel::custoFrete()])->save();
            }

            return $this->resultadoJ3($order, (string) $naJ3->j3_tracking_number);
        }

        $jaEmOutro = app(CorreiosAutoShipping::class)->geradaPara($order) || app(MelhorEnvioAutoShipping::class)->doPedido($order)?->me_order_id;

        if (! $jaEmOutro && $j3->atendeSite($order)) {
            $pedido = $j3->criarPedidoDoSite($order);

            ChannelShipment::query()->where('order_id', $order->id)->where('channel', Order::ORIGIN_STORE)->update([
                'j3_tracking_number' => $pedido['tracking'],
                'j3_order_code' => $pedido['order_code'],
                'j3_custo_frete' => J3FlexLabel::custoFrete(),
            ]);

            return $this->resultadoJ3($order, $pedido['tracking']);
        }

        if ($this->peloMelhorEnvio($order)) {
            $envio = app(MelhorEnvioAutoShipping::class)->confirm($order);

            return [
                'external_shipment_id' => $envio->me_order_id,
                'tracking_code' => $envio->rastreio ?: $envio->protocolo,
                'shipping_method' => 'Melhor Envio '.$envio->servico,
                'status' => 'confirmed',
            ];
        }

        $prePostagem = app(CorreiosAutoShipping::class)->confirm($order);

        return [
            'external_shipment_id' => $prePostagem->correios_id,
            'tracking_code' => $prePostagem->codigo_objeto,
            'shipping_method' => 'Correios '.$prePostagem->service_label,
            'status' => 'confirmed',
        ];
    }

    /** @return array{external_shipment_id: string, tracking_code: string, shipping_method: string, status: string} */
    private function resultadoJ3(Order $order, string $tracking): array
    {
        return [
            'external_shipment_id' => app(J3FlexLabel::class)->integracaoDoSite($order),
            'tracking_code' => $tracking,
            'shipping_method' => self::METODO_J3,
            'status' => 'confirmed',
        ];
    }

    public function fetchLabel(Order $order): array
    {
        $j3Tracking = ChannelShipment::query()->where('order_id', $order->id)->where('channel', Order::ORIGIN_STORE)->value('j3_tracking_number');

        if ($j3Tracking) {
            return ['ready' => true, 'contents' => $this->comMargem(app(J3FlexLabel::class)->etiquetaPorRastreio($j3Tracking), $order), 'content_type' => 'application/pdf'];
        }

        if ($envio = app(MelhorEnvioAutoShipping::class)->geradaPara($order)) {
            $pdf = app(MelhorEnvioAutoShipping::class)->pdf($envio);

            // ACHADO REAL 2026-11-09 (#3978): a etiqueta do Melhor Envio vem
            // numa folha de 204 x 287 mm; a térmica 10x15 recebeu, marcou
            // impresso e não saiu nada. Encaixa no papel como a do TikTok.
            $original = $pdf;
            if ($pdf) {
                $variacoes = app(VariacaoDoItem::class);
                $pdf = app(EtiquetaMelhorEnvioComMarca::class)->aplicar(
                    $pdf,
                    $envio->servico,
                    $order->id,
                    $order->site_origem,
                    // SKU e quantidade abaixo do remetente (pedido do Lira 14/11).
                    // Kit (30/11/2026, #4731 separado errado): embaixo do SKU,
                    // uma linha por produto que vai dentro, com a quantidade.
                    $order->loadMissing('items.product')->items
                        ->flatMap(fn ($i) => [
                            // Variação ao lado do SKU (10/12/2026): o SKU do livro
                            // amarelo não diz a cor; "COR: AMARELO" diz.
                            ['sku' => $i->product?->sku, 'quantidade' => (int) $i->quantity, 'variacao' => $variacoes->doItem($i, $order->origin)['texto']],
                            ...array_map(fn (array $c) => ['nome' => $c['nome'], 'quantidade' => $c['quantidade']], ComposicaoKit::itens($i->product, (int) $i->quantity, $order->origin === Order::ORIGIN_STORE)),
                        ])
                        ->values()
                        ->all(),
                );
                // Conferência por OCR (pedido do Lira em 15/11/2026, #4198): se
                // a marca do Melhor Envio ainda aparece, a etiqueta não vai
                // para a impressora e o admin é avisado. Desde 21/11/2026
                // (#4356 saiu com o logo do Melhor Envio: o OCR travou e a
                // falta de conferência deixava imprimir): sem a conferência
                // dizer "sem marca do Melhor Envio", NÃO imprime. Fica para a
                // próxima rodada da busca de etiquetas, que tenta de novo.
                $temMarca = app(EtiquetaOcr::class)->temMarcaDoMelhorEnvio($pdf);
                if ($temMarca !== false) {
                    Log::warning('melhorenvio.etiqueta_com_marca_me', ['order_id' => $order->id, 'servico' => $envio->servico, 'ocr' => $temMarca === null ? 'sem_conferencia' : 'marca_me']);
                    app(AlertasAdmin::class)->disparar(
                        AlertasAdmin::ETIQUETA_MARCA,
                        'pedido-'.$order->id,
                        $temMarca === null
                            ? "Etiqueta do pedido #{$order->id} esperando a conferência do logo"
                            : "Etiqueta do pedido #{$order->id} ainda com o Melhor Envio",
                        $temMarca === null
                            ? "Não deu para conferir o logo da loja na etiqueta {$envio->servico}. Ela não foi impressa e o sistema tenta de novo sozinho."
                            : "A troca pelo logo da loja não pegou na etiqueta {$envio->servico}. Ela não foi impressa; a original está no pedido.",
                        "/admin/pedidos/{$order->id}",
                    );

                    return ['ready' => false, 'contents' => null, 'content_type' => null];
                }
                app(AlertasAdmin::class)->resolver(AlertasAdmin::ETIQUETA_MARCA, 'pedido-'.$order->id);

                try {
                    // Pixel a pixel (08/12/2026, #5293): esticar até 4" deixava
                    // as barras tortas e a Jadlog não leu o código.
                    $pdf = app(LabelProcessingService::class)->encaixarPixelAPixel($pdf);
                } catch (\Throwable $e) {
                    Log::warning('melhorenvio.etiqueta_encaixe_falhou', ['order_id' => $order->id, 'message' => $e->getMessage()]);
                }
                $pdf = $this->comMargem($pdf, $order);
            }

            return $pdf
                ? ['ready' => true, 'contents' => $pdf, 'content_type' => 'application/pdf', 'original' => $original]
                : ['ready' => false, 'contents' => null, 'content_type' => null];
        }

        $correios = app(CorreiosAutoShipping::class);
        $prePostagem = $correios->geradaPara($order);

        // Etiqueta que não descreve mais o pacote não vai pra impressora.
        if ($prePostagem && ($problema = $correios->problemaDaEtiqueta($order, $prePostagem))) {
            Log::warning('correios.etiqueta_bloqueada', ['order_id' => $order->id, 'motivo' => $problema]);

            return ['ready' => false, 'contents' => null, 'content_type' => null];
        }

        return $prePostagem
            ? ['ready' => true, 'contents' => $this->comMargem(app(CorreiosLabelPdf::class)->render($prePostagem), $order), 'content_type' => 'application/pdf']
            : ['ready' => false, 'contents' => null, 'content_type' => null];
    }

    /**
     * Folga nas bordas da etiqueta da loja: a térmica 10x15 cortava a
     * lateral esquerda (Lira 04/12/2026). Se der erro, imprime a etiqueta
     * como estava (melhor que não imprimir).
     */
    private function comMargem(string $pdf, Order $order): string
    {
        try {
            return app(LabelProcessingService::class)->comMargemDeSeguranca(
                $pdf,
                (float) config('loja.etiqueta.margem_esquerda_mm', 5),
                (float) config('loja.etiqueta.margem_direita_mm', 2),
                (float) config('loja.etiqueta.margem_topo_mm', 2),
                (float) config('loja.etiqueta.margem_base_mm', 2),
            );
        } catch (\Throwable $e) {
            Log::warning('loja.etiqueta_margem_falhou', ['order_id' => $order->id, 'message' => $e->getMessage()]);

            return $pdf;
        }
    }

    /**
     * Etiqueta do Melhor Envio: já começou nele (carrinho/compra feitos) ou
     * o Melhor Envio está conectado e o pedido ainda não tem pré-postagem
     * dos Correios.
     */
    private function peloMelhorEnvio(Order $order): bool
    {
        $melhorEnvio = app(MelhorEnvioAutoShipping::class);
        if ($melhorEnvio->doPedido($order)?->me_order_id) {
            return true;
        }

        if (app(CorreiosAutoShipping::class)->geradaPara($order)) {
            return false;
        }

        // Caixa que os Correios recusam: só o Melhor Envio leva.
        if ($this->caixaForaDosCorreios($order)) {
            return true;
        }

        if (FreteProvedor::doPedido($order->site_origem) !== FreteProvedor::MELHOR_ENVIO) {
            return false;
        }

        // 2026-11-14 (#4172): com o Melhor Envio conectado, o contrato dos
        // Correios ainda leva a etiqueta quando cobra menos pelo mesmo pacote.
        return ! app(FreteMaisBarato::class)->correiosGanha($order);
    }

    /**
     * ACHADO REAL 2026-11-09 (#3978, árvore de Natal com caixa de 115 cm):
     * os Correios recusam a pré-postagem (PPN-055) e a etiqueta nunca saía.
     * Pedido da KazaKora com caixa acima do limite dos Correios (um lado
     * maior que 100 cm ou soma dos lados maior que 200 cm) vai sozinho para
     * o Melhor Envio, mesmo com os Correios conectados em Logística. O frete
     * do resto do site continua no provedor escolhido.
     */
    private function caixaForaDosCorreios(Order $order): bool
    {
        if ($order->site_origem !== null && ! in_array($order->site_origem, FreteProvedor::SITES_QUE_SEGUEM, true)) {
            return false;
        }

        // Sem medida cadastrada segue o caminho de sempre (os Correios dizem o que falta).
        try {
            $pacote = app(PackageDataResolver::class)->forOrder($order, consultarCanais: false);
        } catch (\Throwable) {
            return false;
        }
        $lados = array_map('floatval', [$pacote['height'] ?? 0, $pacote['width'] ?? 0, $pacote['length'] ?? 0]);

        return max($lados) > self::CORREIOS_MAIOR_LADO_CM || array_sum($lados) > self::CORREIOS_SOMA_LADOS_CM;
    }

    public function publishProduct(Product $product, ProductChannelListing $listing): string
    {
        throw $this->naoSeAplica('publicar produto');
    }

    public function updateStock(Product $product, ProductChannelListing $listing): void
    {
        throw $this->naoSeAplica('atualizar estoque');
    }

    public function autoImportProduct(string $externalId, int $quantitySold = 0, ?string $externalModelId = null): ?Product
    {
        return null;
    }

    public function unpublishProduct(ProductChannelListing $listing): void
    {
        throw $this->naoSeAplica('despublicar produto');
    }

    public function importOrder(string $externalOrderId): array
    {
        throw $this->naoSeAplica('importar pedido');
    }

    public function submitInvoice(Order $order, Invoice $invoice): array
    {
        throw $this->naoSeAplica('enviar nota ao canal');
    }

    public function fetchReviews(string $externalId): array
    {
        throw $this->naoSeAplica('buscar avaliações');
    }

    public function replyReview(string $externalId, string $comment): array
    {
        throw $this->naoSeAplica('responder avaliação');
    }

    private function naoSeAplica(string $acao): RuntimeException
    {
        return new RuntimeException("Pedido do site não tem canal externo: {$acao} não se aplica.");
    }
}
