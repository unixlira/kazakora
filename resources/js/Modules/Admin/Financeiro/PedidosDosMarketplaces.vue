<script setup>
/**
 * Dashboard financeiro › Pedidos por marketplace (pedido do Lira em
 * 03/12/2026): a lista de pedidos do mês fica no próprio dashboard, uma aba
 * por canal, com o ID da venda na plataforma, o pedido no sistema, preço de
 * venda (nota), custo, pago pela plataforma, descontos, margem e a coluna
 * Ações com o olho (detalhe do pagamento). A conta vem pronta do servidor
 * (PedidosDoMarketplace, a mesma da tela /admin/painel/marketplaces/{canal}).
 */
import ModalPagamento from '@/Modules/Admin/MarketplacePedidos/ModalPagamento.vue';
import { Link } from '@inertiajs/vue3';
import { formatPrice } from '@/Shared/graficos';
import { computed, onMounted, ref, watch } from 'vue';

const CANAIS = [
    { slug: 'shopee', nome: 'Shopee' },
    { slug: 'mercado-livre', nome: 'Mercado Livre' },
    { slug: 'tiktok-shop', nome: 'TikTok Shop' },
    { slug: 'amazon', nome: 'Amazon' },
    { slug: 'shein', nome: 'Shein' },
];

const PERIODOS = [
    { chave: 'mes', rotulo: 'Este mês' },
    { chave: 'mes_passado', rotulo: 'Mês passado' },
    { chave: '30dias', rotulo: 'Últimos 30 dias' },
];
const periodo = ref('mes');
const canal = ref('shopee');
const busca = ref('');
const pagina = ref(1);
const dados = ref(null);
const carregando = ref(false);
const erro = ref('');

const hoje = new Date();
const iso = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
const filtro = computed(() => {
    if (dados.value?.busca_ampliada) {
        const de = new Date(hoje); de.setDate(de.getDate() - 365);
        return { periodo: 'personalizado', de: iso(de), ate: iso(hoje) };
    }
    if (periodo.value === 'mes_passado') {
        return { periodo: 'mes_passado', de: iso(new Date(hoje.getFullYear(), hoje.getMonth() - 1, 1)), ate: iso(new Date(hoje.getFullYear(), hoje.getMonth(), 0)) };
    }
    if (periodo.value === '30dias') {
        const de = new Date(hoje); de.setDate(de.getDate() - 29);
        return { periodo: '30dias', de: iso(de), ate: iso(hoje) };
    }
    return { periodo: 'mes', de: iso(new Date(hoje.getFullYear(), hoje.getMonth(), 1)), ate: iso(hoje) };
});

