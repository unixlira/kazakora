<script setup>
/**
 * Conta do fornecedor (pedido do Lira em 21/12/2026): a dívida com a Kicool
 * por dia de retirada, igual à planilha dele. Verde = a plataforma já pagou
 * a venda, pode pagar a Kicool; amarelo = devolução/cancelamento, não paga;
 * neutro = esperando a plataforma; vermelho = prejuízo. Embaixo de cada dia,
 * quanto vai para a Kicool, DAS, Zion e o lucro para a Cora. Regras em
 * app/Modules/Financeiro/Support/ContaDoFornecedor.php.
 */
import AdminLayout from '@/Shared/Layouts/AdminLayout.vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { confirmDelete } from '@/Shared/notify';

const props = defineProps({
    filtro: { type: Object, required: true },
    painel: { type: Object, required: true },
    diasComRetirada: { type: Array, default: () => [] },
    aliquota: { type: Number, default: 4 },
    zionBases: { type: Object, default: () => ({}) },
    podeEditar: { type: Boolean, default: false },
    segunda: { type: Object, required: true },
    pagamentos: { type: Array, default: () => [] },
});

const brl = (v) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(v ?? 0);
const dataCurta = (d) => (d ? new Date(`${d}T00:00:00`).toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' }) : '');
const dataLonga = (d) => new Date(`${d}T00:00:00`).toLocaleDateString('pt-BR', { weekday: 'long', day: '2-digit', month: 'long' });
const somaDias = (d, n) => {
    const x = new Date(`${d}T12:00:00`);
    x.setDate(x.getDate() + n);
    return x.toISOString().slice(0, 10);
};

const ir = (dia, ver = props.filtro.ver) => router.get('/admin/conta-fornecedor', { dia, ver }, { preserveScroll: true, preserveState: false });
const passo = computed(() => ({ dia: 1, semana: 7, mes: 30 })[props.filtro.ver] ?? 1);
const titulo = computed(() => {
    if (props.filtro.ver === 'dia') return dataLonga(props.filtro.dia);
    if (props.filtro.ver === 'semana') return `Semana de ${dataCurta(props.filtro.de)} a ${dataCurta(props.filtro.ate)}`;
    return new Date(`${props.filtro.dia}T00:00:00`).toLocaleDateString('pt-BR', { month: 'long', year: 'numeric' });
});

const aberto = computed(() => props.painel.aberto);
const semana = ['Dom', 'Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb'];
const diaSemana = (d) => `${semana[new Date(`${d}T12:00:00`).getDay()]} ${dataCurta(d)}`;
const canaisTexto = (canais) => canais.map((c) => `${c.canal} ${brl(c.valor)}`).join(' · ');
const atualizadoEm = computed(() => {
    if (!props.segunda.atualizado_em) return 'ainda não conferido';
    const d = new Date(props.segunda.atualizado_em);
    return `Atualizado em ${d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit' })} às ${d.toLocaleTimeString('pt-BR', { hour: '2-digit', minute: '2-digit' })}`;
});
const zion = computed(() => props.painel.zion);

const cores = {
    pagar: 'border-l-emerald-500 bg-emerald-50 dark:bg-emerald-950/30',
    espera: 'border-l-amber-400 bg-amber-50 dark:bg-amber-950/30',
    esperando: 'border-l-slate-300 bg-[var(--surface)]',
    pago: 'border-l-slate-400 bg-slate-50 opacity-75 dark:bg-slate-900/40',
    adiantado: 'border-l-sky-500 bg-sky-50 dark:bg-sky-950/30',
    devolvido: 'border-l-slate-400 bg-slate-50 opacity-75 dark:bg-slate-900/40',
};
const rotulos = {
    pagar: { texto: 'Pagar', classe: 'bg-emerald-600 text-white' },
    espera: { texto: 'Em espera', classe: 'bg-amber-400 text-amber-950' },
    esperando: { texto: 'Esperando a plataforma', classe: 'bg-slate-200 text-slate-700' },
    pago: { texto: 'Pago à Kicool', classe: 'bg-slate-500 text-white' },
    adiantado: { texto: 'Adiantado do C6', classe: 'bg-sky-600 text-white' },
    devolvido: { texto: 'Devolvido à Kicool', classe: 'bg-slate-500 text-white' },
};

const acao = async (linha, nome, extra = {}) => {
    const perguntas = {
        pagar: `Marcar ${brl(linha.custo)} como pago à Kicool?`,
        devolvido: `O produto voltou para a Kicool? ${brl(linha.custo)} sai da dívida.`,
        pagar_mesmo_assim: `Pagar ${brl(linha.custo)} mesmo com a devolução (o produto fica com você)?`,
    };
    if (perguntas[nome] && !(await confirmDelete({ title: perguntas[nome], text: 'Dá para desfazer depois.', icon: 'question', confirmButtonText: 'Sim', confirmButtonColor: '#059669' }))) return;
    if (nome === 'espera') {
        const motivo = window.prompt('Por que fica em espera?', 'Devolução combinada com o cliente');
        if (motivo === null) return;
        extra.motivo = motivo;
    }
    if (nome === 'perda') {
        const valor = window.prompt('Quanto perdeu além do custo (frete de volta, produto avariado)? Em R$', linha.perda_extra ?? '');
        if (valor === null) return;
        const motivo = window.prompt('Motivo da perda', linha.perda_motivo ?? 'Frete de volta');
        if (motivo === null) return;
        extra.valor = Number(String(valor).replace(',', '.')) || 0;
        extra.motivo = motivo;
    }
    router.post(`/admin/conta-fornecedor/${linha.id}/acao`, { acao: nome, ...extra }, { preserveScroll: true });
};

// "Paguei a Kicool": pede valor, data e o ID do Pix e registra o pagamento.
const agoraLocal = () => {
    const d = new Date();
    d.setMinutes(d.getMinutes() - d.getTimezoneOffset());
    return d.toISOString().slice(0, 16);
};
const pagando = ref(null);
const formPagamento = useForm({ valor: '', pago_em: '', transacao_id: '', autenticacao: '', destino: 'Kicool (Pix)', observacao: '', ids: [], acertar_c6: false });
const pagarTudo = (ids, valor, onde, acertarC6 = false) => {
    if (!ids.length && !acertarC6) return;
    pagando.value = { onde, linhas: ids.length, valor };
    formPagamento.clearErrors();
    Object.assign(formPagamento, { valor: Number(valor).toFixed(2), pago_em: agoraLocal(), transacao_id: '', autenticacao: '', observacao: '', ids, acertar_c6: acertarC6 });
    setTimeout(() => document.querySelector('[data-test=form-pagamento]')?.scrollIntoView({ behavior: 'smooth', block: 'center' }), 50);
};
const salvarPagamento = () => formPagamento.post('/admin/conta-fornecedor/pagamento', { preserveScroll: true, onSuccess: () => (pagando.value = null) });
const dataHora = (iso) => new Date(iso).toLocaleString('pt-BR', { day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit' });
const verAdiantado = ref(false);
const verdesDoDia = (dia) => dia.linhas.filter((l) => l.situacao === 'pagar').map((l) => l.id);

const abrirZion = ref(false);
const formZion = useForm({ fixo_mensal: zion.value.fixo_mensal, percentual: zion.value.percentual, base: zion.value.base });
const salvarZion = () => formZion.post('/admin/conta-fornecedor/zion', { preserveScroll: true, onSuccess: () => (abrirZion.value = false) });
</script>

<template>
    <Head title="Conta do fornecedor" />

    <AdminLayout>
        <div class="mx-auto max-w-6xl">
            <h1 class="text-2xl font-bold">Conta do fornecedor <span class="text-base font-medium text-[var(--texto-suave)]">Kicool</span></h1>
            <p class="mt-1 text-sm text-[var(--texto-suave)]">
                Você paga a Kicool quando a plataforma te paga. <b class="text-emerald-700">Verde</b> = o dinheiro da venda já caiu, pode pagar.
                <b class="text-amber-600">Amarelo</b> = devolução ou cancelamento, não pague: espere o produto voltar e devolva.
                Sem cor = a plataforma ainda não pagou. <b class="text-red-600">Vermelho</b> = prejuízo.
            </p>

            <!-- Segunda-feira: soma acumulada do que a plataforma já liberou (inclui o atrasado) -->
            <section class="mt-4 rounded-2xl border border-emerald-200 bg-emerald-50 p-4 dark:border-emerald-900 dark:bg-emerald-950/30" data-test="segunda">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="text-sm font-extrabold uppercase tracking-wider text-emerald-800 dark:text-emerald-300">Pagar na segunda {{ dataCurta(segunda.segunda) }}</div>
                        <div class="text-4xl font-extrabold sm:text-5xl" data-test="pagar-segunda">{{ brl(segunda.pagar) }}</div>
                        <div class="mt-1 text-xs text-[var(--texto-suave)]">
                            soma do que as plataformas já liberaram e você ainda não pagou à Kicool · <b>{{ atualizadoEm }}</b>
                        </div>
                    </div>
                    <button v-if="podeEditar && segunda.verdes_ids.length" type="button" class="rounded-xl bg-emerald-600 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-700"
                        @click="pagarTudo(segunda.verdes_ids, segunda.pagar, 'da soma da segunda', true)">
                        <i class="fas fa-check mr-1" /> Paguei a Kicool
                    </button>
                </div>

                <ul class="mt-3 divide-y divide-emerald-200/70 rounded-xl bg-white/70 text-sm dark:divide-emerald-900 dark:bg-slate-800" data-test="soma-dias">
                    <li v-if="segunda.atrasado.valor > 0" class="flex flex-wrap items-baseline justify-between gap-x-3 px-3 py-2">
                        <span><b>Atrasado</b> <span class="text-xs text-[var(--texto-suave)]">(liberado antes de {{ dataCurta(segunda.desde) }})</span></span>
                        <span class="text-right"><b>{{ brl(segunda.atrasado.valor) }}</b> <span class="block text-xs text-[var(--texto-suave)] sm:inline">{{ canaisTexto(segunda.atrasado.canais) }}</span></span>
                    </li>
                    <li v-for="d in segunda.dias" :key="d.dia" class="flex flex-wrap items-baseline justify-between gap-x-3 px-3 py-2" :class="d.valor > 0 ? '' : 'text-[var(--texto-suave)]'">
                        <span class="font-semibold">{{ diaSemana(d.dia) }}</span>
                        <span class="text-right"><b>{{ d.valor > 0 ? '+' + brl(d.valor) : '—' }}</b> <span v-if="d.canais.length" class="block text-xs text-[var(--texto-suave)] sm:inline">{{ canaisTexto(d.canais) }}</span></span>
                    </li>
                </ul>

                <div class="mt-3 grid grid-cols-2 gap-2 text-sm sm:grid-cols-4">
                    <div class="rounded-xl bg-amber-100 p-2 dark:bg-amber-900/40"><div class="text-xs text-amber-900 dark:text-amber-200">Em espera (fora da soma)</div><b>{{ brl(segunda.espera) }}</b></div>
                    <div class="rounded-xl bg-white/70 p-2 dark:bg-slate-800"><div class="text-xs text-[var(--texto-suave)]">Aguardando a plataforma (fora da soma)</div><b>{{ brl(segunda.esperando) }}</b></div>
                    <div class="rounded-xl bg-white/70 p-2 dark:bg-slate-800"><div class="text-xs text-[var(--texto-suave)]">Dívida aberta total</div><b>{{ brl(aberto.total) }}</b></div>
                    <div class="rounded-xl bg-emerald-600 p-2 text-white"><div class="text-xs">Transferir do C6 para a Cora</div><b>{{ brl(aberto.deposito.cora) }}</b></div>
                </div>
                <p class="mt-2 text-xs text-[var(--texto-suave)]">
                    A tela soma sozinha toda noite às 23h30 (Mercado Livre, Mercado Pago e Shopee; Amazon e TikTok quando o demonstrativo chega). Marcou como pago, a soma zera e começa a semana nova.
                    Do que caiu ({{ brl(aberto.deposito.caiu) }}): Kicool {{ brl(aberto.deposito.kicool) }}<template v-if="aberto.deposito.reembolso_c6 > 0"> · volta para o C6 (adiantado) {{ brl(aberto.deposito.reembolso_c6) }}</template> · DAS {{ aliquota }}% {{ brl(aberto.deposito.imposto) }} ·
                    Zion {{ brl(aberto.deposito.zion) }} ({{ brl(aberto.deposito.zion_fixo) }} fixo dos últimos 7 dias + {{ brl(aberto.deposito.zion_percentual) }} de {{ zion.percentual }}%).
                    <span v-if="aberto.sem_custo" class="font-bold text-red-600">{{ aberto.sem_custo }} linha(s) sem preço de custo.</span>
                </p>
            </section>

            <!-- Formulário do pagamento (Pix do C6 para a Kicool) -->
            <section v-if="pagando" class="mt-4 rounded-2xl border-2 border-emerald-500 bg-[var(--surface)] p-4" data-test="form-pagamento">
                <h2 class="text-lg font-bold">Registrar pagamento à Kicool</h2>
                <p class="text-xs text-[var(--texto-suave)]">{{ pagando.linhas }} {{ pagando.linhas === 1 ? 'linha' : 'linhas' }} {{ pagando.onde }} ({{ brl(pagando.valor) }}). Linha que a plataforma ainda não pagou fica como <b>adiantado do C6</b>.</p>
                <form class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="salvarPagamento">
                    <label class="text-sm">Valor do Pix (R$)<input v-model="formPagamento.valor" type="number" step="0.01" min="0.01" required class="mt-1 w-full rounded-lg border px-3 py-2" /><span v-if="formPagamento.errors.valor" class="text-xs text-red-600">{{ formPagamento.errors.valor }}</span></label>
                    <label class="text-sm">Data e hora<input v-model="formPagamento.pago_em" type="datetime-local" required class="mt-1 w-full rounded-lg border px-3 py-2" /></label>
                    <label class="text-sm">ID da transação<input v-model="formPagamento.transacao_id" type="text" maxlength="80" class="mt-1 w-full rounded-lg border px-3 py-2" placeholder="E318…" /><span v-if="formPagamento.errors.transacao_id" class="text-xs text-red-600">{{ formPagamento.errors.transacao_id }}</span></label>
                    <label class="text-sm">Autenticação<input v-model="formPagamento.autenticacao" type="text" maxlength="80" class="mt-1 w-full rounded-lg border px-3 py-2" /></label>
                    <label class="text-sm sm:col-span-2">Observação<input v-model="formPagamento.observacao" type="text" maxlength="500" class="mt-1 w-full rounded-lg border px-3 py-2" /></label>
                    <label v-if="segunda.adiantado.volta_c6 > 0" class="flex items-center gap-2 text-sm sm:col-span-2"><input v-model="formPagamento.acertar_c6" type="checkbox" /> Acertar também {{ brl(segunda.adiantado.volta_c6) }} de adiantado que já voltou para o C6</label>
                    <div class="flex gap-2 sm:col-span-2">
                        <button type="submit" :disabled="formPagamento.processing" class="rounded-xl bg-emerald-600 px-4 py-2 text-sm font-bold text-white hover:bg-emerald-700">Registrar pagamento</button>
                        <button type="button" class="rounded-xl border px-4 py-2 text-sm" @click="pagando = null">Cancelar</button>
                    </div>
                </form>
            </section>

            <!-- Adiantado do C6: pago à Kicool antes da plataforma pagar -->
            <section v-if="segunda.adiantado.valor > 0 || segunda.adiantado.volta_c6 > 0" class="mt-4 rounded-2xl border border-sky-200 bg-sky-50 p-4 dark:border-sky-900 dark:bg-sky-950/30" data-test="adiantado">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div>
                        <div class="text-sm font-extrabold uppercase tracking-wider text-sky-800 dark:text-sky-300">Adiantado do C6</div>
                        <div class="text-3xl font-extrabold" data-test="adiantado-valor">{{ brl(segunda.adiantado.valor) }}</div>
                        <div class="text-xs text-[var(--texto-suave)]">pago à Kicool antes da plataforma pagar · volta para o C6 quando a plataforma pagar</div>
                        <div v-if="segunda.adiantado.canais.length" class="mt-1 text-xs">{{ canaisTexto(segunda.adiantado.canais) }}</div>
                    </div>
                    <div v-if="segunda.adiantado.volta_c6 > 0" class="rounded-xl bg-white/80 p-2 text-sm dark:bg-slate-800">
                        <div class="text-xs text-[var(--texto-suave)]">A plataforma já pagou: volta para o C6</div>
                        <b>{{ brl(segunda.adiantado.volta_c6) }}</b>
                    </div>
                </div>
                <button v-if="segunda.adiantado.linhas.length" type="button" class="mt-2 text-xs font-semibold text-sky-800 underline dark:text-sky-300" @click="verAdiantado = !verAdiantado">
                    {{ verAdiantado ? 'Esconder' : 'Ver' }} os {{ segunda.adiantado.linhas.length }} pedidos
                </button>
                <ul v-if="verAdiantado" class="mt-2 divide-y divide-sky-200/70 rounded-xl bg-white/70 text-sm dark:bg-slate-800">
                    <li v-for="l in segunda.adiantado.linhas" :key="l.id" class="flex flex-wrap justify-between gap-x-3 px-3 py-1.5">
                        <span>#{{ l.pedido }} {{ l.canal_nome }} <span class="text-xs text-[var(--texto-suave)]">retirado {{ dataCurta(l.retirado_em) }} · pago {{ dataCurta(l.pago_em) }}</span></span>
                        <b>{{ brl(l.custo) }}</b>
                    </li>
                </ul>
            </section>

            <!-- Pagamentos feitos à Kicool -->
            <section v-if="pagamentos.length" class="mt-4 rounded-2xl border border-[var(--surface-border)] bg-[var(--surface)] p-4 text-sm" data-test="pagamentos">
                <h2 class="font-bold">Pagamentos à Kicool</h2>
                <ul class="mt-2 divide-y divide-[var(--surface-border)]">
                    <li v-for="p in pagamentos" :key="p.id" class="flex flex-wrap items-baseline justify-between gap-x-3 py-1.5">
                        <span>{{ dataHora(p.pago_em) }} · {{ p.conta_origem }} → {{ p.destino || 'Kicool' }} <span class="block text-xs text-[var(--texto-suave)] sm:inline">{{ p.transacao_id }}</span></span>
                        <span class="text-right"><b>{{ brl(p.valor) }}</b> <span class="block text-xs text-[var(--texto-suave)] sm:inline">{{ p.linhas }} linhas = {{ brl(p.ligado) }}</span></span>
                    </li>
                </ul>
            </section>

            <!-- Filtro de data -->
            <section class="sticky top-0 z-10 mt-4 rounded-2xl border border-[var(--surface-border)] bg-[var(--surface)] p-3 shadow-sm" data-test="filtro">
                <div class="flex flex-wrap items-center gap-2">
                    <button type="button" class="rounded-lg border border-[var(--surface-border)] px-3 py-1.5" aria-label="Anterior" @click="ir(somaDias(filtro.dia, -passo))"><i class="fas fa-chevron-left" /></button>
                    <input type="date" :value="filtro.dia" class="rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] px-2 py-1.5 text-sm" @change="ir($event.target.value)">
                    <button type="button" class="rounded-lg border border-[var(--surface-border)] px-3 py-1.5" aria-label="Próximo" @click="ir(somaDias(filtro.dia, passo))"><i class="fas fa-chevron-right" /></button>
                    <button type="button" class="rounded-lg px-3 py-1.5 text-sm font-semibold" :class="filtro.dia === filtro.hoje ? 'bg-indigo-600 text-white' : 'border border-[var(--surface-border)]'" @click="ir(filtro.hoje)">Hoje</button>
                    <button type="button" class="rounded-lg border border-[var(--surface-border)] px-3 py-1.5 text-sm font-semibold" @click="ir(somaDias(filtro.hoje, -1))">Ontem</button>
                    <div class="ml-auto flex overflow-hidden rounded-lg border border-[var(--surface-border)] text-sm">
                        <button v-for="v in ['dia', 'semana', 'mes']" :key="v" type="button" class="px-3 py-1.5 font-semibold capitalize"
                            :class="filtro.ver === v ? 'bg-indigo-600 text-white' : ''" @click="ir(filtro.dia, v)">{{ v === 'mes' ? 'mês' : v }}</button>
                    </div>
                </div>
                <div v-if="diasComRetirada.length" class="mt-2 flex gap-1 overflow-x-auto pb-1 text-xs">
                    <span class="shrink-0 py-1 text-[var(--texto-suave)]">Dias com retirada:</span>
                    <button v-for="d in diasComRetirada.slice(0, 20)" :key="d" type="button" class="shrink-0 rounded-full border px-2 py-1"
                        :class="d === filtro.dia ? 'border-indigo-600 bg-indigo-600 text-white' : 'border-[var(--surface-border)]'" @click="ir(d, 'dia')">{{ dataCurta(d) }}</button>
                </div>
            </section>

            <h2 class="mt-5 text-lg font-bold capitalize">{{ titulo }}</h2>

            <div v-if="!painel.dias.length" class="mt-3 rounded-2xl border border-dashed border-[var(--surface-border)] p-6 text-center text-sm text-[var(--texto-suave)]">
                Nenhuma retirada na Kicool {{ filtro.ver === 'dia' ? 'neste dia' : 'neste período' }}. Use as setas ou um dos dias com retirada acima.
            </div>

            <!-- Um bloco por dia de retirada -->
            <section v-for="dia in painel.dias" :key="dia.dia" class="mt-4 rounded-2xl border border-[var(--surface-border)] bg-[var(--surface)] p-3 sm:p-4" :data-dia="dia.dia">
                <header class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="text-base font-bold">Retirada de {{ dataCurta(dia.dia) }} <span class="font-normal text-[var(--texto-suave)]">· {{ dia.totais.linhas }} linhas · {{ brl(dia.totais.custo) }}</span></h3>
                        <div class="mt-1 flex flex-wrap gap-1 text-xs">
                            <span v-if="dia.totais.pagar" class="rounded-full bg-emerald-600 px-2 py-0.5 text-white">pagar {{ brl(dia.totais.pagar) }}</span>
                            <span v-if="dia.totais.espera" class="rounded-full bg-amber-400 px-2 py-0.5 text-amber-950">espera {{ brl(dia.totais.espera) }}</span>
                            <span v-if="dia.totais.esperando" class="rounded-full bg-slate-200 px-2 py-0.5 text-slate-700">esperando {{ brl(dia.totais.esperando) }}</span>
                            <span v-if="dia.totais.pago" class="rounded-full bg-slate-500 px-2 py-0.5 text-white">pago {{ brl(dia.totais.pago) }}</span>
                            <span v-if="dia.totais.devolvido" class="rounded-full bg-slate-500 px-2 py-0.5 text-white">devolvido {{ brl(dia.totais.devolvido) }}</span>
                            <span v-if="dia.totais.prejuizo" class="rounded-full bg-red-600 px-2 py-0.5 text-white">prejuízo {{ brl(dia.totais.prejuizo) }}</span>
                        </div>
                    </div>
                    <button v-if="podeEditar && verdesDoDia(dia).length" type="button" class="rounded-lg bg-emerald-600 px-3 py-1.5 text-xs font-bold text-white"
                        @click="pagarTudo(verdesDoDia(dia), dia.totais.pagar, `da retirada de ${dataCurta(dia.dia)}`)">Paguei os verdes deste dia</button>
                </header>

                <ul class="mt-3 space-y-2">
                    <li v-for="l in dia.linhas" :key="l.id" class="rounded-xl border border-[var(--surface-border)] border-l-4 p-3 text-sm" :class="[cores[l.situacao], l.prejuizo ? 'ring-1 ring-red-400' : '']" :data-situacao="l.situacao">
                        <div class="flex flex-wrap items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="font-semibold">
                                    <a v-if="l.pedido" :href="`/admin/pedidos/${l.pedido}`" class="text-indigo-700 hover:underline dark:text-indigo-300">#{{ l.pedido }}</a>
                                    <span v-else>{{ l.descricao || 'Sem pedido ligado' }}</span>
                                    <span class="ml-1 rounded bg-white/70 px-1.5 py-0.5 text-xs font-medium dark:bg-slate-800">{{ l.canal_nome }}</span>
                                    <span v-if="l.externo" class="ml-1 text-xs text-[var(--texto-suave)]">{{ l.externo }}</span>
                                </div>
                                <ul class="mt-1 text-xs text-[var(--texto)]">
                                    <li v-for="(i, n) in l.itens" :key="n">
                                        {{ i.qtd }}× {{ i.nome }}
                                        <span v-if="i.planilha" class="text-[var(--texto-suave)]">(planilha: {{ i.planilha }})</span>
                                        · <span :class="i.custo <= 0 ? 'font-bold text-red-600' : ''">{{ i.custo <= 0 ? 'SEM CUSTO' : brl(i.custo) }}</span>
                                    </li>
                                </ul>
                            </div>
                            <div class="text-right">
                                <span class="rounded-full px-2 py-0.5 text-xs font-bold" :class="rotulos[l.situacao].classe">{{ rotulos[l.situacao].texto }}</span>
                                <div class="mt-1 text-base font-bold">{{ brl(l.custo) }}</div>
                            </div>
                        </div>

                        <div class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-[var(--texto-suave)]">
                            <span v-if="l.venda !== null">Venda {{ brl(l.venda) }}</span>
                            <span v-if="l.repasse !== null" class="font-semibold text-emerald-700 dark:text-emerald-300">Caiu {{ brl(l.repasse) }} em {{ dataCurta(l.repasse_em) }} ({{ l.repasse_fonte }})</span>
                            <span v-else-if="l.previsao">Previsão de cair: ~{{ dataCurta(l.previsao) }}</span>
                            <span v-if="l.venda !== null">DAS {{ brl(l.imposto) }}</span>
                            <span v-if="l.resultado !== null" :class="l.resultado < 0 ? 'font-bold text-red-600' : 'text-emerald-700 dark:text-emerald-300'">
                                {{ l.resultado < 0 ? 'Prejuízo' : 'Sobra' }} {{ brl(l.resultado) }}
                            </span>
                            <span v-if="l.perda_extra" class="text-red-600">Perda extra {{ brl(l.perda_extra) }} ({{ l.perda_motivo }})</span>
                            <span v-if="l.pago_em">Pago em {{ dataCurta(l.pago_em) }}</span>
                            <span v-if="l.devolvido_em">Devolvido em {{ dataCurta(l.devolvido_em) }}</span>
                        </div>
                        <p v-if="l.motivo" class="mt-1 text-xs font-medium" :class="l.situacao === 'espera' ? 'text-amber-800 dark:text-amber-300' : 'text-[var(--texto-suave)]'">{{ l.motivo }}</p>

                        <div v-if="podeEditar" class="mt-2 flex flex-wrap gap-1 text-xs">
                            <button v-if="l.situacao === 'pagar' || l.situacao === 'esperando'" type="button" class="rounded-lg border border-emerald-600 px-2 py-1 font-semibold text-emerald-700" @click="acao(l, 'pagar')">Marcar como pago</button>
                            <button v-if="l.situacao === 'pago'" type="button" class="rounded-lg border px-2 py-1" @click="acao(l, 'desfazer_pago')">Desfazer pagamento</button>
                            <button v-if="l.situacao === 'espera'" type="button" class="rounded-lg border border-amber-600 px-2 py-1 font-semibold text-amber-800" @click="acao(l, 'devolvido')">Devolvi à Kicool</button>
                            <button v-if="l.situacao === 'espera'" type="button" class="rounded-lg border px-2 py-1" @click="acao(l, 'pagar_mesmo_assim')">Pagar mesmo assim</button>
                            <button v-if="l.situacao === 'espera' && l.espera_manual" type="button" class="rounded-lg border px-2 py-1" @click="acao(l, 'tirar_espera')">Tirar da espera</button>
                            <button v-if="l.situacao === 'pagar' || l.situacao === 'esperando'" type="button" class="rounded-lg border px-2 py-1" @click="acao(l, 'espera')">Pôr em espera</button>
                            <button v-if="l.situacao === 'devolvido'" type="button" class="rounded-lg border px-2 py-1" @click="acao(l, 'desfazer_devolvido')">Desfazer devolução</button>
                            <button v-if="l.pedido" type="button" class="rounded-lg border px-2 py-1" @click="acao(l, 'perda')">Lançar perda</button>
                        </div>
                    </li>
                </ul>

                <!-- Valor para depositar do dia -->
                <footer class="mt-3 rounded-xl bg-slate-50 p-3 text-sm dark:bg-slate-900/50" data-test="deposito-dia">
                    <div class="mb-1 text-xs font-bold uppercase tracking-wider text-[var(--texto-suave)]">Valor do dia (só os verdes)</div>
                    <dl class="grid grid-cols-2 gap-x-4 gap-y-1 sm:grid-cols-6">
                        <div><dt class="text-xs text-[var(--texto-suave)]">Caiu das plataformas</dt><dd class="font-semibold">{{ brl(dia.deposito.caiu) }}</dd></div>
                        <div><dt class="text-xs text-[var(--texto-suave)]">Kicool a pagar</dt><dd class="font-semibold">{{ brl(dia.deposito.kicool) }}</dd></div>
                        <div><dt class="text-xs text-[var(--texto-suave)]">DAS {{ aliquota }}%</dt><dd class="font-semibold">{{ brl(dia.deposito.imposto) }}</dd></div>
                        <div><dt class="text-xs text-[var(--texto-suave)]">Zion (fixo + {{ zion.percentual }}%)</dt><dd class="font-semibold">{{ brl(dia.deposito.zion) }}</dd></div>
                        <div><dt class="text-xs text-[var(--texto-suave)]">Lucro para a Cora</dt><dd class="font-bold" :class="dia.deposito.cora < 0 ? 'text-red-600' : 'text-emerald-700 dark:text-emerald-300'">{{ brl(dia.deposito.cora) }}</dd></div>
                        <div><dt class="text-xs text-[var(--texto-suave)]">Prejuízo do dia</dt><dd class="font-semibold" :class="dia.totais.prejuizo ? 'text-red-600' : ''">{{ brl(dia.totais.prejuizo) }}</dd></div>
                    </dl>
                </footer>
            </section>

            <!-- Total do período (semana ou mês) -->
            <section v-if="filtro.ver !== 'dia' && painel.dias.length" class="mt-4 rounded-2xl border border-indigo-200 bg-indigo-50 p-4 text-sm dark:border-indigo-900 dark:bg-indigo-950/30">
                <h3 class="font-bold">Total {{ filtro.ver === 'semana' ? 'da semana' : 'do mês' }}</h3>
                <dl class="mt-2 grid grid-cols-2 gap-2 sm:grid-cols-4">
                    <div><dt class="text-xs">Retirado</dt><dd class="font-semibold">{{ brl(painel.periodo.totais.custo) }}</dd></div>
                    <div><dt class="text-xs">Já pago</dt><dd class="font-semibold">{{ brl(painel.periodo.totais.pago) }}</dd></div>
                    <div><dt class="text-xs">Pagar agora</dt><dd class="font-semibold text-emerald-700">{{ brl(painel.periodo.totais.pagar) }}</dd></div>
                    <div><dt class="text-xs">Em espera</dt><dd class="font-semibold text-amber-700">{{ brl(painel.periodo.totais.espera) }}</dd></div>
                    <div><dt class="text-xs">DAS</dt><dd class="font-semibold">{{ brl(painel.periodo.deposito.imposto) }}</dd></div>
                    <div><dt class="text-xs">Zion</dt><dd class="font-semibold">{{ brl(painel.periodo.deposito.zion) }}</dd></div>
                    <div><dt class="text-xs">Lucro para a Cora</dt><dd class="font-bold">{{ brl(painel.periodo.deposito.cora) }}</dd></div>
                    <div><dt class="text-xs">Prejuízo</dt><dd class="font-semibold text-red-600">{{ brl(painel.prejuizo.periodo) }}</dd></div>
                </dl>
            </section>

            <!-- Prejuízo -->
            <section class="mt-4 rounded-2xl border border-red-200 bg-red-50 p-4 text-sm dark:border-red-900 dark:bg-red-950/30" data-test="prejuizo">
                <h3 class="font-bold text-red-700 dark:text-red-300">Prejuízo</h3>
                <p class="text-xs text-[var(--texto-suave)]">Pedido em que a plataforma pagou menos que Kicool + DAS, mais a perda lançada à mão (frete de volta, produto avariado).</p>
                <div class="mt-2 grid grid-cols-3 gap-2">
                    <div><div class="text-xs">{{ filtro.ver === 'dia' ? 'No dia' : 'No período' }}</div><b class="text-red-700">{{ brl(painel.prejuizo.periodo) }}</b></div>
                    <div><div class="text-xs">Na semana</div><b class="text-red-700">{{ brl(painel.prejuizo.semana) }}</b></div>
                    <div><div class="text-xs">No mês</div><b class="text-red-700">{{ brl(painel.prejuizo.mes) }}</b></div>
                </div>
                <ul v-if="painel.prejuizo.linhas.length" class="mt-2 divide-y divide-red-200">
                    <li v-for="l in painel.prejuizo.linhas" :key="l.id" class="flex justify-between gap-2 py-1.5">
                        <span>#{{ l.pedido }} {{ l.canal_nome }} · retirada {{ dataCurta(l.retirado_em) }} · {{ l.itens.map((i) => i.nome).join(', ') }}</span>
                        <b class="shrink-0 text-red-700">{{ brl(l.prejuizo) }}</b>
                    </li>
                </ul>
            </section>

            <!-- Zion -->
            <section class="mt-4 rounded-2xl border border-[var(--surface-border)] bg-[var(--surface)] p-4 text-sm">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h3 class="font-bold">Zion (marketing)</h3>
                        <p class="text-xs text-[var(--texto-suave)]">
                            {{ brl(zion.fixo_mensal) }} fixos por mês + {{ zion.percentual }}% sobre {{ zionBases[zion.base] }}.
                            Zion: <b>{{ brl(zion.hoje) }} hoje</b> (parte fixa), <b>{{ brl(zion.acumulado_mes) }} acumulado no mês</b>. Sai antes do lucro da Cora.
                        </p>
                    </div>
                    <button v-if="podeEditar" type="button" class="rounded-lg border px-3 py-1.5 text-xs font-semibold" @click="abrirZion = !abrirZion">Ajustar</button>
                </div>
                <form v-if="abrirZion" class="mt-3 grid gap-2 sm:grid-cols-4" @submit.prevent="salvarZion">
                    <label class="text-xs">Fixo por mês (R$)<input v-model="formZion.fixo_mensal" type="number" step="0.01" min="0" class="mt-1 w-full rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] px-2 py-1.5"></label>
                    <label class="text-xs">Porcentagem (%)<input v-model="formZion.percentual" type="number" step="0.01" min="0" max="100" class="mt-1 w-full rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] px-2 py-1.5"></label>
                    <label class="text-xs">Sobre<select v-model="formZion.base" class="mt-1 w-full rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] px-2 py-1.5"><option v-for="(r, k) in zionBases" :key="k" :value="k">{{ r }}</option></select></label>
                    <button type="submit" class="self-end rounded-lg bg-indigo-600 px-3 py-2 font-bold text-white" :disabled="formZion.processing">Salvar</button>
                </form>
            </section>
        </div>
    </AdminLayout>
</template>
