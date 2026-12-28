<?php
require __DIR__.'/kora_zap.php';

require __DIR__.'/editorial.php';

use App\Modules\Admin\Http\Controllers\AdsRechargeController;
use App\Modules\Admin\Http\Controllers\ApiPartnerController;
use App\Modules\Admin\Http\Controllers\AuditLogController;
use App\Modules\Admin\Http\Controllers\VidsController;
use App\Modules\Admin\Http\Controllers\BannerController;
use App\Modules\Admin\Http\Controllers\CouponController;
use App\Modules\Admin\Http\Controllers\CashFlowController;
use App\Modules\Admin\Http\Controllers\CategoryController;
use App\Modules\Admin\Http\Controllers\CompanyController;
use App\Modules\Admin\Http\Controllers\CompetitorAnalysisController;
use App\Modules\Admin\Http\Controllers\CorreiosController;
use App\Modules\Admin\Http\Controllers\CostCenterController;
use App\Modules\Admin\Http\Controllers\DashboardController;
use App\Modules\Admin\Http\Controllers\DiagnosticoAcaoController;
use App\Modules\Admin\Http\Controllers\ConversionPageController;
use App\Modules\Admin\Http\Controllers\DigitalMarketingController;
use App\Modules\Admin\Http\Controllers\PdfEscolhidoController;
use App\Modules\Admin\Http\Controllers\OportunidadesKazakoraController;
use App\Modules\Admin\Http\Controllers\PdfOpportunityController;
use App\Modules\Admin\Http\Controllers\LowTicketOfertaController;
use App\Modules\Admin\Http\Controllers\FinancialDashboardController;
use App\Http\Controllers\Api\DashboardAgentController;
use App\Modules\Admin\Http\Controllers\IntegrationController;
use App\Modules\Admin\Http\Controllers\KoraSyncController;
use App\Modules\Admin\Http\Controllers\LivroDigitalController;
use App\Modules\Admin\Http\Controllers\PdfBrindeController;
use App\Modules\Admin\Http\Controllers\EnviosFlexController;
use App\Modules\Admin\Http\Controllers\DevolucoesController;
use App\Modules\Admin\Http\Controllers\MercadoLivreClaimsController;
use App\Modules\Admin\Http\Controllers\MercadoLivreFlexController;
use App\Modules\Admin\Http\Controllers\MercadoLivreListingsController;
use App\Modules\Admin\Http\Controllers\MercadoLivreSalesController;
use App\Modules\Admin\Http\Controllers\MercadoLivreShippingController;
use App\Modules\Admin\Http\Controllers\FiscalClosingController;
use App\Modules\Admin\Http\Controllers\InvoiceController;
use App\Modules\Admin\Http\Controllers\InvoiceManualController;
use App\Modules\Admin\Http\Controllers\InvoiceReturnController;
use App\Modules\Admin\Http\Controllers\KpiController;
use App\Modules\Admin\Http\Controllers\MarketplaceAdPhotoController;
use App\Modules\Admin\Http\Controllers\ManualLabelController;
use App\Modules\Admin\Http\Controllers\CustomerController;
use App\Modules\Admin\Http\Controllers\ManualOrderController;
use App\Modules\Admin\Http\Controllers\MercadoLivreFullPrintController;
use App\Modules\Admin\Http\Controllers\OrderImportController;
use App\Modules\Admin\Http\Controllers\PaymentSettingsController;
use App\Modules\Admin\Http\Controllers\PixelMetaController;
use App\Modules\Admin\Http\Controllers\OrderController as AdminOrderController;
use App\Modules\Admin\Http\Controllers\PricingCalculatorController;
use App\Modules\Admin\Http\Controllers\PrintJobController;
use App\Modules\Admin\Http\Controllers\PrintTestController;
use App\Modules\Admin\Http\Controllers\WebhookLogController;
use App\Modules\Admin\Http\Controllers\WebhookTestController;
use App\Modules\Admin\Http\Controllers\WhatsAppCampaignController;
use App\Modules\Admin\Http\Controllers\WhatsAppInboxController;
use App\Modules\Admin\Http\Controllers\WhatsAppSettingsController;
use App\Modules\Admin\Http\Controllers\ProductController;
use App\Modules\Admin\Http\Controllers\ProductFiscalController;
use App\Modules\Admin\Http\Controllers\ProductImageController;
use App\Modules\Admin\Http\Controllers\ProductBrindeFisicoController;
use App\Modules\Admin\Http\Controllers\ProductLogisticsController;
use App\Modules\Admin\Http\Controllers\ProductQuantityDiscountController;
use App\Modules\Admin\Http\Controllers\ProductVideoController;
use App\Modules\Admin\Http\Controllers\VideoDownloadController;
use App\Modules\Admin\Http\Controllers\PurchaseOrderController;
use App\Modules\Admin\Http\Controllers\RadarController;
use App\Modules\Admin\Http\Controllers\ReportController;
use App\Modules\Admin\Http\Controllers\ReviewController as AdminReviewController;
use App\Modules\Admin\Http\Controllers\PromotionalNotificationController;
use App\Modules\Admin\Http\Controllers\ServiceOrderController;
use App\Modules\Admin\Http\Controllers\ShippingMethodController;
use App\Modules\Admin\Http\Controllers\StockMovementController;
use App\Modules\Admin\Http\Controllers\PromocaoController;
use App\Modules\Admin\Http\Controllers\SorteioController;
use App\Modules\Admin\Http\Controllers\SupplierController;
use App\Modules\Admin\Http\Controllers\SiteVisitLogController;
use App\Modules\Admin\Http\Controllers\FerraKoraProdutoController;
use App\Modules\Admin\Http\Controllers\OfertaRelampagoController;
use App\Modules\Admin\Http\Controllers\OutroSiteVisitLogController;
use App\Modules\Analytics\Models\SiteVisit;
use App\Modules\Admin\Http\Controllers\BeautyKoraPedidoController;
use App\Modules\Admin\Http\Controllers\ValidacaoCriativosController;
use App\Modules\Admin\Http\Controllers\VideosEmbalagemController;
use App\Modules\Admin\Http\Controllers\SystemLogController;
use App\Modules\Admin\Http\Controllers\UserPermissionController;
use App\Modules\Cart\Http\Controllers\CartController;
use App\Modules\Catalog\Http\Controllers\CatalogController;
use App\Modules\Catalog\Http\Controllers\FavoriteController;
use App\Modules\Catalog\Http\Controllers\ReviewController;
use App\Modules\Catalog\Http\Controllers\AvaliacaoDoPedidoController;
use App\Modules\Checkout\Http\Controllers\CheckoutController;
use App\Modules\Checkout\Http\Controllers\TrackingController;
use App\Modules\Contato\Http\Controllers\ContatoController;
use App\Modules\Marketplace\Http\Controllers\ProductChannelController;
use App\Modules\Notifications\Http\Controllers\NotificationController;
use App\Modules\Profile\Http\Controllers\ProfileAddressController;
use App\Modules\Profile\Http\Controllers\ProfileAvatarController;
use App\Modules\Profile\Http\Controllers\ProfileController;
use App\Modules\Profile\Http\Controllers\ProfilePasswordController;
use App\Modules\Profile\Http\Controllers\SettingsController;
use Illuminate\Support\Facades\Route;

Route::get('/', [CatalogController::class, 'index'])->name('catalogo.inicio');
// Todas as ofertas no ar, com filtros (pedido 2026-10-15).
Route::get('/ofertas', [CatalogController::class, 'ofertas'])->name('catalogo.ofertas');
// Busca instantânea do topo: foto e nome enquanto digita (pedido 2026-10-15).
Route::get('/busca/sugestoes', [CatalogController::class, 'sugestoes'])->middleware('throttle:120,1')->name('catalogo.busca.sugestoes');
// Mapa do site para o Google Search Console (pedido 2026-10-12).
Route::get('/sitemap.xml', \App\Modules\Catalog\Http\Controllers\SitemapController::class)->name('sitemap');
// Feed de produtos do Google Merchant Center (pedido 2026-11-23).
Route::get('/feeds/google.xml', \App\Modules\Catalog\Http\Controllers\GoogleMerchantFeedController::class)->name('feeds.google');
Route::get('/produtos/{product:slug}', [CatalogController::class, 'show'])
    ->name('produtos.ver')
    // Slug que o produto já teve (renomeado no admin, 2026-10-20) ou link
    // antigo da Nuvemshop (/produtos/<slug>-<id>/): 301 para o produto atual, se houver par.
    ->missing(function (\Illuminate\Http\Request $request) {
        $slug = (string) $request->route('product');
        $produto = \App\Modules\Catalog\Models\ProductSlugAntigo::query()->where('slug', $slug)->first()?->product
            ?? \App\Modules\Catalog\Support\ProdutoDaLojaAntiga::encontrar($slug);
        abort_unless($produto, 404);

        // Mantém UTMs e fbclid dos anúncios (25/11/2026): sem eles a venda perde a origem. Produto
        // fora da vitrine ou opção de outro anúncio vai direto para a página final (26/11/2026).
        return redirect(\App\Modules\Catalog\Models\Product::enderecoDoRedirecionamento(
            $produto->redirecionamentoNaKazaKora() ?? [$produto, null],
            $request->getQueryString(),
        ), 301);
    });
Route::get('/produtos/{product:slug}/envio', [CatalogController::class, 'shipping'])->name('produtos.envio.detalhes');
// "Carregar mais avaliações" da página do produto, de 12 em 12 (tarefa 3878, 06/11).
Route::get('/produtos/{product:slug}/avaliacoes', [CatalogController::class, 'avaliacoes'])->middleware('throttle:120,1')->name('produtos.avaliacoes');

// Páginas institucionais/legais — públicas de propósito, precisam ser
// rastreáveis sem login para aprovação no Google Merchant Center.
Route::inertia('/trocas-e-devolucoes', 'Legal/Trocas')->name('legal.trocas');
// Política de Entrega com o Full e as regiões atendidas (pedido 2026-10-10).
Route::get('/politica-de-entrega', fn () => \Inertia\Inertia::render('Legal/Entrega', [
    // Entrega Rápida no mesmo dia (faixas da Grande SP) e Entrega Expressa paga
    // (pedido do Lira 2026-11-24: sem Full/Flex/Turbo na vista do cliente).
    'rapida' => [
        'horario_corte' => str_replace(':00', 'h', (string) config('entrega_expressa.horario_corte', '13:00')),
        'horario_entrega' => (string) config('entrega_expressa.horario_entrega', '21h'),
        'faixas' => config('entrega_expressa.faixas', []),
    ],
    'motoboy' => (float) config('entrega_expressa.motoboy.valor_sp', 0) > 0 ? [
        'preco' => (float) config('entrega_expressa.motoboy.valor_sp'),
        'semana' => config('entrega_expressa.motoboy.semana'),
        'sabado' => config('entrega_expressa.motoboy.sabado'),
    ] : null,
]))->name('legal.entrega');
Route::inertia('/politica-de-privacidade', 'Legal/Privacidade')->name('legal.privacidade');
// Exclusão de dados (pedido 2026-10-10, URL exigida pela Meta para o WhatsApp).
Route::redirect('/exclusao-de-dados', '/politica-de-privacidade#exclusao-de-dados')->name('legal.exclusao');
// Cookies (pedido 2026-10-10, docs/privacidade-e-cookies.md).
Route::get('/politica-de-cookies', fn () => \Inertia\Inertia::render('Legal/Cookies', [
    'sessaoMinutos' => (int) config('session.lifetime'),
    'nomeSessao' => (string) config('session.cookie'),
    'versao' => \App\Support\Privacidade\Cookies::VERSAO,
]))->name('legal.cookies');
Route::post('/cookies/aceitar', [\App\Modules\Analytics\Http\Controllers\CookiesController::class, 'aceitar'])->middleware('throttle:20,1')->name('cookies.aceitar');
Route::inertia('/termos-de-uso', 'Legal/Termos')->name('legal.termos');
// Quem Somos (pedido 2026-11-02): link só no rodapé, sem item no menu.
Route::inertia('/quem-somos', 'Legal/QuemSomos')->name('legal.quem-somos');
// Página pública da promoção (pedido 2026-10-21): título e descrição de Vender › Promoções.
Route::get('/promocoes/{slug}', [\App\Modules\Catalog\Http\Controllers\PromocaoPublicaController::class, 'show'])->where('slug', '[a-z0-9-]+')->name('promocoes.ver');

// URLs da loja antiga (Nuvemshop) que o Google ainda mostra nos resultados
// (pedido 2026-10-12).
// 301 para a página atual equivalente, o Google troca o link sozinho.
Route::permanentRedirect('/produtos', '/?todos=1');
Route::permanentRedirect('/politica-de-frete', '/politica-de-entrega');
Route::permanentRedirect('/contato', '/fale-conosco');
// Mais URLs da Nuvemshop que o Search Console ainda lista como erro (2026-10-12).
// As com barra final já resolvem; só estas não tinham equivalente.
Route::permanentRedirect('/politica-de-devolucoes', '/trocas-e-devolucoes');
Route::permanentRedirect('/account/login', '/entrar');
Route::permanentRedirect('/account/register', '/cadastro');

// Documentação da API pública de parceiros (ver routes/api_v1.php) — página
// estática (Blade puro, não Inertia/SPA), pública de propósito pra
// desenvolvedor de integrador externo conseguir consultar sem login. Nunca
// mostra um token real, só placeholder — o token de cada parceiro é gerado
// e entregue separadamente (ver Admin\ApiPartnerController::issueToken()).
Route::view('/api/documentacao', 'api.documentation')->name('api.documentacao');

// Minigame público, isolado da loja/checkout. Usa só créditos fictícios no navegador.
Route::view('/frute-jogo', 'frute-jogo')->name('frute-jogo');

// Favoritos sem login (pedido 2026-10-15): o visitante guarda no navegador
// (localStorage) e a página lista pelos ids que ele manda; ao entrar, o que
// estava no navegador se junta à conta por /favoritos/sincronizar.
Route::get('/favoritos', [FavoriteController::class, 'index'])
    ->name('favoritos.listar');

Route::post('/favoritos/sincronizar', [FavoriteController::class, 'sincronizar'])
    ->middleware(['auth', 'throttle:30,1'])
    ->name('favoritos.sincronizar');

Route::post('/favoritos/{product}', [FavoriteController::class, 'toggle'])
    ->middleware('auth')
    ->name('favoritos.alternar');

// Esboço "Avalie suas compras" com recompensas (pedido 2026-10-20).
Route::get('/avaliar', [ReviewController::class, 'index'])
    ->middleware('auth')
    ->name('avaliacoes.minhas');

Route::post('/produtos/{product}/avaliacoes', [ReviewController::class, 'store'])
    ->middleware(['auth', 'throttle:20,1'])
    ->name('avaliacoes.armazenar');

// Link de avaliação do pedido, 5 dias depois da entrega (pedido do Lira 2026-11-23):
// público e assinado (30 dias), sem login. Ver PedidoDeAvaliacao.
Route::get('/avaliar-pedido/{pedido}', [AvaliacaoDoPedidoController::class, 'ver'])
    ->whereNumber('pedido')
    ->middleware('signed')
    ->name('avaliacao-pedido.ver');
Route::post('/avaliar-pedido/{pedido}', [AvaliacaoDoPedidoController::class, 'salvar'])
    ->whereNumber('pedido')
    ->middleware(['signed', 'throttle:20,1'])
    ->name('avaliacao-pedido.salvar');

// Modal "Avalie sua compra" depois do login: "Não avaliar agora" fecha só neste login (2026-10-29).
Route::post('/avaliar/dispensar', [ReviewController::class, 'dispensar'])
    ->middleware('auth')
    ->name('avaliacoes.dispensar');

// "Comprar" na página do produto: finalização só com aquele item (pedido 2026-10-11).
Route::post('/comprar-agora', [CartController::class, 'comprarAgora'])->name('comprar-agora');

Route::prefix('carrinho')->name('carrinho.')->group(function () {
    Route::get('/', [CartController::class, 'index'])->name('ver');
    // Links do e-mail de carrinho abandonado (pedido 2026-10-10), assinados.
    Route::get('/recuperar/{carrinho}', [CartController::class, 'recuperar'])->middleware('signed')->name('recuperar');
    Route::get('/lembretes/parar/{carrinho}', [CartController::class, 'pararLembretes'])->middleware('signed')->name('lembretes.parar');
    // Descadastro do e-mail da sequência de carrinho abandonado (2026-11-21), assinado.
    Route::get('/sequencia/parar/{registro}', [CartController::class, 'pararSequencia'])->middleware('signed')->name('sequencia.parar');
    Route::post('/', [CartController::class, 'store'])->name('adicionar');
    Route::patch('/{product}', [CartController::class, 'update'])->name('atualizar');
    Route::delete('/{product}', [CartController::class, 'destroy'])->name('remover');
});

// Sair das promoções por e-mail (link assinado do rodapé do cupom).
Route::get('/promocoes/sair/{user}', function (\App\Models\User $user) {
    $user->forceFill(['recebe_promocoes' => false])->save();

    return redirect()->route('catalogo.inicio')->with('success', 'Pronto! Você não vai mais receber promoções por e-mail.');
})->middleware('signed')->name('promocoes.sair');

// Fale conosco > Mandar mensagem (pedido 2026-10-10): 5 envios a cada 10 min por IP.
Route::get('/fale-conosco', [ContatoController::class, 'index'])->name('contato');
Route::post('/fale-conosco', [ContatoController::class, 'store'])->middleware('throttle:5,10')->name('contato.enviar');

// Newsletter (pedido do Lira 24/11/2026): bloco antes do rodapé, duplo opt-in e saída com 1 clique.
Route::post('/newsletter', [\App\Modules\Newsletter\Http\Controllers\NewsletterController::class, 'inscrever'])->middleware('throttle:5,10')->name('newsletter.inscrever');
Route::get('/newsletter/confirmar/{token}', [\App\Modules\Newsletter\Http\Controllers\NewsletterController::class, 'confirmar'])->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:30,1')->name('newsletter.confirmar');
Route::get('/newsletter/sair/{token}', [\App\Modules\Newsletter\Http\Controllers\NewsletterController::class, 'sair'])->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:30,1')->name('newsletter.sair');
Route::post('/newsletter/sair/{token}', [\App\Modules\Newsletter\Http\Controllers\NewsletterController::class, 'sairUmClique'])->where('token', '[A-Za-z0-9]{20,64}')->middleware('throttle:30,1')->name('newsletter.sair.um-clique');

