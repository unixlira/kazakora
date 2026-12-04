// Pixel da Meta (pedido 2026-10-16). Desde 2026-10-26 carrega para todo
// visitante, sem esperar aceite: a faixa de cookies saiu (cobria o Comprar no
// celular) e o aceite fica nos Termos de Uso e no Finalizar pedido. Decisão do
// Lira; a API de Conversões (servidor) continua só com aceite.
// Detalhe em docs/privacidade-e-cookies.md.
// Quem decide o que disparar em cada página é `rastrearPagina`, chamada pelo
// app.js a cada navegação; as páginas não precisam saber do pixel.
let iniciado = false;
// Pixel liberado na página atual (loja com ID configurado). Os eventos de clique
// (AddToCart) e do modal de pagamento (Purchase) só disparam com ele.
let liberado = false;
// Última página rastreada: POST que volta para a mesma página (carrinho pelo
// card, CEP) não repete PageView/ViewContent.
let ultimaUrl = null;

// Desempenho (PageSpeed, pedido 2026-10-21): o fbq nasce na hora e guarda os
// eventos na fila; o fbevents.js (~100 KB) só é baixado na 1ª interação do
// visitante ou 3 s depois do load, e então envia a fila inteira. Nenhum
// evento se perde, só sai alguns segundos depois.
const INTERACOES = ['scroll', 'pointerdown', 'touchstart', 'keydown'];
const ESPERA_MS = 3000;

// fbevents.js falhou (503 do CDN da Meta, 24/11/2026): sem o script a fila
// do fbq nunca sai. Tenta de novo até 2 vezes (5 s e 20 s); a fila continua
// guardada e é enviada inteira quando o script finalmente carrega.
const NOVAS_TENTATIVAS_MS = [5000, 20000];
let tentativa = 0;

function baixarScript() {
    if (document.querySelector('script[src*="connect.facebook.net/en_US/fbevents.js"]')) return;
    INTERACOES.forEach((ev) => window.removeEventListener(ev, baixarScript));
    const t = document.createElement('script');
    t.async = true;
    t.src = 'https://connect.facebook.net/en_US/fbevents.js';
    t.onerror = () => {
        t.remove();
        const espera = NOVAS_TENTATIVAS_MS[tentativa++];
        if (espera) setTimeout(baixarScript, espera);
    };
    document.head.appendChild(t);
}

// `imediato`: o OK chegou com a página já aberta (a faixa aceita sozinha em
// 3 s, 2026-10-25). Aí o script baixa na hora: somar mais 3 s fazia quem
// clica em Comprar logo sair da página com PageView, ViewContent e
// AddToCart ainda na fila, e a Meta não recebia nada.
function carregar(id, imediato = false) {
    if (iniciado) return;
    iniciado = true;
    /* eslint-disable */
    !function(f,n){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[]}(window);
    /* eslint-enable */
    window.fbq('init', id);

    if (imediato) {
        baixarScript();
        return;
    }

    INTERACOES.forEach((ev) => window.addEventListener(ev, baixarScript, { once: true, passive: true }));
    const depoisDoLoad = () => setTimeout(baixarScript, ESPERA_MS);
    if (document.readyState === 'complete') depoisDoLoad();
    else window.addEventListener('load', depoisDoLoad, { once: true });
}

const numero = (v) => Math.round(Number(v ?? 0) * 100) / 100;

function itens(lista) {
    return (lista ?? []).map((i) => ({
        id: String(i.product_id ?? i.product?.id ?? i.id),
        quantity: Number(i.quantity ?? 1),
        item_price: numero(i.product_price ?? Number(i.subtotal ?? 0) / Math.max(1, Number(i.quantity ?? 1))),
    }));
}

