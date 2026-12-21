<script setup>
import AdminLayout from '@/Shared/Layouts/AdminLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    ofertas: { type: Array, default: () => [] },
    radar: { type: String, default: 'low-ticket-latam' },
    radares: { type: Array, default: () => [] },
    formatos: { type: Object, default: () => ({}) },
    destinos: { type: Object, default: () => ({}) },
    latam: { type: Array, default: () => [] },
    coletadoEm: { type: String, default: null },
    totalEscolhidos: { type: Number, default: 0 },
});

const lowTicket = computed(() => props.radar === 'low-ticket-latam');

const clonando = ref(null);
const clonar = (o) => {
    clonando.value = o.id;
    router.post(`/admin/pdf-oportunidades/${o.id}/clonar`, {}, { preserveScroll: true, onFinish: () => { clonando.value = null; } });
};

const TODOS = 'Todos';
const IDIOMAS = { es: 'Espanhol', en: 'Inglês', pt: 'Português', fr: 'Francês', de: 'Alemão', it: 'Italiano', ro: 'Romeno' };
const nomeIdioma = (codigo) => IDIOMAS[codigo] ?? (codigo || '—');
const FAIXAS = { ate5: 'Até US$ 5', '5a10': 'US$ 5 a 10', '10a30': 'US$ 10 a 30', acima30: 'Acima de US$ 30', sem: 'Preço não visível' };

const nicho = ref(TODOS);
const regiao = ref(TODOS);
const idioma = ref(TODOS);
const faixa = ref(TODOS);
const formato = ref(TODOS);
const destino = ref(TODOS);
const mostrarNaoCopiar = ref(false);

const ordenado = (lista) => [TODOS, ...[...new Set(lista.filter(Boolean))].sort((a, b) => a.localeCompare(b, 'pt-BR'))];
const nichos = computed(() => ordenado(props.ofertas.map((o) => o.nicho)));
const paises = computed(() => [...new Set(props.ofertas.flatMap((o) => o.paises ?? []))].sort());
const idiomas = computed(() => ordenado(props.ofertas.map((o) => o.idioma)));
const formatosUsados = computed(() => Object.entries(props.formatos).filter(([k]) => props.ofertas.some((o) => o.formato === k)));
const destinosUsados = computed(() => Object.entries(props.destinos).filter(([k]) => props.ofertas.some((o) => o.destino === k)));
const totalNaoCopiar = computed(() => props.ofertas.filter((o) => o.naoCopiar).length);

const naRegiao = (o) => {
    if (regiao.value === TODOS) return true;
    const lista = o.paises ?? [];
    if (regiao.value === 'LATAM') return lista.length === 0 || lista.some((p) => props.latam.includes(p));
    return lista.includes(regiao.value);
};

const filtradas = computed(() => props.ofertas.filter((o) => (nicho.value === TODOS || o.nicho === nicho.value)
    && naRegiao(o)
    && (idioma.value === TODOS || o.idioma === idioma.value)
    && (faixa.value === TODOS || (o.faixaPreco ?? 'sem') === faixa.value)
    && (formato.value === TODOS || o.formato === formato.value)
    && (destino.value === TODOS || o.destino === destino.value)
    && (mostrarNaoCopiar.value || !o.naoCopiar)));

const dinheiro = (valor, moeda) => `${moeda ?? ''} ${Number(valor).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`.trim();
const preco = (o) => {
    if (o.precoUsd !== null && o.precoUsd !== undefined) return dinheiro(o.precoUsd, 'US$');
    return o.preco === null || o.preco === undefined ? null : dinheiro(o.preco, o.moeda);
};
const pontos = (o) => Number(o.pontuacao).toLocaleString('pt-BR', { maximumFractionDigits: 1 });
const dataColeta = computed(() => (props.coletadoEm ? new Date(props.coletadoEm).toLocaleDateString('pt-BR') : null));
const resumoPaises = (lista) => (lista.length > 4 ? `${lista.slice(0, 4).join(' · ')} +${lista.length - 4}` : lista.join(' · '));
const trocarRadar = (chave) => router.get('/admin/pdf-oportunidades', { radar: chave }, { preserveScroll: false });
const verComoCalcula = ref(false);
</script>

