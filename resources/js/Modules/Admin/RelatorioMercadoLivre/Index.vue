<script setup>
// Relatório mensal do Mercado Livre (Lira, 03/12/2026: "temos que estar à
// frente da Zaio"). Mostra tudo o que o relatório da agência mostra e o que
// ela não tem: lucro real do canal e de cada anúncio, ADS por anúncio e os
// próximos passos tirados dos números. O texto para WhatsApp vem pronto do
// servidor (TextoRelatorioMercadoLivre).
import AdminLayout from '@/Shared/Layouts/AdminLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    historico: { type: Array, default: () => [] },
    relatorio: { type: Object, default: null },
    verLucro: { type: Boolean, default: false },
    sugestao: { type: Object, required: true },
});

const d = computed(() => props.relatorio?.dados ?? null);
const v = computed(() => d.value?.vendas?.atual ?? {});
const va = computed(() => d.value?.vendas?.anterior ?? {});
const ads = computed(() => d.value?.ads?.atual ?? null);
const adsAnt = computed(() => d.value?.ads?.anterior ?? null);
const lucro = computed(() => d.value?.lucro?.atual ?? null);
const lucroAnt = computed(() => d.value?.lucro?.anterior ?? null);

const reais = (n) => (n === null || n === undefined ? '—' : new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(n));
const num = (n, casas = 0) => (n === null || n === undefined ? '—' : Number(n).toLocaleString('pt-BR', { minimumFractionDigits: casas, maximumFractionDigits: casas }));
const pct = (n, casas = 2) => (n === null || n === undefined ? '—' : `${num(n, casas)}%`);
const data = (s) => (s ? new Date(`${String(s).slice(0, 10)}T00:00:00`).toLocaleDateString('pt-BR') : '');

// Variação contra o período anterior. `menorMelhor` inverte a cor (ACOS, TACOS, investimento).
const variacao = (atual, anterior) => {
    if (atual === null || atual === undefined || !anterior) return null;
    return ((atual - anterior) / Math.abs(anterior)) * 100;
};
const seta = (atual, anterior, menorMelhor = false) => {
    const x = variacao(atual, anterior);
    if (x === null) return null;
    const bom = menorMelhor ? x <= 0 : x >= 0;
    return { texto: `${x >= 0 ? '▲' : '▼'} ${num(Math.abs(x), 1)}%`, classe: bom ? 'text-emerald-600' : 'text-red-600' };
};
const setaPp = (atual, anterior) => {
    if (atual === null || atual === undefined || anterior === null || anterior === undefined) return null;
    const x = atual - anterior;
    return { texto: `${x >= 0 ? '▲' : '▼'} ${num(Math.abs(x), 1)} p.p.`, classe: x >= 0 ? 'text-emerald-600' : 'text-red-600' };
};

const cards = computed(() => {
    if (!d.value) return [];
    const lista = [
        { t: 'Vendas brutas', v: reais(v.value.bruto), s: seta(v.value.bruto, va.value.bruto), dica: `${v.value.vendas} vendas · ${v.value.unidades} unidades` },
        { t: 'Ticket médio', v: reais(v.value.ticket), s: seta(v.value.ticket, va.value.ticket) },
        { t: 'Visitas', v: num(d.value.visitas.atual), s: seta(d.value.visitas.atual, d.value.visitas.anterior) },
        { t: 'Conversão', v: pct(v.value.conversao, 1), s: setaPp(v.value.conversao, va.value.conversao), dica: 'vendas ÷ visitas' },
    ];
    if (lucro.value) {
        lista.push({ t: 'Lucro real', v: reais(lucro.value.lucro), s: seta(lucro.value.lucro, lucroAnt.value?.lucro), dica: `margem ${pct(lucro.value.margem, 1)} da receita`, destaque: true });
    }
    return lista;
});

