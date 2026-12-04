<script setup>
import InputError from '@/Shared/Components/InputError.vue';
import { computed, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useSkuPreview } from '@/Shared/useSkuPreview';

// Pedido 2026-10-18: o preço digitado é o preço da loja; o Pix desconta só no checkout ("Desconto Checkout").

const props = defineProps({
    form: {
        type: Object,
        required: true,
    },
    categories: {
        type: Array,
        default: () => [],
    },
    submitLabel: {
        type: String,
        default: 'Salvar',
    },
    // BUG REAL 2026-08-17: na edição, o campo Estoque mandava um valor
    // ABSOLUTO pré-carregado quando a página abriu — se uma venda real
    // descontasse o estoque enquanto a tela ficava aberta, salvar
    // sobrescrevia o estoque real pelo valor antigo da tela (achados
    // reais: -51/-167/-182/-240 unidades numa tacada só). isEdit troca o
    // campo por um AJUSTE explícito (+/-, default 0) só na edição — não
    // tocar nele nunca muda o estoque, não importa há quanto tempo a
    // página está aberta. Criação continua com o valor absoluto normal
    // (produto novo, sem estoque concorrente pra proteger).
    isEdit: {
        type: Boolean,
        default: false,
    },
    // Variação: a origem do envio vem do pai e troca junto quando o pai troca.
    eVariacao: {
        type: Boolean,
        default: false,
    },
});

const emit = defineEmits(['submit']);

// Origem do envio (pedido do Lira 04/12/2026): com Dropshipping o link do
// fornecedor e o prazo aparecem em destaque; com Estoque local ficam guardados,
// recolhidos, para quando faltar estoque e precisar comprar no fornecedor.
const ehDropshipping = computed(() => props.form.origem_envio === 'dropshipping');
const linkValido = computed(() => /^https?:\/\//.test(props.form.fornecedor_link || ''));
const mostrarFornecedor = ref(false);

// Desconto Site em % ou em valor fixo (R$), opcional (pedido 2026-10-18).
const siteDiscountType = ref(
    Number(props.form.discount_percentage) > 0 ? 'percentage' : (Number(props.form.discount_amount) > 0 ? 'amount' : ''),
);

watch(siteDiscountType, (type) => {
    if (type !== 'percentage') props.form.discount_percentage = null;
    if (type !== 'amount') props.form.discount_amount = null;
});

// Desconto Checkout (Pix) em % ou em valor fixo, opcional (pedido 2026-10-18).
const checkoutDiscountType = ref(
    Number(props.form.checkout_discount_percentage) > 0 ? 'percentage' : (Number(props.form.checkout_discount_amount) > 0 ? 'amount' : ''),
);

watch(checkoutDiscountType, (type) => {
    if (type !== 'percentage') props.form.checkout_discount_percentage = null;
    if (type !== 'amount') props.form.checkout_discount_amount = null;
});

// Prévia automática do SKU: dispara depois que o usuário para de digitar
// (debounce) em qualquer campo que alimenta o gerador (categoria, nome,
// marca, modelo, cor, variação). Um produto que já chegou do servidor COM
// sku (tela de edição) nunca entra aqui — SkuGeneratorService nunca
// regenera um SKU existente (ver ProductController::update()), então
// ficar reescrevendo o campo ali seria mentira (não é o que vai ser
// salvo). Já num produto novo (sku começa vazio), a prévia é recalculada
// a cada mudança até o usuário salvar de vez.
const hadSkuOnLoad = Boolean(props.form.sku);
const { loading: skuLoading, preview: previewSku } = useSkuPreview();
let skuDebounceTimer = null;

watch(
    () => [props.form.category_id, props.form.name, props.form.brand, props.form.model, props.form.color, props.form.variation],
    () => {
        if (hadSkuOnLoad) {
            return;
        }

        clearTimeout(skuDebounceTimer);
        skuDebounceTimer = setTimeout(async () => {
            const result = await previewSku({
                category_id: props.form.category_id,
                name: props.form.name,
                brand: props.form.brand,
                model: props.form.model,
                color: props.form.color,
                variation: props.form.variation,
            });

            if (result) {
                props.form.sku = result.toUpperCase();
            }
        }, 600);
    },
);

// Pedido explícito 2026-08-10: na edição, o SKU passa a poder ser digitado
// à mão (antes era travado pra sempre — ver ProductController::update(),
// também ajustado) + um botão do lado que gera uma sugestão nova a partir
// dos campos atuais, reaproveitando o mesmo endpoint de prévia (não grava
// nada sozinho, só preenche o campo — quem confirma é o "Salvar" normal do
// formulário, igual qualquer outro campo editado).
const regeneratingSku = ref(false);

const regenerateSku = async () => {
    regeneratingSku.value = true;

    const result = await previewSku({
        category_id: props.form.category_id,
        name: props.form.name,
        brand: props.form.brand,
        model: props.form.model,
        color: props.form.color,
        variation: props.form.variation,
    });

    if (result) {
        props.form.sku = result.toUpperCase();
    }

    regeneratingSku.value = false;
};

// Pedido 2026-10-18: resumo financeiro no cadastro. Mesma conta da loja
// (Product::precoSemOferta() e DescontoPix): Desconto Site sobre o preço
// cheio, Pix sobre o preço já com o Desconto Site. Frete fixo estimado em
// R$ 30,00. Imposto padrão (Simples) e taxa do Pix sobre o preço final.
// Lucro sem frete = preço final - imposto - taxa - custo; o Lucro Líquido
// Estimado tira também o frete. Sem Lucro Mínimo nem trava (pedido do Lira).
const FRETE_ESTIMADO = 30;
const taxas = computed(() => usePage().props.taxasLucro ?? { imposto: 4.5, taxa_pix: 0.99, taxa_cartao: 4.98 });
// Cupom automático do checkout (BEMVINDO, 2026-10-24): 3% em qualquer
// pagamento, sobre o preço com o Desconto Site, somando com o do Pix.
const cupomAutomatico = computed(() => usePage().props.cupomAutomatico ?? { codigo: '', percentual: 0 });

const moeda = (valor) => Number(valor || 0).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });
const percentual = (valor) => `${Number(valor || 0).toLocaleString('pt-BR', { maximumFractionDigits: 2 })}%`;
const limitarPct = (valor) => Math.min(100, Math.max(0, Number(valor) || 0));
const centavos = (valor) => Math.round(valor * 100) / 100;

