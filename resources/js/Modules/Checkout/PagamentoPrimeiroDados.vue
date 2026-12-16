<script setup>
// Checkout "pagamento primeiro" (V2, pedido do Lira 15/12/2026), passo 2 e
// último: pagamento já aprovado; nome, WhatsApp, e-mail e endereço numa tela
// só, com um botão "Confirmar entrega". Sem repetir CPF nem o que já foi
// digitado (nome do cartão e e-mail vêm preenchidos). Sem estes dados o pedido
// não é preparado: nada de nota, etiqueta nem separação até aqui.
import CheckoutLayout from '@/Shared/Layouts/CheckoutLayout.vue';
import PassosPagamentoPrimeiro from './Partes/PassosPagamentoPrimeiro.vue';
import { maskCep, useCep } from '@/Shared/useCep';
import { isValidEmail, maskPhone } from '@/Shared/useMasks';
import { Head, router, usePage } from '@inertiajs/vue3';
import { computed, reactive, ref, watch } from 'vue';

const props = defineProps({
    order: { type: Object, required: true },
    prefill: { type: Object, default: () => ({}) },
    salvarUrl: { type: String, required: true },
    suporteWhatsapp: { type: String, required: true },
});

const page = usePage();
const errosServidor = computed(() => page.props.errors ?? {});
const formatPrice = (valor) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(valor) || 0);

const form = reactive({
    nome: props.prefill.nome ?? '',
    telefone: props.prefill.telefone ? maskPhone(props.prefill.telefone) : '',
    email: props.prefill.email ?? '',
    cep: '',
    numero: '',
    complemento: '',
    rua: '',
    bairro: '',
    cidade: '',
    uf: '',
});

// CEP: autocompleta rua, bairro, cidade e UF. Sem resposta, os campos abrem para digitar.
const { loading: cepCarregando, error: cepErro, lookup } = useCep();
const enderecoAberto = ref(false);
const cepAchado = ref(false);
const buscarCep = async () => {
    const digitos = form.cep.replace(/\D/g, '');
    cepAchado.value = false;
    if (digitos.length !== 8) return;
    const achado = await lookup(digitos);
    if (achado) {
        Object.assign(form, { rua: achado.street, bairro: achado.neighborhood, cidade: achado.city, uf: achado.state });
        cepAchado.value = true;
        // CEP de cidade inteira (sem rua): pede a rua.
        enderecoAberto.value = !achado.street || !achado.neighborhood;
    } else {
        enderecoAberto.value = true;
    }
};
watch(() => form.cep, (valor) => { if (valor.replace(/\D/g, '').length === 8) buscarCep(); });

const nomeValido = computed(() => form.nome.trim().split(/\s+/).filter(Boolean).length >= 2);
const telefoneValido = computed(() => { const d = form.telefone.replace(/\D/g, ''); return d.length === 10 || d.length === 11; });
const completo = computed(() => nomeValido.value && telefoneValido.value && isValidEmail(form.email.trim())
    && form.cep.replace(/\D/g, '').length === 8 && form.numero.trim() !== ''
    && form.rua.trim() !== '' && form.bairro.trim() !== '' && form.cidade.trim() !== '' && form.uf.trim().length === 2);

const enviando = ref(false);
const confirmar = () => {
    if (!completo.value || enviando.value) return;
    enviando.value = true;
    router.post(props.salvarUrl, { ...form, uf: form.uf.toUpperCase() }, {
        preserveScroll: true,
        onError: (erros) => {
            if (erros.rua || erros.bairro || erros.cidade || erros.uf) enderecoAberto.value = true;
        },
        onFinish: () => { enviando.value = false; },
    });
};

const erro = (campo) => errosServidor.value[campo] ?? null;
const inputClass = 'mt-1 w-full rounded-full border border-transparent bg-[#F1F2F4] px-5 py-3 text-[15px] text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-slate-300 focus:bg-white focus:ring-2 focus:ring-emerald-100';
const inputErroClass = 'border-red-500 bg-red-50 ring-1 ring-red-200';
const rotuloClass = 'ml-4 text-xs font-semibold text-slate-600';
</script>

