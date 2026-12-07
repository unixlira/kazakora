<script setup>
import AdminLayout from '@/Shared/Layouts/AdminLayout.vue';
import ProductForm from '@/Modules/Admin/Products/ProductForm.vue';
import SupplierValues from '@/Modules/Admin/Products/SupplierValues.vue';
import FiscalForm from '@/Modules/Admin/Products/FiscalForm.vue';
import BrindeFisicoForm from '@/Modules/Admin/Products/BrindeFisicoForm.vue';
import LogisticsForm from '@/Modules/Admin/Products/LogisticsForm.vue';
import QuantityDiscountsManager from '@/Modules/Admin/Products/QuantityDiscountsManager.vue';
import ImagesManager from '@/Modules/Admin/Products/ImagesManager.vue';
import VideoManager from '@/Modules/Admin/Products/VideoManager.vue';
import ChannelsManager from '@/Modules/Admin/Products/ChannelsManager.vue';
import StockHistory from '@/Modules/Admin/Products/StockHistory.vue';
import VariationsManager from '@/Modules/Admin/Products/VariationsManager.vue';
import BrindesManager from '@/Modules/Admin/Products/BrindesManager.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { ref } from 'vue';

const props = defineProps({
    supplierValues: { type: Object, default: () => ({}) },
    product: {
        type: Object,
        required: true,
    },
    // Conteúdo do anúncio (benefícios + descrição em blocos) — pedido 2026-10-09.
    adContent: {
        type: Object,
        default: null,
    },
    categories: {
        type: Array,
        default: () => [],
    },
    fiscalData: {
        type: Object,
        default: null,
    },
    images: {
        type: Array,
        default: () => [],
    },
    channels: {
        type: Array,
        default: () => [],
    },
    channelListings: {
        type: Array,
        default: () => [],
    },
    stockMovements: {
        type: Array,
        default: () => [],
    },
    quantityDiscounts: {
        type: Array,
        default: () => [],
    },
    variations: {
        type: Object,
        default: () => ({ parent: null, siblings: [] }),
    },
    linkableOrphans: {
        type: Array,
        default: () => [],
    },
});

const form = useForm({
    name: props.product.name,
    nome_interno: props.product.nome_interno ?? '',
    cta_compra: props.product.cta_compra ?? '',
    sku: props.product.sku,
    category_id: props.product.category_id,
    brand: props.product.brand ?? '',
    model: props.product.model ?? '',
    color: props.product.color ?? '',
    variation: props.product.variation ?? '',
    grupo_modelos: props.product.grupo_modelos ?? '',
    rotulo_modelo: props.product.rotulo_modelo ?? '',
    seo_title: props.product.seo_title ?? '',
    seo_description: props.product.seo_description ?? '',
    tags: Array.isArray(props.product.tags) ? props.product.tags.join(', ') : '',
    description: props.product.description ?? '',
    price: props.product.price,
    cost_price: props.product.cost_price ?? '',
    fornecedor: props.product.fornecedor ?? '',
    fornecedor_link: props.product.fornecedor_link ?? '',
    prazo_fornecedor_min: props.product.prazo_fornecedor_min ?? '',
    prazo_fornecedor_max: props.product.prazo_fornecedor_max ?? '',
    discount_percentage: props.product.discount_percentage,
    discount_amount: props.product.discount_amount,
    checkout_discount_percentage: props.product.checkout_discount_percentage,
    checkout_discount_amount: props.product.checkout_discount_amount,
    // stock aqui é só EXIBIÇÃO ("Estoque atual: X" no ProductForm) — quem
    // muda o estoque de verdade é stock_adjustment (0 = não mexe), ver
    // BUG REAL 2026-08-17 no ProductController::update().
    stock: props.product.stock,
    stock_adjustment: 0,
    is_active: props.product.is_active,
    is_featured: props.product.is_featured,
    is_new_release: props.product.is_new_release,
});

const submit = () => {
    form.put(`/admin/produtos/${props.product.id}`);
};