const resumo = computed(() => {
    const cheio = Math.max(0, Number(props.form.price) || 0);
    const custo = Math.max(0, Number(props.form.cost_price) || 0);
    const valorSite = siteDiscountType.value === 'amount'
        ? Math.min(cheio, Math.max(0, Number(props.form.discount_amount) || 0))
        : centavos(cheio * limitarPct(props.form.discount_percentage) / 100);
    const precoSite = centavos(cheio - valorSite);
    const valorCheckout = checkoutDiscountType.value === 'amount'
        ? Math.min(precoSite, Math.max(0, Number(props.form.checkout_discount_amount) || 0))
        : centavos(precoSite * limitarPct(props.form.checkout_discount_percentage) / 100);
    const valorCupom = centavos(precoSite * limitarPct(cupomAutomatico.value.percentual) / 100);
    const precoFinal = centavos(Math.max(0, precoSite - valorCheckout - valorCupom));
    const imposto = centavos(precoFinal * taxas.value.imposto / 100);
    const taxa = centavos(precoFinal * taxas.value.taxa_pix / 100);
    const lucroSemFrete = centavos(precoFinal - imposto - taxa - custo);

    return {
        cheio,
        custo,
        descontoSite: cheio > 0 ? valorSite * 100 / cheio : 0,
        valorSite,
        descontoCheckout: precoSite > 0 ? valorCheckout * 100 / precoSite : 0,
        valorCheckout,
        valorCupom,
        precoFinal,
        imposto,
        taxa,
        lucroSemFrete,
        lucro: centavos(lucroSemFrete - FRETE_ESTIMADO),
    };
});
</script>

