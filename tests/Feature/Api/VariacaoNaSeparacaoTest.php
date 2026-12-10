<?php

namespace Tests\Feature\Api;

use App\Models\User;
use App\Modules\Catalog\Models\Product;
use App\Modules\Checkout\Models\Order;
use App\Modules\Checkout\Models\OrderItem;
use App\Modules\Marketplace\Models\MarketplaceAccount;
use App\Modules\Marketplace\Models\ProductChannelListing;
use App\Modules\Marketplace\Support\EtiquetaMelhorEnvioComMarca;
use App\Modules\Marketplace\Support\OrderImportService;
use App\Modules\Marketplace\Support\VariacaoDoItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use setasign\Fpdi\Fpdi;
use Tests\TestCase;

/**
 * Pedido do Lira 10/12/2026: "precisa arrumar variação no KoraSync de todos
 * os produtos, o pessoal tá se perdendo pra separar". A variação de cada
 * item (cor, tamanho, voltagem, kit, modelo) sai em selos para a separação,
 * em todos os canais, e "CONFERIR VARIAÇÃO" quando não dá para saber qual.
 * Os casos abaixo são os pedidos reais de produção vistos em 10/12.
 */
class VariacaoNaSeparacaoTest extends TestCase
{
    use RefreshDatabase;

    private function pedido(string $canal, array $itens): Order
    {
        $user = User::factory()->create(['role' => User::ROLE_CUSTOMER]);
        $order = Order::create([
            'user_id' => $user->id, 'status' => Order::STATUS_PAID, 'origin' => $canal,
            'external_order_id' => 'EXT-'.uniqid(),
            'shipping_name' => 'Cliente', 'shipping_phone' => '11999999999', 'shipping_zip' => '01000-000',
            'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_neighborhood' => 'Centro',
            'shipping_city' => 'Salvador', 'shipping_state' => 'BA', 'subtotal' => 100, 'total' => 100,
        ]);
        foreach ($itens as $item) {
            $order->items()->create($item + ['product_price' => 50, 'quantity' => 1, 'subtotal' => 50]);
        }

        return $order->load('items.product');
    }

    private function variacao(OrderItem $item, string $canal): array
    {
        return app(VariacaoDoItem::class)->doItem($item, $canal);
    }

    /** @return array<string, string> rotulo => valor */
    private function selos(array $variacao): array
    {
        return collect($variacao['itens'])->mapWithKeys(fn ($s) => [$s['rotulo'] => $s['valor']])->all();
    }

    private function livroRosa(): Product
    {
        $amarelo = Product::factory()->create(['sku' => 'BRI-LIV-KIT-0001', 'color' => 'Amarelo', 'variation' => 'Kit Primeiras Palavras (Livro Falante)', 'nome_interno' => 'Livro Falante Bilíngue AMARELO']);

        return Product::factory()->create(['parent_product_id' => $amarelo->id, 'sku' => 'BRI-LIV-KIT-0001-ROS', 'color' => 'Rosa', 'variation' => 'Kit Primeiras Palavras (Livro Falante)', 'nome_interno' => 'Livro Falante Bilíngue ROSA']);
    }

    public function test_kazakora_livro_mostra_cor_e_kit(): void
    {
        $rosa = $this->livroRosa();
        $order = $this->pedido(Order::ORIGIN_STORE, [['product_id' => $rosa->id, 'product_name' => 'Aprende Inglês e Português Ouvindo, Cria com Luz e Monta com Ímãs']]);

        $v = $this->variacao($order->items->first(), Order::ORIGIN_STORE);

        $this->assertSame(['COR' => 'ROSA', 'KIT' => 'PRIMEIRAS PALAVRAS (LIVRO FALANTE)'], $this->selos($v));
        $this->assertFalse($v['conferir']);
        $this->assertSame('COR: ROSA · KIT: PRIMEIRAS PALAVRAS (LIVRO FALANTE)', $v['texto']);
        $this->assertSame('#F472B6', $v['itens'][0]['hex']);
    }

    public function test_kazakora_roupa_mostra_cor_e_tamanho_e_eletrico_mostra_voltagem(): void
    {
        $pai = Product::factory()->create(['sku' => 'MOD-FS-02-VER-PM', 'color' => 'Verde', 'variation' => 'Verde · P/M (Veste 36 ao 42)']);
        $top = Product::factory()->create(['parent_product_id' => $pai->id, 'sku' => 'MOD-FS-02-PRE-GG', 'color' => 'Preto', 'variation' => 'Preto · G/GG (Veste 44 ao 48)']);
        $moedor = Product::factory()->create(['sku' => 'KZ-MOEDOR-GRAOS-110V-KIT2', 'variation' => '110V · Kit 2 unidades']);
        $order = $this->pedido(Order::ORIGIN_STORE, [
            ['product_id' => $top->id, 'product_name' => 'Top Suplex Alcinha'],
            ['product_id' => $moedor->id, 'product_name' => 'Moedor'],
        ]);

        $this->assertSame(['COR' => 'PRETO', 'TAM' => 'G/GG (VESTE 44 AO 48)'], $this->selos($this->variacao($order->items[0], Order::ORIGIN_STORE)));
        $this->assertSame(['VOLT' => '110V', 'KIT' => '2 UNIDADES'], $this->selos($this->variacao($order->items[1], Order::ORIGIN_STORE)));
    }