export function rastrearPagina(page, { imediato = false } = {}) {
    const cookies = page?.props?.cookies;
    liberado = false;
    if (!cookies?.pixelMeta) return;
    if (page.url.startsWith('/admin')) return;
    carregar(cookies.pixelMeta, imediato);
    liberado = true;
    if (page.url === ultimaUrl) return;
    ultimaUrl = page.url;

    window.fbq('track', 'PageView');

    const { component, props } = page;
    if (component.startsWith('Catalog/ProductDetail') && props.product) {
        // T0.1 (04/12/2026): valor no Pix (preco_pix, o que a página destaca) e
        // o mesmo event_id no Pixel e no servidor (POST /meta/evento), que
        // calcula o valor de novo pelo produto. content_ids = id do produto,
        // o mesmo g:id do feed do catálogo (GoogleMerchantFeedController).
        const eventId = novoEventId();
        window.fbq('track', 'ViewContent', {
            content_type: 'product',
            content_ids: [String(props.product.id)],
            content_name: props.product.name,
            value: numero(props.product.preco_pix ?? props.product.final_price),
            currency: 'BRL',
        }, { eventID: eventId });
        enviarAoServidor({ evento: 'ViewContent', event_id: eventId, product_id: props.product.id });
    } else if (component === 'Checkout/CheckoutV2' && props.items?.length) {
        const contents = itens(props.items);
        window.fbq('track', 'InitiateCheckout', {
            content_type: 'product',
            content_ids: [...new Set(contents.map((c) => c.id))],
            contents,
            num_items: props.items.reduce((t, i) => t + Number(i.quantity ?? 1), 0),
            value: numero(props.subtotal),
            currency: 'BRL',
        }, props.metaInitiateCheckout?.event_id ? { eventID: props.metaInitiateCheckout.event_id } : undefined);
    } else if (component === 'Checkout/Confirmation' && props.metaPurchase) {
        rastrearPurchase(props.metaPurchase);
    }
}

// Evento que o servidor também manda à API de Conversões (ViewContent e
// AddPaymentInfo, T0.1 04/12/2026), com o event_id gerado aqui: a Meta junta
// os dois. O servidor só manda com o OK de cookies. Nunca atrapalha a página.
function enviarAoServidor(corpo) {
    try {
        const xsrf = decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/) ?? [])[1] ?? '');
        fetch('/meta/evento', {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-XSRF-TOKEN': xsrf },
            body: JSON.stringify(corpo),
        }).catch(() => {});
    } catch (e) { /* rastreio é bônus */ }
}

// event_id dos eventos de clique: o mesmo vai ao Pixel e ao servidor (API de
// Conversões, pedido 2026-10-18), e a Meta conta uma vez só.
export function novoEventId() {
    try {
        if (window.crypto?.randomUUID) return window.crypto.randomUUID();
    } catch (e) { /* navegador antigo */ }
    return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 12)}`;
}

// "Comprar" do card e da página do produto. O servidor manda o AddToCart com
// o mesmo eventId (CartController), mas só com o OK de cookies; sem OK, sai só o do navegador.
export function rastrearAddToCart({ id, preco, quantidade = 1 }, eventId) {
    if (!liberado || !window.fbq || id == null) return;
    const qtd = Math.max(1, Number(quantidade) || 1);
    window.fbq('track', 'AddToCart', {
        content_type: 'product',
        content_ids: [String(id)],
        contents: [{ id: String(id), quantity: qtd, item_price: numero(preco) }],
        num_items: qtd,
        value: numero(Number(preco ?? 0) * qtd),
        currency: 'BRL',
    }, { eventID: eventId });
}

// AddPaymentInfo (T0.1, 04/12/2026): forma de pagamento escolhida no
// checkout. Quem chama evita repetir a mesma forma na mesma tela. Mesmo
// event_id no Pixel e no servidor (que só manda com o OK de cookies).
export function rastrearAddPaymentInfo({ metodo, valor, ids = [] }) {
    if (!liberado || !window.fbq) return;
    const eventId = novoEventId();
    const contentIds = [...new Set((ids ?? []).filter((id) => id != null).map(String))];
    window.fbq('track', 'AddPaymentInfo', {
        ...(contentIds.length ? { content_type: 'product', content_ids: contentIds } : {}),
        value: numero(valor),
        currency: 'BRL',
    }, { eventID: eventId });
    enviarAoServidor({ evento: 'AddPaymentInfo', event_id: eventId, metodo, valor: numero(valor), content_ids: contentIds });
}

// Purchase só com o pagamento APROVADO (modal do checkout ou página de
// confirmação). eventID "purchase-{pedido}" vem do servidor, o mesmo do
// EnviarPurchaseMetaJob. Uma vez por pedido, mesmo recarregando a página.
export function rastrearPurchase(metaPurchase) {
    if (!liberado || !window.fbq || !metaPurchase?.event_id) return;
    const chave = `kz_${metaPurchase.event_id}`;
    try {
        if (localStorage.getItem(chave)) return;
        localStorage.setItem(chave, '1');
    } catch (e) { /* sem localStorage: dispara mesmo assim */ }
    window.fbq('track', 'Purchase', metaPurchase.dados, { eventID: metaPurchase.event_id });
}
