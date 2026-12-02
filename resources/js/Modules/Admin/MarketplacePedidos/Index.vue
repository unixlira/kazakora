<script setup>
/**
 * Painel › Marketplaces › pedidos de um canal (pedido do Lira em
 * 02/12/2026). Cada linha: número na plataforma, produto, preço de venda
 * (nota), custo, pago pela plataforma, descontos da plataforma e margem de
 * contribuição; o olho abre o detalhe do pagamento. Toda a conta vem pronta
 * do servidor (PedidosDoMarketplace, a mesma do painel); aqui só se mostra.
 * Computador: tabela. Celular: cartões.
 */
import AdminLayout from '@/Shared/Layouts/AdminLayout.vue';
import CabecalhoGrupo from '@/Modules/Admin/Painel/CabecalhoGrupo.vue';
import ConfirmModal from '@/Shared/Components/ConfirmModal.vue';
import ServerPagination from '@/Shared/Components/ServerPagination.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { formatPrice, useTemaEscuro } from '@/Shared/graficos';
import { computed, ref, watch } from 'vue';

const props = defineProps({
    canal: { type: Object, required: true },
    canais: { type: Array, default: () => [] },
    filtro: { type: Object, required: true },
    pedidos: { type: Object, required: true },
    totais: { type: Object, required: true },
    conciliacao: { type: Object, required: true },
    regras: { type: Object, required: true },
});

const { channelColor } = useTemaEscuro();
const URL_BASE = computed(() => `/admin/painel/marketplaces/${props.canal.slug}`);

// ---- Filtros (na URL) ------------------------------------------------------
const PERIODOS = [
    { chave: 'mes', rotulo: 'Este mês' },
    { chave: 'mes_passado', rotulo: 'Mês passado' },
    { chave: '30dias', rotulo: 'Últimos 30 dias' },
    { chave: 'personalizado', rotulo: 'Personalizado' },
];
const de = ref(props.filtro.de);
const ate = ref(props.filtro.ate);
const busca = ref(props.filtro.busca);
const personalizado = ref(props.filtro.periodo === 'personalizado');
watch(() => props.filtro, (f) => { de.value = f.de; ate.value = f.ate; busca.value = f.busca; personalizado.value = f.periodo === 'personalizado'; });

const carregando = ref(false);
const parametros = (extra = {}) => {
    const p = { periodo: props.filtro.periodo, ...extra };
    if (p.periodo === 'personalizado') {
        p.de = p.de ?? props.filtro.de;
        p.ate = p.ate ?? props.filtro.ate;
    } else {
        delete p.de;
        delete p.ate;
    }
    const b = 'busca' in extra ? extra.busca : props.filtro.busca;
    if (b) p.busca = b; else delete p.busca;
    const c = 'cancelados' in extra ? extra.cancelados : props.filtro.cancelados;
    if (c) p.cancelados = 1; else delete p.cancelados;
    return p;
};
const visitar = (extra = {}, url = URL_BASE.value) => router.get(url, parametros(extra), {
    preserveState: true, preserveScroll: true, replace: true,
    onStart: () => { carregando.value = true; }, onFinish: () => { carregando.value = false; },
});
const escolherPeriodo = (chave) => {
    if (chave === 'personalizado') { personalizado.value = true; return; }
    personalizado.value = false;
    visitar({ periodo: chave });
};
const aplicarDatas = () => { if (de.value && ate.value) visitar({ periodo: 'personalizado', de: de.value, ate: ate.value }); };
let espera = null;
watch(busca, (v) => {
    clearTimeout(espera);
    espera = setTimeout(() => { if (v !== props.filtro.busca) visitar({ busca: v.trim() }); }, 400);
});
const periodoAtivo = (chave) => (chave === 'personalizado' ? personalizado.value : !personalizado.value && props.filtro.periodo === chave);
const hrefCanal = (slug) => `/admin/painel/marketplaces/${slug}`;
const dataCurta = (iso) => (iso ? iso.slice(0, 10).split('-').reverse().join('/') : '—');
const rotuloPeriodo = computed(() => `${dataCurta(props.filtro.de)} a ${dataCurta(props.filtro.ate)}`);