    public function test_mercado_livre_com_variacao_gravada_do_canal(): void
    {
        $generico = Product::factory()->create(['sku' => 'BRQ-WAT3-LED-SRT', 'color' => null, 'variation' => null]);
        $order = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, [['product_id' => $generico->id, 'product_name' => 'Arma Elétrica Watergun', 'external_model_id' => '123', 'variacao_canal' => 'Cor: Rosa · Tamanho: G']]);

        $v = $this->variacao($order->items->first(), Order::ORIGIN_MERCADO_LIVRE);

        $this->assertSame(['COR' => 'ROSA', 'TAM' => 'G'], $this->selos($v));
        $this->assertFalse($v['conferir']);
    }

    public function test_mercado_livre_antigo_tira_a_cor_do_fim_do_titulo(): void
    {
        // Pedido 5468 (10/12): produto genérico "SRT", cliente escolheu Branco no anúncio.
        $generico = Product::factory()->create(['sku' => 'BRQ-WAT3-LED-SRT', 'color' => null, 'variation' => null]);
        $espremedor = Product::factory()->create(['sku' => 'KZ-ESPREMEDOR-USB', 'color' => null, 'variation' => null]);
        $bike = Product::factory()->create(['sku' => 'ML-MLB7718127820', 'color' => null, 'variation' => null]);
        $order = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, [
            ['product_id' => $generico->id, 'product_name' => 'Arma Elétrica Lançadora De Água Watergun Com Led Piscina Branco'],
            ['product_id' => $espremedor->id, 'product_name' => 'Espremedor De Laranja'],
            ['product_id' => $bike->id, 'product_name' => 'Bicicleta Ergométrica Bike Spinning Profissional Mecânica Preto/vermelho'],
        ]);

        $this->assertSame(['COR' => 'BRANCO'], $this->selos($this->variacao($order->items[0], Order::ORIGIN_MERCADO_LIVRE)));
        $this->assertSame([], $this->selos($this->variacao($order->items[1], Order::ORIGIN_MERCADO_LIVRE)));
        $this->assertSame(['COR' => 'PRETO/VERMELHO'], $this->selos($this->variacao($order->items[2], Order::ORIGIN_MERCADO_LIVRE)));
    }

    public function test_titulo_com_duas_cores_ligadas_por_e_mostra_as_duas(): void
    {
        // Homolog 10/12: "... 150kg Preto e Vermelho" saía só VERMELHO.
        $bike = Product::factory()->create(['sku' => 'ML-BIKE', 'color' => null, 'variation' => null]);
        $order = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, [
            ['product_id' => $bike->id, 'product_name' => 'Bike Spinning Ergométrica Profissional 150kg Preto e Vermelho'],
            ['product_id' => $bike->id, 'product_name' => 'Bike Spinning Ergométrica 150kg e Vermelho'],
        ]);

        $this->assertSame(['COR' => 'PRETO E VERMELHO'], $this->selos($this->variacao($order->items[0], Order::ORIGIN_MERCADO_LIVRE)));
        $this->assertSame([], $this->selos($this->variacao($order->items[1], Order::ORIGIN_MERCADO_LIVRE)));
    }

    public function test_cor_do_anuncio_diferente_do_cadastro_pede_conferencia_e_vale_a_do_cliente(): void
    {
        $preto = Product::factory()->create(['sku' => 'MIN-ULT-ULT-PRE-0001', 'color' => 'Preto']);
        $order = $this->pedido(Order::ORIGIN_MERCADO_LIVRE, [['product_id' => $preto->id, 'product_name' => 'Mini Caixa De Som Bluetooth Roxo']]);

        $v = $this->variacao($order->items->first(), Order::ORIGIN_MERCADO_LIVRE);

        $this->assertSame(['COR' => 'ROXO'], $this->selos($v));
        $this->assertTrue($v['conferir']);
        $this->assertSame('Anúncio diz ROXO, cadastro diz PRETO', $v['motivo']);
    }

    public function test_shopee_antigo_le_a_variacao_depois_do_traco_quando_tem_model_id(): void
    {
        $generico = Product::factory()->create(['sku' => 'SHOPEE-1', 'color' => null]);
        $order = $this->pedido(Order::ORIGIN_SHOPEE, [['product_id' => $generico->id, 'product_name' => 'Faixa Modeladora - Azul,G', 'external_model_id' => '219195478290']]);

        $this->assertSame(['COR' => 'AZUL', 'TAM' => 'G'], $this->selos($this->variacao($order->items->first(), Order::ORIGIN_SHOPEE)));
    }

    public function test_shopee_variante_com_modelo_no_nome_interno(): void
    {
        $pai = Product::factory()->create(['sku' => 'ELE-KIT-SEM-10-PRE-0001', 'color' => 'Preto', 'variation' => 'Tipo C', 'nome_interno' => 'Kit Criador de Conteudo']);
        $iphone = Product::factory()->create(['parent_product_id' => $pai->id, 'sku' => 'ELE-IPH-SEM-10-PRE-0001', 'color' => 'Preto', 'variation' => null, 'nome_interno' => 'Iphone']);
        $order = $this->pedido(Order::ORIGIN_SHOPEE, [['product_id' => $iphone->id, 'product_name' => 'Kit Criador de Conteúdo Ring Light - iPhone', 'external_model_id' => '219195478290']]);

        $v = $this->variacao($order->items->first(), Order::ORIGIN_SHOPEE);

        $this->assertSame(['COR' => 'PRETO', 'MODELO' => 'IPHONE'], $this->selos($v));
        $this->assertFalse($v['conferir']);
    }

    public function test_tiktok_pelo_sku_do_produto_vinculado(): void
    {
        $pai = Product::factory()->create(['sku' => 'CAR-CAR-SEM-POW-PRE-0001', 'color' => 'Preto', 'variation' => 'Preto']);
        $branco = Product::factory()->create(['parent_product_id' => $pai->id, 'sku' => 'CAR-CAR-SEM-POW-BRA-0001', 'color' => null, 'variation' => null]);
        $order = $this->pedido(Order::ORIGIN_TIKTOK_SHOP, [['product_id' => $branco->id, 'product_name' => 'Carregador Portátil Power Bank 10000mAh']]);

        $this->assertSame(['COR' => 'BRANCO'], $this->selos($this->variacao($order->items->first(), Order::ORIGIN_TIKTOK_SHOP)));
    }

    public function test_amazon_alicate_mostra_o_tamanho(): void
    {
        $pai = Product::factory()->create(['sku' => '264-ALICATE-BOMBADAGUA-8POL', 'variation' => '8"']);
        Product::factory()->create(['parent_product_id' => $pai->id, 'sku' => '264-ALICATE-BOMBADAGUA-10POL', 'variation' => '10"']);
        $order = $this->pedido(Order::ORIGIN_AMAZON, [['product_id' => $pai->id, 'product_name' => "Alicate Bomba D'água Bico Papagaio Articulado Profissional 8\""]]);

        $this->assertSame(['TAM' => '8"'], $this->selos($this->variacao($order->items->first(), Order::ORIGIN_AMAZON)));
    }

    public function test_produto_com_variacoes_sem_variacao_identificada_pede_conferir(): void
    {
        $pai = Product::factory()->create(['sku' => 'SHOPEE-58265381152', 'color' => null, 'variation' => null]);
        Product::factory()->create(['parent_product_id' => $pai->id, 'sku' => 'ROS-SEM-POW-ROSA-0001', 'color' => 'Rosa']);
        $semFamilia = Product::factory()->create(['sku' => 'BRQ-MAQ-LAV-ACC', 'color' => null, 'variation' => null]);
        $sortido = Product::factory()->create(['sku' => 'COZ-MAQ-LCK-SOR-0001', 'color' => 'sortido']);
        $order = $this->pedido(Order::ORIGIN_SHOPEE, [
            ['product_id' => $pai->id, 'product_name' => 'Mini Power Bank'],
            ['product_id' => $semFamilia->id, 'product_name' => 'Máquina De Lavar Infantil'],
            ['product_id' => $sortido->id, 'product_name' => 'Máquina de Algodão Doce'],
        ]);

        $v = $this->variacao($order->items[0], Order::ORIGIN_SHOPEE);
        $this->assertTrue($v['conferir']);
        $this->assertSame('CONFERIR VARIAÇÃO', VariacaoDoItem::linha($v));

        // Produto sem variação nenhuma: nada a mostrar e nada a conferir.
        foreach ([1, 2] as $i) {
            $v = $this->variacao($order->items[$i], Order::ORIGIN_SHOPEE);
            $this->assertSame([], $v['itens']);
            $this->assertFalse($v['conferir']);
            $this->assertSame('', VariacaoDoItem::linha($v));
        }
    }

    public function test_texto_do_canal(): void
    {
        $this->assertSame('Cor: Rosa · Voltagem: 220V', VariacaoDoItem::textoDoCanal([
            ['id' => 'COLOR', 'name' => 'Cor', 'value_name' => 'Rosa'],
            ['id' => 'VOLTAGE', 'name' => 'Voltagem', 'value_name' => '220V'],
        ]));
        $this->assertNull(VariacaoDoItem::textoDoCanal([]));
        $this->assertNull(VariacaoDoItem::textoDoCanal('-'));
        $this->assertSame('Azul,G', VariacaoDoItem::textoDoCanal(' Azul,G '));
    }

    public function test_importacao_grava_a_variacao_do_canal(): void
    {
        Queue::fake();
        $produto = Product::factory()->create(['stock' => 10]);
        ProductChannelListing::create([
            'product_id' => $produto->id, 'channel' => MarketplaceAccount::CHANNEL_MERCADO_LIVRE, 'is_enabled' => true,
            'status' => ProductChannelListing::STATUS_PUBLISHED, 'external_id' => 'MLB1',
        ]);

        $pedido = app(OrderImportService::class)->importNormalized(MarketplaceAccount::CHANNEL_MERCADO_LIVRE, [
            'external_order_id' => 'ML-VAR-1', 'status' => Order::STATUS_PAID, 'channel_status' => 'paid',
            'buyer_name' => 'Cliente', 'buyer_document' => null, 'buyer_phone' => null, 'buyer_email' => null,
            'shipping_zip' => '01000-000', 'shipping_street' => 'Rua X', 'shipping_number' => '1', 'shipping_complement' => null,
            'shipping_neighborhood' => 'Centro', 'shipping_city' => 'São Paulo', 'shipping_state' => 'SP',
            'subtotal' => 100, 'shipping_cost' => 0, 'total' => 100,
            'items' => [[
                'external_id' => 'MLB1', 'external_model_id' => null, 'external_name' => 'Caixa de Som',
                'variacao' => [['name' => 'Cor', 'value_name' => 'Roxo']], 'unit_price' => 100, 'quantity' => 1,
            ]],
        ], dispatchShippingConfirmation: false);

        $this->assertSame('Cor: Roxo', $pedido->items->first()->variacao_canal);
    }

    public function test_fila_do_korasync_manda_selos_e_linha_de_variacao(): void
    {
        $rosa = $this->livroRosa();
        $pai = Product::factory()->create(['sku' => 'SHOPEE-58265381152', 'color' => null]);
        Product::factory()->create(['parent_product_id' => $pai->id, 'sku' => 'ROS-SEM-POW-ROSA-0001', 'color' => 'Rosa']);
        $order = $this->pedido(Order::ORIGIN_STORE, [
            ['product_id' => $rosa->id, 'product_name' => 'Livro'],
            ['product_id' => $pai->id, 'product_name' => 'Mini Power Bank'],
        ]);

        $res = $this->withHeaders(['Authorization' => 'Bearer test-print-agent-token'])->getJson('/api/print-agent/dashboard/queue')->assertOk();

        $card = collect($res->json('queue'))->merge($res->json('out_of_stock'))->firstWhere('id', $order->id);
        $this->assertNotNull($card);
        $this->assertSame('COR: ROSA · KIT: PRIMEIRAS PALAVRAS (LIVRO FALANTE)', $card['products'][0]['variation_name']);
        $this->assertSame('COR', $card['products'][0]['variacao']['itens'][0]['rotulo']);
        $this->assertFalse($card['products'][0]['variacao']['conferir']);
        $this->assertSame('CONFERIR VARIAÇÃO', $card['products'][1]['variation_name']);
        $this->assertTrue($card['products'][1]['variacao']['conferir']);
    }

    public function test_etiqueta_da_loja_escreve_a_variacao_ao_lado_do_sku(): void
    {
        $pdf = new Fpdi('P', 'pt', [577.5, 813]);
        $pdf->AddPage();
        $pdf->SetFont('Helvetica', '', 12);
        $pdf->Text(50, 50, 'etiqueta');
        $original = $pdf->Output('S');

        $soSku = app(EtiquetaMelhorEnvioComMarca::class)->aplicar($original, 'Correios SEDEX', 1, null, [['sku' => 'BRI-LIV-KIT-0001', 'quantidade' => 1]]);
        $comCor = app(EtiquetaMelhorEnvioComMarca::class)->aplicar($original, 'Correios SEDEX', 1, null, [['sku' => 'BRI-LIV-KIT-0001', 'quantidade' => 1, 'variacao' => 'COR: AMARELO']]);

        $this->assertGreaterThan(strlen($soSku), strlen($comCor));
    }
}
