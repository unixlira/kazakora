<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        {{-- App de celular das conversas (Kora Zap, 29/11/2026): tela até a borda (safe-area do iPhone)
             e o teclado do Android encolhe a tela em vez de cobrir o campo de mensagem. --}}
        @php
            $koraZap = request()->is('kora-zap', 'kora-zap/*');
            $appCelular = $koraZap || request()->is('admin/app/whatsapp') || request()->is('admin/app/whatsapp/*');
        @endphp
        @if ($appCelular)
            <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover, interactive-widget=resizes-content">
        @else
            <meta name="viewport" content="width=device-width, initial-scale=1">
        @endif

        {{-- Verificação de propriedade do domínio no Norton Safe Web (pedido do Lira, 2026-10-23). --}}
        <meta name="norton-safeweb-site-verification" content="77EVMTMGAB7-91DHNRR4XGA1S26545597MEHYHHH7AT1758N5UGGNBO9359JJ35T2CZ0X93SDBOGZTQ333Y-72UD-SD1TZQJOXV6ZQUSV1-XP5X3D9TQOHC4GSTIA1ZF" />

        {{-- Página de produto: título, descrição, foto e dados estruturados já no HTML inicial
             (Search Console, pedido 2026-10-12). O <Head> do Vue troca o título depois pelo mesmo texto. --}}
        @php
            $seoEditorial = ($page['component'] ?? '') === 'Blog/Show' && !request()->is('admin*') ? ($page['props']['post'] ?? null) : null;
            $seoProduto = str_starts_with($page['component'] ?? '', 'Catalog/ProductDetail') ? ($page['props']['product'] ?? null) : null;
            $seoProduto = $seoProduto !== null ? json_decode(json_encode($seoProduto), true) : null;
            $seoProduto = is_array($seoProduto) && filled($seoProduto['name'] ?? null) ? $seoProduto : null;
        @endphp
        {{-- Início com título próprio (2026-11-20): no Google aparecia só "KazaKora" e a descrição repetia o nome. Post do blog: título do post. --}}
        <title inertia>{{ $seoEditorial ? $seoEditorial['title'].' | KazaKora' : ($seoProduto ? (filled($seoProduto['nome_produto'] ?? null) ? $seoProduto['nome_produto'] : (filled($seoProduto['seo_title'] ?? null) ? $seoProduto['seo_title'] : $seoProduto['name'])).' | KazaKora' : (request()->path() === '/' ? 'KazaKora: Loja de Casa, Cozinha e Eletrônicos' : config('app.name', 'KazaKora'))) }}</title>
        @if(request()->is('admin/editorial*'))
            <meta name="robots" content="noindex, nofollow">
        @endif

        {{-- SEO no HTML inicial (pedido 2026-10-12): o Google lê isto antes de rodar o JavaScript.
             Canonical sem parâmetros (busca e filtros apontam para a página limpa). --}}
        @unless ($koraZap || request()->is('admin*'))
            @php
                $canonical = rtrim(config('app.url'), '/').'/'.ltrim(request()->path() === '/' ? '' : request()->path(), '/');
                // Variação é a mesma página do produto pai: canônica aponta para o pai.
                if ($seoProduto && ! empty($seoProduto['parent_product_id'])) {
                    $slugPai = \App\Modules\Catalog\Models\Product::query()->whereKey($seoProduto['parent_product_id'])->value('slug');
                    $canonical = $slugPai ? rtrim(config('app.url'), '/').'/produtos/'.$slugPai : $canonical;
                }
                $descricao = $seoProduto && filled($seoProduto['seo_description'] ?? null)
                    ? trim($seoProduto['seo_description'])
                    : ($seoProduto && filled($seoProduto['description'] ?? null)
                    ? \Illuminate\Support\Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($seoProduto['description'])))), 155)
                    : 'Utilidades domésticas, gadgets e achados do cotidiano. Entrega em todo o Brasil, compra segura, 5% de desconto no Pix.');
                // Tags do produto (só do site): meta keywords e keywords do JSON-LD.
                $tagsSeo = collect($seoProduto['tags'] ?? [])->map(fn ($t) => trim((string) $t))->filter()->values()->all();
                $imagens = collect($seoProduto['images'] ?? [])->pluck('url')->filter()->take(5)->values()->all();
                // Prévia do link no WhatsApp: foto leve (pedido 2026-10-27, ver ImagemDeCompartilhamento).
                $imagemOg = $seoProduto ? \App\Modules\Catalog\Support\ImagemDeCompartilhamento::escolher($seoProduto['images'] ?? []) : null;
                if ($seoEditorial) $descricao = $seoEditorial['excerpt'] ?: \Illuminate\Support\Str::limit($seoEditorial['body'], 155);
            @endphp
            <link rel="canonical" href="{{ $canonical }}">
            <meta name="description" content="{{ $descricao }}">
            @if ($seoProduto && $tagsSeo)
                <meta name="keywords" content="{{ implode(', ', $tagsSeo) }}">
            @endif
            <meta property="og:site_name" content="KazaKora">
            <meta property="og:type" content="{{ $seoEditorial ? 'article' : ($seoProduto ? 'product' : 'website') }}">
            <meta property="og:url" content="{{ $canonical }}">
            <meta property="og:locale" content="pt_BR">
            @if ($seoEditorial)
                <meta property="og:title" content="{{ $seoEditorial['title'] }}">
                <meta property="og:description" content="{{ $descricao }}">
                <meta property="og:image" content="{{ !empty($seoEditorial['poster_url']) ? (str_starts_with($seoEditorial['poster_url'], '/') ? rtrim(config('app.url'), '/').$seoEditorial['poster_url'] : $seoEditorial['poster_url']) : rtrim(config('app.url'), '/').'/images/marca/og-blog-kazakora.jpg' }}">
                <meta property="og:image:alt" content="{{ $seoEditorial['title'] }}">
                <meta name="twitter:card" content="summary_large_image">
            @elseif ($seoProduto)
                <meta property="og:title" content="{{ filled($seoProduto['seo_title'] ?? null) ? $seoProduto['seo_title'] : $seoProduto['name'] }}">
                <meta property="og:description" content="{{ $descricao }}">
                @if ($imagemOg)
                    <meta property="og:image" content="{{ $imagemOg }}">
                    <meta property="og:image:alt" content="{{ filled($seoProduto['seo_title'] ?? null) ? $seoProduto['seo_title'] : $seoProduto['name'] }}">
                    <meta name="twitter:card" content="summary_large_image">
                @else
                    {{-- Produto sem foto: a prévia leva a logo da loja em vez de sair sem imagem. --}}
                    <meta property="og:image" content="{{ url('/images/marca/og-kazakora.png') }}">
                    <meta property="og:image:type" content="image/png">
                    <meta property="og:image:width" content="1200">
                    <meta property="og:image:height" content="630">
                    <meta name="twitter:card" content="summary_large_image">
                @endif
                {{-- '@'.'context' separado de propósito (06/12/2026): escrito inteiro, o Blade lia como a diretiva
                     @context e o JSON-LD saía quebrado em todas as páginas (Google sem preço nem estrelas). --}}
                @php
                    $notaSeo = rescue(function () use ($seoProduto) {
                    $grupo = \App\Modules\Catalog\Models\Product::query()->find($seoProduto['parent_product_id'] ?? $seoProduto['id'] ?? null)?->variantGroupIds() ?? [];
                    $r = \App\Modules\Catalog\Models\Review::query()->whereIn('product_id', $grupo)->selectRaw('count(*) as total, avg(rating) as media')->first();
                    return $r && $r->total > 0 ? ['@type' => 'AggregateRating', 'ratingValue' => round((float) $r->media, 1), 'reviewCount' => (int) $r->total, 'bestRating' => 5, 'worstRating' => 1] : null;
                    }, null, false);
                    // Search Console (09/12/2026, "O campo review não foi encontrado"): até 5 avaliações com texto do
                    // mesmo grupo, as mais recentes, iguais às que a página mostra. Nome oculto vira "Cliente".
                    $avaliacoesSeo = $notaSeo ? rescue(function () use ($seoProduto) {
                    $grupo = \App\Modules\Catalog\Models\Product::query()->find($seoProduto['parent_product_id'] ?? $seoProduto['id'] ?? null)?->variantGroupIds() ?? [];
                    return \App\Modules\Catalog\Models\Review::query()->whereIn('product_id', $grupo)->whereNotNull('comment')->where('comment', '!=', '')
                        ->latest('created_at')->limit(5)->get(['reviewer_name', 'ocultar_nome', 'rating', 'comment', 'created_at'])
                        ->map(fn ($a) => [
                            '@type' => 'Review',
                            'author' => ['@type' => 'Person', 'name' => (! $a->ocultar_nome && filled($a->reviewer_name)) ? \Illuminate\Support\Str::limit(trim((string) $a->reviewer_name), 60, '') : 'Cliente'],
                            'reviewRating' => ['@type' => 'Rating', 'ratingValue' => (int) $a->rating, 'bestRating' => 5, 'worstRating' => 1],
                            'reviewBody' => \Illuminate\Support\Str::limit(trim((string) $a->comment), 500),
                            'datePublished' => optional($a->created_at)->toDateString(),
                        ])->values()->all();
                    }, [], false) : [];
                @endphp
                <script type="application/ld+json">{!! json_encode(array_filter([
                    '@'.'context' => 'https://schema.org',
                    '@type' => 'Product',
                    'name' => $seoProduto['name'],
                    'description' => $descricao,
                    'sku' => $seoProduto['sku'] ?? null,
                    // Marca e GTIN iguais aos do feed do Merchant Center (08/12/2026, Search Console: "Nenhum
                    // identificador global fornecido"): sem marca cadastrada vai KazaKora; GTIN só se o dígito bate.
                    'brand' => ['@type' => 'Brand', 'name' => filled($seoProduto['brand'] ?? null) ? trim((string) $seoProduto['brand']) : 'KazaKora'],
                    'gtin' => rescue(fn () => \App\Modules\Catalog\Http\Controllers\GoogleMerchantFeedController::gtinValido(
                        \App\Modules\Catalog\Models\Product::query()->find($seoProduto['id'] ?? null)?->fiscalData?->gtin
                    ), null, false),
                    'image' => $imagens ?: null,
                    'keywords' => $tagsSeo ? implode(', ', $tagsSeo) : null,
                    // Estrelas no Google (06/12/2026): nota e total das avaliações do grupo de variações, as mesmas da página.
                    'aggregateRating' => $notaSeo,
                    'review' => $avaliacoesSeo ?: null,
                    'offers' => [
                        '@type' => 'Offer',
                        'url' => $canonical,
                        'priceCurrency' => 'BRL',
                        'price' => number_format((float) ($seoProduto['final_price'] ?? $seoProduto['price'] ?? 0), 2, '.', ''),
                        'availability' => ((int) ($seoProduto['stock'] ?? 0)) > 0 ? 'https://schema.org/InStock' : 'https://schema.org/OutOfStock',
                        'itemCondition' => 'https://schema.org/NewCondition',
                        // Frete e devolução (08/12/2026, Search Console "Listagens do comerciante": faltavam
                        // shippingDetails e hasMerchantReturnPolicy). Frete grátis para o Brasil, como no feed;
                        // prazo do PAC grátis (até 7 dias úteis). Devolução em 7 dias pelo correio, sem custo
                        // (política em /trocas-e-devolucoes).
                        'shippingDetails' => [
                            '@type' => 'OfferShippingDetails',
                            'shippingRate' => ['@type' => 'MonetaryAmount', 'value' => '0.00', 'currency' => 'BRL'],
                            'shippingDestination' => ['@type' => 'DefinedRegion', 'addressCountry' => 'BR'],
                            'deliveryTime' => [
                                '@type' => 'ShippingDeliveryTime',
                                'handlingTime' => ['@type' => 'QuantitativeValue', 'minValue' => 0, 'maxValue' => 2, 'unitCode' => 'DAY'],
                                'transitTime' => ['@type' => 'QuantitativeValue', 'minValue' => 2, 'maxValue' => 7, 'unitCode' => 'DAY'],
                            ],
                        ],
                        'hasMerchantReturnPolicy' => [
                            '@type' => 'MerchantReturnPolicy',
                            'applicableCountry' => 'BR',
                            'returnPolicyCategory' => 'https://schema.org/MerchantReturnFiniteReturnWindow',
                            'merchantReturnDays' => 7,
                            'returnMethod' => 'https://schema.org/ReturnByMail',
                            'returnFees' => 'https://schema.org/FreeReturn',
                            'merchantReturnLink' => rtrim(config('app.url'), '/').'/trocas-e-devolucoes',
                        ],
                    ],
                ]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
                {{-- Vídeo com miniatura (pedido 2026-10-15: Search Console, "Nenhum URL de miniatura enviado"). --}}
                @php($video = \App\Modules\Catalog\Support\VideoParaGoogle::dados($seoProduto['video_path'] ?? null, $seoProduto['video_duration_seconds'] ?? null, $seoProduto['name'], $seoProduto['description'] ?? null, $seoProduto['images'][0]['media_url'] ?? $imagens[0] ?? null, $seoProduto['created_at'] ?? null))
                @if ($video)
                    <meta property="og:video" content="{{ $video['conteudo'] }}">
                    <script type="application/ld+json">{!! json_encode(\App\Modules\Catalog\Support\VideoParaGoogle::schema($video), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
                @endif
            @else
                {{-- Link da loja compartilhado no WhatsApp/Instagram/Facebook saía sem logo
                     (pedido 2026-10-23): fora da página de produto vai a logo oficial 1200x630. --}}
                <meta property="og:title" content="{{ request()->path() === '/' ? 'KazaKora: Loja de Casa, Cozinha e Eletrônicos' : (request()->is('blog') ? 'Blog KazaKora: dicas e ideias para a sua casa' : config('app.name', 'KazaKora')) }}">
                <meta property="og:description" content="{{ $descricao }}">
                @if (request()->path() === '/')
                    {{-- Nome do site no resultado do Google (em vez de "kazakora.com"). --}}
                    <script type="application/ld+json">{!! json_encode(['@'.'context' => 'https://schema.org', '@type' => 'WebSite', 'name' => 'KazaKora', 'alternateName' => ['Kaza Kora', 'Loja KazaKora'], 'url' => rtrim(config('app.url'), '/').'/', 'inLanguage' => 'pt-BR'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) !!}</script>
                @endif
                {{-- Lista do blog (/blog, 23/11/2026): imagem própria do blog na prévia do link. --}}
                @php($ogBlog = request()->is('blog'))
                <meta property="og:image" content="{{ url($ogBlog ? '/images/marca/og-blog-kazakora.jpg' : '/images/marca/og-kazakora.png') }}">
                <meta property="og:image:type" content="{{ $ogBlog ? 'image/jpeg' : 'image/png' }}">
                <meta property="og:image:width" content="1200">
                <meta property="og:image:height" content="630">
                <meta property="og:image:alt" content="{{ $ogBlog ? 'Blog KazaKora: dicas e ideias para a sua casa' : 'Logo KazaKora' }}">
                <meta name="twitter:card" content="summary_large_image">
            @endif
        @endunless

        {{-- Favicon (Admin > Banners > Logos e favicon; padrão: laranja com logo branca). --}}
        @php($marca = rescue(fn () => \App\Support\Marca::urls(), ['favicon' => '/images/marca/favicon-32.png', 'faviconTipo' => 'image/png'], false))
        <link rel="icon" type="{{ $koraZap ? 'image/png' : $marca['faviconTipo'] }}" href="{{ $koraZap ? '/kora-zap/icons/icon-192.png' : $marca['favicon'] }}">
        @if ($appCelular)
            {{-- PWA instalável (Android e iPhone): manifesto, ícone e barra de status do app. --}}
            <link rel="manifest" href="{{ $koraZap ? '/kora-zap' : '/admin/app/whatsapp' }}/manifest.webmanifest">
            <meta name="theme-color" content="#008069">
            <meta name="mobile-web-app-capable" content="yes">
            <meta name="apple-mobile-web-app-capable" content="yes">
            <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
            <meta name="apple-mobile-web-app-title" content="Kora Zap">
            <meta name="robots" content="noindex, nofollow">
            <link rel="apple-touch-icon" href="{{ $koraZap ? '/kora-zap/icons' : '/images/app-whatsapp' }}/apple-touch-icon.png">
        @else
            <link rel="apple-touch-icon" href="{{ str_starts_with($marca['favicon'], '/images/marca/') ? '/images/marca/favicon-180.png' : $marca['favicon'] }}">
        @endif

        {{-- Fontes do Google servidas pelo próprio site, dentro do app.css (resources/css/fontes-google.css).
             A da loja (IBM Plex Sans) é pedida já aqui, sem esperar o CSS chegar. --}}
        @unless ($koraZap || request()->is('admin*'))
            <link rel="preload" as="font" type="font/woff2" crossorigin href="{{ \Illuminate\Support\Facades\Vite::asset('resources/fonts/google/ibm-plex-sans-variavel-latin.woff2') }}">
            {{-- Desempenho (pedido 2026-10-21, PageSpeed): na loja, o CSS não trava
                 a primeira pintura. A tela de abertura (estilo próprio, abaixo) cobre a página
                 até a loja montar, e o app.js só a tira depois que o CSS chegou: o visual
                 não muda, só aparece mais cedo. --}}
            @php(\Illuminate\Support\Facades\Vite::useStyleTagAttributes(['media' => 'print', 'onload' => "this.media='all'", 'data-adiado' => true]))
            {{-- 1º banner da home pedido já no HTML, sem esperar o JavaScript montar a vitrine. --}}
            @php($bannerTopo = ($page['component'] ?? '') === 'Catalog/Home' && ! empty($page['props']['vitrine']) ? (json_decode(json_encode($page['props']['banners'] ?? []), true)[0] ?? null) : null)
            @if ($bannerTopo)
                <link rel="preload" as="image" fetchpriority="high" media="(max-width: 767px)"
                    href="{{ $bannerTopo['image_url_mobile'] ?? $bannerTopo['image_url'] }}"
                    @if (! empty($bannerTopo['image_srcset_mobile'])) imagesrcset="{{ $bannerTopo['image_srcset_mobile'] }}" imagesizes="100vw" @endif>
                <link rel="preload" as="image" fetchpriority="high" media="(min-width: 768px)"
                    href="{{ $bannerTopo['image_url'] }}"
                    @if (! empty($bannerTopo['image_srcset'])) imagesrcset="{{ $bannerTopo['image_srcset'] }}" imagesizes="100vw" @endif>
            @endif
            {{-- Foto grande do produto (capa do vídeo ou 1ª foto) pedida já no HTML (PageSpeed 2026-10-21,
                 LCP). srcset e sizes iguais aos da galeria (FOTO_SIZES em ProductDetailV2.vue), senão baixa duas vezes. --}}
            @php($fotoTopo = ($page['component'] ?? '') === 'Catalog/ProductDetailV2' && $seoProduto
                ? (empty($seoProduto['video_url']) ? (json_decode(json_encode($page['props']['galeria'] ?? []), true)[0] ?? null) : null) ?? ($seoProduto['images'][0] ?? null)
                : null)
            @if ($fotoTopo && ($fotoTopo['media_url'] ?? $fotoTopo['url'] ?? null))
                <link rel="preload" as="image" fetchpriority="high"
                    href="{{ $fotoTopo['media_url'] ?? $fotoTopo['url'] }}"
                    @if (! empty($fotoTopo['thumb_url']) && ! empty($fotoTopo['media_url']) && $fotoTopo['thumb_url'] !== $fotoTopo['media_url'])
                        imagesrcset="{{ $fotoTopo['thumb_url'] }} 512w, {{ $fotoTopo['media_url'] }} 1200w"
                        imagesizes="(max-width: 767px) calc(100vw - 40px), (max-width: 900px) 75vw, (max-width: 1320px) 48vw, 600px"
                    @endif>
            @endif
        @endunless
        {{-- Mapa de cliques (tela Comportamento, 2026-11-26): /js/kzm.js (3 KB, sem cookie, sem dado
             pessoal) em TODA página da loja, com defer: começa a medir assim que o HTML termina, sem
             esperar o navegador ficar ocioso (antes perdia quem clicava ou saía nos primeiros segundos).
             A troca de página no Inertia avisa o script em resources/js/Shared/medicao.js. --}}
        @php($medicao = $page['props']['medicao'] ?? null)
        @if (is_array($medicao) && ! empty($medicao['p']))
            <script src="/js/kzm.js?v={{ @filemtime(public_path('js/kzm.js')) }}" defer data-p="{{ $medicao['p'] }}" data-pg="{{ $medicao['pg'] }}" data-l="pt"></script>
        @endif
        @vite(['resources/css/app.css', 'resources/js/app.js'], $koraZap ? 'kora-zap/build' : 'build')
        @inertiaHead
    </head>
    {{-- Sem a margem padrão do navegador antes do CSS da loja chegar (ele carrega sem travar): a página
         inteira pulava 8 px quando o CSS aplicava (CLS 0,15 na página de brinquedo, 24/11/2026). --}}
    <body class="antialiased">
        <style>body{margin:0}</style>
        {{-- Tela de abertura (pedido 2026-10-10): logo + carregando até a loja
             montar; some sozinha (resources/js/app.js). Fora do admin. --}}
        @unless ($koraZap || request()->is('admin*'))
            <div id="tela-abertura" aria-hidden="true">
                <style>
                    #tela-abertura { position: fixed; inset: 0; z-index: 9999; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 22px; background: #fff; transition: opacity .35s ease, visibility .35s ease; }
                    #tela-abertura.saindo { opacity: 0; visibility: hidden; }
                    #tela-abertura img { width: 190px; max-width: 60vw; height: auto; animation: abertura-pulsa 1.4s ease-in-out infinite; }
                    #tela-abertura .abertura-barra { width: 150px; height: 4px; border-radius: 999px; background: #f1f1f1; overflow: hidden; position: relative; }
                    #tela-abertura .abertura-barra::after { content: ''; position: absolute; inset: 0; width: 40%; border-radius: 999px; background: #f27a2a; animation: abertura-anda 1s ease-in-out infinite; }
                    @keyframes abertura-anda { 0% { transform: translateX(-100%); } 100% { transform: translateX(250%); } }
                    @keyframes abertura-pulsa { 0%, 100% { opacity: 1; transform: scale(1); } 50% { opacity: .75; transform: scale(.97); } }
                    @media (prefers-reduced-motion: reduce) { #tela-abertura img, #tela-abertura .abertura-barra::after { animation: none; } }
                </style>
                <img src="{{ rescue(fn () => \App\Support\Marca::urlLoja('logo_nav'), '/images/marca/logo-nav.webp', false) }}" alt="KazaKora" width="190" height="34" fetchpriority="high">
                <div class="abertura-barra"></div>
            </div>
            <script>
                // Garantia: se o JavaScript da loja falhar, a abertura não prende a tela.
                setTimeout(function () { var t = document.getElementById('tela-abertura'); if (t) t.classList.add('saindo'); }, 8000);
            </script>
        @endunless
        @inertia
    </body>
</html>