// Rastreio só com login (pedido 2026-10-17): o dono do pedido ou um admin.
// Visitante cai no login e volta para o mesmo link depois de entrar.
Route::middleware('auth')->group(function () {
    Route::get('/rastreio', [TrackingController::class, 'index'])->name('rastreio');
    Route::post('/rastreio', [TrackingController::class, 'search'])->middleware('throttle:20,1')->name('rastreio.buscar');
    // CAPTCHA depois de 3 buscas com erro do mesmo IP (pedido 2026-10-22). Antes do {ref}.
    Route::get('/rastreio/captcha', [TrackingController::class, 'captcha'])->middleware('throttle:30,1')->name('rastreio.captcha');
});

// Link direto do rastreio fora do login (2026-10-23): com Pix aberto
// (pedidos:novo-pix) o cliente paga sem entrar; sem Pix aberto o próprio
// controller manda para o login e volta (regra de 2026-10-17 mantida).
Route::get('/rastreio/{ref}', [TrackingController::class, 'show'])
    ->where('ref', '[0-9]+-[a-f0-9]{10}')->name('rastreio.ver');
Route::get('/rastreio/{ref}/pix', [TrackingController::class, 'statusDoPix'])
    ->where('ref', '[0-9]+-[a-f0-9]{10}')->middleware('throttle:20,1')->name('rastreio.pix');

Route::get('/frete/prazo', [CheckoutController::class, 'deliveryEstimate'])->middleware('throttle:30,1')->name('frete.prazo');
// Frete grátis com o frete embutido (2026-10-12): itens, subtotal e TURBO pelo CEP.
Route::get('/finalizacao/entrega-gratis', [CheckoutController::class, 'entregaGratis'])->middleware('throttle:30,1')->name('finalizacao.entrega-gratis');

// Medição do checkout (pedido do Lira 2026-10-23): o que a pessoa fez na tela,
// sem o que ela digitou. Fora do CSRF (sendBeacon); ver CheckoutEventosController.
Route::post('/finalizacao/eventos', [\App\Modules\Analytics\Http\Controllers\CheckoutEventosController::class, 'store'])->middleware('throttle:60,1')->name('finalizacao.eventos');

// API de Conversões da Meta (T0.1, 04/12/2026): ViewContent e AddPaymentInfo
// do servidor, com o event_id que o Pixel do navegador usou (pixelMeta.js).
Route::post('/meta/evento', [\App\Modules\Checkout\Http\Controllers\MetaEventoController::class, 'store'])->middleware('throttle:60,1')->name('meta.evento');

// Checkout no subdomínio seguro (pedido 2026-10-23): https://seguro.<loja>/pagamento
// é a mesma tela de /finalizacao (RedirecionarCheckoutSeguro, App\Support\CheckoutSeguro).
Route::get('/pagamento', [CheckoutController::class, 'delivery'])->name('pagamento.seguro');

Route::prefix('finalizacao')->name('finalizacao.')->group(function () {
    Route::get('/', [CheckoutController::class, 'delivery'])->name('entrega');
    Route::post('/entrega', [CheckoutController::class, 'storeDelivery'])->name('entrega.salvar');
    // Carrinho abandonado (pedido 2026-10-24): contato de quem clicou "Ir para Entrega". Com CSRF; ver LeadCheckoutController.
    Route::post('/lead', [\App\Modules\Checkout\Http\Controllers\LeadCheckoutController::class, 'store'])->middleware('throttle:10,1')->name('lead.salvar');
    // Leads (pedido 2026-11-06): cada campo preenchido no checkout salva por ajax. Com CSRF; ver LeadCampoController.
    Route::post('/lead-campo', [\App\Modules\Checkout\Http\Controllers\LeadCampoController::class, 'store'])->middleware('throttle:60,1')->name('lead-campo.salvar');
    Route::post('/frete', [CheckoutController::class, 'quoteFreight'])->middleware('throttle:20,1')->name('frete.cotar');
    Route::get('/pagamento', [CheckoutController::class, 'payment'])->name('pagamento');
    Route::patch('/itens/{product}', [CheckoutController::class, 'updateItem'])->whereNumber('product')->middleware('throttle:60,1')->name('itens.atualizar');
    Route::post('/pagamento/cupom', [CheckoutController::class, 'applyCoupon'])->name('pagamento.cupom');
    Route::post('/cupom', [CheckoutController::class, 'applyCouponJson'])->middleware('throttle:20,1')->name('cupom.aplicar');
    Route::delete('/cupom', [CheckoutController::class, 'removeCouponJson'])->name('cupom.remover');
    // 30/min (27/11/2026): a tela repete sozinha até 6 vezes por clique quando a rede falha.
    Route::post('/pagamento', [CheckoutController::class, 'storePayment'])->middleware('throttle:30,1')->name('pagamento.iniciar');
    Route::post('/pagamento-falhou', [CheckoutController::class, 'pagamentoFalhou'])->middleware('throttle:10,1')->name('pagamento.falhou');
    Route::post('/{order}/pagamento/proxima-parte', [CheckoutController::class, 'storeSecondPayment'])->middleware('throttle:10,1')->name('pagamento.proxima-parte');
    Route::get('/{order}/status', [CheckoutController::class, 'status'])->name('status');
    // Sem middleware auth: o convidado não fica logado (2026-10-24); confirmation() confere o dono.
    Route::get('/{order}/confirmacao', [CheckoutController::class, 'confirmation'])->name('confirmacao');
});

Route::get('/pedidos', [CheckoutController::class, 'myOrders'])->middleware('auth')->name('pedidos.meus');
// Detalhe da compra e chat de suporte com a Manuela (pedido 2026-10-11).
Route::middleware('auth')->group(function () {
    Route::get('/pedidos/{order}', [CheckoutController::class, 'showOrder'])->whereNumber('order')->name('pedidos.ver');
    // Cliente cancela a própria compra antes de a etiqueta sair (2026-10-17).
    Route::post('/pedidos/{order}/cancelar', [CheckoutController::class, 'cancelOrder'])->whereNumber('order')->middleware('throttle:10,1')->name('pedidos.cancelar.cliente');
    Route::get('/pedidos/{order}/nota/{tipo}', [CheckoutController::class, 'notaDoCliente'])->whereNumber('order')->whereIn('tipo', ['pdf', 'xml'])->name('pedidos.nota.cliente');
    Route::get('/pedidos/{order}/suporte', [\App\Modules\Suporte\Http\Controllers\ChatSuporteController::class, 'mostrar'])->whereNumber('order')->name('pedidos.suporte');
    Route::post('/pedidos/{order}/suporte', [\App\Modules\Suporte\Http\Controllers\ChatSuporteController::class, 'enviar'])->whereNumber('order')->middleware('throttle:20,1')->name('pedidos.suporte.enviar');
    Route::get('/pedidos/{order}/suporte/anexo/{mensagem}', [\App\Modules\Suporte\Http\Controllers\ChatSuporteController::class, 'anexo'])->whereNumber('order')->whereNumber('mensagem')->name('pedidos.suporte.anexo');
});
// Boleto com o logo da KazaKora (2026-10-24): link assinado, abre sem login.
Route::get('/boleto/{payment}', [\App\Modules\Checkout\Http\Controllers\BoletoController::class, 'pdf'])
    ->whereNumber('payment')
    ->middleware(['signed', 'throttle:30,1'])
    ->name('boleto.pdf');