const tabs = [
    { key: 'geral', label: 'Geral' },
    { key: 'variacoes', label: 'Variações' },
    { key: 'fiscal', label: 'Dados fiscais' },
    { key: 'logistica', label: 'Logística' },
    { key: 'desconto-quantidade', label: 'Desconto por quantidade' },
    { key: 'midia', label: 'Fotos e vídeo' },
    { key: 'anuncio', label: 'Conteúdo do anúncio' },
    // PDFs de brinde e a fila de criação deles (pedido do Lira 20/11/2026).
    { key: 'brindes', label: 'Brindes (PDF)' },
    { key: 'canais', label: 'Canais de venda' },
    { key: 'estoque', label: 'Histórico de estoque' },
];

const activeTab = ref('geral');

const gerandoAnuncio = ref(false);
const gerarAnuncio = () => {
    gerandoAnuncio.value = true;
    router.post(`/admin/produtos/${props.product.id}/conteudo-anuncio`, {}, {
        preserveScroll: true,
        onFinish: () => { gerandoAnuncio.value = false; },
    });
};
// "Gerar descrição com IA pelas fotos" (2026-10-14): o Gemini olha as fotos e
// o nome e devolve uma descrição para revisar; só vai para o cadastro quando
// quem cadastra clica em "Usar esta descrição" e depois salva.
const descricaoIa = ref(null);
const conteudoIa = ref(null);
const gerandoDescricao = ref(false);
const erroDescricao = ref('');
const xsrf = () => decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/) ?? [])[1] ?? '');
// Gemini sem resposta (2026-10-25): o servidor devolve 202 com o pedido do
// Claude e a tela consulta a cada 10 s até ficar pronto (até 20 min).
const avisoDescricao = ref('');
const esperarClaude = async (pedido) => {
    const limite = Date.now() + 20 * 60 * 1000;
    while (Date.now() < limite) {
        await new Promise((ok) => setTimeout(ok, 10000));
        const resposta = await fetch(`/admin/produtos/${props.product.id}/descricao-ia/${pedido}`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        }).catch(() => null);
        const dados = resposta?.ok ? await resposta.json().catch(() => ({})) : {};
        if (dados.status === 'pronto') {
            descricaoIa.value = dados.descricao;
            conteudoIa.value = dados.conteudo;
            return;
        }
        if (dados.status === 'falhou') {
            erroDescricao.value = dados.message || 'O Claude não conseguiu escrever. Tente de novo.';
            return;
        }
    }
    erroDescricao.value = 'O Claude ainda não terminou (o PC do Homer pode estar desligado). Tente de novo mais tarde.';
};
const gerarDescricao = async () => {
    gerandoDescricao.value = true;
    erroDescricao.value = '';
    avisoDescricao.value = '';
    try {
        const resposta = await fetch(`/admin/produtos/${props.product.id}/descricao-ia`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrf() },
            body: '{}',
        });
        const dados = await resposta.json().catch(() => ({}));
        if (!resposta.ok) {
            erroDescricao.value = dados.message || 'Não deu para gerar agora. Tente de novo.';
            return;
        }
        if (dados.claude) {
            avisoDescricao.value = dados.message;
            await esperarClaude(dados.claude);
            return;
        }
        descricaoIa.value = dados.descricao;
        conteudoIa.value = dados.conteudo;
    } catch {
        erroDescricao.value = 'Falha de conexão. Tente de novo.';
    } finally {
        gerandoDescricao.value = false;
        avisoDescricao.value = '';
    }
};
const usarDescricao = () => {
    form.description = descricaoIa.value;
    descricaoIa.value = null;
    conteudoIa.value = null;
};
const descartarDescricao = () => {
    descricaoIa.value = null;
    conteudoIa.value = null;
};
const formatarData = (valor) => (valor ? new Date(valor).toLocaleString('pt-BR') : '—');
</script>

