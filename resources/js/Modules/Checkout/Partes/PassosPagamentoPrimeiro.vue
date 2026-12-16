<script setup>
// Linha do tempo do checkout "pagamento primeiro" (V2, pedido do Lira 15/12/2026):
// só 2 passos, pequenininha e discreta no topo (texto ~12px, bolinhas pequenas,
// verde suave). Não compete com o botão de pagar.
defineProps({
    // 1 = Pagamento (atual); 2 = Seus dados e entrega (pagamento concluído).
    passo: { type: Number, default: 1 },
});
</script>

<template>
    <nav aria-label="Etapas da compra" class="mx-auto flex w-full max-w-[640px] items-center justify-center gap-2 px-4 py-2 text-[12px] leading-none">
        <span class="inline-flex items-center gap-1.5 rounded-full px-2 py-1"
            :class="passo === 1 ? 'bg-emerald-50 font-semibold text-[#00843f]' : 'text-[#00843f]'"
            :aria-current="passo === 1 ? 'step' : undefined">
            <span class="flex h-4 w-4 items-center justify-center rounded-full text-[9px] font-bold"
                :class="passo > 1 ? 'bg-[#00843f] text-white' : 'border border-[#00843f] bg-white'">
                <i v-if="passo > 1" class="fa-solid fa-check" aria-hidden="true"></i><template v-else>1</template>
            </span>
            Pagamento<span v-if="passo > 1" class="sr-only"> (concluído)</span>
        </span>
        <span class="h-px w-6 shrink-0" :class="passo > 1 ? 'bg-[#00843f]/40' : 'bg-slate-200'" aria-hidden="true"></span>
        <span class="inline-flex items-center gap-1.5 rounded-full px-2 py-1"
            :class="passo === 2 ? 'bg-emerald-50 font-semibold text-[#00843f]' : 'text-slate-400'"
            :aria-current="passo === 2 ? 'step' : undefined">
            <span class="flex h-4 w-4 items-center justify-center rounded-full border text-[9px] font-bold"
                :class="passo === 2 ? 'border-[#00843f] bg-white' : 'border-slate-300 bg-white'">2</span>
            Seus dados e entrega
        </span>
    </nav>
</template>
