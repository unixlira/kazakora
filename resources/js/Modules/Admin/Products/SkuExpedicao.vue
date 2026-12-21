<script setup>
/**
 * Produtos › SKU de expedição (pedido do Lira 21/12/2026: "tem sku diferente
 * no korasync"). O mesmo item físico vendido em canais diferentes sai na
 * separação com um SKU só: o do cadastro canônico. Pendência = produto
 * vendido com SKU automático de anúncio ("ML-MLB…"), que hoje chega no
 * KoraSync como SKU PROVISÓRIO (pedido #6111: ring light embalado como
 * máquina de algodão doce). Regras em app/Modules/Catalog/Support.
 */
import AdminLayout from '@/Shared/Layouts/AdminLayout.vue';
import { Head, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

const props = defineProps({
    pendentes: { type: Array, default: () => [] },
    grupos: { type: Array, default: () => [] },
    busca: { type: Array, default: () => [] },
    podeEditar: { type: Boolean, default: false },
});

const brl = (v) => (v == null ? '—' : new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(v));
const canais = { mercado_livre: 'ML', shopee: 'Shopee', tiktok_shop: 'TikTok', amazon: 'Amazon', magalu: 'Magalu', loja: 'Site' };
const nomeCanais = (lista) => (lista || []).map((c) => canais[c] || c).join(' · ') || 'sem anúncio';

const filtro = ref('');
const escolhido = ref({});
const opcoes = computed(() => {
    const t = filtro.value.trim().toLowerCase();
    if (t.length < 2) return [];
    return props.busca.filter((p) => `${p.id} ${p.sku} ${p.nome}`.toLowerCase().includes(t)).slice(0, 12);
});

const ligar = (produtoId, canonicoId) => {
    if (!canonicoId) return;
    router.post(`/admin/sku-expedicao/${produtoId}/ligar`, { canonico_id: canonicoId }, { preserveScroll: true });
};
const desligar = (produtoId) => router.post(`/admin/sku-expedicao/${produtoId}/desligar`, {}, { preserveScroll: true });
const skuNovo = ref({});
const darSku = (produtoId) => router.post(`/admin/sku-expedicao/${produtoId}/sku`, { sku: (skuNovo.value[produtoId] || '').trim().toUpperCase() || null }, { preserveScroll: true });
</script>

<template>
    <Head title="SKU de expedição" />

    <AdminLayout>
        <div class="mx-auto max-w-6xl">
            <h1 class="text-2xl font-bold">SKU de expedição</h1>
            <p class="mt-1 text-sm text-[var(--texto-suave)]">
                O mesmo produto vendido no Mercado Livre, Shopee, TikTok, Amazon ou site sai na separação com <b>um SKU só</b>, o mesmo nome curto,
                a mesma foto e o mesmo kit. Nenhum cadastro é apagado: o anúncio de outro canal só aponta para o produto certo.
            </p>

            <!-- Pendências: SKU automático de anúncio chegando na separação -->
            <section class="mt-5" data-test="pendentes">
                <h2 class="text-lg font-bold">
                    <i class="fas fa-triangle-exclamation mr-1 text-amber-500" />
                    Pendências <span class="text-sm font-medium text-[var(--texto-suave)]">({{ pendentes.length }}) — aparecem no KoraSync como “SKU PROVISÓRIO”</span>
                </h2>
                <p v-if="!pendentes.length" class="mt-2 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm dark:border-emerald-900 dark:bg-emerald-950/30">
                    Nenhum produto vendido com SKU automático. Tudo sai com SKU legível.
                </p>
                <div v-for="p in pendentes" :key="p.id" class="mt-3 rounded-2xl border border-amber-300 bg-amber-50 p-4 dark:border-amber-800 dark:bg-amber-950/30" :data-test="`pendente-${p.id}`">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0">
                            <div class="font-bold">{{ p.nome }}</div>
                            <div class="text-xs text-[var(--texto-suave)]">
                                #{{ p.id }} · SKU do anúncio <code>{{ p.sku }}</code> · {{ nomeCanais(p.canais) }}<span v-if="p.cor"> · {{ p.cor }}</span>
                            </div>
                        </div>
                        <div class="text-right text-sm">
                            <b>{{ p.vendas }}</b> pedido(s) em 60 dias
                            <span v-if="p.em_aberto" class="ml-2 rounded-full bg-red-600 px-2 py-0.5 text-xs font-bold text-white">{{ p.em_aberto }} esperando separação</span>
                        </div>
                    </div>

                    <div v-if="p.sugestoes.length" class="mt-3 text-sm">
                        <div class="text-xs font-bold uppercase tracking-wide text-[var(--texto-suave)]">É o mesmo produto que…</div>
                        <div v-for="s in p.sugestoes" :key="s.id" class="mt-1 flex flex-wrap items-center justify-between gap-2 rounded-xl bg-white/80 px-3 py-2 dark:bg-slate-800">
                            <span class="min-w-0"><b>{{ s.sku_expedicao }}</b> — {{ s.nome }} <span class="text-xs text-[var(--texto-suave)]">#{{ s.id }} · custo {{ brl(s.custo) }} · {{ Math.round(s.parecido * 100) }}% parecido</span></span>
                            <button v-if="podeEditar" type="button" class="rounded-lg bg-emerald-600 px-3 py-1 text-xs font-bold text-white hover:bg-emerald-700" @click="ligar(p.id, s.id)">
                                É o mesmo: usar este SKU
                            </button>
                        </div>
                    </div>

                    <div v-if="podeEditar" class="mt-3 grid gap-2 text-sm sm:grid-cols-2">
                        <label class="block">
                            <span class="text-xs font-bold uppercase tracking-wide text-[var(--texto-suave)]">Ligar a outro produto</span>
                            <input v-model="filtro" type="search" placeholder="Buscar por nome, SKU ou #id" class="mt-1 w-full rounded-lg border px-2 py-1" />
                            <select v-if="opcoes.length" v-model="escolhido[p.id]" class="mt-1 w-full rounded-lg border px-2 py-1">
                                <option :value="undefined">Escolha…</option>
                                <option v-for="o in opcoes" :key="o.id" :value="o.id">{{ o.sku }} — {{ o.nome }}{{ o.cor ? ` (${o.cor})` : '' }}</option>
                            </select>
                            <button type="button" class="mt-1 rounded-lg bg-slate-700 px-3 py-1 text-xs font-bold text-white disabled:opacity-40" :disabled="!escolhido[p.id]" @click="ligar(p.id, escolhido[p.id])">Ligar</button>
                        </label>
                        <label class="block">
                            <span class="text-xs font-bold uppercase tracking-wide text-[var(--texto-suave)]">Ou é um produto novo: dar SKU legível</span>
                            <input v-model="skuNovo[p.id]" type="text" placeholder="vazio = gerar (ex.: ELE-RIN-LIG-PRE-0001)" class="mt-1 w-full rounded-lg border px-2 py-1 uppercase" />
                            <button type="button" class="mt-1 rounded-lg bg-slate-700 px-3 py-1 text-xs font-bold text-white" @click="darSku(p.id)">Salvar SKU de expedição</button>
                        </label>
                    </div>
                </div>
            </section>

            <!-- Grupos ligados -->
            <section class="mt-8" data-test="grupos">
                <h2 class="text-lg font-bold">Produtos unificados <span class="text-sm font-medium text-[var(--texto-suave)]">({{ grupos.length }})</span></h2>
                <p v-if="!grupos.length" class="mt-2 text-sm text-[var(--texto-suave)]">Nenhum cadastro ligado ainda.</p>
                <div v-for="g in grupos" :key="g.canonico.id" class="mt-3 rounded-2xl border bg-[var(--surface)] p-4">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <div class="min-w-0">
                            <span class="rounded-md bg-slate-900 px-2 py-0.5 font-mono text-sm font-bold text-white dark:bg-slate-200 dark:text-slate-900">{{ g.canonico.sku_expedicao }}</span>
                            <b class="ml-2">{{ g.canonico.nome }}</b>
                            <span v-if="g.canonico.provisorio" class="ml-2 rounded-full bg-amber-500 px-2 py-0.5 text-xs font-bold text-white">SKU PROVISÓRIO</span>
                        </div>
                        <span class="text-xs text-[var(--texto-suave)]">#{{ g.canonico.id }} · {{ nomeCanais(g.canonico.canais) }} · {{ g.canonico.vendas }} pedido(s)</span>
                    </div>
                    <ul class="mt-2 divide-y text-sm">
                        <li v-for="d in g.duplicados" :key="d.id" class="flex flex-wrap items-center justify-between gap-2 py-1.5">
                            <span class="min-w-0">
                                <i class="fas fa-arrow-turn-up mr-1 rotate-90 text-[var(--texto-suave)]" />
                                #{{ d.id }} <code class="text-xs">{{ d.sku }}</code> — {{ d.nome_cadastro }}
                                <span class="text-xs text-[var(--texto-suave)]">· {{ nomeCanais(d.canais) }} · {{ d.vendas }} pedido(s)</span>
                            </span>
                            <button v-if="podeEditar" type="button" class="text-xs font-semibold text-red-600 hover:underline" @click="desligar(d.id)">Desligar</button>
                        </li>
                    </ul>
                </div>
            </section>
        </div>
    </AdminLayout>
</template>