// ---- Linhas ----------------------------------------------------------------
const linhas = computed(() => props.pedidos.data ?? []);
const SITUACAO = {
    cancelado: 'Cancelado', aguardando: 'Aguardando pagamento', estornado: 'Estornado', devolvido: 'Devolvido', amostra: 'Amostra',
};
const corMargem = (v) => (v === null ? '' : v < 0 ? 'text-error' : 'text-success');
const pct = (v) => (v === null || v === undefined ? '—' : `${v.toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%`);
const dataHora = (iso) => new Intl.DateTimeFormat('pt-BR', {
    day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'America/Sao_Paulo',
}).format(new Date(iso));
const dataLonga = (iso) => new Intl.DateTimeFormat('pt-BR', {
    day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'America/Sao_Paulo',
}).format(new Date(iso));

// ---- Conciliação com o painel ---------------------------------------------
const c = computed(() => props.conciliacao);
const pontes = computed(() => [
    ...(c.value.zaio_no_painel ? [] : [{ rotulo: `Zaio (${props.regras.zaio_percentual}%) volta: o painel ainda não desconta`, valor: c.value.zaio }]),
    { rotulo: 'ADS do canal no período', valor: -c.value.ads },
    ...(c.value.flex ? [{ rotulo: 'Flex (motoboy)', valor: -c.value.flex }] : []),
    ...(c.value.bonificacoes ? [{ rotulo: 'Bônus do Flex', valor: c.value.bonificacoes }] : []),
    ...(c.value.cobrancas ? [{ rotulo: 'Cobranças e créditos sem pedido', valor: -c.value.cobrancas }] : []),
    ...(Math.abs(c.value.arredondamento) >= 0.01 ? [{ rotulo: 'Arredondamento', valor: c.value.arredondamento }] : []),
]);