<template>
    <!-- Pedido 2026-10-17: grid em linhas (Nome | Categoria; Marca | Modelo | Cor;
         Variação em destaque) e formulário mais largo, pra não quebrar rótulo. -->
    <form class="max-w-4xl space-y-5" @submit.prevent="emit('submit')">
        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <label for="name" class="block text-sm font-medium">Nome</label>
                <input
                    id="name"
                    v-model="form.name"
                    type="text"
                    required
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <InputError :message="form.errors.name" />
            </div>

            <div v-if="form.nome_interno !== undefined">
                <label for="nome_interno" class="block text-sm font-medium">Nome interno (nota e separação)</label>
                <input
                    id="nome_interno"
                    v-model="form.nome_interno"
                    type="text"
                    maxlength="255"
                    aria-describedby="nome_interno-hint"
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <p id="nome_interno-hint" class="mt-1 text-xs text-gray-400">Vai na NF-e e no KoraSync dos pedidos do site. Vazio = usa o Nome.</p>
                <InputError :message="form.errors.nome_interno" />
            </div>

            <div v-if="form.cta_compra !== undefined">
                <label for="cta_compra" class="block text-sm font-medium">Texto do botão de compra</label>
                <input
                    id="cta_compra"
                    v-model="form.cta_compra"
                    type="text"
                    maxlength="28"
                    placeholder="Quero meu Livro Falante"
                    aria-describedby="cta_compra-hint"
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <p id="cta_compra-hint" class="mt-1 text-xs text-gray-400">
                    Substitui o "Comprar agora" na página do produto. Ex.: "Quero meu Livro Falante", "Quero minha Luminária agora".
                    Até 28 caracteres, sem preço nem prazo. Vazio = a IA escreve ao salvar.
                </p>
                <InputError :message="form.errors.cta_compra" />
            </div>

            <div>
                <label for="category_id" class="block text-sm font-medium">Categoria</label>
                <select
                    id="category_id"
                    v-model="form.category_id"
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                    <option :value="null">Sem categoria</option>
                    <option v-for="category in categories" :key="category.id" :value="category.id">
                        {{ category.name }}
                    </option>
                </select>
                <InputError :message="form.errors.category_id" />
            </div>
        </div>

        <div class="grid gap-4 sm:grid-cols-3">
            <div>
                <label for="brand" class="block text-sm font-medium">Marca</label>
                <input
                    id="brand"
                    v-model="form.brand"
                    type="text"
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <InputError :message="form.errors.brand" />
            </div>
            <div>
                <label for="model" class="block text-sm font-medium">Modelo</label>
                <input
                    id="model"
                    v-model="form.model"
                    type="text"
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <InputError :message="form.errors.model" />
            </div>
            <div>
                <label for="color" class="block text-sm font-medium">Cor</label>
                <input
                    id="color"
                    v-model="form.color"
                    type="text"
                    placeholder="Ex: Preta, Inox"
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <InputError :message="form.errors.color" />
            </div>
        </div>

        <div class="rounded-lg border border-primary/40 bg-lightprimary p-4">
            <label for="variation" class="block text-sm font-semibold">Variação</label>
            <p id="variation-hint" class="text-xs text-gray-500">Tamanho, voltagem, capacidade... É o que diferencia este item dos irmãos e entra no SKU.</p>
            <input
                id="variation"
                v-model="form.variation"
                type="text"
                placeholder="Ex: P, 20W, 12L"
                aria-describedby="variation-hint"
                class="mt-2 w-full rounded border border-gray-300 bg-white px-3 py-2 sm:max-w-md"
            >
            <InputError :message="form.errors.variation" />
        </div>

        <!-- Modelos ligados (2026-10-21): anúncios separados que aparecem como
             "Modelo" na página uns dos outros, sem virar variação. Só na edição. -->
        <div v-if="form.grupo_modelos !== undefined" class="rounded-lg border border-gray-200 p-4">
            <p class="text-sm font-semibold">Modelos ligados</p>
            <p class="text-xs text-gray-500">Anúncios separados com o mesmo grupo mostram um seletor "Modelo" na página, cada um com a sua foto principal. Só aparece com 2 ou mais anúncios ativos no grupo.</p>
            <div class="mt-2 grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="grupo_modelos" class="block text-sm font-medium">Grupo de modelos</label>
                    <input
                        id="grupo_modelos"
                        v-model="form.grupo_modelos"
                        type="text"
                        placeholder="Ex: caixa-sanfonada"
                        aria-describedby="grupo_modelos-hint"
                        class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                    >
                    <p id="grupo_modelos-hint" class="mt-1 text-xs text-gray-400">Mesmo texto em todos os anúncios do grupo. Vazio = sem seletor.</p>
                    <InputError :message="form.errors.grupo_modelos" />
                </div>
                <div>
                    <label for="rotulo_modelo" class="block text-sm font-medium">Nome do modelo</label>
                    <input
                        id="rotulo_modelo"
                        v-model="form.rotulo_modelo"
                        type="text"
                        placeholder="Ex: 85 peças"
                        aria-describedby="rotulo_modelo-hint"
                        class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                    >
                    <p id="rotulo_modelo-hint" class="mt-1 text-xs text-gray-400">Texto da opção no seletor. Vazio = nome do anúncio.</p>
                    <InputError :message="form.errors.rotulo_modelo" />
                </div>
            </div>
        </div>

        <!-- SEO só do site (kazakora.com). Marketplaces seguem usando o nome do anúncio. -->
        <div v-if="form.seo_title !== undefined" class="rounded-lg border border-gray-200 p-4">
            <p class="text-sm font-semibold">SEO do site</p>
            <p class="text-xs text-gray-500">Vale só para a página do produto em kazakora.com. Vazio = usa o nome e a descrição do anúncio. Não muda Shopee, Mercado Livre, Amazon nem TikTok.</p>
            <div class="mt-2 space-y-4">
                <div>
                    <label for="seo_title" class="block text-sm font-medium">Título SEO</label>
                    <input id="seo_title" v-model="form.seo_title" type="text" maxlength="255" aria-describedby="seo_title-hint" class="mt-1 w-full rounded border border-gray-300 px-3 py-2">
                    <p id="seo_title-hint" class="mt-1 text-xs text-gray-400">{{ (form.seo_title || '').length }} caracteres. Ideal até 120.</p>
                    <InputError :message="form.errors.seo_title" />
                </div>
                <div>
                    <label for="seo_description" class="block text-sm font-medium">Meta description</label>
                    <textarea id="seo_description" v-model="form.seo_description" rows="2" maxlength="320" aria-describedby="seo_description-hint" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" />
                    <p id="seo_description-hint" class="mt-1 text-xs text-gray-400">{{ (form.seo_description || '').length }} de 320 caracteres. Ideal até 160.</p>
                    <InputError :message="form.errors.seo_description" />
                </div>
                <div>
                    <label for="seo_tags" class="block text-sm font-medium">Tags</label>
                    <textarea id="seo_tags" v-model="form.tags" rows="2" aria-describedby="seo_tags-hint" class="mt-1 w-full rounded border border-gray-300 px-3 py-2" />
                    <p id="seo_tags-hint" class="mt-1 text-xs text-gray-400">Separadas por vírgula. Entram nas palavras-chave da página e na busca do site.</p>
                    <InputError :message="form.errors.tags" />
                </div>
            </div>
        </div>

        <div v-if="form.sku !== undefined">
            <label for="sku" class="block text-sm font-medium">SKU</label>

            <!-- Edição: campo editável + botão que gera uma sugestão nova
                 do lado. Criação: continua travado, só mostrando a prévia
                 automática (comportamento de sempre, sem alteração). -->
            <div v-if="hadSkuOnLoad" class="mt-1 flex gap-2">
                <input
                    id="sku"
                    v-model="form.sku"
                    type="text"
                    class="w-full rounded border border-gray-300 px-3 py-2 uppercase"
                    @input="form.sku = form.sku.toUpperCase()"
                >
                <button
                    type="button"
                    :disabled="regeneratingSku"
                    class="flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded border border-gray-300 px-3 py-2 text-sm font-medium hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                    title="Gerar um novo SKU automaticamente a partir dos campos acima"
                    @click="regenerateSku"
                >
                    <i class="fas fa-arrows-rotate" :class="{ 'fa-spin': regeneratingSku }"></i>
                    Gerar novo
                </button>
            </div>
            <div v-else class="relative mt-1">
                <input
                    id="sku"
                    name="sku"
                    type="text"
                    :value="skuLoading ? 'Gerando...' : (form.sku || 'Preencha os campos acima para gerar')"
                    disabled
                    class="w-full rounded border border-warning bg-lightwarning px-3 py-2 pr-9 text-warning-emphasis disabled:cursor-not-allowed"
                >
                <i v-if="skuLoading" class="fas fa-spinner fa-spin absolute right-3 top-1/2 -translate-y-1/2 text-warning-emphasis"></i>
            </div>

            <p class="mt-1 text-xs text-gray-400">
                <template v-if="hadSkuOnLoad">Pode editar livremente ou clicar em "Gerar novo" pra sugerir outro a partir dos campos acima.</template>
                <template v-else>Gerado automaticamente a partir de categoria, nome, marca, modelo, cor e variação, em caixa alta.</template>
            </p>
            <InputError :message="form.errors.sku" />
        </div>

        <div>
            <label for="description" class="block text-sm font-medium">Descrição</label>
            <textarea
                id="description"
                v-model="form.description"
                rows="4"
                class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
            />
            <p class="mt-1 text-xs text-gray-500">
                Dica: separe parágrafos com uma linha em branco. Um título como "Principais benefícios:" seguido de
                linhas começando com "-" vira uma lista com destaque visual na página do produto.
            </p>
            <InputError :message="form.errors.description" />
        </div>

        <div class="grid items-start gap-4 sm:grid-cols-3">
            <div>
                <label for="price" class="block text-sm font-medium">Preço (R$)</label>
                <input
                    id="price"
                    v-model="form.price"
                    type="number"
                    step="0.01"
                    min="0"
                    required
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <p class="mt-1 text-xs text-gray-500">
                    Preço cheio da loja. Os descontos do site e do Pix ficam nos campos abaixo.
                </p>
                <InputError :message="form.errors.price" />
            </div>

            <div>
                <label for="cost_price" class="block text-sm font-medium">Preço de custo (R$)</label>
                <input
                    id="cost_price"
                    v-model="form.cost_price"
                    type="number"
                    step="0.01"
                    min="0"
                    placeholder="Opcional"
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <p class="mt-1 text-xs text-gray-400">Uso interno (margem/relatórios) — não aparece na loja.</p>
                <InputError :message="form.errors.cost_price" />
            </div>

            <div v-if="form.fornecedor !== undefined">
                <label for="fornecedor" class="block text-sm font-medium">Fornecedor</label>
                <input
                    id="fornecedor"
                    v-model="form.fornecedor"
                    type="text"
                    maxlength="255"
                    placeholder="Ex.: Atacado Pet (frete grátis, envia em 2 dias)"
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <InputError :message="form.errors.fornecedor" />
            </div>

            <div v-if="form.origem_envio !== undefined" class="sm:col-span-3" data-origem-envio>
                <span class="block text-sm font-medium">Origem do envio</span>
                <div class="mt-1 inline-flex overflow-hidden rounded border border-gray-300" role="radiogroup" aria-label="Origem do envio">
                    <label class="cursor-pointer px-3 py-2 text-sm" :class="!ehDropshipping ? 'bg-emerald-600 text-white' : 'bg-white text-gray-700'">
                        <input v-model="form.origem_envio" type="radio" value="estoque_local" class="sr-only"> Estoque local
                    </label>
                    <label class="cursor-pointer border-l border-gray-300 px-3 py-2 text-sm" :class="ehDropshipping ? 'bg-orange-500 text-white' : 'bg-white text-gray-700'">
                        <input v-model="form.origem_envio" type="radio" value="dropshipping" class="sr-only"> Dropshipping (comprar no fornecedor)
                    </label>
                </div>
                <p class="mt-1 text-xs text-gray-400">
                    Estoque local: sai do galpão com o prazo normal da loja. Dropshipping: a cada venda você compra no fornecedor; a loja promete o prazo do fornecedor e o pedido mostra o botão "Comprar no fornecedor" e o campo do rastreio internacional.
                    <template v-if="eVariacao"> Esta é uma variação: ela segue o pai quando o pai troca, mas dá para trocar só ela aqui.</template>
                    <template v-else> Trocar aqui troca também as variações.</template>
                </p>
                <InputError :message="form.errors.origem_envio" />
            </div>

            <div v-if="form.fornecedor_link !== undefined && !ehDropshipping && !mostrarFornecedor" class="sm:col-span-3">
                <button type="button" class="text-sm text-blue-600 underline" @click="mostrarFornecedor = true">
                    Link e prazo do fornecedor (guardados{{ linkValido ? ', com link' : '' }})
                </button>
            </div>

            <template v-if="ehDropshipping || mostrarFornecedor || form.fornecedor_link === undefined">
            <div v-if="form.fornecedor_link !== undefined">
                <label for="fornecedor_link" class="block text-sm font-medium">Link do fornecedor<span v-if="ehDropshipping" class="text-orange-600"> (para comprar a cada venda)</span></label>
                <input
                    id="fornecedor_link"
                    v-model="form.fornecedor_link"
                    type="text"
                    maxlength="1000"
                    placeholder="https://"
                    class="mt-1 w-full rounded border px-3 py-2"
                    :class="ehDropshipping ? 'border-orange-400 ring-1 ring-orange-200' : 'border-gray-300'"
                >
                <p v-if="ehDropshipping && !linkValido" class="mt-1 text-xs font-medium text-orange-600" data-aviso-link-fornecedor>
                    Produto em dropshipping sem link do fornecedor: o botão "Comprar no fornecedor" do pedido não vai aparecer.
                </p>
                <p class="mt-1 text-xs text-gray-400">
                    Uso interno: onde comprar este produto. Não aparece na loja.
                    <a v-if="/^https?:\/\//.test(form.fornecedor_link || '')" :href="form.fornecedor_link" target="_blank" rel="noopener noreferrer" class="text-blue-600 underline">Abrir</a>
                </p>
                <InputError :message="form.errors.fornecedor_link" />
            </div>

            <div v-if="form.prazo_fornecedor_min !== undefined">
                <span class="block text-sm font-medium">Prazo do fornecedor (dias úteis)</span>
                <div class="mt-1 flex items-center gap-2">
                    <input
                        id="prazo_fornecedor_min"
                        v-model="form.prazo_fornecedor_min"
                        type="number"
                        min="1"
                        max="180"
                        placeholder="De"
                        aria-label="Prazo do fornecedor: mínimo em dias úteis"
                        class="w-24 rounded border border-gray-300 px-3 py-2"
                    >
                    <span class="text-sm text-gray-500">a</span>
                    <input
                        id="prazo_fornecedor_max"
                        v-model="form.prazo_fornecedor_max"
                        type="number"
                        min="1"
                        max="180"
                        placeholder="Até"
                        aria-label="Prazo do fornecedor: máximo em dias úteis"
                        class="w-24 rounded border border-gray-300 px-3 py-2"
                    >
                </div>
                <p class="mt-1 text-xs text-gray-400">
                    Vale só com Origem do envio = Dropshipping (ex.: AliExpress, 10 a 20). Aí a página, o FAQ e o checkout mostram "Chega entre DD/MM e DD/MM" por este prazo, sem Entrega Rápida nem Expressa. Com Estoque local fica guardado e a loja usa o prazo normal. No produto pai vale para todas as variações.
                </p>
                <InputError :message="form.errors.prazo_fornecedor_min || form.errors.prazo_fornecedor_max" />
            </div>

            </template>

            <div v-if="isEdit">
                <label for="stock_adjustment" class="block text-sm font-medium">
                    Estoque atual: {{ form.stock }} — Ajustar (+/-)
                </label>
                <input
                    id="stock_adjustment"
                    v-model.number="form.stock_adjustment"
                    type="number"
                    step="1"
                    placeholder="0"
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <p class="mt-1 text-xs text-gray-400">
                    Deixe 0 pra não mexer no estoque. Some (ex: 5) ou subtraia (ex: -3) — nunca digite o total final, senão uma venda que chegar
                    entre você abrir esta tela e salvar seria desfeita por engano.
                </p>
                <InputError :message="form.errors.stock_adjustment" />
            </div>
            <div v-else>
                <label for="stock" class="block text-sm font-medium">Estoque</label>
                <input
                    id="stock"
                    v-model="form.stock"
                    type="number"
                    min="0"
                    required
                    class="mt-1 w-full rounded border border-gray-300 px-3 py-2"
                >
                <InputError :message="form.errors.stock" />
            </div>
        </div>

        <!-- Pedido 2026-10-18: Desconto Site e Desconto Checkout no mesmo formato:
             rótulo, seletor "Tipo do Desconto" (% ou R$) e o campo do valor embaixo.
             Um bloco ao lado do outro (empilha no celular). -->
        <div class="grid items-start gap-4 sm:grid-cols-2">
            <div class="space-y-2">
                <label :for="siteDiscountType === 'amount' ? 'discount_amount' : 'discount_percentage'" class="block text-sm font-medium">
                    Desconto Site {{ siteDiscountType === 'amount' ? '(R$)' : '(%)' }}
                </label>
                <select id="site_discount_type" v-model="siteDiscountType" aria-label="Tipo do Desconto Site" title="Tipo do Desconto Site"
                    class="w-full rounded border border-gray-300 px-3 py-2">
                    <option value="">Tipo do Desconto Site: sem desconto</option>
                    <option value="percentage">Percentual (%)</option>
                    <option value="amount">Valor Fixo (R$)</option>
                </select>
                <input v-if="siteDiscountType === 'amount'" id="discount_amount" v-model="form.discount_amount" type="number" step="0.01" min="0"
                    placeholder="Ex: 10,00" class="w-full rounded border border-gray-300 px-3 py-2">
                <input v-else id="discount_percentage" v-model="form.discount_percentage" type="number" step="any" min="0" max="100"
                    placeholder="Ex: 5" :disabled="siteDiscountType === ''"
                    class="w-full rounded border border-gray-300 px-3 py-2 disabled:bg-gray-100">
                <InputError :message="form.errors.discount_percentage || form.errors.discount_amount" />
                <p class="text-xs text-gray-400">Desconto direto no produto: o card e a página mostram o preço riscado e o preço com desconto. Valor fixo é por unidade.</p>
            </div>
            <div class="space-y-2">
                <label :for="checkoutDiscountType === 'amount' ? 'checkout_discount_amount' : 'checkout_discount_percentage'" class="block text-sm font-medium">
                    Desconto Checkout {{ checkoutDiscountType === 'amount' ? '(R$)' : '(%)' }}
                </label>
                <select id="checkout_discount_type" v-model="checkoutDiscountType" aria-label="Tipo do Desconto Checkout" title="Tipo do Desconto Checkout"
                    class="w-full rounded border border-gray-300 px-3 py-2">
                    <option value="">Tipo do Desconto Checkout: sem desconto</option>
                    <option value="percentage">Percentual (%)</option>
                    <option value="amount">Valor Fixo (R$)</option>
                </select>
                <input v-if="checkoutDiscountType === 'amount'" id="checkout_discount_amount" v-model="form.checkout_discount_amount" type="number" step="0.01" min="0"
                    placeholder="Ex: 10,00" class="w-full rounded border border-gray-300 px-3 py-2">
                <input v-else id="checkout_discount_percentage" v-model="form.checkout_discount_percentage" type="number" step="0.01" min="0" max="100"
                    placeholder="Ex: 2" :disabled="checkoutDiscountType === ''"
                    class="w-full rounded border border-gray-300 px-3 py-2 disabled:bg-gray-100">
                <InputError :message="form.errors.checkout_discount_percentage || form.errors.checkout_discount_amount" />
                <p class="text-xs text-gray-400">Desconto no Pix: sai no checkout só pagando 100% no Pix, somado ao cupom automático (BEMVINDO, 3% em qualquer pagamento): 2% aqui = 5% no Pix. Valor fixo é por unidade.</p>
            </div>
        </div>

        <!-- Pedido 2026-10-18: resumo financeiro num alerta de sucesso verde.
             Texto branco, descontos em vermelho e Preço Final em verde destacado.
             Claro: verde forte; escuro: verde fechado com borda. -->
        <div
            role="status"
            aria-live="polite"
            class="rounded-lg border border-success-emphasis bg-success-emphasis p-4 text-white dark:border-success/60 dark:bg-[#0b2a20]"
        >
            <p class="flex items-center gap-2 text-sm font-semibold">
                <i class="fas fa-circle-check" aria-hidden="true"></i>
                Resumo financeiro
            </p>

            <dl class="mt-3 grid gap-x-6 gap-y-1.5 text-sm sm:grid-cols-2">
                <div class="flex justify-between gap-3">
                    <dt>Preço de custo</dt>
                    <dd class="font-medium tabular-nums">{{ moeda(resumo.custo) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt>Valor do Produto Cheio</dt>
                    <dd class="font-medium tabular-nums">{{ moeda(resumo.cheio) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt>Desconto Opcional</dt>
                    <dd class="resumo-negativo font-semibold tabular-nums">-{{ siteDiscountType === 'amount' ? moeda(resumo.valorSite) : percentual(resumo.descontoSite) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt>Desconto do Checkout</dt>
                    <dd class="resumo-negativo font-semibold tabular-nums">
                        -{{ checkoutDiscountType === 'amount' ? moeda(resumo.valorCheckout) : percentual(resumo.descontoCheckout) }}
                    </dd>
                </div>
                <div v-if="resumo.valorCupom > 0" class="flex justify-between gap-3">
                    <dt>Cupom {{ cupomAutomatico.codigo }} ({{ percentual(cupomAutomatico.percentual) }})</dt>
                    <dd class="resumo-negativo font-semibold tabular-nums">-{{ moeda(resumo.valorCupom) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt>Imposto ({{ percentual(taxas.imposto) }})</dt>
                    <dd class="font-medium tabular-nums">-{{ moeda(resumo.imposto) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt>Taxa do Pix ({{ percentual(taxas.taxa_pix) }})</dt>
                    <dd class="font-medium tabular-nums">-{{ moeda(resumo.taxa) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt>Lucro sem frete</dt>
                    <dd class="font-semibold tabular-nums" :class="{ 'resumo-negativo': resumo.lucroSemFrete < 0 }">{{ moeda(resumo.lucroSemFrete) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt>Estimativa de Frete</dt>
                    <dd class="font-medium tabular-nums">-{{ moeda(FRETE_ESTIMADO) }}</dd>
                </div>
                <div class="flex justify-between gap-3">
                    <dt>Lucro Líquido Estimado</dt>
                    <dd class="font-semibold tabular-nums" :class="{ 'resumo-negativo': resumo.lucro < 0 }">{{ moeda(resumo.lucro) }}</dd>
                </div>
            </dl>

            <div class="mt-3 flex flex-wrap items-baseline justify-between gap-2 rounded-md bg-black/20 px-3 py-2">
                <span class="text-sm font-semibold">Preço Final</span>
                <span class="resumo-preco-final text-2xl font-extrabold tabular-nums">{{ moeda(resumo.precoFinal) }}</span>
            </div>
        </div>

        <!-- Pedido 2026-10-18: Ativo, Destaque e Lançamento lado a lado numa linha
             logo abaixo do resumo (empilha no celular). -->
        <div class="grid gap-3 rounded-lg border border-gray-200 px-4 py-3 sm:grid-cols-3">
            <label class="flex items-start gap-2 text-sm">
                <input class="mt-0.5" v-model="form.is_active" type="checkbox">
                Produto ativo (visível no catálogo)
            </label>

            <label class="flex items-start gap-2 text-sm">
                <input class="mt-0.5" v-model="form.is_featured" type="checkbox">
                Destaque (aparece na seção "Destaques" da home)
            </label>

            <label class="flex items-start gap-2 text-sm">
                <input class="mt-0.5" v-model="form.is_new_release" type="checkbox">
                Lançamento (aparece como novidade)
            </label>
        </div>

        <button
            type="submit"
            :disabled="form.processing"
            class="rounded bg-gray-900 px-4 py-2 text-sm font-medium text-white hover:bg-gray-700 disabled:cursor-not-allowed disabled:bg-gray-300"
        >
            {{ submitLabel }}
        </button>
    </form>
</template>

<style scoped>
/* Vermelho e verde claros o bastante para ler sobre o fundo verde, nos dois temas. */
.resumo-negativo { color: #fecaca; }
.resumo-preco-final { color: #86efac; }
:global(.dark .resumo-negativo) { color: #fca5a5; }
:global(.dark .resumo-preco-final) { color: #4ade80; }
</style>
