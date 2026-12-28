<script setup>
import { nextTick, onMounted, ref } from 'vue';
import { EMOJIS_REACAO } from './conversasUtil';

// Barra de reações do balão, igual à do WhatsApp (pedido do Lira 28/12/2026):
// 6 emojis rápidos + "+" para escolher outro. Tocar no emoji que já está
// marcado tira a reação. Usada na tela de Conversas (PC) e no app do celular.

defineProps({
    atual: { type: String, default: null },
    emojis: { type: Array, default: () => EMOJIS_REACAO },
    lado: { type: String, default: 'in' },
});

const emit = defineEmits(['escolher', 'fechar']);

const RAPIDAS = ['👍', '❤️', '😂', '😮', '😢', '🙏'];

const barra = ref(null);
const mais = ref(false);
const abaixo = ref(false);

// Balão no topo da lista: a barra abre embaixo para não sumir atrás do cabeçalho.
function ajustarPosicao() {
    const el = barra.value;
    if (!el) return;
    let pai = el.parentElement;
    while (pai && pai !== document.body) {
        const estilo = getComputedStyle(pai);
        if (/(auto|scroll)/.test(estilo.overflowY)) break;
        pai = pai.parentElement;
    }
    const topoVisivel = pai && pai !== document.body ? pai.getBoundingClientRect().top : 0;
    abaixo.value = el.getBoundingClientRect().top < topoVisivel + 4;
}

onMounted(() => nextTick(ajustarPosicao));

function abrirMais() {
    mais.value = true;
    nextTick(ajustarPosicao);
}

function escolher(emoji) {
    emit('escolher', emoji);
}
</script>

<template>
    <!-- Fundo transparente: tocar fora fecha -->
    <div class="fixed inset-0 z-40" @click.stop="emit('fechar')" @touchstart.passive.stop @contextmenu.prevent="emit('fechar')"></div>
    <div
        ref="barra"
        class="kz-reacoes absolute z-50"
        :class="[lado === 'out' ? 'right-0' : 'left-0', abaixo ? 'top-full mt-1' : 'bottom-full mb-1']"
        role="dialog"
        aria-label="Reagir à mensagem"
        @click.stop
    >
        <div v-if="!mais" class="flex items-center gap-0.5 px-1.5 py-1">
            <button
                v-for="emoji in RAPIDAS"
                :key="emoji"
                type="button"
                class="kz-reacao-btn"
                :class="atual === emoji ? 'kz-reacao-marcada' : ''"
                :title="atual === emoji ? 'Tirar a reação' : 'Reagir com ' + emoji"
                @click="escolher(emoji)"
            >{{ emoji }}</button>
            <button type="button" class="kz-reacao-btn kz-reacao-mais" title="Outro emoji" aria-label="Outro emoji" @click="abrirMais">+</button>
        </div>
        <div v-else class="grid max-h-56 w-[17.5rem] grid-cols-7 gap-0.5 overflow-y-auto p-2">
            <button
                v-for="emoji in emojis"
                :key="emoji"
                type="button"
                class="kz-reacao-btn"
                :class="atual === emoji ? 'kz-reacao-marcada' : ''"
                @click="escolher(emoji)"
            >{{ emoji }}</button>
        </div>
    </div>
</template>

<style scoped>
.kz-reacoes {
    border-radius: 9999px;
    background: #fff;
    box-shadow: 0 2px 10px rgba(11, 20, 26, 0.22);
    white-space: nowrap;
}
.kz-reacoes:has(.grid) { border-radius: 14px; }
.kz-reacao-btn {
    display: inline-flex;
    height: 38px;
    width: 38px;
    align-items: center;
    justify-content: center;
    border-radius: 9999px;
    font-size: 24px;
    line-height: 1;
    transition: transform 0.12s ease, background-color 0.12s ease;
}
.kz-reacao-btn:hover { transform: scale(1.18); background: rgba(0, 0, 0, 0.05); }
.kz-reacao-marcada { background: rgba(0, 0, 0, 0.1); }
.kz-reacao-mais { font-size: 22px; color: #54656f; background: rgba(0, 0, 0, 0.05); }
:global(.dark) .kz-reacoes { background: #233138; }
:global(.dark) .kz-reacao-btn:hover, :global(.dark) .kz-reacao-marcada, :global(.dark) .kz-reacao-mais { background: rgba(255, 255, 255, 0.1); }
:global(.dark) .kz-reacao-mais { color: #aebac1; }
</style>
