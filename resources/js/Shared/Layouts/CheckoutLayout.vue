<script setup>
// Layout do checkout no modelo Yampi (pedido 2026-10-23, referência
// seguro.mavoloja.com.br). Desde 2026-10-24 o topo segue o print da Mavo:
// uma faixa só, com a logo, o CNPJ e o endereço. Em 2026-11-23 (pedido do
// Lira) o topo ficou branco com o logo de letra preta e a razão social voltou
// ao lado do CNPJ, no topo e no rodapé. A barra roxa "Oferta termina em" (relógio de
// 30 minutos que recomeçava para cada visitante) saiu em 2026-11-10, pedido do
// Lira: não era uma oferta de verdade e passava cara de truque (urgência
// enganosa, art. 37 do CDC).
// Rodapé TOTALMENTE estático desde 2026-10-25 (pedido do Lira): só texto e
// imagens, sem link nem sanfona, igual em todas as telas. No celular as
// bandeiras e os selos ficam sempre centralizados. Sem menu, busca e rodapé
// da loja. Sempre claro (cores fixas). Desde 2026-11-03 (pedido do Lira) o selo
// RA é a imagem do rodapé do site, sem QR Code; o resto do rodapé não muda.

import { COMPANY } from '@/Shared/company.js';

defineProps({
    // Sem efeito desde 2026-11-10 (o relógio saiu); fica para não quebrar quem passa.
    semRelogio: { type: Boolean, default: false },
});

const BANDEIRAS = ['amex', 'visa', 'mastercard', 'elo', 'hiper', 'boleto', 'pix'];
const ano = new Date().getFullYear();

</script>

