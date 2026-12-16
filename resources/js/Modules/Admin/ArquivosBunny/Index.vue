<script setup>
// Sistema > Arquivos (Bunny) (Lira, 15/12/2026): "tela no painel que manda upload
// para o bunny e faz download também, listagem de arquivos, editar, ver e deletar;
// quando for deletar dar modal de aviso que será excluído, tem certeza".
// Zona genesis-media (São Paulo). O navegador só fala com o Laravel
// (ArquivosBunnyController); a AccessKey do Bunny nunca vem para cá.
// Upload em pedaços de 16 MB (o nginx de produção aceita 64 MB por requisição).
import AdminLayout from '@/Shared/Layouts/AdminLayout.vue';
import ConfirmModal from '@/Shared/Components/ConfirmModal.vue';
import { notifyError, notifySuccess } from '@/Shared/notify';
import { Head } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';

const props = defineProps({
    pastaInicial: { type: String, default: '' },
    configurado: { type: Boolean, default: false },
    zona: { type: String, default: '' },
    textoEditavel: { type: Array, default: () => [] },
    limiteTexto: { type: Number, default: 1048576 },
});

const BASE = '/admin/arquivos-bunny';
const PEDACO = 16 * 1024 * 1024;

const EXT = {
    imagem: ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'svg', 'bmp', 'ico'],
    video: ['mp4', 'webm', 'mov', 'm4v', 'ogv'],
    audio: ['mp3', 'wav', 'ogg', 'oga', 'm4a', 'aac', 'flac', 'opus'],
    pdf: ['pdf'],
};

// ---------- utilidades ----------
function xsrf() {
    const m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
    return m ? decodeURIComponent(m[1]) : '';
}

async function api(caminho, { method = 'GET', corpo = null } = {}) {
    const r = await fetch(`${BASE}/${caminho}`, {
        method,
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...(corpo ? { 'Content-Type': 'application/json' } : {}),
            ...(method !== 'GET' ? { 'X-XSRF-TOKEN': xsrf() } : {}),
        },
        ...(corpo ? { body: JSON.stringify(corpo) } : {}),
    });
    let dados = {};
    try {
        dados = await r.json();
    } catch {
        /* resposta sem corpo */
    }
    if (!r.ok && r.status !== 207) {
        const msg = r.status === 419 ? 'Sua sessão expirou. Atualize a página.' : dados.message || `Erro ${r.status}`;
        throw new Error(msg);
    }
    return dados;
}

const q = (params) => new URLSearchParams(params).toString();
const extensao = (nome) => (nome.includes('.') ? nome.split('.').pop().toLowerCase() : '');
const juntar = (pasta, nome) => (pasta ? `${pasta}/${nome}` : nome);
const urlVer = (item) => `${BASE}/ver?${q({ caminho: item.caminho })}`;
const urlBaixar = (item) => `${BASE}/baixar?${q({ caminho: item.caminho })}`;

function tamanho(bytes) {
    if (!bytes) return '0 B';
    const u = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), u.length - 1);
    return `${(bytes / 1024 ** i).toLocaleString('pt-BR', { maximumFractionDigits: i ? 1 : 0 })} ${u[i]}`;
}

function data(valor) {
    if (!valor) return '';
    const d = new Date(/[zZ]|[+-]\d\d:?\d\d$/.test(valor) ? valor : `${valor}Z`);
    return Number.isNaN(d.getTime()) ? valor : d.toLocaleString('pt-BR', { dateStyle: 'short', timeStyle: 'short' });
}

function tipoPrevia(item) {
    const ext = extensao(item.nome);
    for (const [tipo, lista] of Object.entries(EXT)) if (lista.includes(ext)) return tipo;
    if (props.textoEditavel.includes(ext) && item.tamanho <= props.limiteTexto) return 'texto';
    return null;
}

const editavel = (item) => !item.pasta && props.textoEditavel.includes(extensao(item.nome)) && item.tamanho <= props.limiteTexto;

function icone(item) {
    if (item.pasta) return 'fa-folder text-amber-500';
    const t = tipoPrevia(item);
    return {
        imagem: 'fa-file-image text-pink-500',
        video: 'fa-file-video text-violet-500',
        audio: 'fa-file-audio text-emerald-500',
        pdf: 'fa-file-pdf text-red-500',
        texto: 'fa-file-lines text-sky-500',
    }[t] || 'fa-file text-slate-400';
}

// ---------- listagem ----------
const pasta = ref(props.pastaInicial || '');
const itens = ref([]);
const carregando = ref(false);
const erro = ref('');
const busca = ref('');
const ordem = ref({ campo: 'nome', sentido: 1 });
const selecionados = ref(new Set());

