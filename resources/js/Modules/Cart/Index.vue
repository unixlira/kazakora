<script setup>
import AppLayout from '@/Shared/Layouts/AppLayout.vue';
import { Head, Link, router } from '@inertiajs/vue3';
import { confirmDelete } from '@/Shared/notify';
import { primaryImage } from '@/Shared/productCard';
import { variacaoDoItem } from '@/Shared/variacaoDoItem';

const props = defineProps({
    items: {
        type: Array,
        default: () => [],
    },
    total: {
        type: Number,
        default: 0,
    },
    // Black Friday automática (2026-11-24): { code, valor } do cupom que já entrou no carrinho.
    cupomBlackFriday: {
        type: Object,
        default: null,
    },
});

const formatPrice = (value) =>
    new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);

const updateQuantity = (productId, quantity) => {
    router.patch(`/carrinho/${productId}`, { quantity }, { preserveScroll: true });
};

const increment = (item) => updateQuantity(item.product.id, item.quantity + 1);
const decrement = (item) => updateQuantity(item.product.id, item.quantity - 1);

const removeItem = async (productId) => {
    if (await confirmDelete({ title: 'Remover item do carrinho?' })) {
        router.delete(`/carrinho/${productId}`, { preserveScroll: true });
    }
};
</script>

<template>
    <Head title="Carrinho" />

    <AppLayout>
        <div class="mx-auto max-w-[1000px] px-4 py-12 md:px-6">
            <h1 class="text-3xl font-bold">Carrinho</h1>

            <!-- Carrinho vazio (pedido 2026-10-23): frase e, abaixo, botão verde para a lista de produtos. -->
            <div v-if="items.length === 0" class="mt-12 flex flex-col items-center text-center">
                <p class="text-store-fg-muted">Seu carrinho está vazio.</p>
                <Link href="/?todos=1#produtos"
                    class="mt-4 inline-flex items-center justify-center rounded-lg bg-green-600 px-6 py-3 text-sm font-semibold text-white transition hover:bg-green-700 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-green-600 focus-visible:ring-offset-2">
                    Ver catálogo
                </Link>
            </div>

            <template v-else>
                <div class="mt-8 divide-y divide-store-border rounded-2xl border border-store-border bg-store-bg-raised">
                    <div v-for="item in items" :key="item.product.id" class="flex flex-wrap items-center gap-4 p-5">
                        <Link :href="`/produtos/${item.product.slug}`"
                            class="flex h-16 w-16 shrink-0 items-center justify-center overflow-hidden rounded-xl border border-store-border bg-store-bg-sunken">
                            <img v-if="primaryImage(item.product)" :src="primaryImage(item.product)" :alt="item.product.name" class="h-full w-full object-cover">
                            <i v-else class="fas fa-box-open text-xl text-store-accent-strong opacity-40"></i>
                        </Link>

                        <div class="min-w-[180px] flex-1">
                            <Link :href="`/produtos/${item.product.slug}`" class="font-medium hover:text-store-accent hover:underline">{{ item.product.name }}</Link>
                            <p v-if="variacaoDoItem(item.product)" class="text-sm text-store-fg-muted" data-variacao-item>{{ variacaoDoItem(item.product) }}</p>
                            <p class="text-sm text-store-fg-muted">{{ formatPrice(item.product.final_price) }}</p>
                        </div>

                        <div class="flex items-center gap-2 rounded-full border border-store-border-strong px-1 py-1">
                            <button type="button" class="flex h-7 w-7 items-center justify-center rounded-full hover:bg-store-bg-sunken" @click="decrement(item)">
                                <i class="fas fa-minus text-xs"></i>
                            </button>
                            <span class="w-6 text-center text-sm font-semibold">{{ item.quantity }}</span>
                            <button type="button" class="flex h-7 w-7 items-center justify-center rounded-full hover:bg-store-bg-sunken disabled:cursor-not-allowed disabled:opacity-40"
                                :disabled="item.quantity >= item.product.stock" @click="increment(item)">
                                <i class="fas fa-plus text-xs"></i>
                            </button>
                        </div>

                        <span class="w-28 text-right font-semibold">{{ formatPrice(item.subtotal) }}</span>

                        <button type="button" class="flex h-9 w-9 items-center justify-center rounded-full text-red-600 hover:bg-red-50 hover:text-red-700" aria-label="Remover" @click="removeItem(item.product.id)">
                            <i class="fas fa-trash-can"></i>
                        </button>
                    </div>
                </div>

                <div class="mt-8 flex justify-end">
                    <div class="w-full max-w-sm rounded-2xl border border-store-border bg-store-bg-raised p-6">
                        <div v-if="cupomBlackFriday" class="mb-3 flex items-baseline justify-between text-sm font-semibold text-[#00843f]" data-cupom-carrinho>
                            <span>Cupom {{ cupomBlackFriday.code }}</span>
                            <span>-{{ formatPrice(cupomBlackFriday.valor) }}</span>
                        </div>
                        <div class="flex items-baseline justify-between border-b border-store-border pb-4">
                            <span class="text-lg font-semibold">Total</span>
                            <span class="text-2xl font-bold">{{ formatPrice(cupomBlackFriday ? Math.round((total - cupomBlackFriday.valor) * 100) / 100 : total) }}</span>
                        </div>
                        <Link href="/finalizacao"
                            class="mt-5 flex items-center justify-center gap-2 rounded-xl bg-[#0FB930] py-3.5 text-center text-lg font-bold text-white shadow-[0_4px_0_#0a8a23] transition hover:brightness-105 active:translate-y-0.5 active:shadow-[0_2px_0_#0a8a23]">
                            <i class="fa-solid fa-lock"></i> Finalizar compra
                        </Link>
                    </div>
                </div>
            </template>
        </div>
    </AppLayout>
</template>
