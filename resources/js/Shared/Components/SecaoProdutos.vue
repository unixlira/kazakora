<script setup>
// Seção de produtos da home (pedido 2026-10-10): título, link "Ver todos"
// e grade de cards: 2 por linha no celular, 3 no tablet e 4 no computador, a
// mesma grade de todas as vitrines (pedido 2026-10-22: card igual em toda a loja).
import ProductCard from '@/Shared/Components/ProductCard.vue';
import { Link, usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    titulo: { type: String, required: true },
    subtitulo: { type: String, default: null },
    link: { type: String, default: null },
    produtos: { type: Array, default: () => [] },
    favoriteIds: { type: Array, default: () => [] },
    reviewableProductIds: { type: Array, default: () => [] },
    reviewedProductIds: { type: Array, default: () => [] },
    // Celular: slide com 2 cards por tela, do tamanho dos outros (Ofertas do dia,
    // pedido 2026-10-10; eram 1 por tela até 2026-10-22).
    slider: { type: Boolean, default: false },
    // Celular: lista de cards deitados, foto ao lado do texto (Utilidades para
    // casa, pedido 2026-10-24). Tablet e computador continuam na grade.
    lista: { type: Boolean, default: false },
    // Celular: título, texto e ação no centro (Oferta Relâmpago no estilo da
    // FerraKora, pedido do Lira em 27/11/2026).
    centro: { type: Boolean, default: false },
    // Uma linha só em carrossel, em todas as telas (Ofertas Relâmpago, pedido do
    // Lira em 04/12/2026): passa sozinho um card a cada ~3 s e, no fim, volta ao
    // primeiro. Para com o mouse em cima ou quando a pessoa toca/arrasta; setas no
    // computador, arrastar no celular. Sem auto-play com "reduzir movimento".
    carrossel: { type: Boolean, default: false },
    intervalo: { type: Number, default: 3000 },
});

const page = usePage();
const isAuthenticated = computed(() => !!page.props.auth?.user);

// Com `slider`, os cards eram montados duas vezes (slide do celular e grade
// do computador, uma escondida por CSS): 16 cards para 8 ofertas logo abaixo
// do banner (PageSpeed 2026-10-21). Agora só a versão da tela atual monta.
const consultaCelular = typeof window !== 'undefined' ? window.matchMedia('(max-width: 767px)') : null;
const celular = ref(consultaCelular?.matches ?? false);
const aoMudarTela = (e) => { celular.value = e.matches; };
onMounted(() => consultaCelular?.addEventListener('change', aoMudarTela));
onBeforeUnmount(() => consultaCelular?.removeEventListener('change', aoMudarTela));

// Carrossel ---------------------------------------------------------------
const faixa = ref(null);
const cabeTudo = ref(true);
const pausadoMouse = ref(false);
const pausadoToque = ref(false);
// Foco pelo teclado (Tab) também para; o clique na seta não conta.
const pausadoFoco = ref(false);
const aoFocar = (e) => { pausadoFoco.value = !!e.target?.matches?.(':focus-visible'); };
let autoPlay = null;
let retomar = null;
let observaTamanho = null;
let visivel = true;
let observaTela = null;
const semMovimento = typeof window !== 'undefined' && window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
const comportamento = semMovimento ? 'auto' : 'smooth';

const medir = () => {
    const el = faixa.value;
    if (el) cabeTudo.value = el.scrollWidth <= el.clientWidth + 4;
};
const larguraDoCard = () => faixa.value?.firstElementChild?.getBoundingClientRect().width || faixa.value?.clientWidth || 0;
const proximo = () => {
    const el = faixa.value;
    if (!el) return;
    if (el.scrollLeft + el.clientWidth >= el.scrollWidth - 4) el.scrollTo({ left: 0, behavior: comportamento });
    else el.scrollBy({ left: larguraDoCard(), behavior: comportamento });
};
const anterior = () => {
    const el = faixa.value;
    if (!el) return;
    if (el.scrollLeft <= 4) el.scrollTo({ left: el.scrollWidth, behavior: comportamento });
    else el.scrollBy({ left: -larguraDoCard(), behavior: comportamento });
};
const passar = () => {
    if (pausadoMouse.value || pausadoToque.value || pausadoFoco.value || cabeTudo.value || !visivel || document.hidden) return;
    proximo();
};
// Toque ou arrasto: para e só volta a passar uns segundos depois do último toque.
const aoTocar = () => {
    pausadoToque.value = true;
    clearTimeout(retomar);
};
const aoSoltar = () => {
    clearTimeout(retomar);
    retomar = setTimeout(() => { pausadoToque.value = false; }, props.intervalo * 2);
};
const clicarSeta = (acao) => {
    acao();
    aoTocar();
    aoSoltar();
};