<template>
    <div class="flex min-h-screen flex-col bg-[#F4F5F7] font-store text-slate-800 [color-scheme:light]">
        <!-- Mercado Pago em modo teste (sandbox): nada é cobrado de verdade. -->
        <div v-if="$page.props.pagamentoTeste" class="bg-yellow-300 px-3 py-1.5 text-center text-xs font-bold uppercase tracking-wide text-yellow-950">
            <i class="fa-solid fa-flask mr-1"></i>Modo teste do Mercado Pago: nenhum valor é cobrado
        </div>

        <!-- Topo branco com o logo de letra preta (pedido do Lira 2026-11-23): o mesmo logo do
             menu da loja (logoNav, feito para fundo branco), sem filtro, então o ícone laranja
             não muda. Textos em cinza-escuro para o contraste sobre o branco. -->
        <header class="border-b border-slate-200 bg-white px-4 py-3 text-center text-slate-900" data-topo-checkout>
            <img :src="$page.props.marca?.logoNav || '/images/marca/logo-nav.webp'" alt="KazaKora" width="160" height="28" class="mx-auto h-7 w-auto md:h-8">
            <!-- Topo só com o logo: a linha de empresa/CNPJ saiu a pedido do Lira (2026-11-24). -->
        </header>
        <div class="checkout-oferta h-[3px]" aria-hidden="true"></div>
        <!-- Faixa de Fim de Ano (pedido do Lira 01/12/2026, no lugar da faixa da Black Friday): fala com quem
             compra presente e só afirma o que a loja garante (compra segura, rastreio, Pix na hora). -->
        <div class="checkout-fim-de-ano text-white" data-faixa-fim-de-ano>
            <div class="relative mx-auto flex max-w-[1200px] items-center justify-center gap-2.5 px-4 py-2.5 sm:gap-4">
                <span class="presente" aria-hidden="true">
                    <svg viewBox="0 0 48 48" width="30" height="30"><rect x="6" y="20" width="36" height="24" rx="3" fill="#E0247A" /><rect x="3" y="13" width="42" height="10" rx="3" fill="#F44D00" /><rect x="21" y="13" width="6" height="31" fill="#FFC21A" /><path d="M24 13c-3-7-12-9-12-3 0 3 6 3 12 3zm0 0c3-7 12-9 12-3 0 3-6 3-12 3z" fill="#FFC21A" /></svg>
                </span>
                <p class="min-w-0 text-left leading-tight">
                    <strong class="block text-[13px] font-extrabold uppercase tracking-[.08em] text-[#FFC21A] sm:inline sm:text-sm">Fim de Ano na KazaKora</strong>
                    <span class="text-[12px] text-white/85 sm:ml-2 sm:text-sm">Presentes para quem você ama, com compra 100% segura e rastreio até a sua porta.</span>
                </p>
            </div>
        </div>

        <slot />

        <footer class="mt-auto px-4 pb-10 pt-2">
            <!-- Rodapé estático (2026-10-25): nada clicável, só texto e imagens. -->
            <div class="mx-auto max-w-[1200px] border-t border-slate-300/70 pt-8 text-center">
                <p class="text-sm font-medium text-slate-600">Formas de pagamento</p>
                <ul class="mx-auto mt-3 flex max-w-[420px] flex-wrap items-center justify-center gap-1.5" aria-label="Bandeiras aceitas">
                    <li v-for="bandeira in BANDEIRAS" :key="bandeira" class="w-[calc(25%-0.3rem)] sm:w-auto sm:min-w-0 sm:flex-1">
                        <img :src="`/images/payments/novas/${bandeira}.webp`" :alt="bandeira" width="249" height="167" loading="lazy" class="mx-auto h-auto w-full rounded-[6px] border border-slate-200 bg-white">
                    </li>
                </ul>

                <!-- Selos sem link (o RA também, com semLink). Título "Segurança" no mesmo estilo de "Formas de pagamento" (2026-11-24). -->
                <p class="mt-6 text-sm font-medium text-slate-600">Segurança</p>
                <!-- Selo próprio "Compra blindada" (Lira 01/12/2026), só com o que é verdade: SSL, Mercado Pago, devolução de 7 dias. -->
                <div class="selo-blindado mx-auto mt-3 flex max-w-[500px] items-center gap-3 rounded-2xl px-4 py-3 text-left" data-selo-blindado>
                    <svg class="h-14 w-12 shrink-0" viewBox="0 0 48 56" aria-hidden="true">
                        <defs>
                            <linearGradient id="escudo-kz" x1="0" y1="0" x2="1" y2="1">
                                <stop offset="0" stop-color="#22c55e" /><stop offset="1" stop-color="#047857" />
                            </linearGradient>
                        </defs>
                        <path d="M24 2 44 9v17c0 13.5-8.6 23.6-20 28C12.6 49.6 4 39.5 4 26V9z" fill="url(#escudo-kz)" />
                        <path d="M24 6.5 40 12v14c0 11.2-6.9 19.6-16 23.4C14.9 45.6 8 37.2 8 26V12z" fill="none" stroke="#fff" stroke-opacity=".45" stroke-width="1.2" />
                        <rect x="16.5" y="25" width="15" height="12" rx="2.2" fill="#fff" />
                        <path d="M19.5 25v-3.5a4.5 4.5 0 0 1 9 0V25" fill="none" stroke="#fff" stroke-width="2.4" />
                        <circle cx="24" cy="30.2" r="1.7" fill="#047857" /><rect x="23.2" y="30.5" width="1.6" height="3.6" rx=".8" fill="#047857" />
                    </svg>
                    <div class="min-w-0">
                        <p class="text-[15px] font-extrabold uppercase tracking-wide text-emerald-800">Compra blindada <span class="font-semibold normal-case tracking-normal text-emerald-700">· KazaKora</span></p>
                        <ul class="mt-1 grid grid-cols-1 gap-x-3 gap-y-0.5 text-[12px] leading-snug text-slate-700 sm:grid-cols-2 sm:whitespace-nowrap">
                            <li><i class="fa-solid fa-lock mr-1 text-emerald-600" aria-hidden="true"></i>Conexão segura (SSL)</li>
                            <li><i class="fa-solid fa-credit-card mr-1 text-emerald-600" aria-hidden="true"></i>Pagamento pelo Mercado Pago</li>
                            <li><i class="fa-solid fa-shield-halved mr-1 text-emerald-600" aria-hidden="true"></i>Seus dados protegidos</li>
                            <li><i class="fa-solid fa-rotate-left mr-1 text-emerald-600" aria-hidden="true"></i>Devolução grátis em 7 dias</li>
                        </ul>
                    </div>
                </div>
                <div class="mt-3 flex flex-wrap items-center justify-center gap-2">
                    <div class="flex h-9 items-center justify-center rounded-[8px] border border-slate-200 bg-white px-2">
                        <img src="/images/selos/selo-google-safe.webp" alt="Google Safe Browsing" width="139" height="45" class="h-7 w-auto">
                    </div>
                    <div class="flex h-9 items-center justify-center rounded-[8px] border border-slate-200 bg-white px-2">
                        <img src="/images/selos/reclame-aqui-verificada.webp" alt="Verificada por Reclame AQUI" width="578" height="158" loading="lazy" class="h-7 w-auto">
                    </div>
                    <div class="flex h-9 items-center justify-center rounded-[8px] border border-slate-200 bg-white px-2">
                        <img src="/images/selos/selo-norton.svg" alt="Norton Safe Web" width="104" height="40" loading="lazy" class="h-6 w-auto">
                    </div>
                </div>

                <!-- Dados da empresa de volta ao rodapé (pedido do Lira 01/12/2026: "igual era antes"). -->
                <div class="mt-6 space-y-1 text-xs text-slate-600" data-rodape-empresa>
                    <p>{{ COMPANY.nomeFantasia }}: kazakora.com</p>
                    <p>{{ COMPANY.enderecoCompleto }}</p>
                    <p>© {{ ano }} {{ COMPANY.nomeFantasia }} | Grupo AlphaKora · {{ COMPANY.razaoSocial }} · CNPJ: {{ COMPANY.cnpj }}</p>
                    <p>WhatsApp: {{ COMPANY.whatsappDisplay }} / E-mail: {{ COMPANY.email }}</p>
                </div>
            </div>
        </footer>
    </div>
