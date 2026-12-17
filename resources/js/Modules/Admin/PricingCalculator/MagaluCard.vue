<script setup>
import { computed, ref, watch } from 'vue';
import {
    MAGALU_COMISSAO_PADRAO_PCT,
    MAGALU_IMPOSTO_DENTRO_PADRAO,
    MAGALU_MARGEM_PADRAO_PCT,
    MAGALU_TARIFA_CATEGORIAS,
    MAGALU_TARIFA_PADRAO,
    MAGALU_TETO_PRECO_DE_PCT,
    precificarMagalu,
    tarifaPorCategoria,
    vendaMagalu,
} from '@/Shared/magaluPricing';
import { MARGIN_STAGES } from '@/Shared/marketplaceFees';

/**
 * Card da Magalu na calculadora (pedido do Lira em 17/12/2026): preço que
 * garante a margem escolhida depois das taxas (padrão Lançamento 18%, com o
 * DAS saindo de dentro da margem), preço "de" até +55% e alerta quando um
 * preço testado fica abaixo da margem. As duas abas são as
 * modalidades de envio, que é o que muda a taxa na Magalu (não existe
 * Clássico/Premium lá). Regras e fontes em `Shared/magaluPricing.js`.
 */
const props = defineProps({
    cost: { type: Number, default: 0 },
    packaging: { type: Number, default: 0 },
    taxPct: { type: Number, default: 0 },
    product: { type: Object, default: null },
});

const abas = [
    { key: 'coleta', label: 'Coleta / Agência', hint: 'Ponto de coleta e postagem (o que a loja usa hoje)' },
    { key: 'full', label: 'Full', hint: 'Estoque no Fulfillment do Magalu Entregas' },
];

const aba = ref('coleta');
const comissaoPct = ref(MAGALU_COMISSAO_PADRAO_PCT);
const tarifa = ref(MAGALU_TARIFA_PADRAO);
const pesoKg = ref(0.5);
const descontoNivelServico = ref(false);
const precoTeste = ref('');
const ajustes = ref(false);
// Margem-alvo: qualquer %, os estágios só preenchem o campo.
const margemPct = ref(MAGALU_MARGEM_PADRAO_PCT);
const impostoDentro = ref(MAGALU_IMPOSTO_DENTRO_PADRAO);
const margemNum = computed(() => Math.max(0, Number(margemPct.value) || 0));

watch(
    () => props.product,
    (produto) => {
        if (!produto) return;
        tarifa.value = tarifaPorCategoria(produto.category);
        if (produto.peso_kg) pesoKg.value = Number(produto.peso_kg);
    },
);

const formatPrice = (value) =>
    new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value || 0);
const pct = (value) => `${(value || 0).toFixed(1).replace('.', ',')}%`;

const opcoes = computed(() => ({
    custo: props.cost,
    embalagem: props.packaging,
    impostoPct: props.taxPct,
    comissaoPct: Number(comissaoPct.value) || 0,
    tarifa: Number(tarifa.value) || 0,
    pesoKg: Number(pesoKg.value) || 0,
    modalidade: aba.value,
    descontoNivelServico: aba.value === 'coleta' && descontoNivelServico.value,
    metaPct: margemNum.value,
    impostoDentroDaMargem: impostoDentro.value,
    tetoPrecoDePct: MAGALU_TETO_PRECO_DE_PCT,
}));

const resultado = computed(() => (props.cost > 0 ? precificarMagalu(opcoes.value) : null));

const teste = computed(() => {
    const preco = Number(precoTeste.value);
    return props.cost > 0 && preco > 0 ? vendaMagalu(preco, opcoes.value) : null;
});