const trilha = computed(() => {
    const partes = pasta.value ? pasta.value.split('/') : [];
    return partes.map((nome, i) => ({ nome, caminho: partes.slice(0, i + 1).join('/') }));
});

const lista = computed(() => {
    const termo = busca.value.trim().toLowerCase();
    const { campo, sentido } = ordem.value;
    const valor = (i) => (campo === 'nome' ? i.nome.toLowerCase() : campo === 'tamanho' ? i.tamanho : i.alterado_em || '');
    return itens.value
        .filter((i) => !termo || i.nome.toLowerCase().includes(termo))
        .sort((a, b) => {
            if (a.pasta !== b.pasta) return a.pasta ? -1 : 1;
            const va = valor(a);
            const vb = valor(b);
            return (va < vb ? -1 : va > vb ? 1 : 0) * sentido;
        });
});

const totalArquivos = computed(() => itens.value.filter((i) => !i.pasta).length);
const totalBytes = computed(() => itens.value.reduce((s, i) => s + (i.pasta ? 0 : i.tamanho), 0));
const todosMarcados = computed(() => lista.value.length > 0 && lista.value.every((i) => selecionados.value.has(i.caminho)));

function ordenar(campo) {
    ordem.value = ordem.value.campo === campo ? { campo, sentido: -ordem.value.sentido } : { campo, sentido: 1 };
}

function marcar(item) {
    const s = new Set(selecionados.value);
    s.has(item.caminho) ? s.delete(item.caminho) : s.add(item.caminho);
    selecionados.value = s;
}

function marcarTodos() {
    selecionados.value = todosMarcados.value ? new Set() : new Set(lista.value.map((i) => i.caminho));
}

async function listar() {
    if (!props.configurado) return;
    carregando.value = true;
    erro.value = '';
    try {
        const d = await api(`listar?${q({ pasta: pasta.value })}`);
        itens.value = d.itens || [];
        selecionados.value = new Set();
    } catch (e) {
        erro.value = e.message;
        itens.value = [];
    } finally {
        carregando.value = false;
    }
}

function abrirPasta(caminho) {
    pasta.value = caminho;
    busca.value = '';
    const u = new URL(window.location.href);
    if (caminho) u.searchParams.set('pasta', caminho);
    else u.searchParams.delete('pasta');
    window.history.replaceState(window.history.state, '', u);
    listar();
}

function clicarItem(item) {
    if (item.pasta) abrirPasta(item.caminho);
    else abrirPrevia(item);
}

onMounted(listar);

// ---------- nova pasta ----------
const novaPasta = ref({ aberto: false, nome: '', salvando: false });

async function criarPasta() {
    const nome = novaPasta.value.nome.trim();
    if (!nome) return;
    novaPasta.value.salvando = true;
    try {
        await api('pasta', { method: 'POST', corpo: { pasta: pasta.value, nome } });
        notifySuccess(`Pasta "${nome}" criada.`);
        novaPasta.value = { aberto: false, nome: '', salvando: false };
        listar();
    } catch (e) {
        notifyError(e.message);
        novaPasta.value.salvando = false;
    }
}

// ---------- upload ----------
const fila = ref([]);
const arrastando = ref(false);
const entrada = ref(null);
const substituir = ref({ aberto: false, arquivos: [], nomes: [] });
let processando = false;

function escolherArquivos(arquivos) {
    const lista = Array.from(arquivos || []).filter((f) => f.size >= 0 && f.name);
    if (!lista.length) return;
    const existentes = new Set(itens.value.filter((i) => !i.pasta).map((i) => i.nome));
    const repetidos = lista.filter((f) => existentes.has(f.name)).map((f) => f.name);
    if (repetidos.length) {
        substituir.value = { aberto: true, arquivos: lista, nomes: repetidos };
        return;
    }
    enfileirar(lista);
}

function confirmarSubstituir() {
    const { arquivos } = substituir.value;
    substituir.value = { aberto: false, arquivos: [], nomes: [] };
    enfileirar(arquivos);
}

function aoSoltar(e) {
    arrastando.value = false;
    escolherArquivos(e.dataTransfer?.files);
}

function aoEscolher(e) {
    escolherArquivos(e.target.files);
    e.target.value = '';
}