// ---- Modal do olho ----------------------------------------------------------
const aberto = ref(false);
const detalhe = ref(null);
const erro = ref('');
const pedidoAberto = ref(null);
const abrir = async (p) => {
    pedidoAberto.value = p;
    detalhe.value = null;
    erro.value = '';
    aberto.value = true;
    const q = new URLSearchParams({ periodo: props.filtro.periodo, de: props.filtro.de, ate: props.filtro.ate });
    try {
        const r = await fetch(`${URL_BASE.value}/pedidos/${p.id}?${q}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!r.ok) throw new Error();
        detalhe.value = await r.json();
    } catch {
        erro.value = 'Não foi possível carregar o detalhe deste pedido.';
    }
};
const fechar = () => { aberto.value = false; };
const ORIGEM = {
    real: { rotulo: 'Valor real', classe: 'bg-success/15 text-success' },
    estimado: { rotulo: 'Estimado', classe: 'estimado-selo' },
    manual: { rotulo: 'Digitado à mão', classe: 'bg-[var(--surface-muted)] text-[var(--texto-suave)]' },
    sem_dado: { rotulo: 'Sem taxa ainda', classe: 'estimado-selo' },
};
</script>

<template>
    <Head :title="`${canal.nome} · Pedidos`" />
    <AdminLayout>
        <CabecalhoGrupo grupo="marketplaces" secao="pedidos" />

        <!-- Canais -->
        <nav class="mb-3 flex gap-2 overflow-x-auto" aria-label="Marketplace">
            <Link v-for="k in canais" :key="k.slug" :href="hrefCanal(k.slug)"
                class="inline-flex shrink-0 items-center gap-1.5 rounded-lg border px-3 py-1.5 text-sm font-semibold whitespace-nowrap"
                :class="k.slug === canal.slug ? 'border-primary bg-primary/10 text-primary' : 'border-[var(--surface-border)] hover:bg-[var(--surface-muted)]'"
                :aria-current="k.slug === canal.slug ? 'page' : undefined">
                {{ k.nome }}
            </Link>
        </nav>

        <!-- Filtros -->
        <section class="mb-4 rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] p-3 shadow-sm" aria-label="Filtros">
            <div class="flex flex-wrap items-center gap-2">
                <div class="flex flex-wrap gap-1" role="group" aria-label="Período">
                    <button v-for="p in PERIODOS" :key="p.chave" type="button"
                        class="rounded-full px-3 py-1 text-sm font-semibold"
                        :class="periodoAtivo(p.chave) ? 'bg-primary text-white' : 'bg-[var(--surface-muted)] text-[var(--texto-suave)] hover:text-[var(--surface-foreground)]'"
                        :aria-pressed="periodoAtivo(p.chave)" @click="escolherPeriodo(p.chave)">{{ p.rotulo }}</button>
                </div>
                <form v-if="personalizado" class="flex flex-wrap items-center gap-2" @submit.prevent="aplicarDatas">
                    <label class="text-xs text-[var(--texto-suave)]">De <input v-model="de" type="date" :max="filtro.hoje" class="campo ml-1"></label>
                    <label class="text-xs text-[var(--texto-suave)]">Até <input v-model="ate" type="date" :max="filtro.hoje" class="campo ml-1"></label>
                    <button type="submit" class="rounded-lg bg-primary px-3 py-1.5 text-sm font-semibold text-white">Aplicar</button>
                </form>
                <div class="ml-auto flex w-full flex-wrap items-center gap-3 sm:w-auto">
                    <label class="relative w-full sm:w-64">
                        <span class="sr-only">Buscar por número do pedido ou produto</span>
                        <i class="fas fa-magnifying-glass pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-xs text-[var(--texto-suave)]" aria-hidden="true"></i>
                        <input v-model="busca" type="search" placeholder="Nº do pedido ou produto" class="campo w-full pl-8">
                    </label>
                    <label class="inline-flex items-center gap-2 text-sm">
                        <input type="checkbox" :checked="filtro.cancelados" class="rounded" @change="visitar({ cancelados: $event.target.checked })">
                        Incluir cancelados
                    </label>
                </div>
            </div>
            <p class="mt-2 text-xs text-[var(--texto-suave)]">{{ rotuloPeriodo }} · pedidos criados no período, pela data da venda.</p>
        </section>

        <div :class="{ 'opacity-60 transition-opacity': carregando }">
            <!-- Totais -->
            <section class="mb-4 grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6" aria-label="Totais do período">
                <div class="cartao"><p class="rotulo">Pedidos</p><p class="valor">{{ totais.pedidos }}</p></div>
                <div class="cartao"><p class="rotulo">Preço de venda</p><p class="valor">{{ formatPrice(totais.preco_venda) }}</p></div>
                <div class="cartao"><p class="rotulo">Custo</p><p class="valor">{{ formatPrice(totais.custo) }}</p></div>
                <div class="cartao"><p class="rotulo">Pago pela plataforma</p><p class="valor">{{ formatPrice(totais.repasse) }}</p></div>
                <div class="cartao"><p class="rotulo">Descontos da plataforma</p><p class="valor">{{ formatPrice(totais.descontos) }}</p></div>
                <div class="cartao">
                    <p class="rotulo">Margem de contribuição</p>
                    <p class="valor" :class="corMargem(totais.margem)">{{ formatPrice(totais.margem) }}</p>
                    <p class="text-[11px] text-[var(--texto-suave)]">{{ pct(totais.margem_pct) }} do preço de venda</p>
                </div>
            </section>

            <!-- Ponte com o card do canal no painel -->
            <details class="mb-4 rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] p-3 text-sm shadow-sm">
                <summary class="cursor-pointer font-semibold">
                    Como chega ao lucro de {{ canal.nome }} no painel: <span :class="corMargem(c.lucro_painel)">{{ formatPrice(c.lucro_painel) }}</span>
                </summary>
                <dl class="mt-2 max-w-xl space-y-1 tabular-nums">
                    <div class="flex justify-between gap-3"><dt>Soma da margem dos pedidos</dt><dd>{{ formatPrice(c.soma_pedidos) }}</dd></div>
                    <div v-for="p in pontes" :key="p.rotulo" class="flex justify-between gap-3 text-[var(--texto-suave)]"><dt>{{ p.rotulo }}</dt><dd>{{ formatPrice(p.valor) }}</dd></div>
                    <div class="flex justify-between gap-3 border-t border-[var(--surface-border)] pt-1 font-bold"><dt>= Lucro do canal no painel</dt><dd>{{ formatPrice(c.lucro_painel) }}</dd></div>
                </dl>
                <p class="mt-2 text-xs text-[var(--texto-suave)]">ADS, Flex e cobranças sem pedido são do canal inteiro e não entram em um pedido só. A soma das linhas pode diferir em centavos dos totais (cada linha é arredondada).</p>
            </details>

            <section class="rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] shadow-sm" :aria-label="`Pedidos ${canal.nome}`">
                <p v-if="!linhas.length" class="p-8 text-center text-sm text-[var(--texto-suave)]">Nenhum pedido {{ canal.nome }} neste período.</p>

                <!-- Computador: tabela -->
                <div v-if="linhas.length" class="hidden overflow-x-auto lg:block">
                    <table class="w-full text-sm tabular-nums">
                        <caption class="sr-only">Pedidos {{ canal.nome }} com o pagamento da plataforma e a margem de cada um</caption>
                        <thead>
                            <tr class="border-b border-[var(--surface-border)] text-[11px] text-[var(--texto-suave)]">
                                <th scope="col" class="px-3 py-2 text-left font-semibold">Nº do pedido</th>
                                <th scope="col" class="px-3 py-2 text-left font-semibold">Produto</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Preço de venda</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Custo</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Pago pela plataforma</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Descontos da plataforma</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Margem de contribuição</th>
                                <th scope="col" class="px-3 py-2 text-center font-semibold">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in linhas" :key="p.id" class="border-b border-[var(--surface-muted)]" :class="{ 'text-[var(--texto-suave)]': !p.efetiva }">
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <Link :href="`/admin/pedidos/${p.id}`" class="font-semibold hover:text-primary hover:underline">{{ p.numero }}</Link>
                                    <span class="block text-[11px] text-[var(--texto-suave)]">{{ dataHora(p.criado_em) }}</span>
                                    <span v-if="!p.efetiva" class="mt-0.5 inline-block rounded-full bg-[var(--surface-muted)] px-2 text-[10px] font-semibold">{{ SITUACAO[p.situacao] ?? p.situacao }}</span>
                                </td>
                                <td class="max-w-[22rem] px-3 py-2">
                                    <span class="line-clamp-2" :title="p.produto">{{ p.produto }}</span>
                                    <span v-if="p.mais_itens" class="text-[11px] font-semibold text-[var(--texto-suave)]">+{{ p.mais_itens }} {{ p.mais_itens === 1 ? 'item' : 'itens' }}</span>
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">
                                    {{ formatPrice(p.preco_venda) }}
                                    <span v-if="p.preco_sem_nota" class="estimado block text-[10px] font-semibold" title="Pedido sem nota fiscal autorizada: valor da venda">sem nota</span>
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">
                                    <template v-if="p.efetiva">{{ formatPrice(p.custo) }}<span v-if="p.sem_custo" class="block text-[10px] font-semibold text-error">sem custo</span></template>
                                    <template v-else>—</template>
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">
                                    <template v-if="p.efetiva">{{ formatPrice(p.repasse) }}<span v-if="p.repasse_estimado" class="estimado block text-[10px] font-semibold">estimado</span></template>
                                    <template v-else>—</template>
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">{{ p.efetiva ? formatPrice(p.descontos) : '—' }}</td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">
                                    <template v-if="p.efetiva">
                                        <span class="font-semibold" :class="corMargem(p.margem)">{{ formatPrice(p.margem) }}</span>
                                        <span class="block text-[11px] text-[var(--texto-suave)]">{{ pct(p.margem_pct) }}</span>
                                    </template>
                                    <template v-else>—</template>
                                </td>
                                <td class="px-3 py-2 text-center">
                                    <button type="button" class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-[var(--surface-border)] hover:bg-[var(--surface-muted)] focus-visible:ring-2 focus-visible:ring-primary"
                                        aria-label="Ver detalhes do pagamento" :title="`Ver detalhes do pagamento do pedido ${p.numero}`" @click="abrir(p)">
                                        <i class="fas fa-eye" aria-hidden="true"></i>
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Celular: cartões -->
                <ul v-if="linhas.length" class="divide-y divide-[var(--surface-muted)] lg:hidden">
                    <li v-for="p in linhas" :key="p.id" class="p-3" :class="{ 'text-[var(--texto-suave)]': !p.efetiva }">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <Link :href="`/admin/pedidos/${p.id}`" class="text-sm font-semibold break-all hover:underline">{{ p.numero }}</Link>
                                <p class="text-[11px] text-[var(--texto-suave)]">{{ dataHora(p.criado_em) }}<template v-if="!p.efetiva"> · {{ SITUACAO[p.situacao] ?? p.situacao }}</template></p>
                                <p class="mt-1 line-clamp-2 text-sm">{{ p.produto }}<span v-if="p.mais_itens" class="text-[11px] font-semibold text-[var(--texto-suave)]"> +{{ p.mais_itens }}</span></p>
                            </div>
                            <button type="button" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-[var(--surface-border)] hover:bg-[var(--surface-muted)]"
                                aria-label="Ver detalhes do pagamento" @click="abrir(p)">
                                <i class="fas fa-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                        <dl class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs tabular-nums">
                            <dt class="text-[var(--texto-suave)]">Preço de venda</dt><dd class="text-right">{{ formatPrice(p.preco_venda) }}<span v-if="p.preco_sem_nota" class="estimado"> (sem nota)</span></dd>
                            <template v-if="p.efetiva">
                                <dt class="text-[var(--texto-suave)]">Custo</dt><dd class="text-right">{{ formatPrice(p.custo) }}</dd>
                                <dt class="text-[var(--texto-suave)]">Pago pela plataforma</dt><dd class="text-right">{{ formatPrice(p.repasse) }}<span v-if="p.repasse_estimado" class="estimado"> (estimado)</span></dd>
                                <dt class="text-[var(--texto-suave)]">Descontos da plataforma</dt><dd class="text-right">{{ formatPrice(p.descontos) }}</dd>
                                <dt class="font-semibold">Margem</dt><dd class="text-right font-semibold" :class="corMargem(p.margem)">{{ formatPrice(p.margem) }} · {{ pct(p.margem_pct) }}</dd>
                            </template>
                        </dl>
                    </li>
                </ul>

                <ServerPagination :paginator="pedidos" embedded />
            </section>

            <p class="mt-3 text-xs text-[var(--texto-suave)]">
                Preço de venda = valor da nota fiscal (sem nota, o valor da venda). Pago pela plataforma = o que {{ canal.nome }} repassa à loja.
                Descontos da plataforma = preço de venda − pago. Margem de contribuição = pago − custo dos produtos − frete pago pela loja − imposto ({{ regras.aliquota }}% da nota)
                <template v-if="canal.zaio">− Zaio ({{ regras.zaio_percentual }}% do preço de venda)</template> − insumo (rateio da tela Insumos).
                <template v-if="canal.zaio && !regras.zaio_no_painel"> O painel ainda não desconta a Zaio: por isso a margem aqui fica {{ regras.zaio_percentual }}% menor que a do painel.</template>
                Cancelados, devolvidos e estornados não entram nos totais.
            </p>
        </div>

        <!-- Modal do olho -->
        <ConfirmModal :open="aberto" :title="pedidoAberto ? `Pagamento do pedido ${pedidoAberto.numero}` : 'Pagamento do pedido'" width="max-w-xl" detalhe @close="fechar">
            <p v-if="erro" class="text-sm text-error" role="alert">{{ erro }}</p>
            <p v-else-if="!detalhe" class="py-6 text-center text-sm text-[var(--texto-suave)]" role="status"><i class="fas fa-spinner fa-spin mr-1" aria-hidden="true"></i> Carregando…</p>
            <div v-else class="space-y-4 text-sm">
                <div class="flex flex-wrap items-center gap-2 text-xs">
                    <span class="inline-flex items-center gap-1 rounded-full border border-[var(--surface-border)] px-2 py-0.5 font-semibold">
                        <i class="inline-block h-2 w-2 rounded-full" :style="{ background: channelColor(detalhe.pedido.canal) }" aria-hidden="true"></i>{{ detalhe.pedido.canal_nome }}
                    </span>
                    <span class="rounded-full px-2 py-0.5 font-semibold" :class="ORIGEM[detalhe.origem.origem].classe">{{ ORIGEM[detalhe.origem.origem].rotulo }}</span>
                    <span v-if="!detalhe.pedido.efetiva" class="rounded-full bg-[var(--surface-muted)] px-2 py-0.5 font-semibold">{{ SITUACAO[detalhe.pedido.situacao] ?? detalhe.pedido.situacao }}</span>
                </div>
                <dl class="grid grid-cols-2 gap-x-3 gap-y-1 text-xs">
                    <dt class="text-[var(--texto-suave)]">Venda</dt><dd>{{ dataLonga(detalhe.pedido.criado_em) }}</dd>
                    <dt class="text-[var(--texto-suave)]">Liquidação</dt><dd>{{ detalhe.pedido.liquidado_em ? dataCurta(detalhe.pedido.liquidado_em) : 'a plataforma não informa' }}</dd>
                    <dt class="text-[var(--texto-suave)]">Situação</dt><dd>{{ detalhe.pedido.status }}</dd>
                    <dt class="text-[var(--texto-suave)]">Pedido no sistema</dt><dd><Link :href="detalhe.pedido.link" class="text-primary hover:underline">#{{ detalhe.pedido.id }}</Link></dd>
                </dl>
                <p class="text-xs text-[var(--texto-suave)]">{{ detalhe.origem.texto }}</p>

                <div v-if="detalhe.cascata.length">
                    <h3 class="mb-1 font-semibold">Do preço de venda ao lucro líquido</h3>
                    <table class="w-full tabular-nums">
                        <caption class="sr-only">Cascata do pagamento do pedido</caption>
                        <tbody>
                            <tr v-for="(l, i) in detalhe.cascata" :key="i"
                                :class="{
                                    'border-t border-[var(--surface-border)] font-semibold': l.tipo === 'subtotal' || l.tipo === 'resultado',
                                    'text-base': l.tipo === 'resultado',
                                }">
                                <th scope="row" class="py-1 pr-3 text-left font-normal" :class="{ 'pl-3': l.tipo === 'desconto', 'font-semibold': ['base', 'subtotal', 'resultado'].includes(l.tipo) }">
                                    <span v-if="l.tipo === 'subtotal' || l.tipo === 'resultado'" aria-hidden="true">= </span>{{ l.rotulo }}
                                    <span v-if="l.nota" class="block text-[11px] font-normal text-[var(--texto-suave)]">{{ l.nota }}</span>
                                </th>
                                <td class="py-1 text-right whitespace-nowrap" :class="l.tipo === 'resultado' ? corMargem(l.valor) : ''">{{ formatPrice(l.valor) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-else class="text-xs text-[var(--texto-suave)]">Este pedido não é venda (cancelado, devolvido ou estornado) e não entra na conta.</p>

                <div v-if="detalhe.informativo.length" class="rounded-lg bg-[var(--surface-muted)] p-2 text-xs">
                    <p class="font-semibold">Só para informação (não sai do repasse da loja)</p>
                    <p v-for="i in detalhe.informativo" :key="i.rotulo" class="flex justify-between gap-3"><span>{{ i.rotulo }}</span><span>{{ formatPrice(i.valor) }}</span></p>
                </div>

                <div>
                    <h3 class="mb-1 font-semibold">Itens do pedido</h3>
                    <table class="w-full text-xs tabular-nums">
                        <thead>
                            <tr class="text-[var(--texto-suave)]">
                                <th scope="col" class="py-1 text-left font-semibold">Produto</th>
                                <th scope="col" class="py-1 text-right font-semibold">Qtd</th>
                                <th scope="col" class="py-1 text-right font-semibold">Custo unit.</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="(it, i) in detalhe.itens" :key="i" class="border-t border-[var(--surface-muted)]">
                                <td class="py-1 pr-2">{{ it.nome }}</td>
                                <td class="py-1 text-right">{{ it.quantidade }}</td>
                                <td class="py-1 text-right whitespace-nowrap">{{ it.custo_unitario === null ? 'sem custo' : formatPrice(it.custo_unitario) }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <template #actions>
                <button type="button" class="rounded-lg border border-[var(--surface-border)] px-4 py-2 text-sm font-medium hover:bg-[var(--surface-muted)]" @click="fechar">Fechar</button>
            </template>
        </ConfirmModal>
    </AdminLayout>
</template>

<style scoped>
.cartao { border-radius: 0.75rem; border: 1px solid var(--surface-border); background: var(--surface); padding: 0.75rem; box-shadow: 0 1px 2px rgb(0 0 0 / 0.05); }
.rotulo { font-size: 11px; color: var(--texto-suave); }
.valor { font-size: 1.125rem; font-weight: 700; font-variant-numeric: tabular-nums; }
.campo { border-radius: 0.5rem; border: 1px solid var(--surface-border); background: var(--surface); padding: 0.375rem 0.5rem; font-size: 0.875rem; color: var(--surface-foreground); }
.estimado { color: #b45309; }
:global(.dark) .estimado { color: #fbbf24; }
.estimado-selo { background: rgb(245 158 11 / 0.15); color: #b45309; }
:global(.dark) .estimado-selo { color: #fbbf24; }
</style>
