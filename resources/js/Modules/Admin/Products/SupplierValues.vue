<script setup>
const props = defineProps({ values: { type: Object, default: () => ({}) } });
const money = (value) => value === null || value === undefined || value === ''
    ? 'Não informado'
    : new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(value));
</script>

<template>
    <section class="rounded border border-slate-200 bg-slate-50 p-4" aria-label="Valores do fornecedor — somente leitura">
        <h2 class="text-sm font-semibold text-slate-700">Valores do fornecedor · somente leitura</h2>
        <p class="mt-1 text-xs text-slate-500">Custo registrado no cadastro do produto (cost_price). Esta consulta não altera o custo nem o preço de venda.</p>
        <dl class="mt-4 space-y-3 text-sm">
            <div>
                <dt class="font-medium text-slate-600">Valor do fornecedor (custo cadastrado)</dt>
                <dd class="mt-1 text-slate-800">{{ money(props.values.cost_price) }}</dd>
            </div>
        </dl>
    </section>
</template>