const cardsAds = computed(() => {
    if (!ads.value) return [];
    const a = ads.value;
    const b = adsAnt.value ?? {};
    return [
        { t: 'Investimento', v: reais(a.investimento), s: seta(a.investimento, b.investimento, true), dica: `orçamento diário ${reais(a.orcamento_diario)} · ${a.campanhas_ativas} campanhas ativas` },
        { t: 'Faturamento atribuído', v: reais(a.faturamento_total), s: seta(a.faturamento_total, b.faturamento_total), dica: `direto ${reais(a.faturamento_direto)} · indireto ${reais(a.faturamento_indireto)}` },
        { t: 'ACOS', v: pct(a.acos), s: seta(a.acos, b.acos, true) },
        { t: 'ROAS', v: num(a.roas, 2), s: seta(a.roas, b.roas) },
        { t: 'TACOS da conta', v: pct(a.tacos), s: seta(a.tacos, b.tacos, true), dica: 'ADS ÷ vendas brutas' },
        { t: 'ROAS geral', v: num(a.roas_geral, 2), s: seta(a.roas_geral, b.roas_geral), dica: 'vendas brutas ÷ ADS' },
        { t: 'Vendas pelo ADS', v: num(a.vendas_ads), s: seta(a.vendas_ads, b.vendas_ads), dica: `${num(a.vendas_organicas)} orgânicas · ${pct(a.participacao_ads, 1)} do ADS` },
        { t: 'Cliques', v: num(a.cliques), s: seta(a.cliques, b.cliques), dica: `CTR ${pct(a.ctr)} · CPC ${reais(a.cpc)}` },
    ];
});

const linhasLucro = computed(() => {
    const l = lucro.value;
    if (!l) return [];
    return [
        { n: 'Receita', v: l.receita, sinal: '' },
        { n: 'Custo dos produtos', v: l.custo_produtos, sinal: '−' },
        { n: 'Taxas do Mercado Livre', v: l.taxas, sinal: '−' },
        { n: 'Frete pago pela loja', v: l.frete, sinal: '−' },
        { n: 'Embalagens e insumos', v: l.insumos, sinal: '−' },
        { n: 'ADS', v: l.ads, sinal: '−' },
        { n: 'Imposto (DAS)', v: l.imposto, sinal: '−' },
    ];
});

const corPrioridade = { P0: 'bg-red-100 text-red-700', P1: 'bg-amber-100 text-amber-800', P2: 'bg-sky-100 text-sky-700' };
const corExperiencia = (e) => {
    if (!e || e.nota === null) return 'text-slate-400';
    if (e.nota < 60) return 'text-red-600 font-semibold';
    if (e.nota < 80) return 'text-amber-600';
    return 'text-emerald-600';
};

// Histórico e geração
const abrir = (id) => router.get('/admin/relatorios/mercado-livre', { id }, { preserveScroll: false });
const gerar = useForm({ de: props.sugestao.de, ate: props.sugestao.ate });
const enviarGerar = () => gerar.post('/admin/relatorios/mercado-livre/gerar', { preserveScroll: true });

// Otimizações do gestor
const otimizacoes = useForm({ otimizacoes: props.relatorio?.otimizacoes ?? '' });
const salvarOtimizacoes = () => otimizacoes.put(`/admin/relatorios/mercado-livre/${props.relatorio.id}/otimizacoes`, { preserveScroll: true });

// Texto para WhatsApp
const copiado = ref(false);
const copiarTexto = async () => {
    try {
        await navigator.clipboard.writeText(props.relatorio.texto);
    } catch {
        const t = document.createElement('textarea');
        t.value = props.relatorio.texto;
        document.body.appendChild(t);
        t.select();
        document.execCommand('copy');
        t.remove();
    }
    copiado.value = true;
    setTimeout(() => (copiado.value = false), 2500);
};
const verTexto = ref(false);
const imprimir = () => window.print();
</script>