onMounted(() => {
    if (!props.carrossel) return;
    medir();
    if (typeof ResizeObserver !== 'undefined' && faixa.value) {
        observaTamanho = new ResizeObserver(medir);
        observaTamanho.observe(faixa.value);
    }
    // Fora da tela não passa (não gasta nada com a home rolada lá embaixo).
    if (typeof IntersectionObserver !== 'undefined' && faixa.value) {
        observaTela = new IntersectionObserver(([entrada]) => { visivel = entrada.isIntersecting; });
        observaTela.observe(faixa.value);
    }
    if (!semMovimento) autoPlay = setInterval(passar, props.intervalo);
});
onBeforeUnmount(() => {
    clearInterval(autoPlay);
    clearTimeout(retomar);
    observaTamanho?.disconnect();
    observaTela?.disconnect();
});

const trilho = ref(null);
const atual = ref(0);
const paginas = computed(() => Math.ceil(props.produtos.length / 2));
const aoRolar = () => {
    const el = trilho.value;
    if (el) atual.value = Math.round(el.scrollLeft / el.clientWidth);
};
const irPara = (indice) => {
    const el = trilho.value;
    if (!el) return;
    const destino = Math.max(0, Math.min(paginas.value - 1, indice));
    el.scrollTo({ left: destino * el.clientWidth, behavior: 'smooth' });
};
</script>

