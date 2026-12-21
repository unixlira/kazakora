<script setup>
/** Busca de produto por nome, SKU ou #id (tela SKU de expedição). v-model = id. */
import { computed, ref } from 'vue';

const props = defineProps({
    catalogo: { type: Array, default: () => [] },
    modelValue: { type: [Number, null], default: null },
    placeholder: { type: String, default: 'Buscar produto (nome, SKU ou #id)' },
});
const emit = defineEmits(['update:modelValue']);

const texto = ref('');
const aberto = ref(false);
const escolhido = computed(() => props.catalogo.find((p) => p.id === props.modelValue) || null);
const opcoes = computed(() => {
    const t = texto.value.trim().toLowerCase().replace(/^#/, '');
    if (t.length < 2) return [];
    return props.catalogo.filter((p) => `${p.id} ${p.sku} ${p.nome} ${p.cor || ''}`.toLowerCase().includes(t)).slice(0, 10);
});
const escolher = (p) => {
    emit('update:modelValue', p.id);
    texto.value = '';
    aberto.value = false;
};
</script>

<template>
    <div class="relative">
        <div v-if="escolhido" class="flex items-center justify-between gap-2 rounded-lg border border-emerald-400 bg-emerald-50 px-2 py-1.5 text-sm dark:bg-emerald-950/30">
            <span class="min-w-0 truncate"><b class="font-mono">{{ escolhido.sku }}</b> — {{ escolhido.nome }}<span v-if="escolhido.cor"> ({{ escolhido.cor }})</span></span>
            <button type="button" class="shrink-0 text-xs font-semibold text-red-600" @click="emit('update:modelValue', null)">trocar</button>
        </div>
        <template v-else>
            <input v-model="texto" type="search" :placeholder="placeholder" class="w-full rounded-lg border px-2 py-1.5 text-sm" @focus="aberto = true" />
            <ul v-if="aberto && opcoes.length" class="absolute z-20 mt-1 max-h-64 w-full overflow-auto rounded-lg border bg-[var(--surface,#fff)] text-sm shadow-lg">
                <li v-for="o in opcoes" :key="o.id">
                    <button type="button" class="w-full px-2 py-1.5 text-left hover:bg-slate-100 dark:hover:bg-slate-700" @click="escolher(o)">
                        <b class="font-mono">{{ o.sku }}</b> — {{ o.nome }}<span v-if="o.cor" class="text-[var(--texto-suave)]"> ({{ o.cor }})</span>
                        <span class="text-xs text-[var(--texto-suave)]"> #{{ o.id }}</span>
                    </button>
                </li>
            </ul>
        </template>
    </div>
</template>
