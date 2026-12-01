<script setup>
// Rastrear pedido (pedido 2026-10-10): busca pelo número ou link direto
// /rastreio/{ref} (o mesmo que vai no WhatsApp de pedido aprovado). Só com
// login desde 2026-10-17: o dono do pedido ou um admin. Depois de 3 buscas
// com erro do mesmo IP, pede o código da imagem (CAPTCHA, 2026-10-22).
// Pix novo de 24 h (pedidos:novo-pix, 2026-10-23): com o Pix aberto, o link
// abre sem login e mostra o QR Code e o copia e cola para pagar.
import AppLayout from '@/Shared/Layouts/AppLayout.vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    pedido: { type: Object, default: null },
    captcha: { type: Boolean, default: false },
});

// Cada imagem vale uma tentativa: se ela já estava na tela, troca depois de
// enviar. Na primeira vez que aparece não troca (seriam duas imagens e a
// sessão ficaria com o código da outra).
const captchaVersao = ref(Date.now());
const trocarCaptcha = () => { captchaVersao.value = Date.now(); };

const form = useForm({ pedido: '', captcha: '' });
const buscar = () => {
    const mostrava = props.captcha;
    form.post('/rastreio', {
        preserveScroll: true,
        onFinish: () => {
            form.captcha = '';
            if (mostrava) trocarCaptcha();
        },
    });
};

const formatPrice = (value) =>
    new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);
const formatDataLimite = (value) => new Intl.DateTimeFormat('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric', timeZone: 'UTC' }).format(new Date(value));
const formatDate = (value) => new Intl.DateTimeFormat('pt-BR', { dateStyle: 'long', timeStyle: 'short' }).format(new Date(value));

const ICONES = ['fa-receipt', 'fa-circle-check', 'fa-file-invoice', 'fa-box-open', 'fa-truck-fast', 'fa-house-circle-check'];

// Etapa atual = a primeira que ainda não aconteceu.
const eventos = computed(() => props.pedido?.eventos_transportadora ?? []);
const previsao = computed(() => props.pedido?.previsao_entrega ?? null);
// Viagem do pacote importado (28/11/2026): títulos em português vindos do servidor.
const internacional = computed(() => props.pedido?.rastreio_internacional ?? null);
const formatDia = (value) => new Intl.DateTimeFormat('pt-BR', { weekday: 'long', day: '2-digit', month: '2-digit', timeZone: 'America/Sao_Paulo' }).format(new Date(value));
const etapaAtual = computed(() => props.pedido?.etapas.findIndex((etapa) => !etapa.feito) ?? -1);

const copiado = ref(false);
const copiarCodigo = async () => {
    try {
        await navigator.clipboard.writeText(props.pedido.codigo_rastreio);
        copiado.value = true;
        setTimeout(() => { copiado.value = false; }, 2000);
    } catch {
        // sem permissão de área de transferência: o código continua visível na tela
    }
};

const pix = computed(() => props.pedido?.pix ?? null);
const pixCopiado = ref(false);
const copiarPix = async () => {
    try {
        await navigator.clipboard.writeText(pix.value.copia_e_cola);
        pixCopiado.value = true;
        setTimeout(() => { pixCopiado.value = false; }, 3000);
    } catch {
        // sem permissão: o código continua visível para copiar à mão
    }
};

// Confere o pagamento enquanto o Pix está na tela; pago ou vencido, recarrega.
let consulta = null;
const conferirPix = async () => {
    if (!pix.value?.status_url || document.hidden) return;
    try {
        const resposta = await fetch(pix.value.status_url, { headers: { Accept: 'application/json' } });
        if (!resposta.ok) return;
        const dados = await resposta.json();
        if (dados.pago || !dados.aberto) {
            clearInterval(consulta);
            router.reload();
        }
    } catch {
        // sem conexão: tenta na próxima
    }
};
onMounted(() => {
    if (pix.value) consulta = setInterval(conferirPix, 8000);
});
onBeforeUnmount(() => clearInterval(consulta));
</script>

