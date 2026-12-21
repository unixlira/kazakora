<script setup>
import AdminLayout from '@/Shared/Layouts/AdminLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    produtos: { type: Array, default: () => [] },
    produto: { type: String, default: '' },
    catalogoLido: { type: Boolean, default: false },
    funil: { type: Object, default: null },
    url: { type: String, default: '' },
    pagina: { type: Object, default: null },
    dominiosPermitidos: { type: Array, default: () => [] },
    referencia: { type: Object, default: null },
    campanha: { type: Object, required: true },
});

const produtoEscolhido = ref(props.produto);
const urlPagina = ref(props.url);
const carregando = ref(false);

const params = (extra = {}) => {
    const p = { produto: produtoEscolhido.value, url: urlPagina.value, ...extra };
    if (props.referencia) p.oferta = props.referencia.id;
    return p;
};
const recarregar = (extra = {}) => {
    carregando.value = true;
    router.get('/admin/pdf-oportunidades/montar-oferta', params(extra), { preserveScroll: true, onFinish: () => { carregando.value = false; } });
};
const trocarProduto = () => {
    urlPagina.value = produtoEscolhido.value ? `https://digitalmktseller.com/${produtoEscolhido.value}/` : '';
    recarregar();
};

const usd = (v) => (v === null || v === undefined ? '—' : `US$ ${Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`);
const dinheiro = (v, moeda) => (moeda === 'BRL' ? `R$ ${Number(v).toLocaleString('pt-BR', { minimumFractionDigits: 2 })}` : usd(v));
const reais = (v) => `R$ ${Number(v).toLocaleString('pt-BR', { maximumFractionDigits: 0 })}`;

const funilOk = computed(() => (props.funil ? props.funil.etapas.filter((e) => e.ok).length : 0));

const LEITURA = [
    ['Thumbstop', 'quantos param no vídeo nos 3 primeiros segundos'],
    ['CPM', 'quanto custa aparecer (no vídeo caiu para ≈ R$ 10)'],
    ['CTR', 'quantos clicam (CPC ≈ R$ 0,40 no caso dele)'],
    ['Custo por carrinho', 'quantos chegam ao checkout'],
    ['Venda', 'só aqui se decide: lucro real = venda − anúncio − taxa − reembolso'],
];
</script>

