/*
 * Service worker do app de conversas do WhatsApp (Kora Zap, 29/11/2026).
 *
 * Escopo: só /admin/app/whatsapp (registrado assim e limitado pelo cabeçalho
 * Service-Worker-Allowed). Não toca na loja, no checkout nem no resto do painel.
 *
 * Cache: SÓ arquivos do "casco" do app (JS/CSS do build, que têm hash no nome,
 * e os ícones). Nunca guarda resposta de API, mensagem, foto de cliente nem a
 * página HTML (que leva as conversas dentro). Sem internet, a página mostra
 * um aviso simples em vez da tela do navegador.
 */
const VERSAO = 'kora-zap-v1';
const CACHE = `${VERSAO}-casco`;
const APP_SCOPE = '/admin/app/whatsapp';
const dentroDoApp = (url) => url.origin === self.location.origin && (url.pathname === APP_SCOPE || url.pathname.startsWith(`${APP_SCOPE}/`));
const ICONES = [
    '/images/app-whatsapp/icon-192.png',
    '/images/app-whatsapp/icon-512.png',
    '/images/app-whatsapp/badge-96.png',
];

self.addEventListener('install', (event) => {
    event.waitUntil(caches.open(CACHE).then((cache) => cache.addAll(ICONES)).catch(() => {}));
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil((async () => {
        const nomes = await caches.keys();
        await Promise.all(nomes.filter((nome) => nome.startsWith(`${VERSAO}-`) && nome !== CACHE).map((nome) => caches.delete(nome)));
        await self.clients.claim();
    })());
});

function ehCasco(url) {
    return url.origin === self.location.origin
        && (url.pathname.startsWith('/build/assets/') || url.pathname.startsWith('/images/app-whatsapp/'));
}

const SEM_INTERNET = `<!doctype html><html lang="pt-BR"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover"><title>Kora Zap</title>
<style>body{margin:0;min-height:100vh;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:16px;
font-family:system-ui,sans-serif;background:#f0f2f5;color:#111b21;text-align:center;padding:24px}
img{width:96px;height:96px;border-radius:22px}button{min-height:48px;padding:0 24px;border:0;border-radius:24px;background:#008069;color:#fff;font-size:16px}</style>
</head><body><img src="/images/app-whatsapp/icon-192.png" alt=""><p>Sem internet agora.<br>As conversas voltam assim que a conexão voltar.</p>
<button onclick="location.reload()">Tentar de novo</button></body></html>`;

self.addEventListener('fetch', (event) => {
    const { request } = event;
    if (request.method !== 'GET') return;
    const url = new URL(request.url);

    // Página do app: o navegador abre direto da rede, sem passar pelo worker.
    // Antes o worker buscava a página com fetch(); no iPhone (Safari) a ida do
    // login para a tela do código é um redirecionamento, o Safari recusa
    // resposta redirecionada vinda do worker e caía no aviso "Sem internet"
    // (05/12/2026). O aviso agora só aparece quando o aparelho está offline.
    if (request.mode === 'navigate') {
        if (self.navigator && self.navigator.onLine === false) {
            event.respondWith(new Response(SEM_INTERNET, {
                status: 503,
                headers: { 'Content-Type': 'text/html; charset=utf-8', 'Cache-Control': 'no-store' },
            }));
        }
        return;
    }

    // Casco do app: arquivo com hash no nome não muda, então cache primeiro.
    if (ehCasco(url)) {
        event.respondWith((async () => {
            const cache = await caches.open(CACHE);
            const guardado = await cache.match(request);
            if (guardado) return guardado;
            const resposta = await fetch(request);
            if (resposta.ok && resposta.type === 'basic') cache.put(request, resposta.clone());
            return resposta;
        })());
    }

    // Todo o resto (API das conversas, mídia, etc.): não mexe, vai direto à rede.
});

// Aviso de mensagem nova (Web Push).
self.addEventListener('push', (event) => {
    let dados = {};
    try {
        dados = event.data ? event.data.json() : {};
    } catch {
        dados = { title: 'Mensagem nova', body: event.data ? event.data.text() : '' };
    }

    const titulo = dados.title || 'Mensagem nova no WhatsApp';
    event.waitUntil(self.registration.showNotification(titulo, {
        body: dados.body || '',
        tag: dados.tag || 'kora-zap',
        renotify: true,
        icon: dados.icon || '/images/app-whatsapp/icon-192.png',
        badge: dados.badge || '/images/app-whatsapp/badge-96.png',
        data: { url: dados.url || '/admin/app/whatsapp', conversaId: dados.conversaId || null },
    }));
});

// Tocar no aviso abre a conversa (no app já aberto, se tiver).
self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const pedido = new URL(event.notification.data?.url || APP_SCOPE, self.location.origin);
    const destino = dentroDoApp(pedido) ? pedido.href : new URL(APP_SCOPE, self.location.origin).href;
    const conversaId = event.notification.data?.conversaId || null;

    event.waitUntil((async () => {
        const janelas = await self.clients.matchAll({ type: 'window', includeUncontrolled: true });
        for (const janela of janelas) {
            if (dentroDoApp(new URL(janela.url))) {
                await janela.focus();
                janela.postMessage({ tipo: 'abrir-conversa', conversaId });
                return;
            }
        }
        await self.clients.openWindow(destino);
    })());
});