</template>

<style scoped>
/* Selo "Compra blindada": verde de segurança, borda dupla. */
.selo-blindado {
    background: linear-gradient(135deg, #ecfdf5 0%, #ffffff 60%);
    border: 1.5px solid #a7f3d0;
    box-shadow: 0 0 0 4px #f0fdf4, 0 6px 18px -10px rgba(4, 120, 87, .45);
}
/* Linha colorida do topo (modelo Mavo, nas cores da KazaKora). */
.checkout-oferta {
    background: linear-gradient(90deg, #F44D00 0%, #E0247A 55%, #6D28D9 100%);
}
/* Fim de Ano: noite azul-escura com brilhos dourados e a mesma linha de cores da marca. */
.checkout-fim-de-ano {
    background:
        radial-gradient(circle at 12% 30%, rgba(255, 194, 26, .35) 0 1.5px, transparent 2px),
        radial-gradient(circle at 38% 75%, rgba(255, 255, 255, .5) 0 1px, transparent 1.6px),
        radial-gradient(circle at 63% 25%, rgba(255, 194, 26, .3) 0 1.2px, transparent 1.8px),
        radial-gradient(circle at 88% 65%, rgba(255, 255, 255, .45) 0 1px, transparent 1.6px),
        linear-gradient(100deg, #1b1035 0%, #2a1250 55%, #3b1240 100%);
}
.checkout-fim-de-ano .presente { flex: 0 0 auto; display: inline-flex; animation: presente-balanca 2.6s ease-in-out infinite; }
@keyframes presente-balanca { 0%, 100% { transform: rotate(-6deg); } 50% { transform: rotate(6deg); } }
@media (prefers-reduced-motion: reduce) { .checkout-fim-de-ano .presente { animation: none; } }
</style>
