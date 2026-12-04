<script setup>
/**
 * Modal do olho: detalhe do pagamento de um pedido de marketplace
 * (PedidosDoMarketplace::detalhe). Usado na tela de pedidos por canal e na
 * lista do Dashboard financeiro (03/12/2026).
 */
import ConfirmModal from '@/Shared/Components/ConfirmModal.vue';
import { Link } from '@inertiajs/vue3';
import { formatPrice, useTemaEscuro } from '@/Shared/graficos';
import { ref, watch } from 'vue';

const props = defineProps({
    open: { type: Boolean, default: false },
    pedido: { type: Object, default: null },
    canalSlug: { type: String, required: true },
    filtro: { type: Object, required: true },
});
const emit = defineEmits(['close']);

const { channelColor } = useTemaEscuro();
const detalhe = ref(null);
const erro = ref('');

watch(() => [props.open, props.pedido?.id], async ([aberto]) => {
    if (!aberto || !props.pedido) return;
    detalhe.value = null;
    erro.value = '';
    const q = new URLSearchParams({ periodo: props.filtro.periodo, de: props.filtro.de, ate: props.filtro.ate });
    try {
        const r = await fetch(`/admin/painel/marketplaces/${props.canalSlug}/pedidos/${props.pedido.id}?${q}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
        if (!r.ok) throw new Error();
        detalhe.value = await r.json();
    } catch {
        erro.value = 'Não foi possível carregar o detalhe deste pedido.';
    }
}, { immediate: true });

const SITUACAO = {
    cancelado: 'Cancelado', aguardando: 'Aguardando pagamento', estornado: 'Estornado', devolvido: 'Devolvido', amostra: 'Amostra',
};
const corMargem = (v) => (v === null ? '' : v < 0 ? 'text-error' : 'text-success');
const dataCurta = (iso) => (iso ? iso.slice(0, 10).split('-').reverse().join('/') : '—');
const dataLonga = (iso) => new Intl.DateTimeFormat('pt-BR', {
    day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit', timeZone: 'America/Sao_Paulo',
}).format(new Date(iso));
const ORIGEM = {
    real: { rotulo: 'Valor real', classe: 'bg-success/15 text-success' },
    estimado: { rotulo: 'Estimado', classe: 'estimado-selo' },
    a_liberar: { rotulo: 'Informado pela plataforma · a liberar', classe: 'bg-sky-500/15 text-sky-500' },
    manual: { rotulo: 'Digitado à mão', classe: 'bg-[var(--surface-muted)] text-[var(--texto-suave)]' },
    sem_dado: { rotulo: 'Sem taxa ainda', classe: 'estimado-selo' },
    aguardando: { rotulo: 'Aguardando pagamento', classe: 'estimado-selo' },
};
</script>

<template>
    <ConfirmModal :open="open" :title="pedido ? `Pagamento do pedido ${pedido.numero}` : 'Pagamento do pedido'" width="max-w-xl" detalhe @close="emit('close')">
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
                <template v-if="detalhe.pedido.pacote"><dt class="text-[var(--texto-suave)]">Pacote com</dt><dd>{{ detalhe.pedido.pacote.length }} pedidos: {{ detalhe.pedido.pacote.map((x) => x.numero).join(', ') }}</dd></template>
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
                            <td class="py-1 text-right whitespace-nowrap" :class="l.tipo === 'resultado' ? corMargem(l.valor) : l.tipo === 'credito' ? 'text-success' : ''">{{ l.valor === null ? 'aguardando' : (l.tipo === 'credito' && l.valor > 0 ? '+ ' : '') + formatPrice(l.valor) }}</td>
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
            <button type="button" class="rounded-lg border border-[var(--surface-border)] px-4 py-2 text-sm font-medium hover:bg-[var(--surface-muted)]" @click="emit('close')">Fechar</button>
        </template>
    </ConfirmModal>
</template>

<style scoped>
.estimado-selo { background: rgb(245 158 11 / 0.15); color: #b45309; }
:global(.dark) .estimado-selo { color: #fbbf24; }
</style>