<template>
    <Head title="Relatório Mercado Livre" />

    <AdminLayout>
        <div class="relatorio-ml space-y-6">
            <div class="flex flex-wrap items-end justify-between gap-3">
                <div>
                    <h1 class="text-2xl font-bold">Relatório mensal · Mercado Livre</h1>
                    <p v-if="d" class="text-sm text-slate-500">
                        {{ data(d.periodo.de) }} a {{ data(d.periodo.ate) }} ({{ d.periodo.dias }} dias), comparado com
                        {{ data(d.anterior.de) }} a {{ data(d.anterior.ate) }} · gerado em {{ new Date(relatorio.gerado_em).toLocaleString('pt-BR') }}
                    </p>
                </div>
                <div v-if="relatorio" class="no-print flex flex-wrap gap-2">
                    <button type="button" class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-semibold text-white hover:bg-emerald-700" @click="copiarTexto">
                        <i class="fab fa-whatsapp mr-1"></i>{{ copiado ? 'Texto copiado!' : 'Copiar texto para WhatsApp' }}
                    </button>
                    <button type="button" class="rounded-lg border border-[var(--surface-border)] px-4 py-2 text-sm font-semibold" @click="verTexto = !verTexto">
                        {{ verTexto ? 'Esconder texto' : 'Ver texto' }}
                    </button>
                    <button type="button" class="rounded-lg border border-[var(--surface-border)] px-4 py-2 text-sm font-semibold" @click="imprimir">
                        <i class="fas fa-file-pdf mr-1"></i>Imprimir / PDF
                    </button>
                </div>
            </div>

            <!-- Histórico e gerar -->
            <div class="no-print flex flex-wrap items-end gap-4 rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] p-4 shadow-sm">
                <div v-if="historico.length">
                    <label class="block text-xs font-medium text-slate-400">Relatório</label>
                    <select class="mt-1 rounded-lg border border-[var(--surface-border)] px-2 py-1.5 text-sm" :value="relatorio?.id" @change="abrir($event.target.value)">
                        <option v-for="h in historico" :key="h.id" :value="h.id">{{ data(h.de) }} a {{ data(h.ate) }}</option>
                    </select>
                </div>
                <form class="flex flex-wrap items-end gap-3" @submit.prevent="enviarGerar">
                    <div>
                        <label class="block text-xs font-medium text-slate-400">De</label>
                        <input v-model="gerar.de" type="date" class="mt-1 rounded-lg border border-[var(--surface-border)] px-2 py-1.5 text-sm">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-slate-400">Até</label>
                        <input v-model="gerar.ate" type="date" class="mt-1 rounded-lg border border-[var(--surface-border)] px-2 py-1.5 text-sm">
                    </div>
                    <button type="submit" :disabled="gerar.processing" class="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-emphasis disabled:opacity-50">
                        Gerar relatório
                    </button>
                </form>
                <p v-if="gerar.errors.de || gerar.errors.ate" class="text-sm text-red-600">{{ gerar.errors.de || gerar.errors.ate }}</p>
                <p class="text-xs text-slate-400">Todo dia 1 o relatório do mês que fechou é gerado sozinho.</p>
            </div>

            <div v-if="!d" class="rounded-xl border border-dashed border-[var(--surface-border)] p-10 text-center text-slate-500">
                Nenhum relatório ainda. Escolha o período acima e clique em <b>Gerar relatório</b>.
            </div>

            <template v-else>
                <div v-if="d.avisos?.length" class="rounded-xl border border-amber-300 bg-amber-50 p-3 text-sm text-amber-800">
                    <p v-for="a in d.avisos" :key="a"><i class="fas fa-triangle-exclamation mr-1"></i>{{ a }}</p>
                </div>

                <pre v-if="verTexto" class="no-print max-h-96 overflow-auto whitespace-pre-wrap rounded-xl border border-[var(--surface-border)] bg-[var(--surface-muted)] p-4 text-sm">{{ relatorio.texto }}</pre>

                <!-- 1. Vendas -->
                <section>
                    <h2 class="mb-2 text-lg font-semibold">📦 Vendas</h2>
                    <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
                        <div v-for="c in cards" :key="c.t" class="rounded-xl border bg-[var(--surface)] p-4 shadow-sm" :class="c.destaque ? 'border-emerald-300' : 'border-[var(--surface-border)]'">
                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">{{ c.t }}</p>
                            <p class="mt-1 text-xl font-bold">{{ c.v }}</p>
                            <p v-if="c.s" class="text-sm font-semibold" :class="c.s.classe">{{ c.s.texto }}</p>
                            <p v-if="c.dica" class="mt-1 text-xs text-slate-400">{{ c.dica }}</p>
                        </div>
                    </div>
                    <p class="mt-2 text-sm text-slate-500">
                        {{ v.canceladas.n }} canceladas ({{ reais(v.canceladas.valor) }}) · {{ v.devolvidas.n }} devoluções ({{ reais(v.devolvidas.valor) }}) ·
                        vendas válidas {{ reais(v.liquido) }}. Período anterior: {{ reais(va.bruto) }} em {{ va.vendas }} vendas.
                    </p>
                </section>

                <!-- 2. Lucro real -->
                <section v-if="lucro" class="rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] p-4 shadow-sm">
                    <h2 class="mb-1 text-lg font-semibold">💰 Lucro real do canal</h2>
                    <p class="mb-3 text-xs text-slate-400">A mesma conta do Fluxo de Caixa: o que sobra depois de produto, taxas, frete, ADS e imposto.</p>
                    <div class="grid gap-x-8 sm:grid-cols-2">
                        <div v-for="l in linhasLucro" :key="l.n" class="flex justify-between border-b border-[var(--surface-border)] py-1.5 text-sm">
                            <span>{{ l.sinal }} {{ l.n }}</span><span class="tabular-nums">{{ reais(l.v) }}</span>
                        </div>
                        <div class="flex justify-between py-2 text-base font-bold sm:col-span-2">
                            <span>= Lucro ({{ pct(lucro.margem, 1) }})</span>
                            <span :class="lucro.lucro >= 0 ? 'text-emerald-600' : 'text-red-600'">{{ reais(lucro.lucro) }}</span>
                        </div>
                    </div>
                    <p v-if="lucroAnt" class="text-xs text-slate-400">Período anterior: {{ reais(lucroAnt.lucro) }} ({{ pct(lucroAnt.margem, 1) }}).</p>
                </section>

                <!-- 3. ADS -->
                <section v-if="ads">
                    <h2 class="mb-2 text-lg font-semibold">📣 Mercado Ads</h2>
                    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
                        <div v-for="c in cardsAds" :key="c.t" class="rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] p-4 shadow-sm">
                            <p class="text-xs font-semibold uppercase tracking-wide text-slate-400">{{ c.t }}</p>
                            <p class="mt-1 text-xl font-bold">{{ c.v }}</p>
                            <p v-if="c.s" class="text-sm font-semibold" :class="c.s.classe">{{ c.s.texto }}</p>
                            <p v-if="c.dica" class="mt-1 text-xs text-slate-400">{{ c.dica }}</p>
                        </div>
                    </div>
                    <div v-if="ads.campanhas?.length" class="mt-3 overflow-x-auto rounded-xl border border-[var(--surface-border)] bg-[var(--surface)]">
                        <table class="w-full text-sm">
                            <thead class="bg-[var(--surface-muted)] text-left text-xs uppercase text-slate-400">
                                <tr><th class="p-2">Campanha</th><th class="p-2">Status</th><th class="p-2 text-right">Orçamento</th><th class="p-2 text-right">Investimento</th><th class="p-2 text-right">Faturamento</th><th class="p-2 text-right">Vendas</th><th class="p-2 text-right">ACOS</th><th class="p-2 text-right">ROAS</th><th class="p-2 text-right">ROAS objetivo</th></tr>
                            </thead>
                            <tbody>
                                <tr v-for="c in ads.campanhas" :key="c.id" class="border-t border-[var(--surface-border)]">
                                    <td class="p-2">{{ c.nome }}</td>
                                    <td class="p-2">{{ c.status === 'active' ? 'Ativa' : 'Pausada' }}</td>
                                    <td class="p-2 text-right tabular-nums">{{ reais(c.orcamento) }}</td>
                                    <td class="p-2 text-right tabular-nums">{{ reais(c.investimento) }}</td>
                                    <td class="p-2 text-right tabular-nums">{{ reais(c.faturamento) }}</td>
                                    <td class="p-2 text-right tabular-nums">{{ c.vendas }}</td>
                                    <td class="p-2 text-right tabular-nums">{{ pct(c.acos) }}</td>
                                    <td class="p-2 text-right tabular-nums font-semibold" :class="c.roas !== null && c.roas_objetivo && c.roas < c.roas_objetivo / 2 ? 'text-red-600' : ''">{{ num(c.roas, 2) }}</td>
                                    <td class="p-2 text-right tabular-nums">{{ num(c.roas_objetivo, 0) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- 4. Anúncios -->
                <section v-if="d.produtos.length">
                    <h2 class="mb-2 text-lg font-semibold">🏆 Anúncios que mais venderam</h2>
                    <div class="overflow-x-auto rounded-xl border border-[var(--surface-border)] bg-[var(--surface)]">
                        <table class="w-full text-sm">
                            <thead class="bg-[var(--surface-muted)] text-left text-xs uppercase text-slate-400">
                                <tr>
                                    <th class="p-2">Anúncio</th><th class="p-2 text-right">Faturamento</th><th class="p-2 text-right">Pedidos</th><th class="p-2 text-right">Visitas</th><th class="p-2 text-right">Conv.</th>
                                    <th v-if="verLucro" class="p-2 text-right">Lucro após ADS</th><th class="p-2 text-right">ADS (ROAS)</th><th class="p-2">Página</th><th class="p-2 text-right">Qualidade</th><th class="p-2 text-right">Exp. compra</th>
                                </tr>
                            </thead>
                            <tbody>
                                <template v-for="p in d.produtos" :key="p.item_id">
                                    <tr class="border-t border-[var(--surface-border)] align-top">
                                        <td class="p-2">
                                            <div class="flex items-center gap-2">
                                                <img v-if="p.imagem" :src="p.imagem" alt="" class="h-10 w-10 rounded object-cover">
                                                <a :href="p.link" target="_blank" rel="noopener" class="font-medium hover:underline">{{ p.nome }}</a>
                                            </div>
                                        </td>
                                        <td class="p-2 text-right tabular-nums">{{ reais(p.receita) }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ p.pedidos }}<span class="text-xs text-slate-400"> ({{ p.unidades }} un.)</span></td>
                                        <td class="p-2 text-right tabular-nums">{{ num(p.visitas) }}</td>
                                        <td class="p-2 text-right tabular-nums">{{ pct(p.conversao, 1) }}</td>
                                        <td v-if="verLucro" class="p-2 text-right tabular-nums font-semibold" :class="(p.lucro_depois_ads ?? 0) < 0 ? 'text-red-600' : 'text-emerald-600'">{{ reais(p.lucro_depois_ads) }}</td>
                                        <td class="p-2 text-right tabular-nums">
                                            <template v-if="p.ads && p.ads.investimento > 0">{{ reais(p.ads.investimento) }} <span class="text-xs text-slate-400">({{ num(p.ads.roas, 1) }})</span></template>
                                            <span v-else class="text-slate-400">—</span>
                                        </td>
                                        <td class="p-2 text-xs">
                                            {{ p.tipo || '—' }}
                                            <span v-if="p.frete_gratis" class="ml-1 rounded bg-emerald-100 px-1 text-emerald-700">frete grátis</span>
                                            <span v-if="p.video === false" class="ml-1 rounded bg-amber-100 px-1 text-amber-800">sem vídeo</span>
                                            <span v-if="p.fotos !== null && p.fotos < 6" class="ml-1 rounded bg-amber-100 px-1 text-amber-800">{{ p.fotos }} fotos</span>
                                        </td>
                                        <td class="p-2 text-right tabular-nums">{{ p.qualidade?.nota ?? '—' }}<span v-if="p.qualidade?.rotulo" class="block text-xs text-slate-400">{{ p.qualidade.rotulo }}</span></td>
                                        <td class="p-2 text-right tabular-nums" :class="corExperiencia(p.experiencia)">{{ p.experiencia?.nota ?? 'sem nota' }}</td>
                                    </tr>
                                    <tr v-if="p.qualidade?.pendencias?.length || (p.experiencia?.nota !== null && p.experiencia?.nota < 60)">
                                        <td :colspan="verLucro ? 10 : 9" class="px-2 pb-2 text-xs text-slate-500">
                                            <span v-if="p.experiencia?.nota !== null && p.experiencia?.nota < 60 && p.experiencia?.acao" class="mr-3 text-red-600"><b>Experiência de compra:</b> {{ p.experiencia.acao }}</span>
                                            <span v-if="p.qualidade?.pendencias?.length"><b>O ML pede:</b> {{ p.qualidade.pendencias.join(' · ') }}</span>
                                        </td>
                                    </tr>
                                </template>
                            </tbody>
                        </table>
                    </div>
                </section>

                <!-- 5. Reputação -->
                <section v-if="d.reputacao" class="rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] p-4 shadow-sm">
                    <h2 class="mb-2 text-lg font-semibold">⭐ Reputação</h2>
                    <p class="text-sm">
                        Cor <b>{{ d.reputacao.cor ?? '—' }}</b> · {{ d.reputacao.mercadolider ?? 'ainda sem MercadoLíder' }} ·
                        {{ d.reputacao.vendas_60d }} vendas concluídas em 60 dias
                    </p>
                    <div class="mt-3 grid gap-3 sm:grid-cols-3">
                        <div v-for="m in d.reputacao.metricas" :key="m.chave" class="rounded-lg border border-[var(--surface-border)] p-3">
                            <p class="text-xs font-semibold uppercase text-slate-400">{{ m.nome }}</p>
                            <p class="text-lg font-bold" :class="m.ok_lider ? 'text-emerald-600' : (m.ok_cor ? 'text-amber-600' : 'text-red-600')">{{ pct(m.taxa) }} <span class="text-sm font-normal text-slate-400">({{ m.quantidade }})</span></p>
                            <p class="text-xs text-slate-400">Limite: {{ pct(m.limite_cor, 1) }} da cor · {{ pct(m.limite_lider, 1) }} MercadoLíder</p>
                        </div>
                    </div>
                </section>

                <!-- 6. Próximos passos -->
                <section class="rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] p-4 shadow-sm">
                    <h2 class="mb-2 text-lg font-semibold">📌 Próximos passos</h2>
                    <ul v-if="d.proximos_passos.length" class="space-y-1.5 text-sm">
                        <li v-for="(p, i) in d.proximos_passos" :key="i" class="flex gap-2">
                            <span class="h-fit rounded px-1.5 text-xs font-bold" :class="corPrioridade[p.prioridade]">{{ p.prioridade }}</span>
                            <span>{{ p.texto }}</span>
                        </li>
                    </ul>
                    <p v-else class="text-sm text-slate-500">Nada urgente no período.</p>
                </section>

                <!-- 7. Otimizações do gestor -->
                <section class="rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] p-4 shadow-sm">
                    <h2 class="mb-2 text-lg font-semibold">✏️ Otimizações feitas</h2>
                    <form class="no-print" @submit.prevent="salvarOtimizacoes">
                        <textarea v-model="otimizacoes.otimizacoes" rows="5" class="w-full rounded-lg border border-[var(--surface-border)] p-2 text-sm" placeholder="O que foi ajustado no período (preço, ADS, fotos, promoções...). Entra no texto do WhatsApp."></textarea>
                        <button type="submit" :disabled="otimizacoes.processing" class="mt-2 rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white disabled:opacity-50">Salvar</button>
                    </form>
                    <p class="hidden whitespace-pre-wrap text-sm print:block">{{ relatorio.otimizacoes || '—' }}</p>
                </section>
            </template>
        </div>
    </AdminLayout>
</template>

<style>
@media print {
    aside, nav, header, .no-print { display: none !important; }
    .relatorio-ml section { break-inside: avoid; }
}
</style>