<template>
    <section v-if="produtos.length" class="mx-auto max-w-[1320px] px-4 py-10 md:px-6">
        <div class="mb-6 flex flex-wrap items-end justify-between gap-3" :class="{ 'max-md:flex-col max-md:items-center max-md:text-center': centro }">
            <div>
                <!-- Slot #titulo: título próprio (TituloRelampago); sem ele, o texto de sempre. -->
                <slot name="titulo"><h2 class="text-2xl font-bold md:text-3xl">{{ titulo }}</h2></slot>
                <p v-if="subtitulo" class="mt-1 text-sm text-store-fg-muted">{{ subtitulo }}</p>
            </div>
            <slot name="acao">
                <Link v-if="link" :href="link" class="text-sm font-semibold text-store-accent hover:underline">
                    Ver todos <i class="fas fa-arrow-right ml-1 text-xs"></i>
                </Link>
            </slot>
        </div>
        <!-- Carrossel numa linha só (04/12/2026): 2 cards por tela no celular, 3 no tablet e
             4 no computador, as mesmas larguras da grade (sem pulo de layout). -->
        <div v-if="carrossel" class="relative" aria-roledescription="carrossel"
            @mouseenter="pausadoMouse = true" @mouseleave="pausadoMouse = false"
            @focusin="aoFocar" @focusout="pausadoFoco = false">
            <div ref="faixa" class="no-scrollbar -mx-2 flex snap-x snap-mandatory overflow-x-auto overscroll-x-contain"
                @touchstart.passive="aoTocar" @touchend.passive="aoSoltar" @touchcancel.passive="aoSoltar"
                @pointerdown="aoTocar" @pointerup="aoSoltar" @wheel.passive="() => { aoTocar(); aoSoltar(); }">
                <div v-for="product in produtos" :key="product.id"
                    class="w-1/2 shrink-0 snap-start px-2 md:w-1/3 xl:w-1/4">
                    <ProductCard :product="product"
                        :is-favorite="favoriteIds.includes(product.id)" :is-authenticated="isAuthenticated"
                        :can-review="reviewableProductIds.includes(product.id)" :has-reviewed="reviewedProductIds.includes(product.id)" />
                </div>
            </div>
            <button v-show="!cabeTudo" type="button" aria-label="Produto anterior"
                class="absolute -left-3 top-[35%] hidden h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full bg-[#f27a2a] text-lg text-white shadow-md transition hover:scale-105 md:flex"
                @click="clicarSeta(anterior)"><i class="fas fa-angle-left"></i></button>
            <button v-show="!cabeTudo" type="button" aria-label="Próximo produto"
                class="absolute -right-3 top-[35%] hidden h-11 w-11 -translate-y-1/2 items-center justify-center rounded-full bg-[#f27a2a] text-lg text-white shadow-md transition hover:scale-105 md:flex"
                @click="clicarSeta(proximo)"><i class="fas fa-angle-right"></i></button>
        </div>
        <!-- Slide do celular: 2 cards por tela, arrasta com o dedo, setas e bolinhas. -->
        <div v-if="!carrossel && slider && celular" class="relative md:hidden">
            <div ref="trilho" class="no-scrollbar -mx-2 flex snap-x snap-mandatory overflow-x-auto scroll-smooth" @scroll.passive="aoRolar">
                <!-- Sem as estrelas ao lado do FULL: com 2 cards por tela elas ficavam cortadas (2026-10-22). -->
                <div v-for="(product, indice) in produtos" :key="product.id" class="w-1/2 shrink-0 px-2" :class="{ 'snap-start': indice % 2 === 0 }">
                    <ProductCard :product="product"
                        :is-favorite="favoriteIds.includes(product.id)" :is-authenticated="isAuthenticated"
                        :can-review="reviewableProductIds.includes(product.id)" :has-reviewed="reviewedProductIds.includes(product.id)" />
                </div>
            </div>
            <!-- Setas laranja (pedido 2026-10-10): fica claro que é ali que passa. -->
            <button v-if="atual > 0" type="button" aria-label="Produtos anteriores"
                class="absolute left-0 top-[35%] flex h-10 w-10 -translate-y-1/2 items-center justify-center rounded-full bg-[#f27a2a] text-lg text-white shadow-md"
                @click="irPara(atual - 1)"><i class="fas fa-angle-left"></i></button>
            <button v-if="atual < paginas - 1" type="button" aria-label="Próximos produtos"
                class="absolute right-0 top-[35%] flex h-10 w-10 -translate-y-1/2 items-center justify-center rounded-full bg-[#f27a2a] text-lg text-white shadow-md"
                @click="irPara(atual + 1)"><i class="fas fa-angle-right"></i></button>
            <div class="mt-2 flex justify-center">
                <button v-for="indice in paginas" :key="indice" type="button" :aria-label="`Produtos ${indice * 2 - 1} e ${indice * 2}`"
                    class="flex h-6 min-w-6 items-center justify-center"
                    @click="irPara(indice - 1)"><span class="h-2 rounded-full transition-all" :class="indice - 1 === atual ? 'w-6 bg-store-accent' : 'w-2 bg-store-border-strong'"></span></button>
            </div>
        </div>
        <!-- Lista do celular: um card deitado por linha. -->
        <div v-if="!carrossel && lista && celular" class="flex flex-col gap-3 md:hidden">
            <ProductCard v-for="product in produtos" :key="product.id" :product="product" horizontal
                :is-favorite="favoriteIds.includes(product.id)" :is-authenticated="isAuthenticated"
                :can-review="reviewableProductIds.includes(product.id)" :has-reviewed="reviewedProductIds.includes(product.id)" />
        </div>
        <div v-if="!carrossel && (!(slider || lista) || !celular)" class="grid grid-cols-2 gap-4 md:grid-cols-3 lg:gap-6 xl:grid-cols-4" :class="{ 'max-md:hidden': slider || lista }">
            <ProductCard v-for="product in produtos" :key="product.id" :product="product"
                :is-favorite="favoriteIds.includes(product.id)" :is-authenticated="isAuthenticated"
                :can-review="reviewableProductIds.includes(product.id)" :has-reviewed="reviewedProductIds.includes(product.id)" />
        </div>
    </section>
</template>