function enfileirar(arquivos) {
    for (const arquivo of arquivos) {
        fila.value.push({
            id: crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2, 12)}`,
            arquivo,
            nome: arquivo.name,
            pasta: pasta.value,
            tamanho: arquivo.size,
            enviado: 0,
            status: 'aguardando',
            erro: '',
        });
    }
    processarFila();
}

function enviarPedaco(envio, indice, blob) {
    return new Promise((resolve, reject) => {
        const form = new FormData();
        form.append('upload_id', envio.id);
        form.append('indice', String(indice));
        form.append('pedaco', blob, `${indice}.part`);
        const xhr = new XMLHttpRequest();
        xhr.open('POST', `${BASE}/upload/pedaco`);
        xhr.setRequestHeader('Accept', 'application/json');
        xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
        xhr.setRequestHeader('X-XSRF-TOKEN', xsrf());
        xhr.upload.onprogress = (ev) => {
            if (ev.lengthComputable) envio.enviado = indice * PEDACO + Math.min(ev.loaded, blob.size);
        };
        xhr.onload = () => {
            if (xhr.status >= 200 && xhr.status < 300) return resolve();
            let msg = `Erro ${xhr.status}`;
            try {
                msg = JSON.parse(xhr.responseText).message || msg;
            } catch {
                /* sem JSON */
            }
            if (xhr.status === 413) msg = 'O servidor recusou o pedaço (muito grande).';
            reject(new Error(msg));
        };
        xhr.onerror = () => reject(new Error('Falha de rede'));
        xhr.send(form);
    });
}

async function enviarArquivo(envio) {
    const total = Math.max(1, Math.ceil(envio.tamanho / PEDACO));
    envio.status = 'enviando';
    try {
        for (let i = 0; i < total; i++) {
            const blob = envio.arquivo.slice(i * PEDACO, Math.min((i + 1) * PEDACO, envio.tamanho));
            for (let tentativa = 1; ; tentativa++) {
                try {
                    await enviarPedaco(envio, i, blob);
                    break;
                } catch (e) {
                    if (tentativa >= 3) throw e;
                    await new Promise((r) => setTimeout(r, 1500 * tentativa));
                }
            }
        }
        envio.enviado = envio.tamanho;
        envio.status = 'juntando';
        await api('upload/finalizar', { method: 'POST', corpo: { upload_id: envio.id, total, pasta: envio.pasta, nome: envio.nome } });
        envio.status = 'ok';
        envio.arquivo = null;
    } catch (e) {
        envio.status = 'erro';
        envio.erro = e.message;
        api('upload/cancelar', { method: 'POST', corpo: { upload_id: envio.id } }).catch(() => {});
    }
}

async function processarFila() {
    if (processando) return;
    processando = true;
    let algum = false;
    try {
        let proximo;
        while ((proximo = fila.value.find((e) => e.status === 'aguardando'))) {
            await enviarArquivo(proximo);
            algum = true;
            if (proximo.status === 'ok' && proximo.pasta === pasta.value) listar();
        }
    } finally {
        processando = false;
    }
    if (algum) {
        const erros = fila.value.filter((e) => e.status === 'erro').length;
        erros ? notifyError(`${erros} arquivo(s) não subiram. Veja a lista de envios.`) : notifySuccess('Envio concluído.');
    }
}

function tentarDeNovo(envio) {
    if (!envio.arquivo) return;
    envio.id = crypto.randomUUID ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2, 12)}`;
    envio.status = 'aguardando';
    envio.erro = '';
    envio.enviado = 0;
    processarFila();
}

const limparFila = () => (fila.value = fila.value.filter((e) => !['ok', 'erro'].includes(e.status)));
const pct = (e) => (e.tamanho ? Math.round((e.enviado / e.tamanho) * 100) : e.status === 'ok' ? 100 : 0);

// ---------- ver ----------
const previa = ref({ aberto: false, item: null, tipo: null, texto: '', carregando: false, erro: '' });

async function abrirPrevia(item) {
    const tipo = tipoPrevia(item);
    previa.value = { aberto: true, item, tipo, texto: '', carregando: tipo === 'texto', erro: '' };
    if (tipo === 'texto') {
        try {
            previa.value.texto = (await api(`conteudo?${q({ caminho: item.caminho })}`)).conteudo;
        } catch (e) {
            previa.value.erro = e.message;
        } finally {
            previa.value.carregando = false;
        }
    }
}

// ---------- renomear / mover ----------
const mover = ref({ aberto: false, item: null, pasta: '', nome: '', salvando: false });

function abrirMover(item) {
    const p = item.caminho.includes('/') ? item.caminho.slice(0, item.caminho.lastIndexOf('/')) : '';
    mover.value = { aberto: true, item, pasta: p, nome: item.nome, salvando: false };
}

async function salvarMover() {
    const m = mover.value;
    m.salvando = true;
    try {
        await api('mover', { method: 'POST', corpo: { de: m.item.caminho, pasta: m.pasta.trim().replace(/^\/+|\/+$/g, ''), nome: m.nome.trim() } });
        notifySuccess('Arquivo atualizado.');
        mover.value.aberto = false;
        listar();
    } catch (e) {
        notifyError(e.message);
    } finally {
        m.salvando = false;
    }
}

// ---------- editar texto ----------
const edicao = ref({ aberto: false, item: null, texto: '', original: '', carregando: false, salvando: false, erro: '' });

async function abrirEdicao(item) {
    edicao.value = { aberto: true, item, texto: '', original: '', carregando: true, salvando: false, erro: '' };
    try {
        const t = (await api(`conteudo?${q({ caminho: item.caminho })}`)).conteudo;
        edicao.value.texto = t;
        edicao.value.original = t;
    } catch (e) {
        edicao.value.erro = e.message;
    } finally {
        edicao.value.carregando = false;
    }
}

async function salvarEdicao() {
    const e = edicao.value;
    if (new Blob([e.texto]).size > props.limiteTexto) {
        notifyError('O texto passou de 1 MB.');
        return;
    }
    e.salvando = true;
    try {
        await api('conteudo', { method: 'PUT', corpo: { caminho: e.item.caminho, conteudo: e.texto } });
        notifySuccess('Conteúdo salvo no Bunny.');
        edicao.value.aberto = false;
        listar();
    } catch (err) {
        notifyError(err.message);
    } finally {
        e.salvando = false;
    }
}

// ---------- excluir (sempre com modal) ----------
const exclusao = ref({ aberto: false, itens: [], contando: false, dentro: 0, completo: true, excluindo: false });

async function pedirExclusao(alvos) {
    if (!alvos.length) return;
    exclusao.value = { aberto: true, itens: alvos, contando: alvos.some((i) => i.pasta), dentro: 0, completo: true, excluindo: false };
    if (!exclusao.value.contando) return;
    try {
        for (const p of alvos.filter((i) => i.pasta)) {
            const c = await api(`contar?${q({ caminho: p.caminho })}`);
            exclusao.value.dentro += c.itens;
            if (!c.completo) exclusao.value.completo = false;
        }
    } catch (e) {
        exclusao.value.completo = false;
        notifyError(`Não deu para contar o que tem dentro: ${e.message}`);
    } finally {
        exclusao.value.contando = false;
    }
}

const excluirSelecionados = () => pedirExclusao(itens.value.filter((i) => selecionados.value.has(i.caminho)));

const tituloExclusao = computed(() => {
    const its = exclusao.value.itens;
    if (its.length === 1) return its[0].pasta ? 'Excluir pasta' : 'Excluir arquivo';
    return `Excluir ${its.length} itens`;
});

const pastasNaExclusao = computed(() => exclusao.value.itens.filter((i) => i.pasta).length);
const textoDentro = computed(() => {
    if (exclusao.value.contando) return 'contando…';
    const n = exclusao.value.dentro;
    return `${exclusao.value.completo ? '' : 'mais de '}${n} ${n === 1 ? 'item' : 'itens'}`;
});

async function confirmarExclusao() {
    const x = exclusao.value;
    x.excluindo = true;
    try {
        const d = await api('excluir', { method: 'DELETE', corpo: { itens: x.itens.map((i) => ({ caminho: i.caminho, pasta: i.pasta })) } });
        if (d.falhas?.length) notifyError(`${d.apagados} apagado(s); ${d.falhas.length} falharam: ${d.falhas.map((f) => f.caminho).join(', ')}`);
        else notifySuccess(d.apagados === 1 ? 'Item excluído.' : `${d.apagados} itens excluídos.`);
        exclusao.value.aberto = false;
        listar();
    } catch (e) {
        notifyError(e.message);
    } finally {
        x.excluindo = false;
    }
}
</script>

<template>
    <Head title="Arquivos (Bunny)" />
    <AdminLayout>
        <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
            <div>
                <h1 class="mb-1 text-2xl font-bold">Arquivos (Bunny)</h1>
                <p class="text-sm text-slate-500 dark:text-slate-400">
                    Zona <code>{{ zona }}</code> no Bunny Storage (São Paulo). Enviar, baixar, ver, renomear e excluir.
                </p>
            </div>
            <div v-if="configurado" class="flex flex-wrap items-center gap-2">
                <button type="button" class="rounded-lg border border-[var(--surface-border)] px-3 py-2 text-sm font-medium hover:bg-[var(--surface-muted)]" @click="listar">
                    <i class="fas fa-rotate-right mr-1" :class="{ 'fa-spin': carregando }"></i> Atualizar
                </button>
                <button type="button" class="rounded-lg border border-[var(--surface-border)] px-3 py-2 text-sm font-medium hover:bg-[var(--surface-muted)]" @click="novaPasta = { aberto: true, nome: '', salvando: false }">
                    <i class="fas fa-folder-plus mr-1 text-amber-500"></i> Nova pasta
                </button>
                <button type="button" class="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-emphasis" @click="entrada?.click()">
                    <i class="fas fa-cloud-arrow-up mr-1"></i> Enviar arquivos
                </button>
                <input ref="entrada" type="file" multiple class="hidden" @change="aoEscolher" />
            </div>
        </div>

        <div v-if="!configurado" class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-800">
            O Bunny ainda não está configurado neste servidor. Preencha <code>BUNNY_STORAGE_PASSWORD</code>
            (e, se quiser, <code>BUNNY_STORAGE_HOST</code>, <code>BUNNY_STORAGE_ZONE</code> e
            <code>BUNNY_STORAGE_READONLY_PASSWORD</code>) no <code>.env</code>.
        </div>

        <template v-else>
            <!-- Área de soltar -->
            <div
                class="mb-4 rounded-xl border-2 border-dashed p-5 text-center text-sm transition-colors"
                :class="arrastando ? 'border-primary bg-primary/5 text-primary' : 'border-[var(--surface-border)] text-slate-500'"
                @dragenter.prevent="arrastando = true"
                @dragover.prevent="arrastando = true"
                @dragleave.prevent="arrastando = false"
                @drop.prevent="aoSoltar"
            >
                <i class="fas fa-cloud-arrow-up mb-1 text-2xl"></i>
                <p>
                    Arraste arquivos aqui para enviar para <strong>/{{ pasta || '' }}</strong>
                    ou <button type="button" class="font-semibold text-primary underline" @click="entrada?.click()">escolha no computador</button>.
                </p>
            </div>

            <!-- Fila de envio -->
            <div v-if="fila.length" class="mb-4 rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] p-4 shadow-sm">
                <div class="mb-2 flex items-center justify-between">
                    <h2 class="text-sm font-semibold">Envios</h2>
                    <button type="button" class="text-xs text-slate-500 hover:underline" @click="limparFila">Limpar concluídos</button>
                </div>
                <ul class="space-y-2">
                    <li v-for="e in fila" :key="e.id" class="text-sm">
                        <div class="flex items-center justify-between gap-2">
                            <span class="truncate" :title="juntar(e.pasta, e.nome)">{{ juntar(e.pasta, e.nome) }}</span>
                            <span class="shrink-0 text-xs" :class="{ 'text-emerald-600': e.status === 'ok', 'text-red-600': e.status === 'erro', 'text-slate-500': !['ok', 'erro'].includes(e.status) }">
                                <template v-if="e.status === 'ok'"><i class="fas fa-check"></i> enviado</template>
                                <template v-else-if="e.status === 'erro'">
                                    {{ e.erro }}
                                    <button v-if="e.arquivo" type="button" class="ml-1 font-semibold underline" @click="tentarDeNovo(e)">tentar de novo</button>
                                </template>
                                <template v-else-if="e.status === 'juntando'">mandando ao Bunny…</template>
                                <template v-else-if="e.status === 'aguardando'">na fila</template>
                                <template v-else>{{ pct(e) }}% de {{ tamanho(e.tamanho) }}</template>
                            </span>
                        </div>
                        <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-[var(--surface-muted)]">
                            <div class="h-full rounded-full transition-all" :class="e.status === 'erro' ? 'bg-red-500' : e.status === 'ok' ? 'bg-emerald-500' : 'bg-primary'" :style="{ width: `${pct(e)}%` }"></div>
                        </div>
                    </li>
                </ul>
            </div>

            <!-- Trilha + busca + ações em lote -->
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                <nav class="flex flex-wrap items-center gap-1 text-sm" aria-label="Pastas">
                    <button type="button" class="rounded px-1.5 py-0.5 font-medium hover:bg-[var(--surface-muted)]" :class="{ 'text-primary': !pasta }" @click="abrirPasta('')">
                        <i class="fas fa-house mr-1"></i>{{ zona }}
                    </button>
                    <template v-for="(p, i) in trilha" :key="p.caminho">
                        <i class="fas fa-chevron-right text-[10px] text-slate-400"></i>
                        <button type="button" class="rounded px-1.5 py-0.5 hover:bg-[var(--surface-muted)]" :class="{ 'font-semibold text-primary': i === trilha.length - 1 }" @click="abrirPasta(p.caminho)">{{ p.nome }}</button>
                    </template>
                </nav>
                <div class="flex flex-wrap items-center gap-2">
                    <button v-if="selecionados.size" type="button" class="rounded-lg bg-error px-3 py-2 text-sm font-medium text-white hover:opacity-90" @click="excluirSelecionados">
                        <i class="fas fa-trash mr-1"></i> Excluir {{ selecionados.size }} selecionado(s)
                    </button>
                    <div class="relative">
                        <i class="fas fa-magnifying-glass pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-xs text-slate-400"></i>
                        <input v-model="busca" type="search" placeholder="Buscar nesta pasta" class="w-56 rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] py-2 pl-8 pr-3 text-sm" />
                    </div>
                </div>
            </div>

            <div v-if="erro" class="mb-3 rounded-lg border border-red-200 bg-red-50 p-3 text-sm text-red-700">{{ erro }}</div>

            <!-- Tabela -->
            <div class="overflow-x-auto rounded-xl border border-[var(--surface-border)] bg-[var(--surface)] shadow-sm">
                <table class="w-full text-sm">
                    <thead class="border-b border-[var(--surface-border)] text-left text-xs uppercase text-slate-500">
                        <tr>
                            <th class="w-10 px-3 py-2">
                                <input type="checkbox" :checked="todosMarcados" aria-label="Marcar todos" class="rounded border-[var(--surface-border)]" @change="marcarTodos" />
                            </th>
                            <th class="px-3 py-2">
                                <button type="button" class="font-semibold uppercase" @click="ordenar('nome')">
                                    Nome <i v-if="ordem.campo === 'nome'" class="fas" :class="ordem.sentido > 0 ? 'fa-arrow-up' : 'fa-arrow-down'"></i>
                                </button>
                            </th>
                            <th class="px-3 py-2 text-right">
                                <button type="button" class="font-semibold uppercase" @click="ordenar('tamanho')">
                                    Tamanho <i v-if="ordem.campo === 'tamanho'" class="fas" :class="ordem.sentido > 0 ? 'fa-arrow-up' : 'fa-arrow-down'"></i>
                                </button>
                            </th>
                            <th class="px-3 py-2">
                                <button type="button" class="font-semibold uppercase" @click="ordenar('data')">
                                    Alterado em <i v-if="ordem.campo === 'data'" class="fas" :class="ordem.sentido > 0 ? 'fa-arrow-up' : 'fa-arrow-down'"></i>
                                </button>
                            </th>
                            <th class="px-3 py-2 text-right">Ações</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-if="carregando && !itens.length">
                            <td colspan="5" class="px-3 py-8 text-center text-slate-500"><i class="fas fa-spinner fa-spin mr-1"></i> Carregando…</td>
                        </tr>
                        <tr v-else-if="!lista.length">
                            <td colspan="5" class="px-3 py-8 text-center text-slate-500">{{ busca ? 'Nada com esse nome nesta pasta.' : 'Pasta vazia.' }}</td>
                        </tr>
                        <tr v-for="item in lista" :key="item.caminho" class="border-b border-[var(--surface-border)] last:border-0 hover:bg-[var(--surface-muted)]/50" :class="{ 'bg-primary/5': selecionados.has(item.caminho) }">
                            <td class="px-3 py-2">
                                <input type="checkbox" :checked="selecionados.has(item.caminho)" :aria-label="`Marcar ${item.nome}`" class="rounded border-[var(--surface-border)]" @change="marcar(item)" />
                            </td>
                            <td class="max-w-0 px-3 py-2">
                                <button type="button" class="flex w-full items-center gap-2 text-left hover:text-primary" :title="item.nome" @click="clicarItem(item)">
                                    <i class="fas w-5 shrink-0 text-center" :class="icone(item)"></i>
                                    <span class="truncate" :class="{ 'font-medium': item.pasta }">{{ item.nome }}</span>
                                </button>
                            </td>
                            <td class="whitespace-nowrap px-3 py-2 text-right tabular-nums text-slate-600">{{ item.pasta ? '—' : tamanho(item.tamanho) }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-slate-600">{{ data(item.alterado_em) }}</td>
                            <td class="whitespace-nowrap px-3 py-2 text-right">
                                <div class="inline-flex items-center gap-1">
                                    <template v-if="!item.pasta">
                                        <button type="button" class="rounded p-1.5 text-slate-500 hover:bg-[var(--surface-muted)] hover:text-primary" title="Ver" @click="abrirPrevia(item)"><i class="fas fa-eye"></i></button>
                                        <a :href="urlBaixar(item)" class="rounded p-1.5 text-slate-500 hover:bg-[var(--surface-muted)] hover:text-primary" title="Baixar" download><i class="fas fa-download"></i></a>
                                        <button type="button" class="rounded p-1.5 text-slate-500 hover:bg-[var(--surface-muted)] hover:text-primary" title="Renomear / mover" @click="abrirMover(item)"><i class="fas fa-pen"></i></button>
                                        <button v-if="editavel(item)" type="button" class="rounded p-1.5 text-slate-500 hover:bg-[var(--surface-muted)] hover:text-primary" title="Editar conteúdo" @click="abrirEdicao(item)"><i class="fas fa-file-pen"></i></button>
                                    </template>
                                    <button v-else type="button" class="rounded p-1.5 text-slate-500 hover:bg-[var(--surface-muted)] hover:text-primary" title="Abrir pasta" @click="abrirPasta(item.caminho)"><i class="fas fa-folder-open"></i></button>
                                    <button type="button" class="rounded p-1.5 text-slate-500 hover:bg-red-50 hover:text-red-600" title="Excluir" @click="pedirExclusao([item])"><i class="fas fa-trash"></i></button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <p class="mt-2 text-xs text-slate-500">
                {{ itens.length - totalArquivos }} pasta(s), {{ totalArquivos }} arquivo(s), {{ tamanho(totalBytes) }} nesta pasta.
            </p>
        </template>

        <!-- Nova pasta -->
        <ConfirmModal :open="novaPasta.aberto" title="Nova pasta" confirm-label="Criar" cancel-label="Cancelar" :loading="novaPasta.salvando" :confirm-disabled="!novaPasta.nome.trim()" @close="novaPasta.aberto = false" @confirm="criarPasta">
            <label class="block text-xs font-medium text-slate-500">Nome da pasta dentro de /{{ pasta }}</label>
            <input v-model="novaPasta.nome" type="text" class="mt-1 w-full rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] px-3 py-2 text-sm" @keydown.enter="criarPasta" />
        </ConfirmModal>

        <!-- Substituir no upload -->
        <ConfirmModal :open="substituir.aberto" title="Substituir arquivos?" confirm-label="Substituir e enviar" cancel-label="Cancelar" danger @close="substituir.aberto = false" @confirm="confirmarSubstituir">
            <p class="text-sm">Já existe nesta pasta um arquivo com o mesmo nome. Se continuar, ele será substituído:</p>
            <ul class="mt-2 max-h-40 list-disc overflow-y-auto pl-5 text-sm">
                <li v-for="n in substituir.nomes" :key="n" class="break-all">{{ n }}</li>
            </ul>
        </ConfirmModal>

        <!-- Ver -->
        <ConfirmModal :open="previa.aberto" :title="previa.item?.nome || ''" width="max-w-5xl" detalhe @close="previa.aberto = false">
            <template v-if="previa.item">
                <div class="flex min-h-[200px] items-center justify-center rounded-lg bg-[var(--surface-muted)]">
                    <img v-if="previa.tipo === 'imagem'" :src="urlVer(previa.item)" :alt="previa.item.nome" class="max-h-[70vh] max-w-full object-contain" />
                    <video v-else-if="previa.tipo === 'video'" :src="urlVer(previa.item)" controls preload="metadata" class="max-h-[70vh] w-full"></video>
                    <audio v-else-if="previa.tipo === 'audio'" :src="urlVer(previa.item)" controls class="w-full p-6"></audio>
                    <iframe v-else-if="previa.tipo === 'pdf'" :src="urlVer(previa.item)" :title="previa.item.nome" class="h-[70vh] w-full rounded-lg bg-white"></iframe>
                    <div v-else-if="previa.tipo === 'texto'" class="w-full self-stretch">
                        <p v-if="previa.carregando" class="p-6 text-center text-sm text-slate-500"><i class="fas fa-spinner fa-spin mr-1"></i> Carregando…</p>
                        <p v-else-if="previa.erro" class="p-6 text-center text-sm text-red-600">{{ previa.erro }}</p>
                        <pre v-else class="max-h-[70vh] overflow-auto whitespace-pre-wrap break-words p-4 text-xs">{{ previa.texto }}</pre>
                    </div>
                    <div v-else class="p-8 text-center text-sm text-slate-500">
                        <i class="fas fa-file mb-2 text-3xl"></i>
                        <p>Não dá para pré-visualizar este tipo de arquivo. Baixe para abrir.</p>
                    </div>
                </div>
                <dl class="mt-3 grid grid-cols-1 gap-x-6 gap-y-1 text-sm sm:grid-cols-3">
                    <div><dt class="text-xs text-slate-500">Caminho</dt><dd class="break-all">/{{ previa.item.caminho }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Tamanho</dt><dd>{{ tamanho(previa.item.tamanho) }}</dd></div>
                    <div><dt class="text-xs text-slate-500">Alterado em</dt><dd>{{ data(previa.item.alterado_em) }}</dd></div>
                </dl>
            </template>
            <template #actions>
                <button type="button" class="rounded-lg border border-[var(--surface-border)] px-4 py-2 text-sm font-medium hover:bg-[var(--surface-muted)]" @click="previa.aberto = false">Fechar</button>
                <a v-if="previa.item" :href="urlBaixar(previa.item)" download class="rounded-lg bg-primary px-4 py-2 text-sm font-medium text-white hover:bg-primary-emphasis"><i class="fas fa-download mr-1"></i> Baixar</a>
            </template>
        </ConfirmModal>

        <!-- Renomear / mover -->
        <ConfirmModal :open="mover.aberto" title="Renomear / mover arquivo" confirm-label="Salvar" cancel-label="Cancelar" :loading="mover.salvando" :confirm-disabled="!mover.nome.trim()" @close="mover.aberto = false" @confirm="salvarMover">
            <div class="space-y-3 text-sm">
                <p class="text-slate-500">Atual: <span class="break-all">/{{ mover.item?.caminho }}</span></p>
                <div>
                    <label class="block text-xs font-medium text-slate-500">Pasta (vazio = raiz da zona)</label>
                    <input v-model="mover.pasta" type="text" placeholder="ex.: videos/2026" class="mt-1 w-full rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] px-3 py-2" />
                </div>
                <div>
                    <label class="block text-xs font-medium text-slate-500">Nome</label>
                    <input v-model="mover.nome" type="text" class="mt-1 w-full rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] px-3 py-2" @keydown.enter="salvarMover" />
                </div>
                <p class="text-xs text-slate-500">O Bunny não renomeia: o arquivo é copiado com o nome novo e o antigo é apagado em seguida. Arquivo grande pode levar alguns minutos.</p>
            </div>
        </ConfirmModal>

        <!-- Editar conteúdo -->
        <ConfirmModal :open="edicao.aberto" :title="`Editar ${edicao.item?.nome || ''}`" width="max-w-4xl" confirm-label="Salvar no Bunny" cancel-label="Cancelar" :loading="edicao.salvando" :confirm-disabled="edicao.carregando || !!edicao.erro || edicao.texto === edicao.original" @close="edicao.aberto = false" @confirm="salvarEdicao">
            <p v-if="edicao.carregando" class="p-6 text-center text-sm text-slate-500"><i class="fas fa-spinner fa-spin mr-1"></i> Carregando…</p>
            <p v-else-if="edicao.erro" class="p-6 text-center text-sm text-red-600">{{ edicao.erro }}</p>
            <textarea v-else v-model="edicao.texto" spellcheck="false" class="h-[60vh] w-full rounded-lg border border-[var(--surface-border)] bg-[var(--surface)] p-3 font-mono text-xs"></textarea>
        </ConfirmModal>

        <!-- Excluir: sempre com aviso -->
        <ConfirmModal :open="exclusao.aberto" :title="tituloExclusao" confirm-label="Excluir" cancel-label="Cancelar" danger :loading="exclusao.excluindo" :confirm-disabled="exclusao.contando" @close="exclusao.aberto = false" @confirm="confirmarExclusao">
            <div class="text-sm">
                <template v-if="exclusao.itens.length === 1 && !exclusao.itens[0].pasta">
                    <p>O arquivo <strong class="break-all">{{ exclusao.itens[0].nome }}</strong> será excluído permanentemente do Bunny. Tem certeza?</p>
                </template>
                <template v-else-if="exclusao.itens.length === 1">
                    <p>
                        A pasta <strong class="break-all">{{ exclusao.itens[0].nome }}</strong> e <strong>tudo o que está dentro dela ({{ textoDentro }})</strong>
                        serão excluídos permanentemente do Bunny. Tem certeza?
                    </p>
                </template>
                <template v-else>
                    <p><strong>{{ exclusao.itens.length }} itens</strong> serão excluídos permanentemente do Bunny. Tem certeza?</p>
                    <p v-if="pastasNaExclusao" class="mt-2 text-red-600">
                        Inclui {{ pastasNaExclusao }} pasta(s); tudo o que está dentro delas ({{ textoDentro }}) também será apagado.
                    </p>
                    <ul class="mt-2 max-h-40 list-disc overflow-y-auto pl-5">
                        <li v-for="i in exclusao.itens" :key="i.caminho" class="break-all">
                            <i class="fas mr-1" :class="i.pasta ? 'fa-folder text-amber-500' : 'fa-file text-slate-400'"></i>{{ i.nome }}
                        </li>
                    </ul>
                </template>
                <p class="mt-3 text-xs text-slate-500">Não tem lixeira: depois de excluído, não dá para recuperar.</p>
            </div>
        </ConfirmModal>
    </AdminLayout>
</template>