let pedidoAtual = 0;
const carregar = async () => {
    const minha = ++pedidoAtual;
    carregando.value = true;
    erro.value = '';
    const q = new URLSearchParams({ periodo: periodo.value, page: String(pagina.value) });
    if (busca.value.trim()) q.set('busca', busca.value.trim());
    try {
        const r = await fetch(`/admin/painel/marketplaces/${canal.value}?${q}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!r.ok) throw new Error();
        const json = await r.json();
        if (minha === pedidoAtual) dados.value = json;
    } catch {
        if (minha === pedidoAtual) erro.value = 'Não foi possível carregar os pedidos.';
    } finally {
        if (minha === pedidoAtual) carregando.value = false;
    }
};
onMounted(carregar);

const escolherPeriodo = (chave) => { periodo.value = chave; pagina.value = 1; carregar(); };
const escolherCanal = (slug) => { canal.value = slug; pagina.value = 1; carregar(); };
let espera = null;
watch(busca, () => { clearTimeout(espera); espera = setTimeout(() => { pagina.value = 1; carregar(); }, 400); });
const irPara = (n) => { pagina.value = n; carregar(); };

const linhas = computed(() => dados.value?.pedidos?.data ?? []);
const pag = computed(() => dados.value?.pedidos ?? null);
const totais = computed(() => dados.value?.totais ?? null);
const nomeCanal = computed(() => CANAIS.find((c) => c.slug === canal.value)?.nome ?? '');

const SITUACAO = { cancelado: 'Cancelado', aguardando: 'Aguardando pagamento', estornado: 'Estornado', devolvido: 'Devolvido', amostra: 'Amostra' };
const corMargem = (v) => (v === null || v === undefined ? '' : v < 0 ? 'text-error' : 'text-success');
const pct = (v) => (v === null || v === undefined ? '—' : `${v.toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 })}%`);
const dataHora = (s) => new Intl.DateTimeFormat('pt-BR', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit', timeZone: 'America/Sao_Paulo' }).format(new Date(s));

const aberto = ref(false);
const pedidoAberto = ref(null);
const abrir = (p) => { pedidoAberto.value = p; aberto.value = true; };
</script>

<template>
    <section class="mb-8" aria-labelledby="titulo-pedidos-mkt">
        <div class="mb-3 flex flex-wrap items-end justify-between gap-2">
            <div>
                <h2 id="titulo-pedidos-mkt" class="text-xl font-bold">Pedidos por marketplace</h2>
                <p class="text-sm text-slate-500 dark:text-slate-400">Cada venda com o ID da plataforma. O olho abre o pagamento da plataforma para a loja até o lucro líquido.</p>
            </div>
            <Link :href="`/admin/painel/marketplaces/${canal}`" class="text-sm font-semibold text-primary hover:underline">Abrir com filtros de período <i class="fas fa-arrow-right text-xs" aria-hidden="true"></i></Link>
        </div>

        <div class="rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] shadow-sm">
            <div class="flex flex-wrap items-center gap-2 border-b border-[var(--surface-border)] p-3">
                <div class="flex gap-2 overflow-x-auto" role="tablist" aria-label="Marketplace">
                    <button v-for="k in CANAIS" :key="k.slug" type="button" role="tab" :aria-selected="k.slug === canal"
                        class="shrink-0 rounded-lg border px-3 py-1.5 text-sm font-semibold whitespace-nowrap"
                        :class="k.slug === canal ? 'border-primary bg-primary/10 text-primary' : 'border-[var(--surface-border)] hover:bg-[var(--surface-muted)]'"
                        @click="escolherCanal(k.slug)">{{ k.nome }}</button>
                </div>
                <div class="flex flex-wrap gap-1" role="group" aria-label="Período">
                    <button v-for="p in PERIODOS" :key="p.chave" type="button" class="rounded-full px-3 py-1 text-sm font-semibold"
                        :class="periodo === p.chave ? 'bg-primary text-white' : 'bg-[var(--surface-muted)] text-slate-500 hover:text-[var(--surface-foreground)]'"
                        :aria-pressed="periodo === p.chave" @click="escolherPeriodo(p.chave)">{{ p.rotulo }}</button>
                </div>
                <label class="relative ml-auto w-full sm:w-64">
                    <span class="sr-only">Buscar por ID da venda ou produto</span>
                    <i class="fas fa-magnifying-glass pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-xs text-slate-400" aria-hidden="true"></i>
                    <input v-model="busca" type="search" placeholder="ID da venda ou produto" class="w-full rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] py-1.5 pr-2 pl-8 text-sm">
                </label>
            </div>

            <p v-if="dados?.busca_ampliada" class="px-3 pt-3 text-xs font-semibold text-primary">Buscando “{{ busca.trim() }}” nos últimos 12 meses, em qualquer data.</p>
            <p v-if="totais" class="flex flex-wrap gap-x-5 gap-y-1 px-3 pt-3 text-xs text-slate-500 tabular-nums dark:text-slate-400">
                <span><b class="text-[var(--surface-foreground)]">{{ totais.pedidos }}</b> pedidos</span>
                <span>Venda <b class="text-[var(--surface-foreground)]">{{ formatPrice(totais.preco_venda) }}</b></span>
                <span>Pago pela plataforma <b class="text-[var(--surface-foreground)]">{{ formatPrice(totais.repasse) }}</b></span>
                <span>Margem <b :class="corMargem(totais.margem)">{{ formatPrice(totais.margem) }}</b> ({{ pct(totais.margem_pct) }})</span>
            </p>

            <div :class="{ 'opacity-60 transition-opacity': carregando }">
                <p v-if="erro" class="p-6 text-center text-sm text-error" role="alert">{{ erro }}</p>
                <p v-else-if="!dados" class="p-6 text-center text-sm text-slate-500" role="status"><i class="fas fa-spinner fa-spin mr-1" aria-hidden="true"></i> Carregando…</p>
                <p v-else-if="!linhas.length" class="p-6 text-center text-sm text-slate-500">Nenhum pedido {{ nomeCanal }} encontrado.</p>

                <!-- Computador -->
                <div v-if="linhas.length" class="hidden overflow-x-auto lg:block">
                    <table class="w-full text-sm tabular-nums">
                        <caption class="sr-only">Pedidos {{ nomeCanal }} do mês com o pagamento da plataforma e a margem</caption>
                        <thead>
                            <tr class="border-b border-[var(--surface-border)] text-[11px] text-slate-500 dark:text-slate-400">
                                <th scope="col" class="px-3 py-2 text-left font-semibold">ID da venda ({{ nomeCanal }})</th>
                                <th scope="col" class="px-3 py-2 text-left font-semibold">Pedido</th>
                                <th scope="col" class="px-3 py-2 text-left font-semibold">Produto</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Preço de venda</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Custo</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Pago pela plataforma</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Descontos da plataforma</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold">Margem</th>
                                <th scope="col" class="px-3 py-2 text-center font-semibold">Ações</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="p in linhas" :key="p.id" class="border-b border-[var(--surface-muted)]" :class="{ 'text-slate-400': !p.efetiva }">
                                <td class="px-3 py-2 whitespace-nowrap">
                                    <span class="font-semibold select-all">{{ p.numero }}</span>
                                    <span class="block text-[11px] text-slate-500">{{ dataHora(p.criado_em) }}</span>
                                    <span v-if="p.pedidos && p.pedidos.length > 1" class="mt-0.5 inline-block rounded-full bg-sky-500/15 px-2 text-[10px] font-semibold text-sky-500">pacote · {{ p.pedidos.length }} pedidos</span>
                                    <span v-if="!p.efetiva" class="mt-0.5 inline-block rounded-full bg-[var(--surface-muted)] px-2 text-[10px] font-semibold">{{ SITUACAO[p.situacao] ?? p.situacao }}</span>
                                </td>
                                <td class="px-3 py-2 whitespace-nowrap"><Link :href="`/admin/pedidos/${p.id}`" class="text-primary hover:underline">#{{ p.id }}</Link></td>
                                <td class="max-w-[20rem] px-3 py-2">
                                    <span class="line-clamp-2" :title="p.produto">{{ p.produto }}</span>
                                    <span v-if="p.mais_itens" class="text-[11px] font-semibold text-slate-500">+{{ p.mais_itens }} {{ p.mais_itens === 1 ? 'item' : 'itens' }}</span>
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">{{ formatPrice(p.preco_venda) }}<span v-if="p.preco_sem_nota" class="block text-[10px] font-semibold text-amber-600">sem nota</span></td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">
                                    <template v-if="p.efetiva">{{ formatPrice(p.custo) }}<span v-if="p.sem_custo" class="block text-[10px] font-semibold text-error">sem custo</span></template><template v-else>—</template>
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">
                                    <template v-if="p.efetiva">{{ formatPrice(p.repasse) }}<span v-if="p.repasse_estimado" class="block text-[10px] font-semibold text-amber-600">estimado</span><span v-else-if="p.repasse_a_liberar" class="block text-[10px] font-semibold text-sky-500">a liberar</span><span v-if="p.bonus_flex" class="block text-[10px] font-semibold text-success">+ {{ formatPrice(p.bonus_flex) }} bônus Flex</span></template><template v-else>—</template>
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">{{ p.efetiva ? formatPrice(p.descontos) : '—' }}</td>
                                <td class="px-3 py-2 text-right whitespace-nowrap">
                                    <template v-if="p.efetiva"><span class="font-semibold" :class="corMargem(p.margem)">{{ formatPrice(p.margem) }}</span><span class="block text-[11px] text-slate-500">{{ pct(p.margem_pct) }}</span></template><template v-else>—</template>
                                </td>
                                <td class="px-3 py-2 text-center">
                                    <button type="button" class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-[var(--surface-border)] hover:bg-[var(--surface-muted)] focus-visible:ring-2 focus-visible:ring-primary"
                                        :aria-label="`Ver detalhes do pedido ${p.numero}`" :title="`Ver detalhes do pedido ${p.numero}`" @click="abrir(p)">
                                        <i class="fas fa-eye" aria-hidden="true"></i>
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Celular -->
                <ul v-if="linhas.length" class="divide-y divide-[var(--surface-muted)] lg:hidden">
                    <li v-for="p in linhas" :key="p.id" class="p-3" :class="{ 'text-slate-400': !p.efetiva }">
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <p class="text-sm font-semibold break-all select-all">{{ p.numero }}</p>
                                <p class="text-[11px] text-slate-500">{{ dataHora(p.criado_em) }} · <Link :href="`/admin/pedidos/${p.id}`" class="text-primary">#{{ p.id }}</Link><template v-if="!p.efetiva"> · {{ SITUACAO[p.situacao] ?? p.situacao }}</template></p>
                                <p class="mt-1 line-clamp-2 text-sm">{{ p.produto }}</p>
                            </div>
                            <button type="button" class="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg border border-[var(--surface-border)]" :aria-label="`Ver detalhes do pedido ${p.numero}`" @click="abrir(p)">
                                <i class="fas fa-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                        <dl v-if="p.efetiva" class="mt-2 grid grid-cols-2 gap-x-3 gap-y-1 text-xs tabular-nums">
                            <dt class="text-slate-500">Preço de venda</dt><dd class="text-right">{{ formatPrice(p.preco_venda) }}</dd>
                            <dt class="text-slate-500">Custo</dt><dd class="text-right">{{ formatPrice(p.custo) }}</dd>
                            <dt class="text-slate-500">Pago pela plataforma</dt><dd class="text-right">{{ formatPrice(p.repasse) }}<span v-if="p.bonus_flex" class="text-success"> + {{ formatPrice(p.bonus_flex) }} bônus Flex</span></dd>
                            <dt class="text-slate-500">Descontos</dt><dd class="text-right">{{ formatPrice(p.descontos) }}</dd>
                            <dt class="font-semibold">Margem</dt><dd class="text-right font-semibold" :class="corMargem(p.margem)">{{ formatPrice(p.margem) }} · {{ pct(p.margem_pct) }}</dd>
                        </dl>
                    </li>
                </ul>

                <nav v-if="pag && pag.last_page > 1" class="flex items-center justify-between gap-3 border-t border-[var(--surface-border)] px-3 py-2 text-sm" aria-label="Paginação">
                    <span class="text-slate-500">{{ pag.from }}–{{ pag.to }} de {{ pag.total }}</span>
                    <div class="flex gap-2">
                        <button type="button" class="rounded-lg border border-[var(--surface-border)] px-3 py-1 disabled:opacity-40" :disabled="pag.current_page <= 1" @click="irPara(pag.current_page - 1)">Anterior</button>
                        <button type="button" class="rounded-lg border border-[var(--surface-border)] px-3 py-1 disabled:opacity-40" :disabled="pag.current_page >= pag.last_page" @click="irPara(pag.current_page + 1)">Próxima</button>
                    </div>
                </nav>
            </div>
        </div>

        <ModalPagamento :open="aberto" :pedido="pedidoAberto" :canal-slug="canal" :filtro="filtro" @close="aberto = false" />
    </section>
</template>