<template>
    <Head title="Oportunidades de infoproduto" />
    <AdminLayout>
        <section class="rounded-3xl bg-[#17110d] px-5 py-6 text-white shadow-xl sm:px-8">
            <p class="text-xs font-bold uppercase tracking-[0.2em] text-purple-200">Biblioteca de Anúncios da Meta</p>
            <h1 class="mt-2 text-2xl font-black sm:text-3xl">{{ lowTicket ? 'Low ticket na América Latina' : 'Oportunidades em PDF' }}</h1>
            <p v-if="lowTicket" class="mt-2 max-w-3xl text-sm leading-6 text-purple-50/80">
                Infoprodutos baratos (US$ 1 a 30) em espanhol que já estão vendendo na América Latina: o tipo de oferta do Z-MAN e da Agencia 3IA.
                A Biblioteca não mostra vendas. O sinal de que a oferta se paga é o anunciante duplicar o mesmo criativo e deixar no ar.
            </p>
            <p v-else class="mt-2 max-w-3xl text-sm leading-6 text-purple-50/80">
                As ofertas de infoproduto em PDF (ebook, guia, planner, apostila) com mais anúncios ativos e há mais tempo no ar.
                A Biblioteca não mostra vendas: anúncio que roda há 30+ dias com muitas variações é sinal de que se paga.
            </p>
            <p v-if="dataColeta" class="mt-3 text-xs font-semibold text-purple-100/70">Coleta de {{ dataColeta }} · {{ ofertas.length }} ofertas</p>
        </section>

        <nav class="mt-4 flex flex-wrap gap-2" aria-label="Listas">
            <button v-for="r in radares" :key="r.chave" type="button" @click="trocarRadar(r.chave)"
                :class="r.chave === radar ? 'bg-purple-700 text-white' : 'bg-white text-slate-700 ring-1 ring-slate-200 hover:ring-purple-300'"
                class="rounded-xl px-4 py-2 text-sm font-black">
                {{ r.nome }} <span class="ml-1 rounded-full bg-black/10 px-2 text-xs">{{ r.total }}</span>
            </button>
            <Link href="/admin/pdf-oportunidades/montar-oferta" class="rounded-xl bg-white px-4 py-2 text-sm font-black text-slate-700 ring-1 ring-slate-200 hover:ring-purple-300">
                <i class="fas fa-list-check"></i> Montar oferta
            </Link>
            <Link href="/admin/pdf-oportunidades/escolhidos"
                class="ml-auto flex items-center justify-center gap-2 rounded-xl bg-slate-900 px-4 py-2 text-sm font-black text-white shadow-sm hover:bg-purple-800">
                <i class="fas fa-star"></i> Escolhidos
                <span class="rounded-full bg-white/20 px-2 text-xs">{{ totalEscolhidos }}</span>
            </Link>
        </nav>

        <section v-if="lowTicket" class="mt-3 rounded-2xl bg-white p-4 text-sm text-slate-600 shadow-sm ring-1 ring-slate-100">
            <button type="button" class="flex w-full items-center justify-between text-left font-black text-slate-900" @click="verComoCalcula = !verComoCalcula">
                Como a pontuação é feita
                <i :class="verComoCalcula ? 'fas fa-chevron-up' : 'fas fa-chevron-down'" class="text-slate-400"></i>
            </button>
            <div v-if="verComoCalcula" class="mt-2 space-y-1 leading-6">
                <p><b>Pontos = 3 × log2(1 + versões) + 2 × log2(1 + dias no ar) + bônus de impressões + 2 × log2(anunciantes)</b>, a mesma régua do relatório dos criativos do Z-MAN.</p>
                <p><b>Versões:</b> quantas vezes o anunciante duplicou o criativo (soma de "N anúncios usam este criativo"). Duplicar é sinal de venda.</p>
                <p><b>Dias no ar:</b> do anúncio mais antigo ainda ativo (conta até 365).</p>
                <p><b>Bônus de impressões:</b> +3 se algum anúncio ficou entre os 5 primeiros numa busca ordenada por impressões; +1,5 entre o 6º e o 15º.</p>
                <p><b>Anunciantes:</b> mais de uma página vendendo a mesma oferta (2 páginas = +2; 4 = +4).</p>
                <p>Oferta de conteúdo sexual, de remédio/cura ou de dinheiro fácil fica marcada <b class="text-red-700">Não copiar</b>, vai para o fim e não pode ser clonada.</p>
            </div>
        </section>

        <section class="mt-3 grid grid-cols-2 items-end gap-2 sm:grid-cols-3 lg:grid-cols-6">
            <label class="text-xs font-bold uppercase tracking-wide text-slate-500">Região
                <select v-model="regiao" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold normal-case text-slate-700">
                    <option :value="TODOS">{{ TODOS }}</option>
                    <option value="LATAM">América Latina</option>
                    <option v-for="p in paises" :key="p" :value="p">{{ p }}</option>
                </select>
            </label>
            <label class="text-xs font-bold uppercase tracking-wide text-slate-500">Idioma
                <select v-model="idioma" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold normal-case text-slate-700">
                    <option v-for="i in idiomas" :key="i" :value="i">{{ i === TODOS ? TODOS : nomeIdioma(i) }}</option>
                </select>
            </label>
            <label class="text-xs font-bold uppercase tracking-wide text-slate-500">Preço
                <select v-model="faixa" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold normal-case text-slate-700">
                    <option :value="TODOS">{{ TODOS }}</option>
                    <option v-for="(nome, k) in FAIXAS" :key="k" :value="k">{{ nome }}</option>
                </select>
            </label>
            <label class="text-xs font-bold uppercase tracking-wide text-slate-500">Nicho
                <select v-model="nicho" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold normal-case text-slate-700">
                    <option v-for="n in nichos" :key="n" :value="n">{{ n }}</option>
                </select>
            </label>
            <label class="text-xs font-bold uppercase tracking-wide text-slate-500">Criativo
                <select v-model="formato" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold normal-case text-slate-700">
                    <option :value="TODOS">{{ TODOS }}</option>
                    <option v-for="[k, nome] in formatosUsados" :key="k" :value="k">{{ nome }}</option>
                </select>
            </label>
            <label class="text-xs font-bold uppercase tracking-wide text-slate-500">Destino
                <select v-model="destino" class="mt-1 w-full rounded-xl border border-slate-200 bg-white px-3 py-2 text-sm font-semibold normal-case text-slate-700">
                    <option :value="TODOS">{{ TODOS }}</option>
                    <option v-for="[k, nome] in destinosUsados" :key="k" :value="k">{{ nome }}</option>
                </select>
            </label>
        </section>
        <label v-if="totalNaoCopiar" class="mt-2 inline-flex min-h-[44px] items-center gap-2 text-sm font-semibold text-slate-600">
            <input v-model="mostrarNaoCopiar" type="checkbox" class="h-5 w-5 rounded border-slate-300" />
            Mostrar as {{ totalNaoCopiar }} marcadas "não copiar"
        </label>

        <p v-if="!ofertas.length" class="mt-6 rounded-2xl bg-white p-6 text-sm text-slate-500 shadow">
            Nenhuma oferta importada ainda. Rode <code class="font-mono">php artisan pdf-oportunidades:importar caminho/ofertas.json</code>.
        </p>
        <p v-else-if="!filtradas.length" class="mt-6 rounded-2xl bg-white p-6 text-sm text-slate-500 shadow">Nenhuma oferta com esses filtros.</p>

        <section class="mt-3 grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-3">
            <article v-for="o in filtradas" :key="o.id"
                :class="o.naoCopiar ? 'opacity-70 ring-red-200' : 'ring-slate-100 hover:ring-purple-300'"
                class="flex flex-col rounded-2xl bg-white p-3 shadow-sm ring-1 transition">
                <Link :href="`/admin/pdf-oportunidades/${o.id}`" class="flex flex-1 gap-3">
                    <div class="relative h-28 w-20 shrink-0 overflow-hidden rounded-xl bg-slate-100">
                        <img v-if="o.miniatura" :src="o.miniatura" alt="" loading="lazy" class="h-full w-full object-cover" />
                        <i v-else class="fas fa-file-pdf absolute inset-0 m-auto h-6 w-6 text-2xl text-slate-300"></i>
                        <span class="absolute left-1 top-1 rounded-md bg-black/70 px-1.5 text-xs font-black text-white">#{{ o.posicao ?? '—' }}</span>
                    </div>
                    <div class="min-w-0 flex-1">
                        <p v-if="o.naoCopiar" class="mb-1 inline-block rounded-md bg-red-50 px-2 py-0.5 text-xs font-black uppercase text-red-700">Não copiar · {{ o.naoCopiar }}</p>
                        <p class="line-clamp-2 text-sm font-black leading-5 text-slate-900">{{ o.nome }}</p>
                        <p class="mt-0.5 truncate text-xs font-bold uppercase tracking-wide text-purple-700">{{ o.nicho || 'Sem nicho' }} · {{ nomeIdioma(o.idioma) }}</p>
                        <p class="mt-0.5 truncate text-xs text-slate-500">{{ o.anunciante }}<span v-if="(o.paises ?? []).length"> · {{ resumoPaises(o.paises) }}</span></p>
                        <div class="mt-2 flex flex-wrap gap-1.5 text-xs font-bold">
                            <span v-if="lowTicket" class="rounded-full bg-purple-50 px-2 py-0.5 text-purple-800">{{ pontos(o) }} pts</span>
                            <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-emerald-700">{{ o.anunciosAtivos }} {{ lowTicket ? 'versões' : 'anúncios' }}</span>
                            <span class="rounded-full bg-amber-50 px-2 py-0.5 text-amber-700">{{ o.diasRodando }} dias</span>
                            <span v-if="o.anunciantes > 1" class="rounded-full bg-sky-50 px-2 py-0.5 text-sky-700">{{ o.anunciantes }} anunciantes</span>
                            <span v-if="preco(o)" class="rounded-full bg-slate-900 px-2 py-0.5 text-white">{{ preco(o) }}</span>
                            <span v-if="o.formatoNome" class="rounded-full bg-slate-100 px-2 py-0.5 text-slate-700">{{ o.formatoNome }}</span>
                            <span v-if="o.destinoNome" class="rounded-full bg-slate-100 px-2 py-0.5 text-slate-700">→ {{ o.destinoNome }}</span>
                            <span v-if="o.concorrenteZman" class="rounded-full bg-yellow-100 px-2 py-0.5 text-yellow-800">Concorrente do Z-MAN</span>
                        </div>
                    </div>
                </Link>
                <div class="mt-3 flex flex-wrap justify-end gap-2">
                    <Link v-if="lowTicket && !o.naoCopiar" :href="`/admin/pdf-oportunidades/montar-oferta?oferta=${o.id}`"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-purple-50 px-3 py-1.5 text-xs font-black text-purple-800 hover:bg-purple-100">
                        <i class="fas fa-list-check"></i> Montar oferta a partir desta
                    </Link>
                    <Link v-if="o.escolhidoId" :href="`/admin/pdf-oportunidades/escolhidos/${o.escolhidoId}`"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-emerald-50 px-3 py-1.5 text-xs font-black text-emerald-700">
                        <i class="fas fa-check"></i> Clonado · ver
                    </Link>
                    <span v-else-if="o.naoCopiar" class="rounded-xl bg-red-50 px-3 py-1.5 text-xs font-black text-red-700">Só para estudo</span>
                    <button v-else type="button" :disabled="clonando === o.id" @click="clonar(o)"
                        class="inline-flex items-center gap-1.5 rounded-xl bg-slate-900 px-3 py-1.5 text-xs font-black text-white hover:bg-purple-700 disabled:opacity-60">
                        <i :class="clonando === o.id ? 'fas fa-spinner fa-spin' : 'fas fa-clone'"></i> {{ clonando === o.id ? 'Clonando…' : 'Clonar' }}
                    </button>
                </div>
            </article>
        </section>
    </AdminLayout>
</template>