<template>
    <Head title="Seus dados e entrega" />

    <CheckoutLayout sem-relogio>
        <PassosPagamentoPrimeiro :passo="2" />

        <div class="mx-auto w-full max-w-[640px] px-3 py-4 md:px-6 lg:py-8">
            <section class="rounded-[24px] bg-white p-5 shadow-[0_4px_24px_rgba(15,23,42,0.07)] md:p-7" aria-labelledby="titulo-dados">
                <p class="flex items-center gap-2 text-sm font-semibold text-[#00843f]">
                    <i class="fa-solid fa-circle-check" aria-hidden="true"></i>
                    Pagamento aprovado{{ order.metodo === 'pix' ? ' no Pix' : order.metodo === 'card' ? ' no cartão' : '' }} · {{ formatPrice(order.total) }}
                </p>
                <h1 id="titulo-dados" class="mt-2 text-xl font-extrabold text-slate-900">Falta pouco para enviar seu pedido</h1>
                <p class="mt-1 text-xs text-slate-500">Pedido {{ order.numero }}</p>

                <div class="mt-4 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm leading-snug text-amber-900" role="note">
                    <strong>Necessário para finalizar seu pedido:</strong> sem estes dados não conseguimos emitir a nota fiscal nem enviar.
                </div>

                <form class="mt-5 space-y-3" novalidate @submit.prevent="confirmar">
                    <label class="block">
                        <span :class="rotuloClass">Nome completo</span>
                        <input v-model="form.nome" type="text" autocomplete="name" required placeholder="Nome e sobrenome" :class="[inputClass, erro('nome') && inputErroClass]">
                        <small v-if="erro('nome')" class="ml-4 text-xs text-red-600">{{ erro('nome') }}</small>
                    </label>
                    <label class="block">
                        <span :class="rotuloClass">WhatsApp</span>
                        <input :value="form.telefone" type="tel" inputmode="tel" autocomplete="tel-national" required placeholder="(11) 99999-9999"
                            :class="[inputClass, erro('telefone') && inputErroClass]" @input="form.telefone = maskPhone($event.target.value)">
                        <small v-if="erro('telefone')" class="ml-4 text-xs text-red-600">{{ erro('telefone') }}</small>
                    </label>
                    <label class="block">
                        <span :class="rotuloClass">E-mail</span>
                        <input v-model="form.email" type="email" inputmode="email" autocomplete="email" required :class="[inputClass, erro('email') && inputErroClass]">
                        <small v-if="erro('email')" class="ml-4 text-xs text-red-600">{{ erro('email') }}</small>
                    </label>

                    <h2 class="pt-2 text-base font-extrabold text-slate-900">Endereço de entrega</h2>
                    <div class="grid grid-cols-[minmax(0,1fr)_minmax(0,0.8fr)] gap-3">
                        <label class="block">
                            <span :class="rotuloClass">CEP</span>
                            <input :value="form.cep" type="text" inputmode="numeric" autocomplete="postal-code" required placeholder="00000-000"
                                :class="[inputClass, (erro('cep') || cepErro) && inputErroClass]" @input="form.cep = maskCep($event.target.value)">
                        </label>
                        <label class="block">
                            <span :class="rotuloClass">Número</span>
                            <input v-model="form.numero" type="text" inputmode="text" autocomplete="address-line2" required placeholder="Nº ou S/N" :class="[inputClass, erro('numero') && inputErroClass]">
                        </label>
                    </div>
                    <small v-if="erro('cep')" class="ml-4 block text-xs text-red-600">{{ erro('cep') }}</small>
                    <small v-else-if="cepErro" class="ml-4 block text-xs text-red-600">{{ cepErro }}</small>
                    <small v-if="erro('numero')" class="ml-4 block text-xs text-red-600">{{ erro('numero') }}</small>
                    <p v-if="cepCarregando" class="ml-4 text-xs text-slate-500"><i class="fa-solid fa-spinner mr-1 animate-spin" aria-hidden="true"></i>Buscando o endereço…</p>
                    <p v-else-if="cepAchado && !enderecoAberto" class="ml-4 text-sm text-slate-700">
                        <i class="fa-solid fa-location-dot mr-1 text-[#00843f]" aria-hidden="true"></i>{{ form.rua }}, {{ form.bairro }} · {{ form.cidade }}/{{ form.uf }}
                        <button type="button" class="ml-1 text-xs font-semibold text-sky-700 underline" @click="enderecoAberto = true">corrigir</button>
                    </p>

                    <template v-if="enderecoAberto">
                        <label class="block">
                            <span :class="rotuloClass">Rua</span>
                            <input v-model="form.rua" type="text" autocomplete="address-line1" required :class="[inputClass, erro('rua') && inputErroClass]">
                            <small v-if="erro('rua')" class="ml-4 text-xs text-red-600">{{ erro('rua') }}</small>
                        </label>
                        <label class="block">
                            <span :class="rotuloClass">Bairro</span>
                            <input v-model="form.bairro" type="text" required :class="[inputClass, erro('bairro') && inputErroClass]">
                        </label>
                        <div class="grid grid-cols-[minmax(0,1fr)_5rem] gap-3">
                            <label class="block">
                                <span :class="rotuloClass">Cidade</span>
                                <input v-model="form.cidade" type="text" autocomplete="address-level2" required :class="[inputClass, erro('cidade') && inputErroClass]">
                            </label>
                            <label class="block">
                                <span :class="rotuloClass">UF</span>
                                <input v-model="form.uf" type="text" maxlength="2" autocomplete="address-level1" required class="uppercase" :class="[inputClass, erro('uf') && inputErroClass]">
                            </label>
                        </div>
                    </template>

                    <label class="block">
                        <span :class="rotuloClass">Complemento <span class="font-normal text-slate-400">(opcional)</span></span>
                        <input v-model="form.complemento" type="text" placeholder="Apto, bloco, referência" :class="inputClass">
                    </label>

                    <button type="submit" :disabled="!completo || enviando" data-testid="confirmar-entrega"
                        class="!mt-5 flex w-full items-center justify-center gap-2 rounded-full bg-[#00843f] px-6 py-4 text-lg font-bold text-white shadow-[0_6px_16px_rgba(0,132,63,0.28)] transition hover:brightness-105 active:translate-y-px disabled:cursor-not-allowed disabled:opacity-50">
                        <i class="fa-solid" :class="enviando ? 'fa-spinner animate-spin' : 'fa-truck-fast'" aria-hidden="true"></i>
                        {{ enviando ? 'Confirmando…' : 'Confirmar entrega' }}
                    </button>
                    <p v-if="!completo" class="text-center text-xs text-slate-500">Preencha todos os campos para confirmar.</p>
                </form>

                <p class="mt-5 text-center text-xs text-slate-500">
                    Alguma dificuldade?
                    <a :href="suporteWhatsapp" target="_blank" rel="noopener" class="font-semibold text-[#128C7E] underline underline-offset-2">
                        <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Falar com o suporte no WhatsApp
                    </a>
                </p>
            </section>
        </div>
    </CheckoutLayout>
</template>