// Livro digital ganho no pedido (Promoção PDFs, 2026-10-21): link com token
// único do e-mail e da página do pedido, abre sem login (2026-10-22). O GET
// mostra os termos de uso e conta a tentativa; o PDF sai no POST do
// "Concordar e baixar", uma vez só (LivroDownloadToken).
Route::get('/livros/baixar/{token}', [CheckoutController::class, 'livroDoPedido'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:30,1')
    ->name('livros.download');
Route::post('/livros/baixar/{token}', [CheckoutController::class, 'aceitarLivroDoPedido'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:30,1')
    ->name('livros.download.aceitar');
// Link assinado antigo (e-mails de 21 e 22/10): leva ao link com token do
// livro, que continua valendo para um download só.
Route::get('/pedidos/{order}/livros/{livro}', [CheckoutController::class, 'livroDoLinkAntigo'])
    ->whereNumber(['order', 'livro'])
    ->middleware(['signed', 'throttle:30,1'])
    ->name('pedidos.livro.baixar');

// Área de conta do usuário autenticado — acessível tanto pela loja quanto
// pelo painel admin, sempre operando sobre o próprio usuário logado.
Route::middleware('auth')->group(function () {
    Route::get('/perfil', [ProfileController::class, 'edit'])->name('perfil.editar');
    Route::put('/perfil', [ProfileController::class, 'update'])->name('perfil.atualizar');
    // Mesma tela, mas abrindo o perfil de outro usuário — o controller exige
    // que quem está logado seja admin sempre que o alvo não for ele mesmo.
    Route::get('/perfil/usuario/{user}', [ProfileController::class, 'edit'])->name('perfil.editar-outro');
    Route::put('/perfil/usuario/{user}', [ProfileController::class, 'update'])->name('perfil.atualizar-outro');
    Route::put('/perfil/senha', [ProfilePasswordController::class, 'update'])->name('perfil.senha.atualizar');
    Route::post('/perfil/avatar', [ProfileAvatarController::class, 'store'])->name('perfil.avatar.adicionar');
    Route::delete('/perfil/avatar', [ProfileAvatarController::class, 'destroy'])->name('perfil.avatar.remover');
    Route::post('/perfil/enderecos', [ProfileAddressController::class, 'store'])->name('perfil.enderecos.adicionar');
    Route::put('/perfil/enderecos/{address}', [ProfileAddressController::class, 'update'])->whereNumber('address')->name('perfil.enderecos.atualizar');
    Route::delete('/perfil/enderecos/{address}', [ProfileAddressController::class, 'destroy'])->whereNumber('address')->name('perfil.enderecos.remover');

    Route::get('/configuracoes', [SettingsController::class, 'edit'])->name('configuracoes.editar');

    Route::get('/notificacoes', [NotificationController::class, 'index'])->name('notificacoes.listar');
    Route::get('/notificacoes/{notification}', [NotificationController::class, 'show'])->whereUuid('notification')->name('notificacoes.ver');
    Route::post('/notificacoes/{notification}/lida', [NotificationController::class, 'markRead'])->name('notificacoes.lida');
    Route::post('/notificacoes/ler-todas', [NotificationController::class, 'markAllRead'])->name('notificacoes.ler-todas');
    Route::delete('/notificacoes/excluir-todas', [NotificationController::class, 'destroyAll'])->name('notificacoes.excluir-todas');
    Route::delete('/notificacoes/{notification}', [NotificationController::class, 'destroy'])->name('notificacoes.excluir');
});

// Vids no servidor (2026-11-20): o nginx pergunta aqui, a cada pedido para
// /vids/, se quem está logado pode usar (auth_request: 204 libera, 401 barra).
// Fora do grupo do admin porque o 'auth' de lá redireciona (302), e o
// auth_request do nginx só entende 2xx, 401 e 403.
Route::get('/admin/vids/acesso', function (\Illuminate\Http\Request $request) {
    $usuario = $request->user();
    $pode = $usuario && $usuario->isStaff() && \App\Support\Rbac\Permissions::has($usuario, 'cadastros.view');

    return response()->noContent($pode ? 204 : 401);
})->name('admin.vids.acesso');

// App de celular das conversas (PWA, 29/11/2026): manifesto e service worker
// públicos (não têm dado nenhum). A tela e a inscrição do aviso ficam no grupo admin.
Route::get('/admin/app/whatsapp/manifest.webmanifest', [\App\Modules\Admin\Http\Controllers\WhatsAppAppController::class, 'manifesto'])->name('admin.app.whatsapp.manifesto');
Route::get('/admin/app/whatsapp/sw.js', [\App\Modules\Admin\Http\Controllers\WhatsAppAppController::class, 'serviceWorker'])->name('admin.app.whatsapp.sw');

Route::prefix('admin')->name('admin.')->middleware(['auth', 'staff'])->group(function () {
    // Filas (Horizon) aberto dentro do admin (pedido 2026-10-11).
    Route::inertia('filas', 'Admin/Filas/Index')->middleware('admin')->name('filas');
    // Sistema > Arquivos (Bunny) (Lira, 15/12/2026): zona genesis-media do Bunny
    // Storage (listar, enviar em pedaços, baixar, ver, editar, mover, excluir). Só admin.
    Route::middleware('admin')->prefix('arquivos-bunny')->name('arquivos-bunny.')
        ->controller(\App\Modules\Admin\Http\Controllers\ArquivosBunnyController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('listar', 'listar')->name('listar');
            Route::get('contar', 'contar')->name('contar');
            Route::post('pasta', 'criarPasta')->name('pasta');
            Route::post('upload/pedaco', 'pedaco')->name('upload.pedaco');
            Route::post('upload/finalizar', 'finalizar')->name('upload.finalizar');
            Route::post('upload/cancelar', 'cancelar')->name('upload.cancelar');
            Route::get('baixar', 'baixar')->name('baixar');
            Route::get('ver', 'ver')->name('ver');
            Route::get('conteudo', 'conteudo')->name('conteudo');
            Route::put('conteudo', 'salvarConteudo')->name('conteudo.salvar');
            Route::post('mover', 'mover')->name('mover');
            Route::delete('excluir', 'excluir')->name('excluir');
        });
    // Apps de vendas KazaKora e FerraKora (2026-11-19): a página de cada app
    // (/app/<app>/, repositório próprio) inscreve o aparelho no Web Push.
    Route::middleware('admin')->prefix('vendas-app/{app}')->name('vendas-app.')
        ->whereIn('app', \App\Modules\Notifications\Push\AppsDeVendas::TODOS)
        ->controller(\App\Modules\Notifications\Push\Http\AppVendasController::class)->group(function () {
            Route::get('entrar', 'entrar')->name('entrar');
            Route::get('estado', 'estado')->name('estado');
            Route::post('inscrever', 'inscrever')->middleware('throttle:20,1')->name('inscrever');
            Route::post('cancelar', 'cancelar')->middleware('throttle:20,1')->name('cancelar');
            Route::post('teste', 'teste')->middleware('throttle:6,1')->name('teste');
        });
    Route::get('/', [DashboardController::class, 'index'])->name('painel');
    // Painel por grupo (Lira, 17/11/2026): Marketplaces ou E-commerces, abre o
    // Resultado (financeiro) ou os Indicadores, conforme a permissão.
    Route::get('painel/{grupo}', [DashboardController::class, 'grupo'])
        ->whereIn('grupo', array_keys(\App\Modules\Financeiro\Support\GruposDeCanais::SLUGS))
        ->name('painel.grupo');
    // Botões de ação do diagnóstico do Cauê (pedido 2026-10-14): mexem na Shopee, só admin.
    Route::post('diagnostico/shopee/acao', [DiagnosticoAcaoController::class, 'shopee'])->middleware('admin')->name('diagnostico.shopee.acao');
    Route::get('diagnostico/shopee/{itemId}/modelos', [DiagnosticoAcaoController::class, 'modelos'])->middleware('admin')->name('diagnostico.shopee.modelos');

    Route::resource('produtos', ProductController::class)->except('show')
        ->parameters(['produtos' => 'product'])
        ->names([
            'index' => 'produtos.listar',
            'create' => 'produtos.criar',
            'store' => 'produtos.armazenar',
            'edit' => 'produtos.editar',
            'update' => 'produtos.atualizar',
            'destroy' => 'produtos.excluir',
        ])
        ->middlewareFor(['create', 'store'], 'permission:cadastros.create')
        ->middlewareFor(['edit', 'update'], 'permission:cadastros.edit')
        ->middlewareFor('destroy', 'permission:cadastros.delete');

    // Produtos › SKU de expedição (pedido do Lira 21/12/2026): o mesmo item
    // físico com um SKU só na separação, venda de qualquer canal.
    Route::get('sku-expedicao', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'index'])
        ->middleware('permission:cadastros.view')->name('sku-expedicao.ver');
    Route::post('sku-expedicao/{product}/ligar', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'ligar'])
        ->whereNumber('product')->middleware('permission:cadastros.edit')->name('sku-expedicao.ligar');
    Route::post('sku-expedicao/{product}/desligar', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'desligar'])
        ->whereNumber('product')->middleware('permission:cadastros.edit')->name('sku-expedicao.desligar');
    Route::post('sku-expedicao/{product}/sku', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'skuLegivel'])
        ->whereNumber('product')->middleware('permission:cadastros.edit')->name('sku-expedicao.sku');
    Route::post('sku-expedicao/nao-sao-o-mesmo', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'naoSaoOMesmo'])
        ->middleware('permission:cadastros.edit')->name('sku-expedicao.nao-sao-o-mesmo');
    Route::post('sku-expedicao/{product}/variacao', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'variacao'])
        ->whereNumber('product')->middleware('permission:cadastros.edit')->name('sku-expedicao.variacao');
    Route::post('sku-expedicao/{product}/kit', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'kit'])
        ->whereNumber('product')->middleware('permission:cadastros.edit')->name('sku-expedicao.kit');
    Route::post('sku-expedicao/anuncio', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'trocarAnuncio'])
        ->middleware('permission:cadastros.edit')->name('sku-expedicao.anuncio');
    Route::post('sku-expedicao/{product}/variacao-de', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'ligarComoVariacao'])
        ->whereNumber('product')->middleware('permission:cadastros.edit')->name('sku-expedicao.variacao-de');
    Route::post('sku-expedicao/variacao-solta/ignorar', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'ignorarVariacaoSolta'])
        ->middleware('permission:cadastros.edit')->name('sku-expedicao.variacao-solta.ignorar');
    Route::post('sku-expedicao/item/{item}/produto', [\App\Modules\Admin\Http\Controllers\SkuExpedicaoController::class, 'vincularItem'])
        ->whereNumber('item')->middleware('permission:cadastros.edit')->name('sku-expedicao.item');

    Route::post('produtos/sku-preview', [ProductController::class, 'previewSku'])
        ->name('produtos.sku-preview')
        ->middleware('permission:cadastros.create');

    Route::resource('categorias', CategoryController::class)->except('show')
        ->parameters(['categorias' => 'category'])
        ->names([
            'index' => 'categorias.listar',
            'create' => 'categorias.criar',
            'store' => 'categorias.armazenar',
            'edit' => 'categorias.editar',
            'update' => 'categorias.atualizar',
            'destroy' => 'categorias.excluir',
        ])
        ->middlewareFor(['create', 'store'], 'permission:cadastros.create')
        ->middlewareFor(['edit', 'update'], 'permission:cadastros.edit')
        ->middlewareFor('destroy', 'permission:cadastros.delete');

    Route::resource('banners', BannerController::class)->except(['show', 'create'])
        ->parameters(['banners' => 'banner'])
        ->names([
            'index' => 'banners.listar',
            'store' => 'banners.armazenar',
            'edit' => 'banners.editar',
            'update' => 'banners.atualizar',
            'destroy' => 'banners.excluir',
        ])
        ->middlewareFor('store', 'permission:cadastros.create')
        ->middlewareFor(['edit', 'update'], 'permission:cadastros.edit')
        ->middlewareFor('destroy', 'permission:cadastros.delete');

    Route::resource('avaliacoes', AdminReviewController::class)->only(['index', 'show', 'edit', 'update', 'destroy'])
        ->parameters(['avaliacoes' => 'review'])
        ->names([
            'index' => 'avaliacoes.listar',
            'show' => 'avaliacoes.exibir',
            'edit' => 'avaliacoes.editar',
            'update' => 'avaliacoes.atualizar',
            'destroy' => 'avaliacoes.excluir',
        ])
        ->middlewareFor(['index', 'show'], 'permission:cadastros.view')
        ->middlewareFor(['edit', 'update'], 'permission:cadastros.edit')
        ->middlewareFor('destroy', 'permission:cadastros.delete');

    // Cupons de desconto + disparo em lote (pedido 2026-10-10).
    Route::get('cupons', [CouponController::class, 'index'])->middleware('permission:cadastros.view')->name('cupons.listar');
    Route::post('cupons', [CouponController::class, 'store'])->middleware('permission:cadastros.create')->name('cupons.armazenar');
    Route::put('cupons/{coupon}', [CouponController::class, 'update'])->middleware('permission:cadastros.edit')->name('cupons.atualizar');
    Route::patch('cupons/{coupon}/ativo', [CouponController::class, 'toggle'])->middleware('permission:cadastros.edit')->name('cupons.alternar');
    Route::delete('cupons/{coupon}', [CouponController::class, 'destroy'])->middleware('permission:cadastros.delete')->name('cupons.excluir');
    Route::get('cupons/{coupon}/disparo', [CouponController::class, 'disparo'])->middleware('permission:cadastros.view')->name('cupons.disparo');
    Route::get('cupons/{coupon}/publico', [CouponController::class, 'contarPublico'])->middleware('permission:cadastros.view')->name('cupons.publico');
    Route::post('cupons/{coupon}/disparo', [CouponController::class, 'disparar'])->middleware('permission:cadastros.create')->name('cupons.disparar');

    // Ofertas Relâmpago por empresa (pedido 2026-10-14): mesmas permissões dos cupons.
    Route::get('ofertas-relampago', [OfertaRelampagoController::class, 'index'])->middleware('permission:cadastros.view')->name('ofertas-relampago.listar');
    Route::get('ofertas-relampago/produtos', [OfertaRelampagoController::class, 'produtos'])->middleware('permission:cadastros.view')->name('ofertas-relampago.produtos');
    Route::get('ofertas-relampago/previa', [OfertaRelampagoController::class, 'previa'])->middleware('permission:cadastros.view')->name('ofertas-relampago.previa');
    // Botão "Preço com 22% de lucro" (pedido do Lira 27/11/2026).
    Route::get('ofertas-relampago/lucro-22', [OfertaRelampagoController::class, 'lucro22'])->middleware('permission:cadastros.view')->name('ofertas-relampago.lucro22');
    Route::post('ofertas-relampago', [OfertaRelampagoController::class, 'store'])->middleware('permission:cadastros.create')->name('ofertas-relampago.armazenar');
    Route::put('ofertas-relampago/{oferta}', [OfertaRelampagoController::class, 'update'])->whereNumber('oferta')->middleware('permission:cadastros.edit')->name('ofertas-relampago.atualizar');
    Route::patch('ofertas-relampago/{oferta}/ativo', [OfertaRelampagoController::class, 'alternar'])->whereNumber('oferta')->middleware('permission:cadastros.edit')->name('ofertas-relampago.alternar');
    Route::delete('ofertas-relampago/{oferta}', [OfertaRelampagoController::class, 'destroy'])->whereNumber('oferta')->middleware('permission:cadastros.delete')->name('ofertas-relampago.excluir');

    // Entregáveis (pedido 2026-10-20): livros digitais (PDF) e sorteios na página do produto.
    Route::get('entregaveis/produtos', [LivroDigitalController::class, 'produtos'])->middleware('permission:cadastros.view')->name('entregaveis.produtos');
    Route::get('entregaveis/livros-digitais', [LivroDigitalController::class, 'index'])->middleware('permission:cadastros.view')->name('entregaveis.livros.listar');
    Route::post('entregaveis/livros-digitais', [LivroDigitalController::class, 'store'])->middleware('permission:cadastros.create')->name('entregaveis.livros.armazenar');
    Route::put('entregaveis/livros-digitais/{livro}', [LivroDigitalController::class, 'update'])->whereNumber('livro')->middleware('permission:cadastros.edit')->name('entregaveis.livros.atualizar');
    Route::patch('entregaveis/livros-digitais/email-pedido', [LivroDigitalController::class, 'alternarEmail'])->middleware('permission:cadastros.edit')->name('entregaveis.livros.email');
    Route::patch('entregaveis/livros-digitais/{livro}/ativo', [LivroDigitalController::class, 'alternar'])->whereNumber('livro')->middleware('permission:cadastros.edit')->name('entregaveis.livros.alternar');
    Route::get('entregaveis/livros-digitais/{livro}/pdf', [LivroDigitalController::class, 'baixar'])->whereNumber('livro')->middleware('permission:cadastros.view')->name('entregaveis.livros.baixar');
    Route::delete('entregaveis/livros-digitais/{livro}', [LivroDigitalController::class, 'destroy'])->whereNumber('livro')->middleware('permission:cadastros.delete')->name('entregaveis.livros.excluir');
    // Fila de PDFs de brinde (pedido do Lira 20/11/2026): a fila inteira e a aba "Brindes (PDF)" do produto.
    Route::get('entregaveis/fila-pdfs', [PdfBrindeController::class, 'index'])->middleware('permission:cadastros.view')->name('entregaveis.fila.listar');
    Route::post('entregaveis/fila-pdfs/montar', [PdfBrindeController::class, 'montarParaTodos'])->middleware('permission:cadastros.create')->name('entregaveis.fila.montar');
    Route::get('produtos/{product}/brindes', [PdfBrindeController::class, 'doProduto'])->middleware('permission:cadastros.view')->name('produtos.brindes');
    Route::post('produtos/{product}/brindes/sugerir', [PdfBrindeController::class, 'sugerir'])->middleware('permission:cadastros.create')->name('produtos.brindes.sugerir');
    Route::post('produtos/{product}/brindes/fila', [PdfBrindeController::class, 'store'])->middleware('permission:cadastros.create')->name('produtos.brindes.fila.criar');
    Route::post('produtos/{product}/brindes/livros/{livro}', [PdfBrindeController::class, 'ligar'])->whereNumber('livro')->middleware('permission:cadastros.edit')->name('produtos.brindes.ligar');
    Route::delete('produtos/{product}/brindes/livros/{livro}', [PdfBrindeController::class, 'desligar'])->whereNumber('livro')->middleware('permission:cadastros.edit')->name('produtos.brindes.desligar');
    Route::put('entregaveis/fila-pdfs/{item}', [PdfBrindeController::class, 'update'])->whereNumber('item')->middleware('permission:cadastros.edit')->name('entregaveis.fila.atualizar');
    Route::post('entregaveis/fila-pdfs/{item}/aprovar', [PdfBrindeController::class, 'aprovar'])->whereNumber('item')->middleware('permission:cadastros.edit')->name('entregaveis.fila.aprovar');
    Route::post('entregaveis/fila-pdfs/{item}/devolver', [PdfBrindeController::class, 'devolver'])->whereNumber('item')->middleware('permission:cadastros.edit')->name('entregaveis.fila.devolver');
    Route::delete('entregaveis/fila-pdfs/{item}', [PdfBrindeController::class, 'destroy'])->whereNumber('item')->middleware('permission:cadastros.delete')->name('entregaveis.fila.excluir');
    Route::get('entregaveis/sorteios', [SorteioController::class, 'index'])->middleware('permission:cadastros.view')->name('entregaveis.sorteios.listar');
    Route::post('entregaveis/sorteios', [SorteioController::class, 'store'])->middleware('permission:cadastros.create')->name('entregaveis.sorteios.armazenar');
    Route::put('entregaveis/sorteios/{sorteio}', [SorteioController::class, 'update'])->whereNumber('sorteio')->middleware('permission:cadastros.edit')->name('entregaveis.sorteios.atualizar');
    Route::patch('entregaveis/sorteios/{sorteio}/ativo', [SorteioController::class, 'alternar'])->whereNumber('sorteio')->middleware('permission:cadastros.edit')->name('entregaveis.sorteios.alternar');
    Route::delete('entregaveis/sorteios/{sorteio}', [SorteioController::class, 'destroy'])->whereNumber('sorteio')->middleware('permission:cadastros.delete')->name('entregaveis.sorteios.excluir');

    // Vender › Promoções (pedido 2026-10-21): regras da Promoção Airfryer e da Promoção PDFs.
    // Tela inicial (2026-10-21): Airfryer e PDFs lado a lado, com a chave, a imagem e os produtos da página do produto.
    Route::get('promocoes', [PromocaoController::class, 'index'])->middleware('permission:cadastros.view')->name('promocoes.listar');
    // Nova promoção pela lista (2026-10-21): o menu abre direto a lista, que cria outras além de Airfryer e PDFs.
    Route::post('promocoes', [PromocaoController::class, 'store'])->middleware('permission:cadastros.edit')->name('promocoes.armazenar');
    Route::patch('promocoes/{slug}/pagina-produto', [PromocaoController::class, 'paginaProduto'])->whereIn('slug', ['airfryer', 'pdfs'])->middleware('permission:cadastros.edit')->name('promocoes.pagina-produto');
    Route::patch('promocoes/{slug}/quadro', [PromocaoController::class, 'quadro'])->whereIn('slug', ['airfryer', 'pdfs'])->middleware('permission:cadastros.edit')->name('promocoes.quadro');
    Route::post('promocoes/{slug}/imagem', [PromocaoController::class, 'imagem'])->whereIn('slug', ['airfryer', 'pdfs'])->middleware('permission:cadastros.edit')->name('promocoes.imagem');
    Route::post('promocoes/{slug}/produtos', [PromocaoController::class, 'adicionarProduto'])->whereIn('slug', ['airfryer', 'pdfs'])->middleware('permission:cadastros.edit')->name('promocoes.produtos.adicionar');
    Route::patch('promocoes/{slug}/produtos/{ligacao}', [PromocaoController::class, 'alternarProduto'])->whereIn('slug', ['airfryer', 'pdfs'])->whereNumber('ligacao')->middleware('permission:cadastros.edit')->name('promocoes.produtos.alternar');
    Route::delete('promocoes/{slug}/produtos/{ligacao}', [PromocaoController::class, 'removerProduto'])->whereIn('slug', ['airfryer', 'pdfs'])->whereNumber('ligacao')->middleware('permission:cadastros.edit')->name('promocoes.produtos.remover');
    Route::get('promocoes/{slug}', [PromocaoController::class, 'show'])->where('slug', '[a-z0-9-]+')->middleware('permission:cadastros.view')->name('promocoes.exibir');
    Route::put('promocoes/{slug}', [PromocaoController::class, 'update'])->where('slug', '[a-z0-9-]+')->middleware('permission:cadastros.edit')->name('promocoes.atualizar');
    // Excluir promoção (2026-10-21): só as criadas pela lista; Airfryer e PDFs controlam os quadros da página do produto.
    Route::delete('promocoes/{slug}', [PromocaoController::class, 'destroy'])->where('slug', '[a-z0-9-]+')->middleware('permission:cadastros.edit')->name('promocoes.excluir');

    Route::get('notificacoes-promocionais', [PromotionalNotificationController::class, 'index'])
        ->middleware('permission:cadastros.view')
        ->name('notificacoes-promocionais.listar');
    Route::post('notificacoes-promocionais', [PromotionalNotificationController::class, 'store'])
        ->middleware('permission:cadastros.create')
        ->name('notificacoes-promocionais.armazenar');

    // Logos e favicon da loja (pedido 2026-10-10).
    Route::post('banners/marca', [BannerController::class, 'salvarMarca'])
        ->middleware('permission:cadastros.edit')
        ->name('banners.marca');
    Route::patch('banners/{banner}/subir', [BannerController::class, 'moveUp'])
        ->middleware('permission:cadastros.edit')
        ->name('banners.subir');
    Route::patch('banners/{banner}/descer', [BannerController::class, 'moveDown'])
        ->middleware('permission:cadastros.edit')
        ->name('banners.descer');

    Route::get('concorrencia', [CompetitorAnalysisController::class, 'index'])
        ->name('concorrencia.listar')
        ->middleware('permission:cadastros.view');

    Route::get('precificacao', [PricingCalculatorController::class, 'index'])
        ->name('precificacao.calculadora')
        ->middleware('permission:cadastros.view');

    // Calculadora de importação (2026-10-12): só calcula, não grava nada.
    Route::get('calculadora-importacao', [\App\Modules\Admin\Http\Controllers\CalculadoraImportacaoController::class, 'index'])
        ->name('calculadora-importacao')
        ->middleware('permission:cadastros.view');
    Route::get('calculadora-importacao/cotacao', [\App\Modules\Admin\Http\Controllers\CalculadoraImportacaoController::class, 'cotacao'])
        ->name('calculadora-importacao.cotacao')
        ->middleware('permission:cadastros.view');

    Route::resource('fornecedores', SupplierController::class)->except('show')
        ->parameters(['fornecedores' => 'supplier'])
        ->names([
            'index' => 'fornecedores.listar',
            'create' => 'fornecedores.criar',
            'store' => 'fornecedores.armazenar',
            'edit' => 'fornecedores.editar',
            'update' => 'fornecedores.atualizar',
            'destroy' => 'fornecedores.excluir',
        ])
        ->middlewareFor(['create', 'store'], 'permission:cadastros.create')
        ->middlewareFor(['edit', 'update'], 'permission:cadastros.edit')
        ->middlewareFor('destroy', 'permission:cadastros.delete');

    Route::resource('centros-de-custo', CostCenterController::class)->except('show')
        ->parameters(['centros-de-custo' => 'cost_center'])
        ->names([
            'index' => 'centros-de-custo.listar',
            'create' => 'centros-de-custo.criar',
            'store' => 'centros-de-custo.armazenar',
            'edit' => 'centros-de-custo.editar',
            'update' => 'centros-de-custo.atualizar',
            'destroy' => 'centros-de-custo.excluir',
        ])
        ->middlewareFor(['create', 'store'], 'permission:cadastros.create')
        ->middlewareFor(['edit', 'update'], 'permission:cadastros.edit')
        ->middlewareFor('destroy', 'permission:cadastros.delete');

    Route::put('produtos/{product}/fiscal', [ProductFiscalController::class, 'update'])->name('produtos.fiscal.atualizar');
    Route::post('produtos/{product}/conteudo-anuncio', [ProductController::class, 'regenerateAdContent'])->middleware('throttle:10,1')->name('produtos.conteudo-anuncio.gerar');
    Route::post('produtos/{product}/descricao-ia', [ProductController::class, 'descricaoPelasFotos'])->middleware('throttle:10,1')->name('produtos.descricao-ia');
    Route::get('produtos/{product}/descricao-ia/{pedido}', [ProductController::class, 'descricaoPelasFotosClaude'])->whereNumber('pedido')->name('produtos.descricao-ia.claude');
    Route::put('produtos/{product}/logistica', [ProductLogisticsController::class, 'update'])->name('produtos.logistica.atualizar');
    Route::put('produtos/{product}/brinde-fisico', [ProductBrindeFisicoController::class, 'update'])->name('produtos.brinde-fisico.atualizar');
    Route::put('produtos/{product}/descontos-quantidade', [ProductQuantityDiscountController::class, 'update'])->name('produtos.descontos-quantidade.atualizar');
    Route::post('produtos/{product}/imagens', [ProductImageController::class, 'store'])->name('produtos.imagens.adicionar');
    Route::put('produtos/{product}/imagens/ordem', [ProductImageController::class, 'reorder'])->name('produtos.imagens.ordenar');
    Route::put('produtos/{product}/imagens/variacao', [ProductImageController::class, 'variacao'])->name('produtos.imagens.variacao');
    Route::delete('produtos/{product}/imagens/{image}', [ProductImageController::class, 'destroy'])->name('produtos.imagens.remover');
    Route::post('produtos/{product}/video', [ProductVideoController::class, 'store'])->name('produtos.video.adicionar');
    Route::delete('produtos/{product}/video', [ProductVideoController::class, 'destroy'])->name('produtos.video.remover');
    Route::put('produtos/{product}/canais/{channel}', [ProductChannelController::class, 'update'])->name('produtos.canais.atualizar');
    Route::put('produtos/{product}/canais/{channel}/preco', [ProductChannelController::class, 'updatePrice'])->name('produtos.canais.preco');
    Route::post('produtos/{product}/canais/{channel}/sincronizar', [ProductChannelController::class, 'sync'])->name('produtos.canais.sincronizar');
    Route::delete('produtos/{product}/canais/{channel}', [ProductChannelController::class, 'destroy'])->name('produtos.canais.excluir');
    Route::post('produtos/{product}/variacoes/vincular', [ProductController::class, 'attachVariation'])->name('produtos.variacoes.vincular');
    Route::post('produtos/{product}/variacoes/desvincular', [ProductController::class, 'detachVariation'])->name('produtos.variacoes.desvincular');

    Route::get('pedidos', [AdminOrderController::class, 'index'])->name('pedidos.listar');
    // Pedidos do site Beauty Kora (2026-10-12): tabela própria, fora de orders.
    Route::get('pedidos-beautykora', [BeautyKoraPedidoController::class, 'index'])
        ->name('pedidos-beautykora.listar')
        ->middleware('permission:pedidos.view');
    Route::patch('pedidos-beautykora/{pedido}/status', [BeautyKoraPedidoController::class, 'status'])
        ->name('pedidos-beautykora.status')
        ->middleware('permission:pedidos.edit');
    Route::post('pedidos/corrigir-etiquetas-hoje', [AdminOrderController::class, 'fixTodaysLabels'])
        ->name('pedidos.corrigir-etiquetas-hoje')
        ->middleware('permission:pedidos.edit');
    Route::get('pedidos/criar', [ManualOrderController::class, 'create'])
        ->name('pedidos.criar')
        ->middleware('permission:pedidos.edit');
    Route::post('pedidos/criar', [ManualOrderController::class, 'store'])
        ->name('pedidos.criar.armazenar')
        ->middleware('permission:pedidos.edit');
    Route::get('pedidos/{order}', [AdminOrderController::class, 'show'])->name('pedidos.exibir');
    // Vídeo da embalagem gravado no KoraSync (2026-10-11): assistir/baixar.
    // Todos os vídeos da embalagem numa página só (2026-10-13).
    Route::get('videos-embalagem', [VideosEmbalagemController::class, 'index'])
        ->name('videos-embalagem.listar')
        ->middleware('permission:pedidos.view');
    // O que o KoraSync grava: todos, nenhum ou só produtos/categorias escolhidos (2026-10-13).
    Route::put('videos-embalagem/regra', [VideosEmbalagemController::class, 'salvarRegra'])
        ->name('videos-embalagem.regra')
        ->middleware('permission:pedidos.edit');
    Route::get('pedidos/{order}/videos/{packingVideo}', [AdminOrderController::class, 'packingVideo'])->name('pedidos.video');
    Route::patch('pedidos/{order}', [AdminOrderController::class, 'update'])
        ->name('pedidos.atualizar')
        ->middleware('permission:pedidos.edit');
    // Botão "Cancelar pedido" com motivo e prévia do que acontece (2026-10-17).
    Route::post('pedidos/{order}/cancelar', [AdminOrderController::class, 'cancel'])
        ->name('pedidos.cancelar')
        ->middleware('permission:pedidos.edit');
    // Botão "Reenviar estorno" do pedido cancelado ainda cobrado (2026-10-18, #3219).
    Route::post('pedidos/{order}/reenviar-estorno', [AdminOrderController::class, 'reenviarEstorno'])
        ->name('pedidos.reenviar-estorno')
        ->middleware('permission:pedidos.edit');
    // Corrigir o endereço de entrega com histórico do digitado (2026-11-17, #4246).
    Route::patch('pedidos/{order}/endereco', [AdminOrderController::class, 'updateEndereco'])
        ->name('pedidos.endereco')
        ->middleware('permission:pedidos.edit');
    // Marca ou desmarca o pedido como amostra: fora do faturamento e das vendas (Lira, 2026-11-12, #4108).
    Route::post('pedidos/{order}/amostra', [AdminOrderController::class, 'amostra'])
        ->name('pedidos.amostra')
        ->middleware('permission:pedidos.edit');
    Route::patch('pedidos/{order}/itens', [AdminOrderController::class, 'updateItems'])
        ->name('pedidos.itens.atualizar')
        ->middleware('permission:pedidos.edit');
    // Código do fornecedor estrangeiro (dropshipping) e rastreio internacional (28/11/2026).
    Route::post('pedidos/{order}/rastreio-internacional', [\App\Modules\Admin\Http\Controllers\RastreioInternacionalController::class, 'store'])
        ->name('pedidos.rastreio-internacional')
        ->middleware(['permission:pedidos.edit', 'throttle:20,1']);
    Route::post('pedidos/{order}/rastreio-internacional/consultar', [\App\Modules\Admin\Http\Controllers\RastreioInternacionalController::class, 'consultar'])
        ->name('pedidos.rastreio-internacional.consultar')
        ->middleware(['permission:pedidos.edit', 'throttle:10,1']);
    Route::delete('pedidos/{order}/rastreio-internacional/{rastreio}', [\App\Modules\Admin\Http\Controllers\RastreioInternacionalController::class, 'destroy'])
        ->name('pedidos.rastreio-internacional.remover')
        ->middleware('permission:pedidos.edit');
    Route::post('pedidos/{order}/verificar-etiqueta', [AdminOrderController::class, 'checkLabel'])
        ->name('pedidos.verificar-etiqueta')
        ->middleware('permission:pedidos.edit');
    Route::get('pedidos/{order}/etiqueta/imprimir', [AdminOrderController::class, 'printLabel'])
        ->name('pedidos.etiqueta.imprimir')
        ->middleware('permission:pedidos.view');
    Route::post('pedidos/{order}/nota/emitir', [InvoiceController::class, 'issue'])
        ->name('pedidos.nota.emitir')
        ->middleware('permission:pedidos.edit');
    Route::post('pedidos/{order}/nota/cancelar', [InvoiceController::class, 'cancel'])
        ->name('pedidos.nota.cancelar')
        ->middleware('permission:pedidos.edit');
    Route::post('pedidos/{order}/nota/reenviar-canal', [InvoiceController::class, 'resubmitToChannel'])
        ->name('pedidos.nota.reenviar-canal')
        ->middleware('permission:pedidos.edit');
    Route::get('pedidos/{order}/nota/danfe', [InvoiceController::class, 'danfe'])
        ->name('pedidos.nota.danfe')
        ->middleware('permission:pedidos.view');
    Route::get('pedidos/{order}/nota/xml', [InvoiceController::class, 'xml'])
        ->name('pedidos.nota.xml')
        ->middleware('permission:pedidos.view');

    Route::get('notas-fiscais', [InvoiceController::class, 'index'])
        ->name('notas-fiscais.listar')
        ->middleware('permission:pedidos.view');
    Route::get('notas-fiscais/emitir', [InvoiceManualController::class, 'create'])
        ->name('notas-fiscais.emitir')
        ->middleware('permission:pedidos.edit');
    Route::post('notas-fiscais/emitir', [InvoiceManualController::class, 'store'])
        ->name('notas-fiscais.emitir.armazenar')
        ->middleware('permission:pedidos.edit');
    Route::post('notas-fiscais/sincronizar', [InvoiceController::class, 'syncSefaz'])
        ->name('notas-fiscais.sincronizar')
        ->middleware('permission:pedidos.edit');
    Route::get('notas-fiscais/fechamento', [FiscalClosingController::class, 'index'])
        ->name('notas-fiscais.fechamento')
        ->middleware('permission:pedidos.view');
    Route::get('notas-fiscais/fechamento/{mes}/zip', [FiscalClosingController::class, 'zip'])
        ->where('mes', '\d{4}-\d{2}')
        ->name('notas-fiscais.fechamento.zip')
        ->middleware('permission:pedidos.view');
    Route::get('notas-fiscais/fechamento/{mes}/csv', [FiscalClosingController::class, 'csv'])
        ->where('mes', '\d{4}-\d{2}')
        ->name('notas-fiscais.fechamento.csv')
        ->middleware('permission:pedidos.view');
    Route::post('notas-fiscais/fechamento/enviar', [FiscalClosingController::class, 'send'])
        ->name('notas-fiscais.fechamento.enviar')
        ->middleware('permission:pedidos.edit');
    Route::post('notas-fiscais/fechamento/inutilizar', [FiscalClosingController::class, 'inutilize'])
        ->name('notas-fiscais.fechamento.inutilizar')
        ->middleware('permission:pedidos.edit');
    Route::post('notas-fiscais/fechamento/duplicidades/{ocorrencia}/conferida', [FiscalClosingController::class, 'resolveDuplicate'])
        ->name('notas-fiscais.fechamento.duplicidade')
        ->middleware('permission:pedidos.edit');
    Route::post('notas-fiscais/fechamento/ufesp', [FiscalClosingController::class, 'updateUfesp'])
        ->name('notas-fiscais.fechamento.ufesp')
        ->middleware('permission:pedidos.edit');
    Route::get('notas-fiscais/{invoice}', [InvoiceController::class, 'show'])
        ->name('notas-fiscais.exibir')
        ->middleware('permission:pedidos.view');
    Route::get('notas-fiscais/{invoice}/danfe', [InvoiceController::class, 'danfeForInvoice'])
        ->name('notas-fiscais.danfe')
        ->middleware('permission:pedidos.view');
    Route::get('notas-fiscais/{invoice}/xml', [InvoiceController::class, 'xmlForInvoice'])
        ->name('notas-fiscais.xml')
        ->middleware('permission:pedidos.view');
    Route::post('notas-fiscais/{invoice}/cancelar', [InvoiceController::class, 'cancelInvoice'])
        ->name('notas-fiscais.cancelar')
        ->middleware('permission:pedidos.edit');
    Route::get('notas-fiscais/{invoice}/cancelamento-xml', [InvoiceReturnController::class, 'cancellationXml'])
        ->name('notas-fiscais.cancelamento-xml')
        ->middleware('permission:pedidos.view');
    Route::get('notas-fiscais/{invoice}/declaracao-devolucao', [InvoiceReturnController::class, 'declaration'])
        ->name('notas-fiscais.declaracao-devolucao')
        ->middleware('permission:pedidos.view');
    Route::post('notas-fiscais/{invoice}/devolucao', [InvoiceReturnController::class, 'store'])
        ->name('notas-fiscais.devolucao')
        ->middleware('permission:pedidos.edit');
    Route::post('notas-fiscais/{invoice}/declaracao-assinada', [InvoiceReturnController::class, 'attachDeclaration'])
        ->name('notas-fiscais.declaracao-assinada')
        ->middleware('permission:pedidos.edit');
    Route::get('notas-fiscais/{invoice}/declaracao-assinada', [InvoiceReturnController::class, 'downloadDeclaration'])
        ->name('notas-fiscais.declaracao-assinada.baixar')
        ->middleware('permission:pedidos.view');

    Route::get('clientes', [CustomerController::class, 'index'])->name('clientes.listar');
    // Carrinho abandonado (pedido 2026-10-24); botões de WhatsApp desde 2026-11-23.
    // Desde 25/11/2026 a tela é Leads (tela única); a lista antiga (LeadCheckoutController::index) fica no código.
    Route::get('carrinhos-abandonados', [\App\Modules\Admin\Http\Controllers\LeadsUnicosController::class, 'deCarrinhos'])->middleware('permission:pedidos.view')->name('carrinhos-abandonados.listar');
    // Recuperação de carrinho por WhatsApp pelo painel (pedido do Lira 2026-11-23).
    Route::post('carrinhos-abandonados/whatsapp-todos', [\App\Modules\Admin\Http\Controllers\LeadCheckoutController::class, 'whatsappTodos'])->middleware(['permission:pedidos.edit', 'throttle:6,1'])->name('carrinhos-abandonados.whatsapp-todos');
    Route::post('carrinhos-abandonados/{lead}/whatsapp', [\App\Modules\Admin\Http\Controllers\LeadCheckoutController::class, 'whatsapp'])->middleware(['permission:pedidos.edit', 'throttle:30,1'])->whereNumber('lead')->name('carrinhos-abandonados.whatsapp');
    // Passo a passo do checkout de um carrinho (pedido do Lira 2026-11-23): JSON da janela "Ver fluxo".
    Route::get('carrinhos-abandonados/{lead}/fluxo', [\App\Modules\Admin\Http\Controllers\LeadCheckoutController::class, 'fluxo'])->middleware('permission:pedidos.view')->whereNumber('lead')->name('carrinhos-abandonados.fluxo');
    // Sequência de carrinho abandonado (pedido 2026-11-21): só leitura, quem manda é o comando.
    // Desde 25/11/2026 vai para Leads com o chip Em remarketing (CarrinhoSequenciaController fica no código).
    Route::get('carrinhos-abandonados/sequencia', [\App\Modules\Admin\Http\Controllers\LeadsUnicosController::class, 'daSequencia'])->middleware('permission:pedidos.view')->name('carrinhos-abandonados.sequencia');
    // Newsletter (pedido do Lira 24/11/2026): inscritos, CSV, prévia e teste do resumo do blog só para quem clicou.
    Route::middleware('permission:pedidos.view')->prefix('newsletter')->name('newsletter.')->group(function () {
        Route::get('/', [\App\Modules\Admin\Http\Controllers\NewsletterAdminController::class, 'index'])->name('listar');
        Route::get('exportar', [\App\Modules\Admin\Http\Controllers\NewsletterAdminController::class, 'exportar'])->middleware('throttle:10,1')->name('exportar');
        Route::get('previa', [\App\Modules\Admin\Http\Controllers\NewsletterAdminController::class, 'previa'])->name('previa');
        Route::post('teste', [\App\Modules\Admin\Http\Controllers\NewsletterAdminController::class, 'teste'])->middleware('throttle:5,1')->name('teste');
    });
    // Leads de materiais gratuitos (26/11/2026): quem baixou o Guia de Viagem da FerraKora, com origem e UTMs.
    Route::get('leads-materiais', [\App\Modules\Admin\Http\Controllers\LeadsMateriaisController::class, 'index'])->middleware('permission:pedidos.view')->name('leads-materiais.listar');
    Route::get('leads-materiais/exportar', [\App\Modules\Admin\Http\Controllers\LeadsMateriaisController::class, 'exportar'])->middleware(['permission:pedidos.view', 'throttle:10,1'])->name('leads-materiais.exportar');
    // Leads (pedido 2026-11-06): o que o cliente digita no checkout, campo a campo, atualizando sozinho. Só leitura.
    // Leads, tela única (plano do Lira 25/11/2026): Leads + Carrinhos abandonados + Sequência numa lista só.
    // A lista antiga (LeadsController::index) fica no código; o /fluxo antigo continua.
    Route::get('leads', [\App\Modules\Admin\Http\Controllers\LeadsUnicosController::class, 'index'])->middleware('permission:pedidos.view')->name('leads.listar');
    Route::get('leads/{lead}/fluxo', [\App\Modules\Admin\Http\Controllers\LeadsController::class, 'fluxo'])->middleware('permission:pedidos.view')->whereNumber('lead')->name('leads.fluxo');
    Route::post('leads/antecipar-todos', [\App\Modules\Admin\Http\Controllers\LeadsUnicosController::class, 'anteciparTodos'])->middleware(['permission:pedidos.edit', 'throttle:6,1'])->name('leads.antecipar-todos');
    Route::get('leads/{chave}/remarketing', [\App\Modules\Admin\Http\Controllers\LeadsUnicosController::class, 'remarketing'])->middleware('permission:pedidos.view')->where('chave', '[lcs][0-9]+')->name('leads.remarketing');
    Route::get('leads/{chave}/jornada', [\App\Modules\Admin\Http\Controllers\LeadsUnicosController::class, 'jornada'])->middleware('permission:pedidos.view')->where('chave', '[lcs][0-9]+')->name('leads.jornada');
    Route::post('leads/{chave}/antecipar', [\App\Modules\Admin\Http\Controllers\LeadsUnicosController::class, 'antecipar'])->middleware(['permission:pedidos.edit', 'throttle:30,1'])->where('chave', '[lcs][0-9]+')->name('leads.antecipar');
    // Rota de teste da tela única (25/11/2026): vai para /admin/leads com os mesmos filtros.
    Route::get('leads-v2', [\App\Modules\Admin\Http\Controllers\LeadsUnicosController::class, 'daV2'])->middleware('permission:pedidos.view')->name('leads-v2.listar');
    Route::get('clientes/{document}', [CustomerController::class, 'show'])->name('clientes.exibir');
    // Clientes dos sites (pedido do Lira 2026-11-16): contas criadas na KazaKora e na FerraKora. Só leitura.
    Route::middleware('permission:pedidos.view')->prefix('clientes-dos-sites')->name('clientes-dos-sites.')->group(function () {
        Route::get('/', [\App\Modules\Admin\Http\Controllers\ClientesDosSitesController::class, 'index'])->name('listar');
        Route::get('exportar', [\App\Modules\Admin\Http\Controllers\ClientesDosSitesController::class, 'exportar'])->middleware('throttle:10,1')->name('exportar');
        Route::get('{site}/{cliente}', [\App\Modules\Admin\Http\Controllers\ClientesDosSitesController::class, 'show'])
            ->whereIn('site', ['kazakora', 'ferrakora'])->whereNumber('cliente')->name('exibir');
        // Linha do tempo completa (26/11/2026): navegação, logins e mensagens, só admin.
        Route::get('{site}/{cliente}/historico', [\App\Modules\Admin\Http\Controllers\ClientesDosSitesController::class, 'historico'])
            ->middleware('admin')->whereIn('site', ['kazakora', 'ferrakora'])->whereNumber('cliente')->name('historico');
    });

    Route::get('empresa', [CompanyController::class, 'edit'])->name('empresa.editar');
    Route::put('empresa', [CompanyController::class, 'update'])->name('empresa.atualizar');

    Route::get('pagamentos', [PaymentSettingsController::class, 'edit'])->name('pagamentos.editar');
    Route::put('pagamentos', [PaymentSettingsController::class, 'update'])->name('pagamentos.atualizar');

    // Gestão
    Route::middleware('permission:relatorios.view')->group(function () {
        Route::get('relatorios', [ReportController::class, 'index'])->name('relatorios.ver');
        // Marketplaces x E-commerces (Lira, 17/11/2026): Indicadores é sempre
        // de um grupo; o endereço antigo leva para o grupo do canal.
        Route::get('indicadores', [KpiController::class, 'antigo'])->name('indicadores.ver');
        Route::get('painel/{grupo}/indicadores', [KpiController::class, 'index'])
            ->whereIn('grupo', array_keys(\App\Modules\Financeiro\Support\GruposDeCanais::SLUGS))
            ->name('painel.indicadores');
        // Radar (2026-10-12): uma tela só, no grupo Oportunidades do menu.
        // Submenu TikTok / Mercado Livre / Google (pedido do Lira 2026-10-12):
        // a mesma tela mostrando só o bloco daquela fonte.
        Route::get('radar', [RadarController::class, 'index'])->name('radar.index');
        // O Radar do ML fica só em Oportunidades › Mercado Livre (mais vendidos
        // em cima, tabela do Radar embaixo; Lira 2026-10-12). O endereço antigo
        // redireciona para lá. Vem antes de radar/{fonte}.
        Route::redirect('radar/mercado-livre', '/admin/oportunidades/mercado-livre', 301)
            ->name('radar.mercado-livre');
        Route::get('radar/{fonte}', [RadarController::class, 'index'])
            ->whereIn('fonte', array_keys(RadarController::FONTES))
            ->name('radar.fonte');
        // Oportunidades (correção do Lira 2026-10-12): mais vendidos e buscas
        // em alta de TERCEIROS no Mercado Livre e na Shopee (dado de mercado,
        // não as vendas da loja).
        // Inteligência (Lira 2026-10-13): JSON do modal do Mercado Livre.
        // Vem antes de oportunidades/{canal}.
        Route::get('oportunidades/mercado-livre/inteligencia', [\App\Modules\Admin\Http\Controllers\OportunidadesController::class, 'inteligencia'])
            ->middleware('throttle:30,1')
            ->name('oportunidades.inteligencia');
        // Oportunidades › KazaKora (Lira, 2026-11-18): produtos físicos escalando
        // na Biblioteca de Anúncios, termômetro e fábrica de criativos. Antes de oportunidades/{canal}.
        Route::get('oportunidades/kazakora', [OportunidadesKazakoraController::class, 'index'])->name('oportunidades.kazakora');
        Route::get('oportunidades/kazakora/{oportunidade}', [OportunidadesKazakoraController::class, 'show'])->whereNumber('oportunidade')->name('oportunidades.kazakora.ver');
        Route::post('oportunidades/kazakora/anuncios/{anuncio}/clonar', [OportunidadesKazakoraController::class, 'clonar'])->whereNumber('anuncio')->middleware('throttle:20,1')->name('oportunidades.kazakora.clonar');
        Route::post('oportunidades/kazakora/{oportunidade}/criativos', [OportunidadesKazakoraController::class, 'criar'])->whereNumber('oportunidade')->middleware('throttle:10,1')->name('oportunidades.kazakora.criar');
        Route::post('oportunidades/kazakora/criativos/{criativo}/refazer', [OportunidadesKazakoraController::class, 'refazer'])->whereNumber('criativo')->middleware('throttle:10,1')->name('oportunidades.kazakora.refazer');
        Route::get('oportunidades/{canal}', [\App\Modules\Admin\Http\Controllers\OportunidadesController::class, 'show'])
            ->whereIn('canal', array_keys(\App\Modules\Admin\Http\Controllers\OportunidadesController::CANAIS))
            ->middleware('throttle:30,1')
            ->name('oportunidades.ver');
        // Gerador de fotos de anúncio (Naia, 28-30/08) — feito direto no
        // servidor, apagado por um deploy e restaurado em 2026-09-29.
        Route::get('marketplaces/fotos-anuncio', [MarketplaceAdPhotoController::class, 'index'])->name('marketplaces.fotos-anuncio');
        Route::get('marketplaces/fotos-anuncio/criar', [MarketplaceAdPhotoController::class, 'create'])->name('marketplaces.fotos-anuncio.criar');
        Route::post('marketplaces/fotos-anuncio', [MarketplaceAdPhotoController::class, 'generate'])
            ->middleware('throttle:10,1')
            ->name('marketplaces.fotos-anuncio.gerar');
        Route::get('marketplaces/fotos-anuncio/{brief}', [MarketplaceAdPhotoController::class, 'show'])->name('marketplaces.fotos-anuncio.exibir');
        Route::patch('marketplaces/fotos-anuncio/{brief}/aprovar', [MarketplaceAdPhotoController::class, 'approve'])->name('marketplaces.fotos-anuncio.aprovar');
        Route::patch('marketplaces/fotos-anuncio/{brief}/reprovar', [MarketplaceAdPhotoController::class, 'reject'])->name('marketplaces.fotos-anuncio.reprovar');
        Route::post('marketplaces/fotos-anuncio/{brief}/gerar-criativos', [MarketplaceAdPhotoController::class, 'startGeneration'])->name('marketplaces.fotos-anuncio.gerar-criativos');
        Route::get('mkt-digital', [DigitalMarketingController::class, 'index'])->name('mkt-digital');
        Route::post('mkt-digital/atualizar', [DigitalMarketingController::class, 'refresh'])
            ->middleware('throttle:4,1')
            ->name('mkt-digital.atualizar');
        Route::get('paginas-de-conversao', [ConversionPageController::class, 'index'])->name('paginas-de-conversao');
        Route::post('paginas-de-conversao/atualizar', [ConversionPageController::class, 'refresh'])
            ->middleware('throttle:4,1')
            ->name('paginas-de-conversao.atualizar');
        Route::get('pdf-oportunidades', [PdfOpportunityController::class, 'index'])->name('pdf-oportunidades');
        // Montar oferta low ticket (2026-12-21): checklist da página, funil do korachekout e campanha de teste.
        Route::get('pdf-oportunidades/montar-oferta', [LowTicketOfertaController::class, 'montar'])->middleware('throttle:30,1')->name('pdf-oportunidades.montar');
        Route::get('pdf-oportunidades/{oferta}', [PdfOpportunityController::class, 'show'])->whereNumber('oferta')->name('pdf-oportunidades.ver');
        // PDFs Escolhidos (2026-11-18): o botão Clonar copia a oferta, os criativos, o plano de ação e o prompt do entregável.
        Route::post('pdf-oportunidades/{oferta}/clonar', [PdfEscolhidoController::class, 'clonar'])->whereNumber('oferta')->middleware('throttle:30,1')->name('pdf-oportunidades.clonar');
        Route::get('pdf-oportunidades/escolhidos', [PdfEscolhidoController::class, 'index'])->name('pdf-oportunidades.escolhidos');
        Route::get('pdf-oportunidades/escolhidos/{escolhido}', [PdfEscolhidoController::class, 'show'])->whereNumber('escolhido')->name('pdf-oportunidades.escolhidos.ver');
        Route::delete('pdf-oportunidades/escolhidos/{escolhido}', [PdfEscolhidoController::class, 'destroy'])->whereNumber('escolhido')->name('pdf-oportunidades.escolhidos.remover');
    });

    Route::middleware('permission:financeiro.view')->group(function () {
        Route::get('dashboard-financeiro', [FinancialDashboardController::class, 'index'])->name('dashboard-financeiro.ver');
        // Conta do fornecedor (pedido do Lira em 21/12/2026): a dívida com a
        // Kicool por dia de retirada; paga quando a plataforma paga a venda.
        Route::get('conta-fornecedor', [\App\Modules\Admin\Http\Controllers\ContaFornecedorController::class, 'index'])->name('conta-fornecedor.ver');
        Route::post('conta-fornecedor/pagar', [\App\Modules\Admin\Http\Controllers\ContaFornecedorController::class, 'pagarVarios'])
            ->middleware('permission:financeiro.edit')->name('conta-fornecedor.pagar');
        Route::post('conta-fornecedor/pagamento', [\App\Modules\Admin\Http\Controllers\ContaFornecedorController::class, 'pagamento'])
            ->middleware('permission:financeiro.edit')->name('conta-fornecedor.pagamento');
        Route::post('conta-fornecedor/zion', [\App\Modules\Admin\Http\Controllers\ContaFornecedorController::class, 'zion'])
            ->middleware('permission:financeiro.edit')->name('conta-fornecedor.zion');
        Route::post('conta-fornecedor/{conta}/acao', [\App\Modules\Admin\Http\Controllers\ContaFornecedorController::class, 'acao'])
            ->whereNumber('conta')->middleware('permission:financeiro.edit')->name('conta-fornecedor.acao');
        // Plataformas x E-commerces (pedido do Lira em 16/11/2026): o lucro
        // dos marketplaces separado do lucro dos sites próprios.
        Route::get('financeiro/plataformas-e-ecommerces', [\App\Modules\Admin\Http\Controllers\PlataformasEcommercesController::class, 'index'])
            ->name('financeiro.plataformas-ecommerces');
        // Estatísticas (pedido do Lira 2026-10-12): curva ABC com lucro por
        // marketplace. Saiu do menu Oportunidades (só dado de mercado).
        Route::get('estatisticas/curva-abc/{canal}', [\App\Modules\Admin\Http\Controllers\EstatisticasController::class, 'curvaAbc'])
            ->whereIn('canal', array_keys(\App\Modules\Admin\Http\Controllers\EstatisticasController::CANAIS))
            ->name('estatisticas.curva-abc');
        // Arquivos financeiros do TikTok enviados à mão (2026-10-11).
        Route::get('arquivos-tiktok', [\App\Modules\Admin\Http\Controllers\ArquivosTikTokController::class, 'index'])->name('arquivos-tiktok.listar');
        Route::post('arquivos-tiktok', [\App\Modules\Admin\Http\Controllers\ArquivosTikTokController::class, 'store'])->name('arquivos-tiktok.enviar');
        // Marketplaces x E-commerces (Lira, 17/11/2026): o Fluxo de Caixa é
        // sempre de um grupo (Resultado do painel); o endereço antigo redireciona.
        Route::get('fluxo-de-caixa', [CashFlowController::class, 'antigo'])->name('fluxo-de-caixa.listar');
        Route::get('painel/{grupo}/resultado', [CashFlowController::class, 'index'])
            ->whereIn('grupo', array_keys(\App\Modules\Financeiro\Support\GruposDeCanais::SLUGS))
            ->name('painel.resultado');
        // Pedidos de cada marketplace (pedido do Lira em 02/12/2026): preço da
        // nota, custo, pago pela plataforma, descontos e margem; o olho abre o
        // detalhe do pagamento. Só marketplaces, nunca os sites próprios.
        Route::get('painel/marketplaces/{canal}', [\App\Modules\Admin\Http\Controllers\MarketplacePedidosController::class, 'index'])
            ->whereIn('canal', array_keys(\App\Modules\Marketplace\Support\PedidosDoMarketplace::CANAIS))
            ->name('painel.marketplaces.pedidos');
        Route::get('painel/marketplaces/{canal}/pedidos/{order}', [\App\Modules\Admin\Http\Controllers\MarketplacePedidosController::class, 'detalhe'])
            ->whereIn('canal', array_keys(\App\Modules\Marketplace\Support\PedidosDoMarketplace::CANAIS))
            ->whereNumber('order')
            ->name('painel.marketplaces.pedidos.detalhe');
        Route::get('anuncios/recargas', [AdsRechargeController::class, 'index'])->name('anuncios.recargas.listar');
        // Menu Publicidade (2026-10-12): resumo de gasto de ADS por canal.
        Route::get('publicidade', [\App\Modules\Admin\Http\Controllers\PublicidadeController::class, 'index'])->name('publicidade.ver');
        // Menu Publicidade (2026-10-12): Meta ADS e Google ADS, só leitura.
        Route::get('publicidade/meta-ads', [\App\Modules\Admin\Http\Controllers\PublicidadePlataformaController::class, 'metaAds'])->name('publicidade.meta-ads');
        Route::get('publicidade/google-ads', [\App\Modules\Admin\Http\Controllers\PublicidadePlataformaController::class, 'googleAds'])->name('publicidade.google-ads');
        // Central de campanhas (2026-10-23): Meta e Google numa lista só, só leitura.
        Route::get('publicidade/campanhas', [\App\Modules\Admin\Http\Controllers\PublicidadeCampanhasController::class, 'index'])->name('publicidade.campanhas');
        // Estratégia Shopee (2026-10-14): campanhas de ADS com prejuízo, só leitura.
        Route::get('publicidade/shopee', [\App\Modules\Admin\Http\Controllers\PublicidadeShopeeController::class, 'index'])->name('publicidade.shopee');
        // Infoprodutos, Criativos e Comportamento (pedido do Lira 2026-11-19): funil dos
        // infoprodutos, anúncio a anúncio das 3 contas Meta e mapa de cliques. Só leitura.
        Route::get('publicidade/infoprodutos', [\App\Modules\Admin\Http\Controllers\InfoprodutosPainelController::class, 'index'])->name('publicidade.infoprodutos');
        Route::get('publicidade/criativos', [\App\Modules\Admin\Http\Controllers\InfoprodutosPainelController::class, 'criativos'])->name('publicidade.criativos');
        Route::get('publicidade/comportamento', [\App\Modules\Admin\Http\Controllers\InfoprodutosPainelController::class, 'comportamento'])->name('publicidade.comportamento');
        // "Zerar a partir de agora" por página (2026-11-26): corte com quem/quando, nada apagado.
        Route::post('publicidade/comportamento/zerar', [\App\Modules\Admin\Http\Controllers\InfoprodutosPainelController::class, 'zerar'])
            ->middleware('permission:financeiro.edit')->name('publicidade.comportamento.zerar');
        Route::get('publicidade/comportamento/visita', [\App\Modules\Admin\Http\Controllers\InfoprodutosPainelController::class, 'visita'])->name('publicidade.comportamento.visita');
        Route::get('publicidade/comportamento/print', [\App\Modules\Admin\Http\Controllers\InfoprodutosPainelController::class, 'print'])->name('publicidade.comportamento.print');
        Route::get('publicidade/comportamento/print/info', [\App\Modules\Admin\Http\Controllers\InfoprodutosPainelController::class, 'printInfo'])->name('publicidade.comportamento.print-info');
        // A imagem do print fora de /publicidade/ (2026-11-20): bloqueador de anúncio
        // corta imagem com "publicidade" no endereço e o print nunca chegava ao painel.
        Route::get('capturas-de-tela/{nome}', [\App\Modules\Admin\Http\Controllers\InfoprodutosPainelController::class, 'captura'])
            ->where('nome', '[a-f0-9]{32}-(celular|computador)(-f[0-9]{1,2})?')->name('capturas-de-tela');
    });
    // Meta ADS (2026-10-13; conjuntos em 2026-10-18): Lira monta a campanha
    // com vários conjuntos e anúncios e ela vai para a Meta pausada. Ver é
    // financeiro.view; criar, enviar, ativar e pausar (gastam dinheiro)
    // exigem financeiro.create.
    Route::prefix('publicidade/meta-ads/campanhas')->name('publicidade.meta-ads.campanhas.')->group(function () {
        Route::get('/', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'index'])->name('listar')->middleware('permission:financeiro.view');
        Route::get('nova', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'create'])->name('criar')->middleware('permission:financeiro.create');
        Route::post('/', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'store'])->name('armazenar')->middleware('permission:financeiro.create');
        Route::post('sincronizar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'sincronizar'])->name('sincronizar')->middleware(['permission:financeiro.create', 'throttle:6,1']);
        Route::get('localizacoes', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'localizacoes'])->name('localizacoes')->middleware(['permission:financeiro.create', 'throttle:30,1']);
        // "Dentro da plataforma" (2026-10-21): criativo aprovado em Validação de criativos vira anúncio.
        Route::get('criativos-aprovados', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'criativosAprovados'])->name('criativos-aprovados')->middleware('permission:financeiro.create');
        Route::get('criativos-aprovados/{criativo}/arquivo', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'criativoAprovadoArquivo'])->whereNumber('criativo')->name('criativos-aprovados.arquivo')->middleware('permission:financeiro.create');
        Route::get('{campanha}', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'show'])->whereNumber('campanha')->name('ver')->middleware('permission:financeiro.view');
        Route::get('{campanha}/editar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'edit'])->whereNumber('campanha')->name('editar')->middleware('permission:financeiro.create');
        Route::put('{campanha}', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'update'])->whereNumber('campanha')->name('atualizar')->middleware('permission:financeiro.create');
        Route::delete('{campanha}', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'destroy'])->whereNumber('campanha')->name('excluir')->middleware('permission:financeiro.create');
        Route::post('{campanha}/videos', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'videoStore'])->whereNumber('campanha')->name('videos.armazenar')->middleware('permission:financeiro.create');
        Route::post('{campanha}/videos/da-plataforma', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'videoDaPlataforma'])->whereNumber('campanha')->name('videos.da-plataforma')->middleware('permission:financeiro.create');
        Route::put('{campanha}/videos/{video}', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'videoUpdate'])->whereNumber(['campanha', 'video'])->name('videos.atualizar')->middleware('permission:financeiro.create');
        Route::delete('{campanha}/videos/{video}', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'videoDestroy'])->whereNumber(['campanha', 'video'])->name('videos.excluir')->middleware('permission:financeiro.create');
        // Editar (PUT acima) e excluir/pausar anúncio que já está na Meta (2026-10-19).
        Route::post('{campanha}/videos/{video}/pausar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'videoPausar'])->whereNumber(['campanha', 'video'])->name('videos.pausar')->middleware(['permission:financeiro.create', 'throttle:20,1']);
        Route::post('{campanha}/videos/{video}/duplicar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'videoDuplicar'])->whereNumber(['campanha', 'video'])->name('videos.duplicar')->middleware('permission:financeiro.create');
        Route::get('{campanha}/videos/{video}/arquivo', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'videoArquivo'])->whereNumber(['campanha', 'video'])->name('videos.arquivo')->middleware('permission:financeiro.view');
        Route::post('{campanha}/enviar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'enviar'])->whereNumber('campanha')->name('enviar')->middleware(['permission:financeiro.create', 'throttle:10,1']);
        Route::post('{campanha}/ativar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'ativar'])->whereNumber('campanha')->name('ativar')->middleware(['permission:financeiro.create', 'throttle:10,1']);
        Route::post('{campanha}/pausar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'pausar'])->whereNumber('campanha')->name('pausar')->middleware(['permission:financeiro.create', 'throttle:10,1']);
        // Conjunto novo em campanha que já está na Meta (Lira 2026-10-19).
        Route::get('{campanha}/conjuntos/novo', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'conjuntoCreate'])->whereNumber('campanha')->name('conjuntos.criar')->middleware('permission:financeiro.create');
        Route::post('{campanha}/conjuntos', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'conjuntoStore'])->whereNumber('campanha')->name('conjuntos.armazenar')->middleware('permission:financeiro.create');
        Route::get('{campanha}/conjuntos/{conjunto}/editar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'conjuntoEdit'])->whereNumber(['campanha', 'conjunto'])->name('conjuntos.editar')->middleware('permission:financeiro.create');
        Route::get('{campanha}/conjuntos/{conjunto}/anuncios', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'conjuntoAnuncios'])->whereNumber(['campanha', 'conjunto'])->name('conjuntos.anuncios')->middleware('permission:financeiro.create');
        Route::put('{campanha}/conjuntos/{conjunto}', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'conjuntoUpdate'])->whereNumber(['campanha', 'conjunto'])->name('conjuntos.atualizar')->middleware('permission:financeiro.create');
        Route::delete('{campanha}/conjuntos/{conjunto}', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'conjuntoDestroy'])->whereNumber(['campanha', 'conjunto'])->name('conjuntos.excluir')->middleware('permission:financeiro.create');
        Route::post('{campanha}/conjuntos/{conjunto}/enviar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'conjuntoEnviar'])->whereNumber(['campanha', 'conjunto'])->name('conjuntos.enviar')->middleware(['permission:financeiro.create', 'throttle:10,1']);
        Route::post('{campanha}/conjuntos/{conjunto}/ativar', [\App\Modules\Admin\Http\Controllers\MetaAdsController::class, 'conjuntoAtivar'])->whereNumber(['campanha', 'conjunto'])->name('conjuntos.ativar')->middleware(['permission:financeiro.create', 'throttle:10,1']);
    });
    // Editar e excluir campanha, conjunto e anúncio pelo id da Meta (Lira
    // 2026-10-20), inclusive os criados direto no Gerenciador.
    // Leitura das campanhas (Lira 2026-11-25): conjunto a conjunto, semáforo e
    // "O que fazer". Só lê a Meta; salva no banco o ciclo e o CPA por produto.
    Route::prefix('publicidade/meta-ads/leitura')->name('publicidade.meta-ads.leitura.')->group(function () {
        Route::get('/', [\App\Modules\Admin\Http\Controllers\LeituraCampanhasMetaController::class, 'index'])->name('ver')->middleware('permission:financeiro.view');
        Route::post('ciclo', [\App\Modules\Admin\Http\Controllers\LeituraCampanhasMetaController::class, 'ciclo'])->name('ciclo')->middleware(['permission:financeiro.create', 'throttle:30,1']);
        Route::post('cpa', [\App\Modules\Admin\Http\Controllers\LeituraCampanhasMetaController::class, 'cpa'])->name('cpa')->middleware(['permission:financeiro.create', 'throttle:30,1']);
    });
    // Régua de CPA (Lira 2026-11-25): preço, CPA máximo/alvo, carrinho e plano de teste.
    Route::get('publicidade/regua-cpa', [\App\Modules\Admin\Http\Controllers\ReguaCpaController::class, 'index'])->name('publicidade.regua-cpa')->middleware('permission:financeiro.view');
    Route::prefix('publicidade/meta-ads/gerenciar')->name('publicidade.meta-ads.gerenciar.')->group(function () {
        Route::get('status', [\App\Modules\Admin\Http\Controllers\MetaAdsGerenciarController::class, 'status'])->name('status')->middleware(['permission:financeiro.view', 'throttle:60,1']);
        Route::post('anuncio/{metaId}/pausar', [\App\Modules\Admin\Http\Controllers\MetaAdsGerenciarController::class, 'pausar'])->whereNumber('metaId')->name('pausar')->middleware(['permission:financeiro.create', 'throttle:20,1']);
        Route::put('anuncio/{metaId}/link',[\App\Modules\Admin\Http\Controllers\MetaAdsGerenciarController::class, 'link'])->whereNumber('metaId')->name('link')->middleware(['permission:financeiro.create', 'throttle:20,1']);
        Route::put('{nivel}/{metaId}', [\App\Modules\Admin\Http\Controllers\MetaAdsGerenciarController::class, 'update'])->whereIn('nivel', ['campanha', 'conjunto', 'anuncio'])->whereNumber('metaId')->name('atualizar')->middleware(['permission:financeiro.create', 'throttle:20,1']);
        Route::delete('{nivel}/{metaId}', [\App\Modules\Admin\Http\Controllers\MetaAdsGerenciarController::class, 'destroy'])->whereIn('nivel', ['campanha', 'conjunto', 'anuncio'])->whereNumber('metaId')->name('excluir')->middleware(['permission:financeiro.create', 'throttle:20,1']);
    });
    // Estratégia Shopee, botão Ação (tarefa 569, 2026-10-14): o Cauê pausa,
    // retoma ou muda a meta de ROAS da campanha do produto, só pelo clique
    // do Lira. Escrita real só com SHOPEE_ADS_ESCRITA=true; sem ela, simula.
    Route::prefix('publicidade/shopee/acoes')->name('publicidade.shopee.acoes.')->group(function () {
        Route::get('item/{item}', [\App\Modules\Admin\Http\Controllers\ShopeeAdsAcaoController::class, 'preparar'])->where('item', '[0-9]+')->name('preparar')->middleware(['permission:financeiro.view', 'throttle:30,1']);
        Route::post('/', [\App\Modules\Admin\Http\Controllers\ShopeeAdsAcaoController::class, 'aplicar'])->name('aplicar')->middleware(['permission:financeiro.create', 'throttle:20,1']);
        Route::post('{acao}/conferir', [\App\Modules\Admin\Http\Controllers\ShopeeAdsAcaoController::class, 'conferir'])->whereNumber('acao')->name('conferir')->middleware(['permission:financeiro.create', 'throttle:20,1']);
        Route::post('{acao}/desfazer', [\App\Modules\Admin\Http\Controllers\ShopeeAdsAcaoController::class, 'desfazer'])->whereNumber('acao')->name('desfazer')->middleware(['permission:financeiro.create', 'throttle:10,1']);
    });
    Route::post('fluxo-de-caixa', [CashFlowController::class, 'store'])->name('fluxo-de-caixa.armazenar')->middleware('permission:financeiro.create');
    Route::put('fluxo-de-caixa/{cash_flow_entry}', [CashFlowController::class, 'update'])->name('fluxo-de-caixa.atualizar')->middleware('permission:financeiro.edit');
    Route::put('fluxo-de-caixa/vendas/{order}/comissao', [CashFlowController::class, 'updateSaleFee'])->name('fluxo-de-caixa.vendas.comissao')->middleware('permission:financeiro.edit');
    Route::put('fluxo-de-caixa/vendas/item/{order_item}/custo', [CashFlowController::class, 'updateItemCost'])->name('fluxo-de-caixa.vendas.custo')->middleware('permission:financeiro.edit');
    Route::delete('fluxo-de-caixa/{cash_flow_entry}', [CashFlowController::class, 'destroy'])->name('fluxo-de-caixa.excluir')->middleware('permission:financeiro.delete');
    Route::post('anuncios/recargas', [AdsRechargeController::class, 'store'])->name('anuncios.recargas.armazenar')->middleware('permission:financeiro.create');
    Route::delete('anuncios/recargas/{ads_recharge}', [AdsRechargeController::class, 'destroy'])->name('anuncios.recargas.excluir')->middleware('permission:financeiro.delete');

    // Operacional
    Route::get('estoque', [StockMovementController::class, 'index'])->name('estoque.listar')->middleware('permission:operacional.view');
    Route::get('download-videos', [VideoDownloadController::class, 'index'])
        ->name('download-videos.index')
        ->middleware('permission:operacional.create');
    Route::post('download-videos', [VideoDownloadController::class, 'store'])
        ->middleware(['permission:operacional.create', 'throttle:5,1'])
        ->name('download-videos.store');

    // Marketing › Vids (2026-11-20): a Máquina de Criativos que o Lira comprou.
    // Ela roda no computador dele (painel em http://localhost:4848); a tela só
    // abre esse painel dentro do admin.
    Route::get('vids', [VidsController::class, 'index'])->name('vids')->middleware('permission:cadastros.view');
    Route::get('vids/produtos', [VidsController::class, 'produtos'])->name('vids.produtos')->middleware(['permission:cadastros.view', 'throttle:120,1']);

    // Marketing › Validação de criativos (2026-10-21): vídeos de anúncio
    // guardados no servidor até o Lira aprovar. Envio em partes de 8 MB.
    Route::prefix('validacao-criativos')->name('validacao-criativos.')->group(function () {
        Route::get('/', [ValidacaoCriativosController::class, 'index'])->name('listar')->middleware('permission:cadastros.view');
        Route::post('parte', [ValidacaoCriativosController::class, 'enviarParte'])->name('parte')->middleware(['permission:cadastros.create', 'throttle:600,1']);
        Route::post('/', [ValidacaoCriativosController::class, 'store'])->name('armazenar')->middleware(['permission:cadastros.create', 'throttle:30,1']);
        Route::patch('{criativo}', [ValidacaoCriativosController::class, 'update'])->whereNumber('criativo')->name('atualizar')->middleware('permission:cadastros.edit');
        Route::patch('{criativo}/identificacao', [ValidacaoCriativosController::class, 'identificar'])->whereNumber('criativo')->name('identificar')->middleware('permission:cadastros.edit');
        Route::patch('{criativo}/avaliar', [ValidacaoCriativosController::class, 'avaliar'])->whereNumber('criativo')->name('avaliar')->middleware('permission:cadastros.edit');
        Route::delete('{criativo}', [ValidacaoCriativosController::class, 'destroy'])->whereNumber('criativo')->name('excluir')->middleware('permission:cadastros.delete');
        Route::patch('{criativo}/restaurar', [ValidacaoCriativosController::class, 'restaurar'])->whereNumber('criativo')->withTrashed()->name('restaurar')->middleware('permission:cadastros.delete');
        Route::get('{criativo}/arquivo', [ValidacaoCriativosController::class, 'arquivo'])->whereNumber('criativo')->withTrashed()->name('arquivo')->middleware('permission:cadastros.view');
    });

    Route::resource('pedidos-de-compra', PurchaseOrderController::class)->except(['edit', 'update'])
        ->parameters(['pedidos-de-compra' => 'purchase_order'])
        ->names([
            'index' => 'pedidos-de-compra.listar',
            'create' => 'pedidos-de-compra.criar',
            'store' => 'pedidos-de-compra.armazenar',
            'show' => 'pedidos-de-compra.exibir',
            'destroy' => 'pedidos-de-compra.excluir',
        ])
        ->middlewareFor(['index', 'show'], 'permission:operacional.view')
        ->middlewareFor(['create', 'store'], 'permission:operacional.create')
        ->middlewareFor('destroy', 'permission:operacional.delete');
    Route::patch('pedidos-de-compra/{purchase_order}/status', [PurchaseOrderController::class, 'updateStatus'])
        ->name('pedidos-de-compra.status.atualizar')->middleware('permission:operacional.edit');
    Route::post('pedidos-de-compra/{purchase_order}/receber', [PurchaseOrderController::class, 'receive'])
        ->name('pedidos-de-compra.receber')->middleware('permission:operacional.edit');

    Route::resource('ordens-de-servico', ServiceOrderController::class)->except('show')
        ->parameters(['ordens-de-servico' => 'service_order'])
        ->names([
            'index' => 'ordens-de-servico.listar',
            'create' => 'ordens-de-servico.criar',
            'store' => 'ordens-de-servico.armazenar',
            'edit' => 'ordens-de-servico.editar',
            'update' => 'ordens-de-servico.atualizar',
            'destroy' => 'ordens-de-servico.excluir',
        ])
        ->middlewareFor('index', 'permission:operacional.view')
        ->middlewareFor(['create', 'store'], 'permission:operacional.create')
        ->middlewareFor(['edit', 'update'], 'permission:operacional.edit')
        ->middlewareFor('destroy', 'permission:operacional.delete');

    Route::middleware('permission:operacional.view')->group(function () {
        Route::get('logistica', [ShippingMethodController::class, 'index'])->name('logistica.listar');
        // Fretes dos Correios para as 27 capitais (2026-10-12): só consulta.
        Route::get('logistica/fretes-por-estado', [\App\Modules\Admin\Http\Controllers\FretesPorEstadoController::class, 'index'])->name('logistica.fretes-por-estado');
        Route::post('logistica/fretes-por-estado/cotar', [\App\Modules\Admin\Http\Controllers\FretesPorEstadoController::class, 'cotar'])->name('logistica.fretes-por-estado.cotar');
        Route::post('logistica/fretes-por-estado/cotar-melhor-envio', [\App\Modules\Admin\Http\Controllers\FretesPorEstadoController::class, 'cotarMelhorEnvio'])->name('logistica.fretes-por-estado.cotar-melhor-envio');
        // Aba Melhor Envio (2026-11-03): frete salvo de todos os produtos por categoria, sem ativar o Melhor Envio.
        Route::get('logistica/fretes-por-estado/produtos-melhor-envio', [\App\Modules\Admin\Http\Controllers\FretesPorEstadoController::class, 'produtosMelhorEnvio'])->name('logistica.fretes-por-estado.produtos-melhor-envio');
        // Frete por cidade (2026-10-24): regra por categoria de pacote. Desde
        // 2026-10-25 sem item próprio no menu: fica dentro de Fretes por estado
        // (estado → cidades → cidade); os endereços antigos redirecionam.
        Route::get('logistica/fretes-por-estado/cidades', [\App\Modules\Admin\Http\Controllers\FretesPorCidadeController::class, 'index'])->name('logistica.fretes-por-estado.cidades');
        Route::put('logistica/fretes-por-estado/categorias', [\App\Modules\Admin\Http\Controllers\FretesPorCidadeController::class, 'salvarCategorias'])->name('logistica.fretes-por-estado.categorias')->middleware('permission:operacional.edit');
        Route::get('logistica/fretes-por-estado/cidades/{municipio}', [\App\Modules\Admin\Http\Controllers\FretesPorCidadeController::class, 'show'])->whereNumber('municipio')->name('logistica.fretes-por-estado.cidade');
        // Aba Melhor Envio da página da cidade (2026-11-03): todas as transportadoras na hora.
        Route::post('logistica/fretes-por-estado/cidades/{municipio}/cotar-melhor-envio', [\App\Modules\Admin\Http\Controllers\FretesPorCidadeController::class, 'cotarMelhorEnvio'])->whereNumber('municipio')->name('logistica.fretes-por-estado.cidade.cotar-melhor-envio');
        Route::put('logistica/fretes-por-estado/cidades/{municipio}/regra', [\App\Modules\Admin\Http\Controllers\FretesPorCidadeController::class, 'salvarRegra'])->whereNumber('municipio')->name('logistica.fretes-por-estado.cidade.regra.salvar')->middleware('permission:operacional.edit');
        Route::delete('logistica/fretes-por-estado/cidades/{municipio}/regra', [\App\Modules\Admin\Http\Controllers\FretesPorCidadeController::class, 'removerRegra'])->whereNumber('municipio')->name('logistica.fretes-por-estado.cidade.regra.remover')->middleware('permission:operacional.edit');
        Route::get('logistica/fretes-por-cidade', fn (\Illuminate\Http\Request $request) => redirect()->route('admin.logistica.fretes-por-estado.cidades', $request->query()));
        Route::get('logistica/fretes-por-cidade/{municipio}', fn (\Illuminate\Http\Request $request, int $municipio) => redirect()->route('admin.logistica.fretes-por-estado.cidade', ['municipio' => $municipio, ...$request->query()]))->whereNumber('municipio');
        // Frete por distrito (2026-10-25): distritos da cidade e a regra de cada um.
        Route::get('logistica/fretes-por-estado/cidades/{municipio}/distritos', [\App\Modules\Admin\Http\Controllers\FretesPorEstadoController::class, 'distritos'])->whereNumber('municipio')->name('logistica.fretes-por-estado.distritos');
        Route::put('logistica/fretes-por-estado/cidades/{municipio}/distritos', [\App\Modules\Admin\Http\Controllers\FretesPorEstadoController::class, 'salvarDistrito'])->whereNumber('municipio')->name('logistica.fretes-por-estado.distritos.salvar')->middleware('permission:operacional.edit');
        Route::delete('logistica/fretes-por-estado/cidades/{municipio}/distritos/{regra}', [\App\Modules\Admin\Http\Controllers\FretesPorEstadoController::class, 'removerDistrito'])->whereNumber(['municipio', 'regra'])->name('logistica.fretes-por-estado.distritos.remover')->middleware('permission:operacional.edit');
        // Regras de frete por planilha (2026-10-25): prévia, gravar e o modelo para baixar.
        Route::get('logistica/fretes-por-estado/importar/modelo', [\App\Modules\Admin\Http\Controllers\FretesImportacaoController::class, 'modelo'])->name('logistica.fretes-por-estado.importar.modelo');
        Route::post('logistica/fretes-por-estado/importar/previa', [\App\Modules\Admin\Http\Controllers\FretesImportacaoController::class, 'previa'])->name('logistica.fretes-por-estado.importar.previa')->middleware('permission:operacional.edit');
        Route::post('logistica/fretes-por-estado/importar', [\App\Modules\Admin\Http\Controllers\FretesImportacaoController::class, 'aplicar'])->name('logistica.fretes-por-estado.importar')->middleware('permission:operacional.edit');
        // Tabela de frete por localidade (2026-10-25): PAC/SEDEX salvos por cidade/distrito e categoria de tamanho.
        // Tela Frete por localidade tirada (pedido do Lira em 2026-11-03: "eu quero frete por estado").
        // A tabela continua: cron e fila preenchem, e Fretes por estado mostra por cidade.
        Route::get('logistica/frete-por-localidade', fn () => redirect()->route('admin.logistica.fretes-por-estado'))->name('logistica.frete-por-localidade');
        Route::get('logistica/frete-por-localidade/status', [\App\Modules\Admin\Http\Controllers\FretePorLocalidadeController::class, 'status'])->name('logistica.frete-por-localidade.status');
        Route::get('logistica/frete-por-localidade/buscar', [\App\Modules\Admin\Http\Controllers\FretePorLocalidadeController::class, 'buscar'])->name('logistica.frete-por-localidade.buscar');
        Route::post('logistica/frete-por-localidade/atualizar', [\App\Modules\Admin\Http\Controllers\FretePorLocalidadeController::class, 'atualizar'])->name('logistica.frete-por-localidade.atualizar')->middleware('permission:operacional.edit');
        Route::put('logistica/frete-por-localidade/categorias/{chave}', [\App\Modules\Admin\Http\Controllers\FretePorLocalidadeController::class, 'salvarCategoria'])->where('chave', '[a-z_]+')->name('logistica.frete-por-localidade.categorias.salvar')->middleware('permission:operacional.edit');
        Route::put('logistica/frete-por-localidade/produtos/{product}', [\App\Modules\Admin\Http\Controllers\FretePorLocalidadeController::class, 'classificar'])->whereNumber('product')->name('logistica.frete-por-localidade.produtos.classificar')->middleware('permission:operacional.edit');
    });
    // Correios ou Melhor Envio, só um conectado (pedido do Lira em 2026-11-03).
    Route::post('logistica/provedor/{provedor}/conectar', [ShippingMethodController::class, 'conectar'])->where('provedor', 'correios|melhor_envio')->name('logistica.provedor.conectar')->middleware('permission:operacional.edit');
    Route::post('logistica', [ShippingMethodController::class, 'store'])->name('logistica.armazenar')->middleware('permission:operacional.create');
    Route::put('logistica/{shipping_method}', [ShippingMethodController::class, 'update'])->name('logistica.atualizar')->middleware('permission:operacional.edit');
    Route::delete('logistica/{shipping_method}', [ShippingMethodController::class, 'destroy'])->name('logistica.excluir')->middleware('permission:operacional.delete');

    // KoraSync (versão web, dentro do admin) — mesma tela do app desktop
    // (Fila normal/Sem estoque/Vendas futuras/Separados/Cancelados), pedido
    // explícito 2026-08-31. korasync.ver serve só a casca Inertia (qual aba
    // abre); os dados de verdade vêm dos MESMOS endpoints que o app desktop
    // já usa (DashboardAgentController, reaproveitado direto — ver
    // KoraSyncController). Autenticação aqui é a sessão normal do admin
    // (auth+staff+permission), diferente do token fixo que o app desktop
    // usa (middleware print.agent, ver prefix('print-agent') em api.php) —
    // por isso são rotas novas, não uma reexposição das de api.php.
    Route::middleware('permission:operacional.view')->group(function () {
        Route::get('korasync/{tab}', [KoraSyncController::class, 'index'])
            ->where('tab', 'fila|sem-estoque|vendas-futuras|separados|cancelados')
            ->name('korasync.ver');

        Route::get('korasync-api/queue', [DashboardAgentController::class, 'queue'])->name('korasync.api.fila');
        Route::get('korasync-api/scheduled-shipments', [DashboardAgentController::class, 'scheduledShipments'])->name('korasync.api.agendados');
        Route::get('korasync-api/mercadolivre-summary', [DashboardAgentController::class, 'mercadoLivreSummary'])->name('korasync.api.resumo-ml');
        Route::get('korasync-api/metrics', [DashboardAgentController::class, 'metrics'])->name('korasync.api.metricas');
        Route::get('korasync-api/queue/{order}/image', [DashboardAgentController::class, 'queueOrderImage'])->name('korasync.api.foto-pedido');
        Route::get('korasync-api/queue/{order}/image/{product}', [DashboardAgentController::class, 'queueOrderProductImage'])->name('korasync.api.foto-produto');
    });
    Route::post('korasync-api/queue/{order}/pack', [DashboardAgentController::class, 'packOrder'])
        ->name('korasync.api.embalar')->middleware('permission:operacional.edit');

    // Envios Flex — controle do que saiu com o entregador, comprovante de
    // retirada e alertas (pedido explícito 2026-09-11). Ver EnviosFlexController.
    Route::middleware('permission:operacional.view')->group(function () {
        Route::get('envios-flex', [EnviosFlexController::class, 'index'])->name('envios-flex.listar');
        Route::get('envios-flex/recibos/{recibo}', [EnviosFlexController::class, 'comprovante'])->name('envios-flex.comprovante');
        Route::get('envios-flex/recibos/{recibo}/{tipo}', [EnviosFlexController::class, 'imagem'])
            ->whereIn('tipo', ['assinatura', 'foto'])
            ->name('envios-flex.recibo.imagem');
    });
    Route::middleware('permission:operacional.edit')->group(function () {
        Route::post('envios-flex/{envio}/resolver', [EnviosFlexController::class, 'resolver'])->name('envios-flex.resolver');
        Route::delete('envios-flex/{envio}/resolver', [EnviosFlexController::class, 'desfazerResolucao'])->name('envios-flex.desfazer-resolucao');
        Route::post('envios-flex/{envio}/justificar', [EnviosFlexController::class, 'justificar'])->name('envios-flex.justificar');
        Route::delete('envios-flex/{envio}/justificar', [EnviosFlexController::class, 'desfazerJustificativa'])->name('envios-flex.desfazer-justificativa');
        Route::post('envios-flex/{envio}/sincronizar', [EnviosFlexController::class, 'sincronizar'])->name('envios-flex.sincronizar');
        Route::post('envios-flex/recibos/{recibo}/reter', [EnviosFlexController::class, 'reter'])->name('envios-flex.reter');
        Route::delete('envios-flex/recibos/{recibo}/reter', [EnviosFlexController::class, 'liberar'])->name('envios-flex.liberar');
    });

    // Devoluções — controle de devoluções e reclamações de todas as
    // plataformas (pedido do usuário 2026-10-06). Ver DevolucoesController.
    Route::get('devolucoes', [DevolucoesController::class, 'index'])->name('devolucoes.listar')->middleware('permission:operacional.view');
    Route::get('devolucoes/{devolucao}/evidencias/{evidencia}', [DevolucoesController::class, 'evidencia'])->whereNumber(['devolucao', 'evidencia'])->name('devolucoes.evidencias.ver')->middleware('permission:operacional.view');
    Route::middleware('permission:operacional.edit')->group(function () {
        Route::post('devolucoes', [DevolucoesController::class, 'store'])->name('devolucoes.registrar');
        Route::post('devolucoes/sincronizar', [DevolucoesController::class, 'sincronizar'])->name('devolucoes.sincronizar');
        Route::post('devolucoes/{devolucao}', [DevolucoesController::class, 'update'])->whereNumber('devolucao')->name('devolucoes.atualizar');
        Route::post('devolucoes/{devolucao}/evidencias', [DevolucoesController::class, 'anexarEvidencia'])->whereNumber('devolucao')->name('devolucoes.evidencias.anexar');
        Route::delete('devolucoes/{devolucao}/evidencias/{evidencia}', [DevolucoesController::class, 'removerEvidencia'])->whereNumber(['devolucao', 'evidencia'])->name('devolucoes.evidencias.remover');
    });

    // WhatsApp > Conversas: atendimento é de quem cuida de pedido, não só do
    // admin (as rotas de configuração do WhatsApp continuam admin-only abaixo).
    Route::middleware('permission:pedidos.view')->group(function () {
        // E-mails do site (Fale conosco da loja) — pedido 2026-10-10.
        Route::get('mensagens-site', [\App\Modules\Admin\Http\Controllers\MensagensSiteController::class, 'index'])->name('mensagens-site.listar');
        Route::get('mensagens-site/chegando', [\App\Modules\Admin\Http\Controllers\MensagensSiteController::class, 'chegando'])->name('mensagens-site.chegando');
        Route::post('mensagens-site/{mensagem}/lida', [\App\Modules\Admin\Http\Controllers\MensagensSiteController::class, 'marcarLida'])->whereNumber('mensagem')->name('mensagens-site.lida');
        Route::post('mensagens-site/{mensagem}/nao-lida', [\App\Modules\Admin\Http\Controllers\MensagensSiteController::class, 'marcarNaoLida'])->whereNumber('mensagem')->name('mensagens-site.nao-lida');
        // Excluir vai para a lixeira (soft delete), com restaurar — pedido 2026-10-12.
        Route::delete('mensagens-site/lidas', [\App\Modules\Admin\Http\Controllers\MensagensSiteController::class, 'excluirLidas'])->name('mensagens-site.excluir-lidas');
        Route::delete('mensagens-site', [\App\Modules\Admin\Http\Controllers\MensagensSiteController::class, 'excluirSelecionadas'])->name('mensagens-site.excluir-selecionadas');
        Route::delete('mensagens-site/{mensagem}', [\App\Modules\Admin\Http\Controllers\MensagensSiteController::class, 'excluir'])->whereNumber('mensagem')->name('mensagens-site.excluir');
        Route::post('mensagens-site/restaurar', [\App\Modules\Admin\Http\Controllers\MensagensSiteController::class, 'restaurar'])->name('mensagens-site.restaurar');
        // Tela antiga Perguntas Mercado Livre (#753) virou Perguntas MK Place.
        Route::redirect('perguntas-mercado-livre', '/admin/perguntas-marketplace');
        // Suporte > Chamados (pedido 2026-10-11).
        Route::get('suporte',[\App\Modules\Suporte\Http\Controllers\AdminSuporteController::class, 'index'])->name('suporte.chamados');
        Route::post('suporte', [\App\Modules\Suporte\Http\Controllers\AdminSuporteController::class, 'criar'])->name('suporte.criar');
        Route::get('suporte/{chamado}/mensagens', [\App\Modules\Suporte\Http\Controllers\AdminSuporteController::class, 'mensagens'])->whereNumber('chamado')->name('suporte.mensagens');
        Route::post('suporte/{chamado}/mensagens', [\App\Modules\Suporte\Http\Controllers\AdminSuporteController::class, 'enviar'])->whereNumber('chamado')->name('suporte.enviar');
        Route::get('suporte/anexo/{mensagem}', [\App\Modules\Suporte\Http\Controllers\AdminSuporteController::class, 'anexo'])->whereNumber('mensagem')->name('suporte.anexo');
        Route::post('suporte/{chamado}/humano', [\App\Modules\Suporte\Http\Controllers\AdminSuporteController::class, 'humano'])->whereNumber('chamado')->name('suporte.humano');
        Route::patch('suporte/{chamado}', [\App\Modules\Suporte\Http\Controllers\AdminSuporteController::class, 'atualizar'])->whereNumber('chamado')->name('suporte.atualizar');
        Route::delete('suporte/{chamado}', [\App\Modules\Suporte\Http\Controllers\AdminSuporteController::class, 'excluir'])->whereNumber('chamado')->name('suporte.excluir');
        // Atendimento > Cancelamentos (2026-11-17): pedidos de cancelamento de compra já postada.
        Route::get('cancelamentos', [\App\Modules\Suporte\Http\Controllers\AdminCancelamentosController::class, 'index'])->name('cancelamentos.listar');
        Route::post('cancelamentos/{solicitacao}/resolver', [\App\Modules\Suporte\Http\Controllers\AdminCancelamentosController::class, 'resolver'])->whereNumber('solicitacao')->name('cancelamentos.resolver');
        // Chat da Shopee (2026-10-25): conversas do sellerchat. Enviar só por ação do atendente.
        Route::get('chat-shopee', [\App\Modules\Admin\Http\Controllers\ShopeeChatController::class, 'index'])->name('chat-shopee.index');
        Route::get('chat-shopee/pendentes', [\App\Modules\Admin\Http\Controllers\ShopeeChatController::class, 'pendentes'])->name('chat-shopee.pendentes');
        Route::post('chat-shopee/{conversa}/mensagens', [\App\Modules\Admin\Http\Controllers\ShopeeChatController::class, 'enviar'])->whereNumber('conversa')->middleware('throttle:30,1')->name('chat-shopee.enviar');
        Route::post('chat-shopee/{conversa}/lida', [\App\Modules\Admin\Http\Controllers\ShopeeChatController::class, 'lida'])->whereNumber('conversa')->name('chat-shopee.lida');
        // Abas Amazon e TikTok Shop de Perguntas MK Place (2026-10-25). Enviar só por ação do atendente.
        Route::post('chat-marketplace/{canal}/{conversa}/mensagens', [\App\Modules\Admin\Http\Controllers\MarketplaceChatController::class, 'enviar'])->whereIn('canal', ['amazon', 'tiktok_shop'])->whereNumber('conversa')->middleware('throttle:30,1')->name('chat-marketplace.enviar');
        Route::post('chat-marketplace/{canal}/{conversa}/lida', [\App\Modules\Admin\Http\Controllers\MarketplaceChatController::class, 'lida'])->whereIn('canal', ['amazon', 'tiktok_shop'])->whereNumber('conversa')->name('chat-marketplace.lida');
        // Perguntas MK Place (pedido 2026-10-20): Manuela atende, humano assume quando precisa.
        Route::get('perguntas-marketplace', [\App\Modules\Admin\Http\Controllers\PerguntasMarketplaceController::class, 'index'])->name('perguntas-marketplace.index');
        Route::get('perguntas-marketplace/chegando', [\App\Modules\Admin\Http\Controllers\PerguntasMarketplaceController::class, 'chegando'])->name('perguntas-marketplace.chegando');
        Route::get('perguntas-marketplace/pendentes', [\App\Modules\Admin\Http\Controllers\PerguntasMarketplaceController::class, 'pendentes'])->name('perguntas-marketplace.pendentes');
        Route::post('perguntas-marketplace/auto-resposta', [\App\Modules\Admin\Http\Controllers\PerguntasMarketplaceController::class, 'autoResposta'])->name('perguntas-marketplace.auto-resposta');
        Route::post('perguntas-marketplace/{pergunta}/enviar', [\App\Modules\Admin\Http\Controllers\PerguntasMarketplaceController::class, 'enviar'])->whereNumber('pergunta')->middleware('throttle:30,1')->name('perguntas-marketplace.enviar');
        Route::post('perguntas-marketplace/{pergunta}/assumir', [\App\Modules\Admin\Http\Controllers\PerguntasMarketplaceController::class, 'assumir'])->whereNumber('pergunta')->name('perguntas-marketplace.assumir');
        Route::post('perguntas-marketplace/{pergunta}/devolver', [\App\Modules\Admin\Http\Controllers\PerguntasMarketplaceController::class, 'devolver'])->whereNumber('pergunta')->name('perguntas-marketplace.devolver');
        Route::get('whatsapp/conversas', [WhatsAppInboxController::class, 'index'])->name('whatsapp.conversas');
        Route::get('whatsapp/conversas/atualizacoes', [WhatsAppInboxController::class, 'updates'])->name('whatsapp.conversas.atualizacoes');
        Route::get('whatsapp/conversas/chegando', [WhatsAppInboxController::class, 'incoming'])->name('whatsapp.conversas.chegando');
        Route::get('whatsapp/conversas/{conversation}/mensagens', [WhatsAppInboxController::class, 'messages'])->whereNumber('conversation')->name('whatsapp.conversas.mensagens');
        Route::get('whatsapp/conversas/midia/{message}', [WhatsAppInboxController::class, 'media'])->whereNumber('message')->name('whatsapp.conversas.midia');
        Route::post('whatsapp/conversas/{conversation}/lida', [WhatsAppInboxController::class, 'markRead'])->whereNumber('conversation')->name('whatsapp.conversas.lida');
        // Nova conversa pelo "+" (2026-10-23): busca por telefone ou número do pedido.
        Route::get('whatsapp/conversas/nova/buscar', [WhatsAppInboxController::class, 'buscarContato'])->name('whatsapp.conversas.nova.buscar');
        // App de celular (PWA, pedido do Lira 29/11/2026): mesma caixa, tela própria
        // e aviso de mensagem nova no celular (Web Push). Mesma permissão da tela de Conversas.
        Route::get('app/whatsapp', [WhatsAppInboxController::class, 'app'])->name('app.whatsapp');
        Route::post('app/whatsapp/aviso', [\App\Modules\Admin\Http\Controllers\WhatsAppAppController::class, 'inscrever'])->middleware('throttle:20,1')->name('app.whatsapp.aviso.ligar');
        Route::delete('app/whatsapp/aviso', [\App\Modules\Admin\Http\Controllers\WhatsAppAppController::class, 'cancelar'])->middleware('throttle:20,1')->name('app.whatsapp.aviso.desligar');
    });
    Route::middleware('permission:pedidos.edit')->group(function () {
        Route::post('whatsapp/conversas/nova', [WhatsAppInboxController::class, 'iniciar'])->name('whatsapp.conversas.nova');
        Route::post('whatsapp/conversas/{conversation}/mensagens', [WhatsAppInboxController::class, 'send'])->whereNumber('conversation')->name('whatsapp.conversas.enviar');
        Route::post('whatsapp/conversas/{conversation}/mensagens/{message}/reacao', [WhatsAppInboxController::class, 'react'])->whereNumber(['conversation', 'message'])->middleware('throttle:60,1')->name('whatsapp.conversas.reagir');
        Route::post('whatsapp/conversas/{conversation}/midia', [WhatsAppInboxController::class, 'sendMedia'])->whereNumber('conversation')->name('whatsapp.conversas.enviar-midia');
        // Modelo aprovado direto da conversa, fora da janela de 24h (Lira 11/11/2026).
        Route::get('whatsapp/conversas/{conversation}/modelos', [WhatsAppInboxController::class, 'modelos'])->whereNumber('conversation')->name('whatsapp.conversas.modelos');
        Route::post('whatsapp/conversas/{conversation}/modelo', [WhatsAppInboxController::class, 'sendTemplate'])->whereNumber('conversation')->name('whatsapp.conversas.enviar-modelo');
        Route::post('whatsapp/conversas/{conversation}/manuela', [WhatsAppInboxController::class, 'toggleManuela'])->whereNumber('conversation')->name('whatsapp.conversas.manuela');
        Route::post('whatsapp/conversas/{conversation}/status', [WhatsAppInboxController::class, 'updateStatus'])->whereNumber('conversation')->name('whatsapp.conversas.status');
        Route::delete('whatsapp/conversas/{conversation}', [WhatsAppInboxController::class, 'destroy'])->whereNumber('conversation')->name('whatsapp.conversas.apagar');
    });

    // Equipes de agentes de IA (pedido do Lira 2026-10-20): menu Equipes ›
    // <squad>. Só admin. As instruções extras salvas aqui saem pela API
    // GET /api/equipe/{slug}/instrucoes para os agentes do Claude Code.
    Route::middleware('admin')->prefix('equipes')->name('equipes.')->group(function () {
        Route::get('/', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'inicio'])->name('inicio');
        Route::get('{squad}', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'show'])->name('ver');
        Route::get('{squad}/membros/nova', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'create'])->name('membros.nova');
        Route::post('{squad}/membros', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'store'])->name('membros.armazenar');
        Route::get('{squad}/membros/{membro:slug}/editar', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'edit'])->name('membros.editar');
        Route::put('{squad}/membros/{membro:slug}', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'update'])->name('membros.atualizar');
        Route::patch('{squad}/membros/{membro:slug}/status', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'status'])->name('membros.status');
        Route::post('{squad}/membros/{membro:slug}/instrucoes', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'storeInstrucao'])->name('membros.instrucoes.armazenar');
        Route::patch('{squad}/membros/{membro:slug}/instrucoes/{instrucao}', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'alternarInstrucao'])->whereNumber('instrucao')->name('membros.instrucoes.alternar');
        Route::delete('{squad}/membros/{membro:slug}/instrucoes/{instrucao}', [\App\Modules\Admin\Http\Controllers\EquipeController::class, 'destroyInstrucao'])->whereNumber('instrucao')->name('membros.instrucoes.excluir');
    });

    Route::middleware('admin')->group(function () {
        Route::get('usuarios-permissoes', [UserPermissionController::class, 'index'])->name('usuarios-permissoes.listar');
        Route::patch('usuarios-permissoes/usuarios/{user}', [UserPermissionController::class, 'updateRole'])->name('usuarios-permissoes.papel.atualizar');
        Route::delete('usuarios-permissoes/usuarios/{user}', [UserPermissionController::class, 'destroy'])->name('usuarios-permissoes.usuarios.excluir');
        Route::put('usuarios-permissoes/matriz', [UserPermissionController::class, 'updatePermissions'])->name('usuarios-permissoes.matriz.atualizar');

        Route::get('auditoria', [AuditLogController::class, 'index'])->name('auditoria.listar');

        // Insumos de escritório e galpão (pedido do Lira em 12/11/2026): só
        // admin; os lançamentos entram no lucro (ContributionMargin).
        Route::get('insumos', [\App\Modules\Admin\Http\Controllers\InsumosController::class, 'index'])->name('insumos.listar');
        Route::post('insumos', [\App\Modules\Admin\Http\Controllers\InsumosController::class, 'store'])->name('insumos.armazenar');
        Route::put('insumos/{insumo}', [\App\Modules\Admin\Http\Controllers\InsumosController::class, 'update'])->whereNumber('insumo')->name('insumos.atualizar');
        Route::delete('insumos/{insumo}', [\App\Modules\Admin\Http\Controllers\InsumosController::class, 'destroy'])->whereNumber('insumo')->name('insumos.excluir');

        // Compras com custo real (pedido do Lira em 12/11/2026): só admin.
        Route::prefix('compras')->name('compras.')->controller(\App\Modules\Admin\Http\Controllers\ComprasController::class)->group(function () {
            Route::get('/', 'index')->name('listar');
            Route::get('nova', 'create')->name('criar');
            Route::post('importar-xml', 'importarXml')->name('importar-xml');
            Route::post('/', 'store')->name('armazenar');
            Route::get('{compra}', 'show')->whereNumber('compra')->name('exibir');
            Route::get('{compra}/editar', 'edit')->whereNumber('compra')->name('editar');
            // POST (com _method=PUT no front) porque o formulário manda arquivo.
            Route::put('{compra}', 'update')->whereNumber('compra')->name('atualizar');
            Route::delete('{compra}', 'destroy')->whereNumber('compra')->name('excluir');
            Route::post('{compra}/atualizar-custo', 'atualizarCusto')->whereNumber('compra')->name('atualizar-custo');
            Route::get('{compra}/comprovante', 'comprovante')->whereNumber('compra')->name('comprovante');
        });

        // Menu "Log": os arquivos de storage/logs na tela, com filtro de
        // data/hora, nível e busca por texto. Admin-only igual à auditoria —
        // log de produção carrega dado de cliente e payload de marketplace.
        Route::get('logs', [SystemLogController::class, 'index'])->name('logs.listar');

        // Alertas do painel (2026-10-16): aviso no sino de notificações (2026-10-17), histórico aqui.
        Route::get('alertas', [\App\Modules\Admin\Http\Controllers\AlertasAdminController::class, 'index'])->name('alertas.listar');
        Route::post('alertas/{alerta}/resolver', [\App\Modules\Admin\Http\Controllers\AlertasAdminController::class, 'resolver'])->whereNumber('alerta')->name('alertas.resolver');
        Route::post('alertas/tipos/{tipo}', [\App\Modules\Admin\Http\Controllers\AlertasAdminController::class, 'tipo'])->name('alertas.tipo');

        // Visitas ao site (2026-10-12): páginas abertas na loja e o IP de
        // quem abriu, lidas de site_visits. Admin-only como Logs (IP é dado
        // pessoal).
        Route::get('visitas-site', [SiteVisitLogController::class, 'index'])->name('visitas-site.listar');
        // Olho (histórico do visitante no período) e lixeira (apaga as
        // visitas daquele IP no período), pedido 2026-10-12.
        Route::get('visitas-site/visitante', [SiteVisitLogController::class, 'visitante'])->name('visitas-site.visitante');
        Route::delete('visitas-site/visitante', [SiteVisitLogController::class, 'apagar'])->name('visitas-site.apagar');
        // Cidades do estado do IP, paginadas (olho da coluna Ações do histórico, 2026-10-24).
        Route::get('visitas-site/cidades', [SiteVisitLogController::class, 'cidades'])->name('visitas-site.cidades');

        // Visitas FerraKora e Visitas Beauty Kora (2026-10-12): o mesmo log
        // para os outros sites, lido de site_visits pela coluna site
        // (gravado por /api/{site}/visita).
        // Visitas FerraKora (pedido do Lira 08/11/2026): a MESMA tela de Visitas
        // Kazakora (SiteVisitLogController + Admin/VisitasSite/Index), só com
        // site_visits.site = 'ferrakora'. Esconde equipe e robôs (robô da Meta
        // 2a03:2880) igual à KazaKora. Beauty Kora segue na tela antiga.
        Route::get('visitas-ferrakora', [SiteVisitLogController::class, 'index'])->defaults('site', 'ferrakora')->name('visitas-ferrakora.listar');
        Route::get('visitas-ferrakora/visitante', [SiteVisitLogController::class, 'visitante'])->defaults('site', 'ferrakora')->name('visitas-ferrakora.visitante');
        Route::delete('visitas-ferrakora/visitante', [SiteVisitLogController::class, 'apagar'])->defaults('site', 'ferrakora')->name('visitas-ferrakora.apagar');
        Route::get('visitas-ferrakora/cidades', [SiteVisitLogController::class, 'cidades'])->name('visitas-ferrakora.cidades');

        foreach (array_diff(array_keys(SiteVisit::OUTROS_SITES), ['ferrakora']) as $outroSite) {
            Route::get("visitas-{$outroSite}", [OutroSiteVisitLogController::class, 'index'])->defaults('site', $outroSite)->name("visitas-{$outroSite}.listar");
            Route::get("visitas-{$outroSite}/visitante", [OutroSiteVisitLogController::class, 'visitante'])->defaults('site', $outroSite)->name("visitas-{$outroSite}.visitante");
            Route::delete("visitas-{$outroSite}/visitante", [OutroSiteVisitLogController::class, 'apagar'])->defaults('site', $outroSite)->name("visitas-{$outroSite}.apagar");
        }

        // Produtos FerraKora (2026-10-13): tabela paginada do catálogo do site,
        // com categoria e ativo editáveis na linha.
        Route::get('produtos-ferrakora', [FerraKoraProdutoController::class, 'index'])->name('produtos-ferrakora.listar');
        Route::patch('produtos-ferrakora/{registro}', [FerraKoraProdutoController::class, 'update'])->name('produtos-ferrakora.atualizar');

        Route::get('api-parceiros', [ApiPartnerController::class, 'index'])->name('api-parceiros.listar');
        Route::post('api-parceiros', [ApiPartnerController::class, 'store'])->name('api-parceiros.armazenar');
        Route::patch('api-parceiros/{api_partner}', [ApiPartnerController::class, 'update'])->name('api-parceiros.atualizar');
        Route::delete('api-parceiros/{api_partner}', [ApiPartnerController::class, 'destroy'])->name('api-parceiros.excluir');
        Route::post('api-parceiros/{api_partner}/tokens', [ApiPartnerController::class, 'issueToken'])->name('api-parceiros.tokens.emitir');
        Route::delete('api-parceiros/{api_partner}/tokens/{token}', [ApiPartnerController::class, 'revokeToken'])->name('api-parceiros.tokens.revogar');


        // WhatsApp/Manuela precisa ser publicado como um conjunto: rotas, controllers,
        // migrations e componentes Vue. Se só o build Vite/manifest for enviado, o menu
        // aponta para /admin/whatsapp, mas o Laravel ativo não encontra a página e a tela quebra.
        // Não remover estas rotas sem remover também o item do menu e os assets relacionados.
        // Pixel da Meta (2026-10-16): ID editável, sem mexer no .env.
        Route::get('pixel-meta', [PixelMetaController::class, 'edit'])->name('pixel-meta.editar');
        Route::put('pixel-meta', [PixelMetaController::class, 'update'])->name('pixel-meta.atualizar');

        Route::get('whatsapp', [WhatsAppSettingsController::class, 'edit'])->name('whatsapp.editar');
        Route::put('whatsapp', [WhatsAppSettingsController::class, 'update'])->name('whatsapp.atualizar');
        Route::post('whatsapp/testar-envio', [WhatsAppSettingsController::class, 'testSend'])->name('whatsapp.testar-envio');
        Route::get('whatsapp/disparos', [WhatsAppCampaignController::class, 'index'])->name('whatsapp.disparos');
        Route::post('whatsapp/disparos', [WhatsAppCampaignController::class, 'store'])->name('whatsapp.disparos.enviar');

        Route::get('integracoes', [IntegrationController::class, 'index'])->name('integracoes.listar');
        Route::delete('integracoes/{channel}', [IntegrationController::class, 'disconnect'])->name('integracoes.desconectar');
        Route::post('integracoes/amazon/conectar', [IntegrationController::class, 'connectAmazon'])->name('integracoes.amazon.conectar');
        Route::post('integracoes/shopee/importar-produtos', [IntegrationController::class, 'importShopeeProducts'])->name('integracoes.shopee.importar-produtos');
        Route::post('integracoes/bling/loja-tiktok', [IntegrationController::class, 'saveBlingTiktokLoja'])->name('integracoes.bling.loja-tiktok');
        // App próprio do TikTok Shop (chat em Perguntas MK Place, 2026-10-25): autorizar a loja.
        // O retorno é a URL de callback cadastrada no app do Partner Center.
        Route::get('integracoes/tiktok-shop/conectar', [\App\Modules\Admin\Http\Controllers\MarketplaceChatController::class, 'conectarTikTok'])->name('integracoes.tiktok-shop.conectar');
        Route::get('integracoes/tiktok-shop/retorno', [\App\Modules\Admin\Http\Controllers\MarketplaceChatController::class, 'retornoTikTok'])->name('integracoes.tiktok-shop.retorno');

        Route::get('integracoes/webhooks', [WebhookLogController::class, 'index'])->name('integracoes.webhooks');
        Route::post('integracoes/webhooks/{channel_webhook_log}/reprocessar', [WebhookLogController::class, 'reprocess'])->name('integracoes.webhooks.reprocessar');

        Route::get('integracoes/mercado-livre/vendas', [MercadoLivreSalesController::class, 'index'])->name('integracoes.mercado-livre.vendas');
        Route::get('integracoes/mercado-livre/anuncios', [MercadoLivreListingsController::class, 'index'])->name('integracoes.mercado-livre.anuncios');
        Route::get('integracoes/mercado-livre/envios', [MercadoLivreShippingController::class, 'index'])->name('integracoes.mercado-livre.envios');
        Route::get('integracoes/mercado-livre/devolucoes', [MercadoLivreClaimsController::class, 'index'])->name('integracoes.mercado-livre.devolucoes');
        Route::post('integracoes/mercado-livre/devolucoes/{marketplace_claim}/reverter-estoque', [MercadoLivreClaimsController::class, 'revertStock'])->name('integracoes.mercado-livre.devolucoes.reverter-estoque');

        Route::get('integracoes/mercado-livre/impressao-full', [MercadoLivreFullPrintController::class, 'create'])->name('integracoes.mercado-livre.impressao-full');
        Route::post('integracoes/mercado-livre/impressao-full', [MercadoLivreFullPrintController::class, 'store'])->name('integracoes.mercado-livre.impressao-full.armazenar');

        Route::get('integracoes/mercado-livre/flex', [MercadoLivreFlexController::class, 'index'])->name('integracoes.mercado-livre.flex');
        Route::put('integracoes/mercado-livre/flex', [MercadoLivreFlexController::class, 'update'])->name('integracoes.mercado-livre.flex.atualizar');

        Route::get('integracoes/mercado-livre/cupom', [\App\Modules\Admin\Http\Controllers\MercadoLivreCupomController::class, 'index'])->name('integracoes.mercado-livre.cupom');
        Route::post('integracoes/mercado-livre/cupom', [\App\Modules\Admin\Http\Controllers\MercadoLivreCupomController::class, 'store'])->middleware('admin')->name('integracoes.mercado-livre.cupom.enviar');

        Route::get('integracoes/teste-impressao', [PrintTestController::class, 'index'])->name('integracoes.teste-impressao');
        Route::post('integracoes/teste-impressao', [PrintTestController::class, 'store'])->name('integracoes.teste-impressao.armazenar');

        Route::get('impressoes', [PrintJobController::class, 'index'])->name('impressoes.listar');
        Route::get('impressoes/lista', [PrintJobController::class, 'list'])->name('impressoes.lista');
        Route::get('impressoes/teste-webhook', [WebhookTestController::class, 'create'])->name('impressoes.teste-webhook');
        Route::post('impressoes/teste-webhook', [WebhookTestController::class, 'store'])->name('impressoes.teste-webhook.armazenar');
        Route::get('impressoes/{print_job}', [PrintJobController::class, 'show'])->name('impressoes.ver');
        Route::get('impressoes/{print_job}/pdf', [PrintJobController::class, 'pdf'])->name('impressoes.pdf');
        Route::delete('impressoes/{print_job}', [PrintJobController::class, 'destroy'])->name('impressoes.excluir');

        Route::get('importar-pedido', [OrderImportController::class, 'create'])->name('importar-pedido.nova');
        Route::post('importar-pedido', [OrderImportController::class, 'store'])->name('importar-pedido.armazenar');

        Route::middleware('permission:operacional.view')->group(function () {
            Route::get('correios', [CorreiosController::class, 'index'])->name('correios.listar');
            Route::get('correios/nova', [CorreiosController::class, 'create'])->name('correios.nova');
            Route::get('correios/buscar-pedido', [CorreiosController::class, 'buscarPedido'])->name('correios.buscar-pedido');
            Route::get('correios/{correio}', [CorreiosController::class, 'show'])->name('correios.ver');
            Route::get('correios/{correio}/etiqueta.pdf', [CorreiosController::class, 'etiqueta'])->name('correios.etiqueta');
            Route::get('correios/{correio}/editar', [CorreiosController::class, 'edit'])->name('correios.editar');
        });
        Route::post('correios', [CorreiosController::class, 'store'])->name('correios.armazenar')->middleware('permission:operacional.create');
        Route::put('correios/{correio}', [CorreiosController::class, 'update'])->name('correios.atualizar')->middleware('permission:operacional.create');
        Route::delete('correios/{correio}', [CorreiosController::class, 'destroy'])->name('correios.excluir')->middleware('permission:operacional.delete');
        Route::post('correios/{correio}/cancelar', [CorreiosController::class, 'cancel'])->name('correios.cancelar')->middleware('permission:operacional.delete');

        Route::get('etiquetas-manuais/nova', [ManualLabelController::class, 'create'])->name('etiquetas-manuais.nova');
        Route::post('etiquetas-manuais', [ManualLabelController::class, 'store'])->name('etiquetas-manuais.armazenar');
        Route::get('etiquetas-manuais', [ManualLabelController::class, 'list'])->name('etiquetas-manuais.listar');
        Route::get('etiquetas-manuais/{print_job}', [ManualLabelController::class, 'show'])->name('etiquetas-manuais.ver');
        Route::get('etiquetas-manuais/{print_job}/pdf', [ManualLabelController::class, 'pdf'])->name('etiquetas-manuais.pdf');
        Route::put('etiquetas-manuais/{print_job}', [ManualLabelController::class, 'update'])->name('etiquetas-manuais.atualizar');
        Route::delete('etiquetas-manuais/{print_job}', [ManualLabelController::class, 'destroy'])->name('etiquetas-manuais.excluir');
    });
});

require __DIR__.'/auth.php';