<template>
    <Head :title="pedido ? `Pedido ${pedido.numero ?? pedido.id}` : 'Rastrear pedido'" />

    <AppLayout>
        <div class="mx-auto max-w-[720px] px-4 py-12 md:px-6">
            <h1 class="font-display text-3xl font-semibold">
                <i class="fa-solid mr-2 text-store-accent" :class="pedido?.publico ? 'fa-receipt' : 'fa-location-dot'"></i>{{ pedido?.publico ? 'Pagamento do pedido' : 'Rastrear pedido' }}
            </h1>

            <form v-if="!pedido" class="mt-8 flex flex-col gap-4 rounded-2xl border border-store-border bg-store-bg-raised p-6" @submit.prevent="buscar">
                <p class="text-sm text-store-fg-muted">
                    Informe o número do pedido.
                </p>
                <label class="flex flex-col gap-1 text-sm font-medium">
                    Número do pedido
                    <input v-model="form.pedido" type="text" autocapitalize="characters" placeholder="Ex.: 261011K7Q2M9XD"
                        class="rounded-lg border border-store-border-strong bg-store-bg px-3 py-2.5 font-normal" />
                </label>
                <p v-if="form.errors.pedido" class="text-sm text-red-600">
                    {{ form.errors.pedido }}
                </p>
                <div v-if="captcha" class="flex flex-col gap-2">
                    <p class="text-sm text-store-fg-muted">
                        Para continuar, digite os caracteres da imagem.
                    </p>
                    <div class="flex flex-wrap items-center gap-3">
                        <img :src="`/rastreio/captcha?v=${captchaVersao}`" alt="Código de verificação" width="200" height="64"
                            class="rounded-lg border border-store-border" />
                        <button type="button" class="rounded-lg border border-store-border-strong px-3 py-1.5 text-sm" @click="trocarCaptcha">
                            <i class="fa-solid fa-rotate mr-1"></i> Trocar imagem
                        </button>
                    </div>
                    <label class="flex flex-col gap-1 text-sm font-medium">
                        Código da imagem
                        <input v-model="form.captcha" type="text" autocomplete="off" autocapitalize="characters" maxlength="10"
                            class="rounded-lg border border-store-border-strong bg-store-bg px-3 py-2.5 font-normal uppercase" />
                    </label>
                    <p v-if="form.errors.captcha" class="text-sm text-red-600">
                        {{ form.errors.captcha }}
                    </p>
                </div>
                <button type="submit" :disabled="form.processing"
                    class="rounded-lg bg-store-accent px-4 py-3 font-semibold text-store-accent-contrast disabled:opacity-50">
                    <i class="fa-solid mr-1.5" :class="form.processing ? 'fa-spinner animate-spin' : 'fa-magnifying-glass'"></i>
                    Rastrear
                </button>
            </form>

            <template v-else>
                <section v-if="pix" class="mt-8 rounded-2xl border-2 border-emerald-500 bg-store-bg-raised p-6" aria-labelledby="pix-titulo">
                    <h2 id="pix-titulo" class="text-lg font-semibold">
                        <i class="fa-brands fa-pix mr-1.5 text-emerald-600"></i>Pague com Pix para confirmar o pedido
                    </h2>
                    <p class="mt-1 text-sm text-store-fg-muted">Pedido {{ pedido.numero ?? pedido.id }}</p>
                    <div class="mt-3 flex flex-wrap items-baseline justify-between gap-2">
                        <p class="text-2xl font-bold text-store-accent">{{ formatPrice(pix.valor) }}</p>
                        <p v-if="pix.vencimento" class="text-sm text-store-fg-muted">
                            Vale até {{ formatDate(pix.vencimento) }}
                        </p>
                    </div>
                    <div class="mt-4 flex flex-col items-center gap-4 md:flex-row md:items-start">
                        <img v-if="pix.qr_base64" :src="`data:image/png;base64,${pix.qr_base64}`" alt="QR Code do Pix"
                            width="200" height="200" class="h-[200px] w-[200px] rounded-lg border border-store-border bg-white p-2" />
                        <div class="flex w-full min-w-0 flex-col gap-3">
                            <p class="text-sm text-store-fg-muted">
                                Abra o app do seu banco, escolha Pix e leia o QR Code ou use o código copia e cola.
                            </p>
                            <label for="pix-copia-e-cola" class="text-xs font-medium text-store-fg-muted">Código Pix copia e cola</label>
                            <textarea id="pix-copia-e-cola" readonly rows="3" :value="pix.copia_e_cola"
                                class="w-full resize-none break-all rounded-lg border border-store-border bg-store-bg px-3 py-2 font-store-mono text-xs"
                                @focus="$event.target.select()"></textarea>
                            <button type="button" class="rounded-lg bg-emerald-600 px-4 py-3 font-semibold text-white hover:bg-emerald-700" @click="copiarPix">
                                <i class="fa-regular mr-1.5" :class="pixCopiado ? 'fa-circle-check' : 'fa-copy'"></i>
                                {{ pixCopiado ? 'Código copiado! Cole no app do banco' : 'Copiar código Pix' }}
                            </button>
                            <p class="text-xs text-store-fg-muted" aria-live="polite">
                                <i class="fa-solid fa-spinner mr-1 animate-spin"></i> Assim que o pagamento cair, esta página confirma sozinha.
                            </p>
                        </div>
                    </div>
                </section>

                <!-- Pacote na agência (2026-11-20, #4172): endereço para retirar, em destaque. -->
                <section v-if="pedido.retirada" class="mt-8 overflow-hidden rounded-2xl border-2 border-orange-400 bg-orange-50 text-orange-950">
                    <div class="bg-orange-500 px-6 py-3 text-white">
                        <p class="text-lg font-bold"><i class="fa-solid fa-store mr-2"></i>Seu pedido está esperando você na agência</p>
                    </div>
                    <div class="flex flex-col gap-3 p-6 text-sm">
                        <p>Os Correios deixaram o pacote disponível para retirada. Ele não será entregue no seu endereço.</p>
                        <div v-if="pedido.retirada.endereco">
                            <p class="text-xs font-semibold uppercase tracking-wide text-orange-700">Onde retirar</p>
                            <p class="mt-1 text-base font-semibold">{{ pedido.retirada.endereco }}</p>
                            <a :href="pedido.retirada.mapa" target="_blank" rel="noopener"
                                class="mt-2 inline-flex items-center gap-1.5 rounded-lg bg-orange-500 px-3 py-2 font-semibold text-white hover:bg-orange-600">
                                <i class="fa-solid fa-location-dot"></i> Abrir no mapa
                            </a>
                        </div>
                        <p v-else>Consulte o endereço da agência pelo botão "Ver nos Correios" com o código abaixo.</p>
                        <div>
                            <p class="text-xs font-semibold uppercase tracking-wide text-orange-700">Leve</p>
                            <p class="mt-1">Documento com foto e o código <span class="font-store-mono font-semibold">{{ pedido.codigo_rastreio }}</span>
                                <button type="button" class="ml-1 rounded border border-orange-300 px-2 py-0.5 text-xs" @click="copiarCodigo">
                                    <i class="fa-regular mr-1" :class="copiado ? 'fa-circle-check' : 'fa-copy'"></i>{{ copiado ? 'Copiado' : 'Copiar' }}
                                </button>
                            </p>
                        </div>
                        <p v-if="pedido.retirada.ate" class="rounded-lg bg-white px-4 py-3 font-medium">
                            <i class="fa-solid fa-hourglass-half mr-1 text-orange-500"></i>
                            Retire até <b>{{ formatDataLimite(pedido.retirada.ate) }}</b>. Depois disso, os Correios devolvem o pacote para nós.
                        </p>
                    </div>
                </section>

                <div v-if="!pedido.publico" class="mt-8 rounded-2xl border border-store-border bg-store-bg-raised p-6">
                    <div class="flex flex-wrap items-baseline justify-between gap-2">
                        <p class="text-lg font-semibold">Pedido {{ pedido.numero ?? pedido.id }}</p>
                        <p class="text-xs text-store-fg-muted">{{ formatDate(pedido.criado_em) }}</p>
                    </div>

                    <p v-if="pedido.cancelado" class="mt-4 rounded-lg bg-red-50 px-4 py-3 text-sm font-medium text-red-700">
                        <i class="fa-solid fa-circle-xmark mr-1"></i> Este pedido foi cancelado.
                    </p>

                    <ol v-else class="mt-6 flex flex-col">
                        <li v-for="(etapa, index) in pedido.etapas" :key="etapa.titulo" class="relative flex gap-4 pb-6 last:pb-0">
                            <span v-if="index < pedido.etapas.length - 1" class="absolute left-[17px] top-9 h-[calc(100%-36px)] w-0.5"
                                :class="etapa.feito ? 'bg-emerald-500' : 'bg-store-border'"></span>
                            <span class="flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-sm"
                                :class="etapa.feito ? 'bg-emerald-500 text-white' : (index === etapaAtual ? 'border-2 border-emerald-500 text-emerald-600' : 'border border-store-border text-store-fg-faint')">
                                <i class="fa-solid" :class="ICONES[index]"></i>
                            </span>
                            <div class="min-w-0 flex-1 pt-1.5">
                                <p class="font-medium" :class="etapa.feito || index === etapaAtual ? '' : 'text-store-fg-faint'">{{ etapa.titulo }}</p>
                                <p v-if="index === etapaAtual" class="text-xs text-emerald-600">Próxima etapa</p>
                                <!-- Etapas da transportadora logo abaixo de "Pedido enviado" (pedido do Lira em 2026-11-09). -->
                                <ol v-if="etapa.titulo === 'Pedido enviado' && eventos.length" class="mt-3 flex flex-col gap-3 border-l-2 border-dashed border-emerald-300 pl-4">
                                    <li v-for="(evento, i) in eventos" :key="i" class="relative">
                                        <span class="absolute -left-[23px] top-1.5 h-2.5 w-2.5 rounded-full" :class="i === 0 ? 'bg-emerald-500 ring-4 ring-emerald-100' : 'bg-emerald-300'"></span>
                                        <p class="text-sm" :class="i === 0 ? 'font-semibold' : 'text-store-fg-muted'">{{ evento.titulo }}</p>
                                        <p v-if="evento.descricao" class="text-xs text-store-fg-muted">{{ evento.descricao }}</p>
                                        <p class="text-xs text-store-fg-faint">
                                            <span v-if="evento.quando">{{ formatDate(evento.quando) }}</span><span v-if="evento.quando && evento.local"> · </span><span v-if="evento.local">{{ evento.local }}</span>
                                        </p>
                                    </li>
                                </ol>
                                <p v-if="etapa.titulo === 'Entregue' && previsao" class="mt-0.5 text-xs" :class="previsao.entregue ? 'text-emerald-600' : 'text-store-fg-muted'">
                                    <i class="fa-regular fa-calendar mr-1"></i>{{ previsao.entregue ? 'Entregue em' : 'Previsão de entrega: até' }} {{ formatDia(previsao.data) }}
                                </p>
                            </div>
                        </li>
                    </ol>
                </div>

                <section v-if="internacional && !pedido.publico && !pedido.cancelado" class="mt-4 rounded-2xl border border-store-border bg-store-bg-raised p-6">
                    <p class="text-sm text-store-fg-muted">Viagem do pacote</p>
                    <p class="mt-1 flex items-center gap-2 text-lg font-semibold" :class="internacional.entregue ? 'text-emerald-600' : ''">
                        <i class="fa-solid" :class="internacional.entregue ? 'fa-house-circle-check' : 'fa-plane'" aria-hidden="true"></i>
                        {{ internacional.titulo }}
                    </p>
                    <p v-if="!internacional.entregue" class="mt-1 text-xs text-store-fg-muted">
                        Este produto vem de fora do Brasil. As atualizações aparecem aqui conforme o pacote avança.
                    </p>
                    <ol v-if="internacional.eventos.length" class="mt-4 flex flex-col gap-3">
                        <li v-for="(evento, index) in internacional.eventos" :key="index" class="border-l-2 pl-3"
                            :class="index === 0 ? 'border-emerald-500' : 'border-store-border'">
                            <p class="text-sm" :class="index === 0 ? 'font-semibold' : 'text-store-fg-muted'">{{ evento.titulo }}</p>
                            <p class="text-xs text-store-fg-faint">
                                <span v-if="evento.quando">{{ formatDate(evento.quando) }}</span><span v-if="evento.quando && evento.local"> · </span><span v-if="evento.local">{{ evento.local }}</span>
                            </p>
                        </li>
                    </ol>
                </section>

                <div v-if="pedido.codigo_rastreio && !pedido.publico" class="mt-4 rounded-2xl border border-store-border bg-store-bg-raised p-6">
                    <p class="text-sm text-store-fg-muted">
                        Código de rastreio<span v-if="pedido.transportadora"> · {{ pedido.transportadora }}</span>
                    </p>
                    <div class="mt-2 flex flex-wrap items-center gap-3">
                        <span class="font-store-mono text-lg font-semibold tracking-wider">{{ pedido.codigo_rastreio }}</span>
                        <button type="button" class="rounded-lg border border-store-border-strong px-3 py-1.5 text-sm" @click="copiarCodigo">
                            <i class="fa-regular mr-1" :class="copiado ? 'fa-circle-check' : 'fa-copy'"></i>{{ copiado ? 'Copiado' : 'Copiar' }}
                        </button>
                        <a v-if="pedido.rastreio_url" :href="pedido.rastreio_url" target="_blank" rel="noopener"
                            class="rounded-lg bg-store-accent px-3 py-1.5 text-sm font-semibold text-store-accent-contrast">
                            <i class="fa-solid fa-truck-fast mr-1"></i> {{ pedido.rastreio_correios ? 'Ver nos Correios' : 'Rastrear entrega' }}
                        </a>
                    </div>
                </div>
                <p v-else-if="!pedido.cancelado && !pedido.publico && !pix && !internacional" class="mt-4 rounded-2xl border border-dashed border-store-border px-6 py-4 text-sm text-store-fg-muted">
                    <i class="fa-regular fa-clock mr-1"></i> O código de rastreio aparece aqui assim que o pedido for despachado.
                </p>

                <div v-if="pedido.eventos?.length && !pedido.publico" class="mt-4 rounded-2xl border border-store-border bg-store-bg-raised p-6">
                    <p class="text-sm font-semibold">Andamento na transportadora</p>
                    <ol class="mt-3 flex flex-col gap-3">
                        <li v-for="(evento, index) in pedido.eventos" :key="index" class="border-l-2 pl-3"
                            :class="index === 0 ? 'border-store-accent' : 'border-store-border'">
                            <p class="text-sm font-medium" :class="index === 0 ? '' : 'text-store-fg-muted'">{{ evento.titulo }}</p>
                            <p v-if="evento.info" class="text-xs text-store-fg-muted">{{ evento.info }}</p>
                            <p class="text-xs text-store-fg-faint">
                                <span v-if="evento.em">{{ formatDate(evento.em) }}</span><span v-if="evento.local"> · {{ evento.local }}</span>
                            </p>
                        </li>
                    </ol>
                </div>

                <div class="mt-4 rounded-2xl border border-store-border bg-store-bg-raised p-6">
                    <p class="text-sm font-semibold">Itens</p>
                    <div class="mt-2 flex flex-col gap-1 text-sm text-store-fg-muted">
                        <span v-for="(item, index) in pedido.itens" :key="index">{{ item.nome }} × {{ item.quantidade }}</span>
                    </div>
                    <div class="mt-3 flex items-baseline justify-between border-t border-store-border pt-3 text-sm">
                        <span>{{ pedido.publico ? 'Total do pedido' : `Entrega em ${pedido.cidade || '—'}` }}</span>
                        <span class="font-semibold text-store-accent">{{ formatPrice(pedido.total) }}</span>
                    </div>
                </div>

                <Link v-if="!pedido.publico" href="/rastreio" class="mt-6 inline-block text-sm font-medium text-store-accent hover:underline">
                    Rastrear outro pedido
                </Link>
            </template>
        </div>
    </AppLayout>
</template>