// Decomposição do preço sugerido: para onde vai cada real.
const linhas = computed(() => {
    const v = resultado.value?.sugerido;
    if (!v) return [];
    return [
        { key: 'custo', label: `Fornecedor (custo${props.packaging > 0 ? ' + embalagem' : ''})`, valor: v.custo, pct: v.pcts.custo },
        { key: 'comissao', label: 'Comissão Magalu', valor: v.comissao, pct: v.pcts.comissao },
        { key: 'tarifa', label: 'Tarifa por item', valor: v.tarifa, pct: v.pcts.tarifa },
        { key: 'frete', label: freteLabel(v), valor: v.frete, pct: v.pcts.frete },
        { key: 'imposto', label: `Imposto DAS (${pct(v.impostoPct)})`, valor: v.imposto, pct: v.pcts.imposto },
    ];
});

const freteLabel = (venda) =>
    venda.faixa === 1
        ? `Frete coparticipação (${aba.value === 'full' ? 3 : 4}% abaixo de R$ 79)`
        : `Frete coparticipação (${venda.faixa === 2 ? 'R$ 79 a R$ 199' : 'acima de R$ 199'}, ${String(pesoKg.value).replace('.', ',')} kg)`;
</script>

<template>
    <div
        class="relative flex flex-col overflow-hidden rounded-2xl text-white shadow-lg transition-transform hover:-translate-y-0.5"
        style="background: linear-gradient(135deg, #0086FF 0%, #0057B8 100%)"
        data-card="magalu"
    >
        <div class="p-5">
            <div class="flex items-center gap-2">
                <span class="flex h-9 w-9 items-center justify-center rounded-full bg-white/15 text-base">
                    <i class="fas fa-bag-shopping"></i>
                </span>
                <div class="min-w-0">
                    <p class="truncate text-sm font-bold">Magalu</p>
                    <p class="truncate text-[11px] opacity-70">Margem {{ pct(margemNum) }} {{ impostoDentro ? '(DAS + lucro)' : 'de lucro líquido' }} · "de" até +{{ MAGALU_TETO_PRECO_DE_PCT }}%</p>
                </div>
            </div>

            <div class="mt-3 flex rounded-lg bg-white/15 p-0.5 text-[11px] font-semibold" role="tablist">
                <button
                    v-for="item in abas"
                    :key="item.key"
                    type="button"
                    role="tab"
                    :aria-selected="aba === item.key"
                    :title="item.hint"
                    class="flex-1 rounded-md px-2 py-1 transition-colors"
                    :class="aba === item.key ? 'bg-white text-[#0057B8] shadow' : 'opacity-80 hover:opacity-100'"
                    @click="aba = item.key"
                >
                    {{ item.label }}
                </button>
            </div>

            <!-- Margem: começa baixa (Lançamento) para rankear e sobe depois -->
            <div class="mt-3 rounded-lg bg-white/10 p-2.5">
                <div class="flex items-center gap-2">
                    <label for="magalu-margem" class="text-[11px] font-medium opacity-80">Margem</label>
                    <div class="relative w-20">
                        <input
                            id="magalu-margem"
                            v-model="margemPct"
                            type="number" step="0.5" min="0" max="80"
                            data-magalu="margem"
                            class="w-full rounded-md border-0 bg-white/90 py-1 pl-2 pr-5 text-sm font-semibold text-slate-700"
                        >
                        <span class="pointer-events-none absolute right-1.5 top-1/2 -translate-y-1/2 text-xs text-slate-400">%</span>
                    </div>
                    <div class="flex flex-wrap gap-1">
                        <button
                            v-for="estagio in MARGIN_STAGES"
                            :key="estagio.key"
                            type="button"
                            :data-estagio="estagio.key"
                            class="rounded-full border px-2 py-0.5 text-[10px] font-semibold transition-colors"
                            :class="margemNum === estagio.pct ? 'border-white bg-white text-[#0057B8]' : 'border-white/40 opacity-90 hover:border-white'"
                            @click="margemPct = estagio.pct"
                        >
                            {{ estagio.label }} {{ estagio.pct }}%
                        </button>
                    </div>
                </div>
                <label class="mt-2 flex items-center gap-2 text-[11px]">
                    <input v-model="impostoDentro" type="checkbox" class="rounded" data-magalu="imposto-dentro">
                    <span class="opacity-90">Imposto dentro da margem <span class="opacity-70">(o DAS sai dos {{ pct(margemNum) }}; lucro = margem − DAS)</span></span>
                </label>
            </div>

            <template v-if="!resultado">
                <p class="mt-5 text-[11px] uppercase tracking-wide opacity-70">Preço sugerido</p>
                <p class="text-3xl font-extrabold leading-tight opacity-40">{{ formatPrice(0) }}</p>
                <p class="mt-4 text-xs opacity-60">Informe o custo acima pra calcular este canal.</p>
            </template>

            <template v-else-if="resultado.invalido">
                <p class="mt-6 text-sm font-medium opacity-90">
                    Comissão{{ impostoDentro ? '' : ' + imposto' }} + {{ pct(margemNum) }} de margem passam de 100% do preço — revise a margem ou a comissão.
                </p>
            </template>

            <template v-else>
                <div class="mt-4 flex items-end justify-between gap-2">
                    <div>
                        <p class="text-[11px] uppercase tracking-wide opacity-70">Preço sugerido</p>
                        <p class="text-3xl font-extrabold leading-tight" data-magalu="sugerido">{{ formatPrice(resultado.sugerido.preco) }}</p>
                    </div>
                    <div class="text-right">
                        <p class="text-[11px] uppercase tracking-wide opacity-70">Preço "de"</p>
                        <p class="text-lg font-bold line-through decoration-1 opacity-90" data-magalu="de">{{ formatPrice(resultado.precoDe) }}</p>
                        <p class="text-[10px] opacity-70">desconto até {{ pct(resultado.descontoMaximoPct) }}</p>
                    </div>
                </div>

                <div class="mt-4 space-y-1.5 border-t border-white/15 pt-3 text-xs" data-magalu="decomposicao">
                    <div v-for="linha in linhas" :key="linha.key" class="flex items-center justify-between gap-2 opacity-90">
                        <span class="min-w-0 truncate">{{ linha.label }}</span>
                        <span class="shrink-0 tabular-nums">{{ formatPrice(linha.valor) }} <span class="inline-block w-12 text-right opacity-70">{{ pct(linha.pct) }}</span></span>
                    </div>
                </div>

                <div class="mt-3 flex items-center justify-between border-t border-white/15 pt-3">
                    <span class="text-xs font-medium opacity-80">Lucro{{ taxPct > 0 ? ' (depois do DAS)' : '' }}</span>
                    <span class="text-lg font-bold text-[#FFD400] tabular-nums" data-magalu="lucro">
                        {{ formatPrice(resultado.sugerido.lucro) }} <span class="text-xs font-semibold">{{ pct(resultado.sugerido.lucroPct) }}</span>
                    </span>
                </div>
                <p v-if="impostoDentro" class="text-right text-[11px] opacity-70">
                    margem {{ formatPrice(resultado.sugerido.margem) }} ({{ pct(resultado.sugerido.margemPct) }}) = DAS {{ formatPrice(resultado.sugerido.imposto) }} + lucro {{ formatPrice(resultado.sugerido.lucro) }}
                </p>
                <p v-else class="text-right text-[11px] opacity-70">margem real {{ pct(resultado.sugerido.lucroPct) }}</p>

                <!-- Testar um preço (o anúncio atual, uma promoção) contra a margem escolhida -->
                <div class="mt-3 rounded-lg bg-white/10 p-2.5">
                    <label class="block text-[11px] font-medium opacity-80">Testar outro preço (R$)</label>
                    <input
                        v-model="precoTeste"
                        type="number" step="0.01" min="0" placeholder="ex.: preço com desconto"
                        class="mt-1 w-full rounded-md border-0 bg-white/90 px-2 py-1.5 text-sm text-slate-700"
                    >
                    <template v-if="teste">
                        <p class="mt-2 flex items-center justify-between text-xs">
                            <span>Lucro a {{ formatPrice(teste.preco) }}</span>
                            <span class="font-bold">{{ formatPrice(teste.lucro) }} · {{ pct(teste.lucroPct) }}<template v-if="impostoDentro"> (margem {{ pct(teste.margemPct) }})</template></span>
                        </p>
                        <p class="text-[10px] opacity-70">
                            comissão {{ formatPrice(teste.comissao) }} · tarifa {{ formatPrice(teste.tarifa) }} · frete {{ formatPrice(teste.frete) }} · imposto {{ formatPrice(teste.imposto) }}
                        </p>
                    </template>
                </div>

                <p
                    v-if="teste && teste.abaixoDaMeta"
                    class="mt-2 rounded-md bg-red-600 px-2.5 py-1.5 text-xs font-semibold"
                    data-magalu="alerta"
                >
                    <i class="fas fa-triangle-exclamation mr-1"></i>
                    Margem abaixo de {{ pct(margemNum) }} neste preço — não baixe para menos de {{ formatPrice(resultado.sugerido.preco) }}.
                </p>
            </template>
        </div>

        <button
            type="button"
            class="mt-auto flex items-center justify-between bg-white/15 px-5 py-2.5 text-[11px] font-medium"
            @click="ajustes = !ajustes"
        >
            <span><i class="fas fa-sliders mr-1"></i>Ajustar comissão, tarifa e peso</span>
            <i class="fas" :class="ajustes ? 'fa-chevron-up' : 'fa-chevron-down'"></i>
        </button>

        <div v-if="ajustes" class="space-y-2 bg-white/15 px-5 py-3 text-[11px]">
            <div class="grid grid-cols-2 gap-2">
                <label class="block">
                    <span class="font-medium opacity-80">Comissão (%)</span>
                    <input v-model="comissaoPct" type="number" step="0.1" min="0" max="90" class="mt-1 w-full rounded-md border-0 bg-white/90 px-2 py-1.5 text-sm text-slate-700">
                </label>
                <label class="block">
                    <span class="font-medium opacity-80">Peso real ou cubado (kg)</span>
                    <input v-model="pesoKg" type="number" step="0.01" min="0" class="mt-1 w-full rounded-md border-0 bg-white/90 px-2 py-1.5 text-sm text-slate-700">
                </label>
            </div>
            <label class="block">
                <span class="font-medium opacity-80">Tarifa por item</span>
                <select v-model.number="tarifa" class="mt-1 w-full rounded-md border-0 bg-white/90 px-2 py-1.5 text-sm text-slate-700">
                    <option :value="MAGALU_TARIFA_PADRAO">R$ 5,00 (maioria das categorias)</option>
                    <option :value="MAGALU_TARIFA_CATEGORIAS">R$ 5,50 (brinquedos, bebê, beleza, esporte, pet, moda e outras)</option>
                </select>
            </label>
            <label v-if="aba === 'coleta'" class="flex items-center gap-2">
                <input v-model="descontoNivelServico" type="checkbox" class="rounded">
                <span class="opacity-90">50% de desconto no frete (nível de serviço acima de 97%)</span>
            </label>
            <p class="leading-snug opacity-80">
                Comissão de 18% conferida nos pedidos reais #5919 e #5920 (16/12/2026); a Magalu divulga 18% como referência e só novos cadastros têm 9,9% por 90 dias.
                Tarifa de R$ 5,00 por item, R$ 5,50 desde 10/09/2026 nas categorias da tabela oficial.
                Frete: abaixo de R$ 79 a Magalu cobra {{ aba === 'full' ? '3%' : '4%' }} do preço; de R$ 79 a R$ 199 e acima de R$ 199, valor fixo pela tabela de peso.
                <template v-if="aba === 'full'"> Armazenagem e manuseio do Full passam a ser cobrados em janeiro de 2027 e não entram aqui.</template>
            </p>
            <p class="text-[10px] opacity-60">Fonte: universo.magalu.com (tarifa por item, política de coparticipação e comissão), checado 17/12/2026</p>
        </div>
    </div>
</template>