<template>
    <Head title="Montar oferta low ticket" />
    <AdminLayout>
        <section class="rounded-3xl bg-[#17110d] px-5 py-6 text-white shadow-xl sm:px-8">
            <p class="text-xs font-bold uppercase tracking-[0.2em] text-purple-200">Método do vídeo do Guilherme Emanoel</p>
            <h1 class="mt-2 text-2xl font-black sm:text-3xl">Montar oferta low ticket</h1>
            <p class="mt-2 max-w-3xl text-sm leading-6 text-purple-50/80">
                Antes de gastar 1 real: a página tem as 10 seções, o funil tem bump, upsell e downsell, e a campanha de teste tem verba e corte definidos.
                O lucro vem do funil, não do produto de US$ 5.
            </p>
        </section>

        <nav class="mt-4 flex flex-wrap gap-2" aria-label="Listas">
            <Link href="/admin/pdf-oportunidades?radar=low-ticket-latam" class="rounded-xl bg-white px-4 py-2 text-sm font-black text-slate-700 ring-1 ring-slate-200 hover:ring-purple-300">Low ticket Latam</Link>
            <Link href="/admin/pdf-oportunidades?radar=pdf-mundo" class="rounded-xl bg-white px-4 py-2 text-sm font-black text-slate-700 ring-1 ring-slate-200 hover:ring-purple-300">PDF no mundo</Link>
            <span class="rounded-xl bg-purple-700 px-4 py-2 text-sm font-black text-white">Montar oferta</span>
        </nav>

        <!-- Concorrente de referência -->
        <section v-if="referencia" class="mt-4 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-yellow-200">
            <p class="text-xs font-black uppercase tracking-wide text-yellow-700">Montando a partir desta oportunidade</p>
            <div class="mt-2 flex gap-3">
                <img v-if="referencia.miniatura" :src="referencia.miniatura" alt="" class="h-24 w-20 shrink-0 rounded-xl object-cover" />
                <div class="min-w-0">
                    <p class="text-base font-black text-slate-900">{{ referencia.nome }}</p>
                    <p class="text-sm text-slate-500">{{ referencia.anunciante }} · {{ referencia.nicho }}</p>
                    <div class="mt-2 flex flex-wrap gap-1.5 text-xs font-bold">
                        <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-emerald-700">{{ referencia.versoes }} versões</span>
                        <span class="rounded-full bg-amber-50 px-2 py-0.5 text-amber-700">{{ referencia.dias }} dias</span>
                        <span class="rounded-full bg-slate-900 px-2 py-0.5 text-white">{{ referencia.precoUsd ? usd(referencia.precoUsd) : 'preço não visível' }}</span>
                        <span v-if="referencia.formatoNome" class="rounded-full bg-slate-100 px-2 py-0.5 text-slate-700">{{ referencia.formatoNome }}</span>
                        <span v-if="referencia.destinoNome" class="rounded-full bg-slate-100 px-2 py-0.5 text-slate-700">→ {{ referencia.destinoNome }}</span>
                    </div>
                </div>
            </div>
            <p v-if="referencia.naoCopiar" class="mt-3 rounded-xl bg-red-50 px-3 py-2 text-sm font-black text-red-700">Não copiar: {{ referencia.naoCopiar }}. Use só como estudo.</p>
            <ul v-else class="mt-3 space-y-1 text-sm leading-6 text-slate-700">
                <li>• <b>Nicho:</b> {{ referencia.nicho }}. Modele a promessa, não copie o material.</li>
                <li>• <b>Preço de entrada:</b> {{ referencia.precoUsd ? `${usd(referencia.precoUsd)}, como o concorrente` : 'US$ 5 (o concorrente não mostra preço)' }}; completa por volta de 3× a entrada.</li>
                <li>• <b>Criativo:</b> {{ referencia.formatoNome ? `o mesmo formato (${referencia.formatoNome})` : 'o formato que mais roda no nicho' }}, em 3 ângulos: dor, autoridade e volume, sem falar preço.</li>
                <li>• <b>Destino:</b> {{ referencia.destino === 'whatsapp' ? 'ele vende pelo WhatsApp; nós vendemos pela página + checkout próprio' : 'página de vendas + checkout próprio' }}.</li>
                <li v-if="referencia.paginaBiblioteca">• <a :href="referencia.paginaBiblioteca" target="_blank" rel="noopener noreferrer" class="font-bold text-purple-700 underline">Ver todos os anúncios dele na Biblioteca</a></li>
            </ul>
        </section>

        <!-- Escolha do produto e da página -->
        <section class="mt-4 grid grid-cols-1 gap-2 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-100 md:grid-cols-[1fr_2fr_auto] md:items-end">
            <label class="text-xs font-bold uppercase tracking-wide text-slate-500">Nosso produto (korachekout)
                <select v-model="produtoEscolhido" @change="trocarProduto" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold normal-case text-slate-700">
                    <option v-if="!produtos.length" value="">Catálogo não encontrado</option>
                    <option v-for="p in produtos" :key="p.slug" :value="p.slug">{{ p.nome }} · {{ dinheiro(p.preco, p.moeda) }}</option>
                </select>
            </label>
            <label class="text-xs font-bold uppercase tracking-wide text-slate-500">Página de vendas
                <input v-model="urlPagina" type="url" inputmode="url" placeholder="https://digitalmktseller.com/produto/" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold normal-case text-slate-700" @keyup.enter="recarregar()" />
            </label>
            <button type="button" :disabled="carregando" @click="recarregar()" class="min-h-[44px] rounded-xl bg-slate-900 px-4 py-2 text-sm font-black text-white hover:bg-purple-700 disabled:opacity-60">
                <i :class="carregando ? 'fas fa-spinner fa-spin' : 'fas fa-magnifying-glass'"></i> Conferir
            </button>
            <p class="text-xs text-slate-400 md:col-span-3">Confere só páginas de {{ dominiosPermitidos.join(', ') }}. O resultado fica guardado por 10 minutos.</p>
        </section>

        <div class="mt-4 grid grid-cols-1 gap-4 xl:grid-cols-2">
            <!-- 1. Página -->
            <section class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-100 sm:p-5">
                <div class="flex items-baseline justify-between gap-2">
                    <h2 class="text-lg font-black text-slate-900">1. Página de vendas</h2>
                    <span v-if="pagina && pagina.ok" :class="pagina.achadas === pagina.total ? 'bg-emerald-600' : 'bg-amber-500'" class="rounded-full px-3 py-1 text-sm font-black text-white">{{ pagina.achadas }}/{{ pagina.total }}</span>
                </div>
                <p class="mt-1 text-sm text-slate-500">A ordem do vídeo. Sem a palavra "PDF": vende a solução. Testar cada botão e cada preço antes de publicar.</p>
                <p v-if="!pagina" class="mt-3 rounded-xl bg-slate-50 p-3 text-sm text-slate-500">Informe a URL da página para conferir.</p>
                <p v-else-if="!pagina.ok" class="mt-3 rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-700">{{ pagina.erro }}</p>
                <ol v-else class="mt-3 divide-y divide-slate-100">
                    <li v-for="(s, i) in pagina.secoes" :key="s.chave" class="flex gap-3 py-2.5">
                        <span :class="s.ok ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700'" class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm font-black" :aria-label="s.ok ? 'tem' : 'falta'">{{ s.ok ? '✔' : '✘' }}</span>
                        <div class="min-w-0">
                            <p class="text-sm font-black text-slate-900">{{ i + 1 }}. {{ s.nome }}</p>
                            <p v-if="s.ok && s.evidencia" class="truncate text-xs text-slate-500">“{{ s.evidencia }}”</p>
                            <p v-else-if="!s.ok" class="text-xs font-semibold text-red-700">Falta: {{ s.dica }}</p>
                        </div>
                    </li>
                </ol>
            </section>

            <!-- 2. Funil -->
            <section class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-100 sm:p-5">
                <div class="flex items-baseline justify-between gap-2">
                    <h2 class="text-lg font-black text-slate-900">2. Funil no checkout</h2>
                    <span v-if="funil" :class="funilOk === funil.etapas.length ? 'bg-emerald-600' : 'bg-amber-500'" class="rounded-full px-3 py-1 text-sm font-black text-white">{{ funilOk }}/{{ funil.etapas.length }}</span>
                </div>
                <p class="mt-1 text-sm text-slate-500">Lido do catálogo do korachekout (só leitura). Validou a entrada? Melhore o funil antes de escalar.</p>
                <p v-if="!catalogoLido" class="mt-3 rounded-xl bg-red-50 p-3 text-sm font-semibold text-red-700">Não consegui ler o catálogo do korachekout neste servidor.</p>
                <template v-else-if="funil">
                    <ul class="mt-3 divide-y divide-slate-100">
                        <li v-for="e in funil.etapas" :key="e.chave" class="flex gap-3 py-2.5">
                            <span :class="e.ok ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700'" class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-sm font-black">{{ e.ok ? '✔' : '✘' }}</span>
                            <div class="min-w-0 flex-1">
                                <p class="flex flex-wrap items-baseline justify-between gap-x-2 text-sm font-black text-slate-900">
                                    <span>{{ e.rotulo }}</span>
                                    <span v-if="e.ok && e.preco !== null" class="text-slate-700">{{ dinheiro(e.preco, funil.moeda) }}</span>
                                </p>
                                <p v-if="e.ok && e.nome" class="truncate text-xs text-slate-500">{{ e.nome }}</p>
                                <ul v-if="e.itens && e.itens.length" class="mt-1 space-y-0.5 text-xs text-slate-500">
                                    <li v-for="b in e.itens" :key="b.nome" class="flex justify-between gap-2"><span class="truncate">{{ b.nome }}</span><span class="shrink-0">{{ dinheiro(b.preco, funil.moeda) }}</span></li>
                                </ul>
                                <p v-if="!e.ok" class="text-xs font-semibold text-red-700">Falta: {{ e.dica }}</p>
                            </div>
                        </li>
                    </ul>
                    <p v-if="funil.garantiaDias !== 7" class="mt-2 text-xs font-semibold text-red-700">Garantia no checkout: {{ funil.garantiaDias ?? 'não definida' }} (o vídeo usa 7 dias).</p>
                    <dl class="mt-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                        <div class="rounded-xl bg-slate-50 p-2.5"><dt class="text-xs font-bold uppercase text-slate-400">Só a entrada</dt><dd class="font-black text-slate-900">{{ dinheiro(funil.ticket.entrada, funil.moeda) }}</dd></div>
                        <div class="rounded-xl bg-slate-50 p-2.5"><dt class="text-xs font-bold uppercase text-slate-400">Upsell a 10%</dt><dd class="font-black text-slate-900">{{ dinheiro(funil.ticket.upsell10, funil.moeda) }}</dd></div>
                        <div class="rounded-xl bg-slate-50 p-2.5"><dt class="text-xs font-bold uppercase text-slate-400">Upsell a 30%</dt><dd class="font-black text-slate-900">{{ dinheiro(funil.ticket.upsell30, funil.moeda) }}</dd></div>
                        <div class="rounded-xl bg-purple-50 p-2.5"><dt class="text-xs font-bold uppercase text-purple-500">Máximo/cliente</dt><dd class="font-black text-purple-800">{{ dinheiro(funil.ticket.maximo, funil.moeda) }}</dd></div>
                    </dl>
                    <p class="mt-2 text-xs text-slate-400">Ticket médio possível por comprador, sem contar bumps nos cenários de 10% e 30% (o vídeo considera upsell de 10 a 30% muito bom). Máximo = oferta completa + todos os bumps + upsell.</p>
                </template>
            </section>
        </div>

        <!-- 3. Campanha -->
        <section class="mt-4 rounded-2xl bg-white p-4 shadow-sm ring-1 ring-slate-100 sm:p-5">
            <h2 class="text-lg font-black text-slate-900">3. Campanha de teste</h2>
            <div class="mt-3 grid grid-cols-1 gap-4 lg:grid-cols-3">
                <div>
                    <p class="text-sm font-black text-slate-900">Estrutura</p>
                    <ul class="mt-1 space-y-1 text-sm leading-6 text-slate-700">
                        <li>• Objetivo Vendas, evento <b>Compra</b>, <b>ABO</b>.</li>
                        <li>• <b>{{ campanha.conjuntos }} conjuntos × R$ {{ campanha.verbaDia }}/dia</b>, 1 criativo em cada (dor, autoridade, volume).</li>
                        <li>• Idioma "Espanhol (todos)", países da América Latina; início às 23:59.</li>
                        <li>• <b>{{ campanha.dias }} dias sem mexer</b> (verba do teste: {{ reais(campanha.verbaTotal) }}).</li>
                        <li>• <b>Corte:</b> conjunto que gastar <b>{{ reais(campanha.corteReais) }}</b> sem venda é pausado (≈ 3× o preço de entrada de {{ usd(campanha.precoEntradaUsd) }}, nunca menos de R$ 100).</li>
                        <li>• Saiu do aprendizado vendendo? Duplica 1× cada conjunto vencedor, sem mexer nos originais.</li>
                    </ul>
                </div>
                <div>
                    <p class="text-sm font-black text-slate-900">Ordem de leitura</p>
                    <ol class="mt-1 space-y-1 text-sm leading-6 text-slate-700">
                        <li v-for="([nome, desc], i) in LEITURA" :key="nome"><b>{{ i + 1 }}. {{ nome }}</b> — {{ desc }}</li>
                    </ol>
                    <p class="mt-2 text-xs text-slate-500">Olhe a média dos dias, não o dia isolado. Em aprendizado não duplica nem aumenta verba.</p>
                </div>
                <div class="rounded-2xl bg-slate-50 p-3">
                    <p class="text-sm font-black text-slate-900">O caso do vídeo <span class="text-xs font-bold text-slate-500">(caso dele, não promessa)</span></p>
                    <ul class="mt-1 space-y-1 text-sm leading-6 text-slate-700">
                        <li>• 1º dia: R$ 101 gastos e 10 vendas.</li>
                        <li>• 7 dias: cerca de R$ 600 gastos e R$ 3.210 de lucro.</li>
                        <li>• Depois: bumps, popup, upsell e downsell, e só então a escala.</li>
                    </ul>
                    <p class="mt-2 rounded-xl border-l-4 border-yellow-400 bg-white px-3 py-2 text-sm font-black text-slate-900">O lucro vem do funil, não do produto de US$ 5.</p>
                </div>
            </div>
        </section>
    </AdminLayout>
</template>