<template>
    <Head title="Editar produto" />

    <AdminLayout>
        <h1 class="text-2xl font-bold text-slate-700">Editar produto</h1>
        <p class="mt-1 text-sm text-slate-500">{{ product.name }} · SKU {{ product.sku }}</p>

        <div class="mt-6 rounded bg-white p-6 shadow-lg">
            <div class="flex flex-wrap gap-2 border-b border-slate-200 pb-4">
                <button v-for="tab in tabs" :key="tab.key" type="button"
                    class="rounded px-3 py-1.5 text-sm font-medium"
                    :class="activeTab === tab.key ? 'bg-emerald-600 text-white' : 'text-slate-500 hover:bg-slate-100'"
                    @click="activeTab = tab.key">
                    {{ tab.label }}
                    <span v-if="tab.key === 'variacoes' && variations.siblings.length"
                        class="ml-1 rounded-full bg-white/20 px-1.5 text-xs" :class="activeTab === tab.key ? '' : 'bg-emerald-100 text-emerald-700'">
                        {{ variations.siblings.length }}
                    </span>
                </button>
            </div>

            <div class="mt-6">
                <div v-if="activeTab === 'geral'" class="space-y-6">
                    <SupplierValues :values="supplierValues" />
                    <div class="rounded border border-violet-200 bg-violet-50/60 p-4">
                        <div class="flex flex-wrap items-center gap-3">
                            <button type="button" :disabled="gerandoDescricao || !images.length"
                                class="rounded bg-violet-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-violet-700 disabled:opacity-50"
                                @click="gerarDescricao">
                                <i class="fas mr-1" :class="gerandoDescricao ? 'fa-spinner animate-spin' : 'fa-wand-magic-sparkles'"></i>
                                {{ gerandoDescricao ? (avisoDescricao ? 'O Claude está escrevendo...' : 'Olhando as fotos...') : 'Gerar descrição com IA pelas fotos' }}
                            </button>
                            <span class="text-xs text-slate-500">
                                {{ images.length ? `A IA lê até 6 fotos e o nome. Nada é salvo antes de você revisar.` : 'Cadastre as fotos (aba Fotos e vídeo) para usar.' }}
                            </span>
                        </div>
                        <p v-if="avisoDescricao" class="mt-3 text-sm text-violet-700" role="status">{{ avisoDescricao }}</p>
                        <p v-if="erroDescricao" class="mt-3 text-sm text-red-600" role="alert">{{ erroDescricao }}</p>
                        <div v-if="descricaoIa !== null" class="mt-4 space-y-3">
                            <label for="descricao-ia" class="block text-sm font-semibold text-slate-700">Descrição sugerida (pode editar aqui)</label>
                            <textarea id="descricao-ia" v-model="descricaoIa" rows="12"
                                class="w-full rounded border border-slate-300 p-3 text-sm text-slate-700"></textarea>
                            <div v-if="conteudoIa?.destaques?.length" class="text-sm text-slate-600">
                                <strong>Benefícios da página:</strong> {{ conteudoIa.destaques.join(' · ') }}
                            </div>
                            <div v-if="conteudoIa?.blocos?.length" class="text-sm text-slate-600">
                                <strong>Blocos:</strong> {{ conteudoIa.blocos.map((bloco) => bloco.titulo).join(' · ') }}
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <button type="button" class="rounded bg-emerald-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700" @click="usarDescricao">
                                    Usar esta descrição
                                </button>
                                <button type="button" class="rounded border border-slate-300 px-3 py-1.5 text-sm text-slate-600 hover:bg-slate-100" @click="descartarDescricao">
                                    Descartar
                                </button>
                            </div>
                            <p class="text-xs text-slate-500">"Usar esta descrição" coloca o texto no campo Descrição abaixo; ele só vale depois de "Salvar alterações".</p>
                        </div>
                    </div>
                    <ProductForm :form="form" :categories="categories" :is-edit="true"
                        submit-label="Salvar alterações" @submit="submit" />
                </div>

                <VariationsManager v-else-if="activeTab === 'variacoes'" :product="product" :variations="variations" :images="images"
                    :linkable-orphans="linkableOrphans" />

                <div v-else-if="activeTab === 'fiscal'" class="space-y-6">
                    <FiscalForm :product="product" :fiscal-data="fiscalData" />
                    <BrindeFisicoForm :product="product" />
                </div>

                <LogisticsForm v-else-if="activeTab === 'logistica'" :product="product" :fiscal-data="fiscalData" />

                <QuantityDiscountsManager v-else-if="activeTab === 'desconto-quantidade'" :product="product"
                    :quantity-discounts="quantityDiscounts" />

                <div v-else-if="activeTab === 'midia'" class="space-y-8">
                    <div>
                        <h3 class="mb-3 text-sm font-semibold uppercase text-slate-500">Fotos</h3>
                        <ImagesManager :product="product" :images="images" />
                    </div>
                    <div>
                        <h3 class="mb-3 text-sm font-semibold uppercase text-slate-500">Vídeo</h3>
                        <VideoManager :product="product" />
                    </div>
                </div>

                <div v-else-if="activeTab === 'anuncio'" class="space-y-5">
                    <p class="text-sm text-slate-500">
                        Benefícios (abaixo das avaliações) e a descrição em blocos com imagem da página do produto.
                        São gerados pela IA (Gemini) a partir da descrição e das fotos sempre que elas mudam (sem
                        descrição, só pelas fotos e pelo nome); se o Gemini não responder, o Claude escreve em alguns
                        minutos e, até lá, o sistema monta tudo pela própria descrição.
                    </p>
                    <div class="flex flex-wrap items-center gap-3">
                        <span v-if="adContent" class="rounded px-2 py-1 text-xs font-semibold"
                            :class="['gemini', 'claude'].includes(adContent.fonte) ? 'bg-violet-100 text-violet-700' : 'bg-slate-100 text-slate-600'">
                            {{ { gemini: 'Gerado com IA', claude: 'Gerado com IA (Claude)' }[adContent.fonte] ?? 'Montado pela regra automática' }} · {{ formatarData(adContent.gerado_em) }}
                        </span>
                        <span v-else class="rounded bg-amber-50 px-2 py-1 text-xs font-semibold text-amber-700">Ainda não gerado — a página usa a descrição como está.</span>
                        <button type="button" :disabled="gerandoAnuncio" class="rounded bg-emerald-600 px-3 py-1.5 text-sm font-semibold text-white hover:bg-emerald-700 disabled:opacity-50" @click="gerarAnuncio">
                            <i class="fas mr-1" :class="gerandoAnuncio ? 'fa-spinner animate-spin' : 'fa-wand-magic-sparkles'"></i>
                            {{ gerandoAnuncio ? 'Gerando...' : (adContent ? 'Gerar de novo' : 'Gerar agora') }}
                        </button>
                    </div>
                    <div v-if="adContent?.destaques?.length">
                        <h3 class="mb-2 text-sm font-semibold uppercase text-slate-500">Benefícios</h3>
                        <ul class="list-inside list-disc text-sm text-slate-700">
                            <li v-for="(item, index) in adContent.destaques" :key="index">{{ item }}</li>
                        </ul>
                    </div>
                    <div v-if="adContent?.blocos?.length">
                        <h3 class="mb-2 text-sm font-semibold uppercase text-slate-500">Blocos da descrição</h3>
                        <ol class="list-inside list-decimal space-y-1 text-sm text-slate-700">
                            <li v-for="(bloco, index) in adContent.blocos" :key="index">
                                <strong>{{ bloco.titulo }}</strong>
                                <span v-if="bloco.imagem !== null" class="text-slate-400"> · foto {{ bloco.imagem + 1 }}</span>
                            </li>
                        </ol>
                    </div>
                </div>

                <BrindesManager v-else-if="activeTab === 'brindes'" :product="product" />

                <ChannelsManager v-else-if="activeTab === 'canais'" :product="product" :channels="channels"
                    :channel-listings="channelListings" />

                <StockHistory v-else-if="activeTab === 'estoque'" :stock-movements="stockMovements" />
            </div>
        </div>
    </AdminLayout>
</template>
