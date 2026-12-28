<script setup>
import { usePermissions } from '@/Shared/usePermissions';
import BarraDeReacoes from './BarraDeReacoes.vue';
import { Head } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import {
    avatarColor,
    dayLabel,
    displayName,
    formatDuration,
    formatPhone,
    hourMinute,
    initials,
    linkify,
    listTime,
    mediaUrl as mediaUrlBase,
    request as requestBase,
    tickTitle,
} from './conversasUtil';

// App de celular das conversas do WhatsApp (Kora Zap, pedido do Lira
// 29/11/2026). PWA instalável no Android e no iPhone, em cima da mesma caixa
// da tela de Conversas (WhatsAppInboxController): mesmos endpoints, mesma
// permissão. Tela própria para o celular, sem o menu do painel: lista com
// filtro por loja (KazaKora | FerraKora | Todas) e a conversa em tela cheia.
// Aviso de mensagem nova por Web Push (AvisoNoCelular no servidor).

const props = defineProps({
    appConfig: { type: Object, default: () => ({ escopo: '/admin/app/whatsapp', api: '/admin/whatsapp/conversas' }) },
    conversations: { type: Array, required: true },
    serverTime: { type: String, required: true },
    status: { type: Object, required: true },
    push: { type: Object, required: true },
    lojas: { type: Array, default: () => [] },
});

const { can } = usePermissions();
const podeEnviar = computed(() => can('pedidos.edit'));
const attendant = props.status.attendantName || 'Manuela';

const ESCOPO = props.appConfig.escopo;
const mediaUrl = (message) => mediaUrlBase(message, props.appConfig.api);
const POLL_VISIVEL_MS = 3000;
const POLL_ESCONDIDO_MS = 20000;
const ANEXO_MAX_BYTES = 60 * 1024 * 1024;
const GRAVACAO_MAX_SEGUNDOS = 600;

// Toda chamada do app leva o cabeçalho do app: com "Lembrar de mim" a
// sessão se renova aqui em vez de cair a cada 8h (ExpireStaleSession).
function request(url, options = {}) {
    return requestBase(url, { ...options, headers: { 'X-Kora-App': '1', ...(options.headers || {}) } });
}

const conversas = ref([...props.conversations]);
const ativaId = ref(null);
const mensagens = ref([]);
const temMais = ref(false);
const carregando = ref(false);
const carregandoAntigas = ref(false);
const busca = ref('');
const loja = ref(lerPreferencia('kz-app-loja', 'todas'));
const soNaoLidas = ref(false);
const rascunho = ref('');
const enviando = ref(false);
const erro = ref(null);
const semConexao = ref(false);
const novasAbaixo = ref(false);
const alternando = ref(new Set());
const alternanciasPendentes = new Map();
const anexo = ref(null);
const anexoPrevia = ref(null);
const gravando = ref(false);
const segundosGravados = ref(0);
const teclado = ref(false);

const caixaMensagens = ref(null);
const campo = ref(null);
const arquivoInput = ref(null);
const cameraInput = ref(null);
const raiz = ref(null);

let gravador = null;
let fluxoGravacao = null;
let relogioGravacao = null;
let desde = props.serverTime;
let timerPoll = null;
let consultando = false;
let geracaoConversa = 0;
let geracaoGravacao = 0;

function contextoConversa() {
    return { id: ativaId.value, geracao: geracaoConversa };
}

function contextoAtual(contexto) {
    return contexto.id === ativaId.value && contexto.geracao === geracaoConversa;
}

watch(loja, (valor) => gravarPreferencia('kz-app-loja', valor));

// ---------- Lista ----------

const ordenadas = computed(() =>
    [...conversas.value].sort((a, b) => (b.lastMessageAt ?? '').localeCompare(a.lastMessageAt ?? '') || b.id - a.id),
);

const naoLidasPorLoja = computed(() => {
    const total = { todas: 0 };
    for (const c of conversas.value) {
        if (!c.unread) continue;
        total.todas += 1;
        total[c.loja] = (total[c.loja] ?? 0) + 1;
    }
    return total;
});

const filtros = computed(() => [
    { chave: 'todas', nome: 'Todas' },
    ...(props.lojas.length ? props.lojas : [{ chave: 'kazakora', nome: 'KazaKora' }, { chave: 'ferrakora', nome: 'FerraKora' }]),
]);

const visiveis = computed(() => {
    const termo = busca.value.trim().toLowerCase();
    const digitos = termo.replace(/\D/g, '');

    return ordenadas.value.filter((c) => {
        if (loja.value !== 'todas' && c.loja !== loja.value) return false;
        if (soNaoLidas.value && !c.unread) return false;
        if (!termo) return true;
        return (c.name ?? '').toLowerCase().includes(termo)
            || (c.clienteNome ?? '').toLowerCase().includes(termo)
            || (digitos && (c.phone ?? '').includes(digitos))
            || (digitos && String(c.pedidoId ?? '') === digitos)
            || (c.preview ?? '').toLowerCase().includes(termo);
    });
});

const ativa = computed(() => conversas.value.find((c) => c.id === ativaId.value) ?? null);

function nomeLoja(chave) {
    return filtros.value.find((f) => f.chave === chave)?.nome ?? (chave === 'ferrakora' ? 'FerraKora' : 'KazaKora');
}

// ---------- Conversa ----------

const linhaDoTempo = computed(() => {
    const itens = [];
    let ultimoDia = null;
    let anterior = null;
    for (const m of mensagens.value) {
        const dia = m.at ? new Date(m.at).toDateString() : null;
        if (dia && dia !== ultimoDia) {
            itens.push({ tipo: 'dia', chave: `d-${m.id}`, rotulo: dayLabel(m.at) });
            ultimoDia = dia;
            anterior = null;
        }
        const primeira = !anterior || anterior.direction !== m.direction || anterior.sentBy !== m.sentBy;
        itens.push({ tipo: 'msg', chave: `m-${m.id}`, m, primeira });
        anterior = m;
    }
    return itens;
});

const bloqueio = computed(() => {
    if (!ativa.value) return null;
    if (!podeEnviar.value) return 'Seu acesso é só de leitura.';
    if (!props.status.readyToSend) return 'Credenciais da Meta não configuradas: a mensagem fica salva aqui, mas não é entregue.';
    if (!ativa.value.insideWindow) return 'Fora da janela de 24h: só modelo aprovado até o cliente escrever.';
    return null;
});

const podeDigitar = computed(() => podeEnviar.value && ativa.value?.insideWindow);

async function abrirConversa(id, { empilhar = true } = {}) {
    if (ativaId.value === id) return;
    pararGravacao(false);
    geracaoConversa += 1;
    ativaId.value = id;
    const contexto = contextoConversa();
    enviando.value = false;
    carregandoAntigas.value = false;
    modeloAberto.value = false;
    modeloEnviando.value = false;
    modelosCarregando.value = false;
    limparModelos({ manterCatalogo: modelosDaLoja.value === ativa.value?.loja });
    mensagens.value = [];
    temMais.value = false;
    rascunho.value = '';
    limparAnexo();
    erro.value = null;
    novasAbaixo.value = false;
    carregando.value = true;

    // Voltar do Android (e o gesto do iPhone) fecha a conversa em vez de sair do app.
    const url = new URL(window.location.href);
    url.searchParams.set('c', id);
    if (empilhar) window.history.pushState({ kzConversa: id }, '', url);
    else window.history.replaceState({ kzConversa: id }, '', url);

    try {
        const dados = await request(`${props.appConfig.api}/${id}/mensagens`);
        if (!contextoAtual(contexto)) return;
        mensagens.value = dados.messages;
        temMais.value = dados.hasMore;
        atualizarConversa(dados.conversation);
        await rolarParaBaixo();
        if (contextoAtual(contexto)) marcarLida(id);
    } catch (e) {
        if (contextoAtual(contexto)) tratarErro(e, 'Não consegui carregar essa conversa.');
    } finally {
        if (contextoAtual(contexto)) carregando.value = false;
    }
}

function voltar() {
    if (window.history.state?.kzConversa) window.history.back();
    else fecharConversa();
}

function fecharConversa() {
    pararGravacao(false);
    geracaoConversa += 1;
    ativaId.value = null;
    mensagens.value = [];
    erro.value = null;
    limparAnexo();
    const url = new URL(window.location.href);
    url.searchParams.delete('c');
    window.history.replaceState({}, '', url);
}

function aoVoltarHistorico(event) {
    const id = event.state?.kzConversa;
    if (id) abrirConversa(id, { empilhar: false });
    else if (ativaId.value) fecharConversa();
}

async function carregarAntigas() {
    if (!mensagens.value.length || carregandoAntigas.value) return;
    const contexto = contextoConversa();
    carregandoAntigas.value = true;
    const caixa = caixaMensagens.value;
    const alturaAntes = caixa?.scrollHeight ?? 0;
    try {
        const id = ativaId.value;
        const dados = await request(`${props.appConfig.api}/${id}/mensagens?before=${mensagens.value[0].id}`);
        if (!contextoAtual(contexto)) return;
        mensagens.value = [...dados.messages, ...mensagens.value];
        temMais.value = dados.hasMore;
        await nextTick();
        if (contextoAtual(contexto) && caixa) caixa.scrollTop = caixa.scrollHeight - alturaAntes;
    } catch (e) {
        if (contextoAtual(contexto)) tratarErro(e, 'Não consegui buscar as mensagens antigas.');
    } finally {
        if (contextoAtual(contexto)) carregandoAntigas.value = false;
    }
}

async function marcarLida(id) {
    const c = conversas.value.find((x) => x.id === id);
    if (c) c.unread = 0;
    try {
        await request(`${props.appConfig.api}/${id}/lida`, { method: 'POST' });
    } catch {
        // o próximo poll acerta
    }
}

function atualizarConversa(conversa) {
    const i = conversas.value.findIndex((c) => c.id === conversa.id);
    const manter = alternando.value.has(conversa.id) && i !== -1 ? { aiEnabled: conversas.value[i].aiEnabled } : {};
    if (i === -1) conversas.value.push(conversa);
    else conversas.value[i] = { ...conversas.value[i], ...conversa, ...manter };
    if (conversa.id === ativaId.value && conversa.unread > 0 && document.visibilityState === 'visible') {
        conversas.value.find((c) => c.id === conversa.id).unread = 0;
    }
}

function juntarMensagens(novas) {
    const adicionadas = [];
    for (const m of novas) {
        const i = mensagens.value.findIndex((x) => x.id === m.id);
        if (i === -1) {
            mensagens.value.push(m);
            adicionadas.push(m);
        } else {
            mensagens.value[i] = m;
        }
    }
    if (adicionadas.length) mensagens.value.sort((a, b) => a.id - b.id);
    return adicionadas;
}

// ---------- Reações (pedido do Lira 28/12/2026) ----------
// Toque longo no balão abre a barra de emojis; tocar no mesmo emoji tira.

const reacaoAberta = ref(null);
let toqueTimer = null;

function podeReagir(m) {
    return Boolean(m?.canReact) && podeEnviar.value;
}

function abrirReacao(m) {
    if (!podeReagir(m)) return;
    reacaoAberta.value = m.id;
}

function toqueInicio(m) {
    clearTimeout(toqueTimer);
    toqueTimer = setTimeout(() => {
        abrirReacao(m);
        navigator.vibrate?.(15);
    }, 450);
}

function toqueFim() {
    clearTimeout(toqueTimer);
}

async function reagir(m, emoji) {
    reacaoAberta.value = null;
    const conversa = ativaId.value;
    if (!conversa) return;
    const novo = m.myReaction === emoji ? '' : emoji;
    const antes = { ...m };
    juntarMensagens([{ ...m, myReaction: novo || null, reactions: [m.customerReaction, novo].filter(Boolean) }]);

    try {
        const dados = await request(`${props.appConfig.api}/${conversa}/mensagens/${m.id}/reacao`, { method: 'POST', body: { emoji: novo } });
        if (ativaId.value === conversa) juntarMensagens([dados.message]);
    } catch (e) {
        if (ativaId.value === conversa) juntarMensagens([antes]);
        erro.value = e.message || 'Não foi possível reagir.';
    }
}

// ---------- Tempo real (mesmo polling da tela de Conversas) ----------

function agendarPoll(ms) {
    clearTimeout(timerPoll);
    timerPoll = setTimeout(poll, ms);
}

async function poll() {
    if (consultando) return;
    consultando = true;
    const contexto = contextoConversa();
    try {
        const params = new URLSearchParams({ since: desde });
        if (contexto.id) params.set('conversation', contexto.id);
        const dados = await request(`${props.appConfig.api}/atualizacoes?${params}`);
        if (!contextoAtual(contexto)) return;
        desde = dados.serverTime;
        semConexao.value = false;
        for (const c of dados.conversations) atualizarConversa(c);
        if (dados.messages.length && ativaId.value) {
            const perto = pertoDoFim();
            const adicionadas = juntarMensagens(dados.messages);
            if (adicionadas.some((m) => m.direction === 'inbound') && document.visibilityState === 'visible') marcarLida(contexto.id);
            if (adicionadas.length) {
                if (perto) rolarParaBaixo();
                else novasAbaixo.value = true;
            }
        }
    } catch (e) {
        if (e?.sessao) {
            if (!contextoAtual(contexto)) return;
            irParaLogin();
            return;
        }
        semConexao.value = true;
    } finally {
        consultando = false;
        agendarPoll(document.visibilityState === 'visible' ? POLL_VISIVEL_MS : POLL_ESCONDIDO_MS);
    }
}

function aoMudarVisibilidade() {
    if (document.visibilityState === 'visible') {
        clearTimeout(timerPoll);
        poll();
        if (ativa.value?.unread) marcarLida(ativa.value.id);
    }
}

// ---------- Envio ----------

async function enviar() {
    const contexto = contextoConversa();
    if (anexo.value) {
        const arquivo = anexo.value;
        if (await enviarArquivo(arquivo, { legenda: rascunho.value.trim(), contexto }) && contextoAtual(contexto)) {
            limparAnexo();
            rascunho.value = '';
            ajustarCampo();
        }
        return;
    }
    const corpo = rascunho.value.trim();
    if (!corpo || enviando.value || !ativa.value) return;
    enviando.value = true;
    erro.value = null;
    const id = ativa.value.id;
    try {
        const dados = await request(`${props.appConfig.api}/${id}/mensagens`, { method: 'POST', body: { body: corpo } });
        if (!contextoAtual(contexto)) return;
        rascunho.value = '';
        ajustarCampo();
        juntarMensagens([dados.message]);
        atualizarConversa(dados.conversation);
        rolarParaBaixo();
        if (dados.message.status === 'failed') erro.value = 'A Meta recusou a mensagem. Toque no ícone vermelho para ver o motivo.';
    } catch (e) {
        if (contextoAtual(contexto)) tratarErro(e, 'Não foi possível enviar.');
    } finally {
        if (contextoAtual(contexto)) {
            enviando.value = false;
            nextTick(() => { if (contextoAtual(contexto)) campo.value?.focus(); });
        }
    }
}

async function enviarArquivo(arquivo, { gravacao = false, legenda = '', contexto = contextoConversa() } = {}) {
    if (enviando.value || !ativa.value || !contextoAtual(contexto)) return false;
    enviando.value = true;
    erro.value = null;
    const id = ativa.value.id;
    const form = new FormData();
    form.append('arquivo', arquivo, arquivo.name);
    if (gravacao) form.append('gravacao', '1');
    if (legenda) form.append('legenda', legenda);
    try {
        const dados = await request(`${props.appConfig.api}/${id}/midia`, { method: 'POST', body: form });
        if (!contextoAtual(contexto)) return false;
        juntarMensagens([dados.message]);
        atualizarConversa(dados.conversation);
        rolarParaBaixo();
        if (dados.message.status === 'failed') erro.value = 'A Meta recusou o arquivo. Toque no ícone vermelho para ver o motivo.';
        return true;
    } catch (e) {
        if (contextoAtual(contexto)) tratarErro(e, 'Não foi possível enviar o arquivo.');
        return false;
    } finally {
        if (contextoAtual(contexto)) enviando.value = false;
    }
}

function escolherArquivo(camera = false) {
    (camera ? cameraInput : arquivoInput).value?.click();
}

function aoEscolherArquivo(event) {
    const arquivo = event.target.files?.[0];
    event.target.value = '';
    if (!arquivo) return;
    if (arquivo.size > ANEXO_MAX_BYTES) {
        erro.value = 'Arquivo grande demais: o limite é 60 MB.';
        return;
    }
    limparAnexo();
    anexo.value = arquivo;
    if (arquivo.type.startsWith('image/')) anexoPrevia.value = URL.createObjectURL(arquivo);
}

function limparAnexo() {
    if (anexoPrevia.value) URL.revokeObjectURL(anexoPrevia.value);
    anexoPrevia.value = null;
    anexo.value = null;
}

// Nota de voz: toca no microfone para gravar, de novo para enviar. Só no modo
// humano (o servidor recusa com a Manuela atendendo).
async function iniciarGravacao() {
    if (gravando.value || enviando.value || !ativa.value) return;
    const contexto = contextoConversa();
    const geracao = ++geracaoGravacao;
    if (ativa.value.aiEnabled) {
        erro.value = `Áudio só no modo humano: desligue a ${attendant} no topo da conversa.`;
        return;
    }
    if (!navigator.mediaDevices?.getUserMedia || typeof MediaRecorder === 'undefined') {
        erro.value = 'Este celular não grava áudio pelo navegador. Atualize o sistema ou o navegador.';
        return;
    }
    try {
        const fluxo = await navigator.mediaDevices.getUserMedia({ audio: true });
        if (!contextoAtual(contexto) || geracao !== geracaoGravacao) {
            fluxo.getTracks().forEach((t) => t.stop());
            return;
        }
        fluxoGravacao = fluxo;
    } catch {
        if (contextoAtual(contexto) && geracao === geracaoGravacao) erro.value = 'Sem acesso ao microfone. Libere o microfone para o app nas configurações do celular.';
        return;
    }
    const tipo = ['audio/ogg;codecs=opus', 'audio/webm;codecs=opus', 'audio/mp4'].find((t) => MediaRecorder.isTypeSupported(t));
    const pedacos = [];
    const atual = new MediaRecorder(fluxoGravacao, tipo ? { mimeType: tipo } : undefined);
    atual.ondataavailable = (e) => {
        if (e.data.size) pedacos.push(e.data);
    };
    atual.onstop = () => {
        if (!atual.deveEnviar || !pedacos.length || !contextoAtual(contexto) || geracao !== geracaoGravacao) return;
        const mime = atual.mimeType || tipo || 'audio/webm';
        const extensao = mime.includes('ogg') ? 'ogg' : mime.includes('mp4') ? 'm4a' : 'webm';
        enviarArquivo(new File(pedacos, `gravacao.${extensao}`, { type: mime }), { gravacao: true, contexto });
    };
    gravador = atual;
    gravador.start(1000);
    segundosGravados.value = 0;
    gravando.value = true;
    relogioGravacao = setInterval(() => {
        segundosGravados.value += 1;
        if (segundosGravados.value >= GRAVACAO_MAX_SEGUNDOS) pararGravacao(true);
    }, 1000);
}

function pararGravacao(enviarAudio) {
    if (!enviarAudio) geracaoGravacao += 1;
    clearInterval(relogioGravacao);
    relogioGravacao = null;
    gravando.value = false;
    if (gravador && gravador.state !== 'inactive') {
        gravador.deveEnviar = enviarAudio;
        gravador.stop();
    }
    gravador = null;
    fluxoGravacao?.getTracks().forEach((t) => t.stop());
    fluxoGravacao = null;
}

watch(() => ativa.value?.aiEnabled, (ligada) => {
    if (ligada && gravando.value) {
        pararGravacao(false);
        erro.value = `Gravação descartada: a ${attendant} voltou a atender.`;
    }
});

async function alternarManuela() {
    const alvo = ativa.value;
    if (!alvo || !podeEnviar.value || alternando.value.has(alvo.id)) return;
    const contexto = contextoConversa();
    const proximo = !alvo.aiEnabled;
    alternanciasPendentes.set(contexto.id, contexto);
    alvo.aiEnabled = proximo;
    alternando.value = new Set(alternando.value).add(alvo.id);
    try {
        const dados = await request(`${props.appConfig.api}/${alvo.id}/manuela`, { method: 'POST', body: { ai_enabled: proximo } });
        if (alternanciasPendentes.get(contexto.id) !== contexto || dados.conversation?.id !== contexto.id) return;
        const feito = new Set(alternando.value);
        feito.delete(alvo.id);
        alternando.value = feito;
        if (contextoAtual(contexto) || ativaId.value !== contexto.id) atualizarConversa(dados.conversation);
    } catch (e) {
        if (alternanciasPendentes.get(contexto.id) !== contexto) return;
        if (contextoAtual(contexto) || ativaId.value !== contexto.id) {
            const original = conversas.value.find((c) => c.id === contexto.id);
            if (original) original.aiEnabled = !proximo;
        }
        if (contextoAtual(contexto)) tratarErro(e, 'Não consegui trocar quem atende.');
    } finally {
        // Reconciliação por ID: não libera o atendimento pendente de outro chat.
        if (alternanciasPendentes.get(contexto.id) === contexto) {
            alternanciasPendentes.delete(contexto.id);
            const feito = new Set(alternando.value);
            feito.delete(contexto.id);
            alternando.value = feito;
        }
    }
}

// ---------- Modelo aprovado (fora da janela de 24h) ----------

const modeloAberto = ref(false);
const modelos = ref([]);
const modelosDaLoja = ref(null);
const modelosCarregando = ref(false);
const modelosErro = ref(null);
const modeloEscolhido = ref(null);
const modeloValores = ref({});
const modeloBotoes = ref({});
const modeloLink = ref('');
const modeloEnviando = ref(false);

function limparModelos({ manterCatalogo = false } = {}) {
    if (!manterCatalogo) {
        modelos.value = [];
        modelosDaLoja.value = null;
    }
    modeloEscolhido.value = null;
    modeloValores.value = {};
    modeloBotoes.value = {};
    modeloLink.value = '';
    modelosErro.value = null;
}

watch(() => ativa.value?.loja, (atual) => {
    geracaoConversa += 1;
    if (atual !== modelosDaLoja.value) {
        limparModelos();
        modelosCarregando.value = false;
    }
}, { flush: 'sync' });

const modeloBotoesVariaveis = computed(() => (modeloEscolhido.value?.botoes || []).filter((b) => b.variavel));
const modeloPedeArquivo = computed(() => ['IMAGE', 'VIDEO', 'DOCUMENT'].includes(modeloEscolhido.value?.cabecalho?.formato));
const modeloPronto = computed(() => {
    const m = modeloEscolhido.value;
    if (!m || !m.suportado || modelosDaLoja.value !== ativa.value?.loja || !modelos.value.includes(m) || modelosCarregando.value || modelosErro.value) return false;
    if (m.variaveis.some((v) => !(modeloValores.value[v] || '').trim())) return false;
    if (modeloBotoesVariaveis.value.some((b) => !(modeloBotoes.value[b.indice] || '').trim())) return false;
    if (modeloPedeArquivo.value && !/^https:\/\//.test(modeloLink.value.trim())) return false;
    return true;
});

async function abrirModelos() {
    if (!ativa.value || !podeEnviar.value) return;
    const contexto = contextoConversa();
    const lojaOriginal = ativa.value.loja;
    modeloAberto.value = true;
    modelosErro.value = null;
    modeloEscolhido.value = null;
    if (modelos.value.length && modelosDaLoja.value === ativa.value.loja) return;
    limparModelos();
    modelosCarregando.value = true;
    try {
        const dados = await request(`${props.appConfig.api}/${contexto.id}/modelos`);
        if (!contextoAtual(contexto) || ativa.value?.loja !== lojaOriginal) return;
        modelos.value = dados.modelos || [];
        modelosDaLoja.value = lojaOriginal;
    } catch (e) {
        if (contextoAtual(contexto) && ativa.value?.loja === lojaOriginal) modelosErro.value = e.message || 'Não consegui buscar os modelos.';
    } finally {
        if (contextoAtual(contexto) && ativa.value?.loja === lojaOriginal) modelosCarregando.value = false;
    }
}

function escolherModelo(m) {
    if (modelosDaLoja.value !== ativa.value?.loja || !modelos.value.includes(m) || modelosCarregando.value || modelosErro.value) return;
    modeloEscolhido.value = m;
    modeloValores.value = Object.fromEntries(m.variaveis.map((v) => [v, '']));
    modeloBotoes.value = {};
    modeloLink.value = '';
    modelosErro.value = null;
}

async function enviarModelo() {
    const m = modeloEscolhido.value;
    if (!m || !modeloPronto.value || modeloEnviando.value || !ativa.value) return;
    const contexto = contextoConversa();
    modeloEnviando.value = true;
    modelosErro.value = null;
    try {
        const dados = await request(`${props.appConfig.api}/${contexto.id}/modelo`, {
            method: 'POST',
            body: {
                nome: m.nome,
                idioma: m.idioma,
                variaveis: modeloValores.value,
                botoes: modeloBotoes.value,
                cabecalho_link: modeloPedeArquivo.value ? modeloLink.value.trim() : null,
            },
        });
        if (!contextoAtual(contexto)) return;
        juntarMensagens([dados.message]);
        atualizarConversa(dados.conversation);
        rolarParaBaixo();
        modeloAberto.value = false;
        modeloEscolhido.value = null;
    } catch (e) {
        if (contextoAtual(contexto)) modelosErro.value = e.message || 'Não foi possível enviar o modelo.';
    } finally {
        if (contextoAtual(contexto)) modeloEnviando.value = false;
    }
}

// ---------- Campo de texto e rolagem ----------

function aoTeclar(event) {
    // No celular o Enter quebra linha (como no WhatsApp); envio pelo botão.
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing && !ehToque()) {
        event.preventDefault();
        enviar();
    }
}

function ajustarCampo() {
    nextTick(() => {
        const el = campo.value;
        if (!el) return;
        el.style.height = 'auto';
        el.style.height = `${Math.min(el.scrollHeight, 132)}px`;
    });
}

function pertoDoFim() {
    const caixa = caixaMensagens.value;
    if (!caixa) return true;
    return caixa.scrollHeight - caixa.scrollTop - caixa.clientHeight < 140;
}

async function rolarParaBaixo() {
    await nextTick();
    const caixa = caixaMensagens.value;
    if (caixa) caixa.scrollTop = caixa.scrollHeight;
    novasAbaixo.value = false;
}

function aoRolar() {
    if (pertoDoFim()) novasAbaixo.value = false;
}

// iPhone: o teclado não encolhe a página, então a altura do app acompanha a
// área visível (visualViewport) e o campo de mensagem fica sempre à vista.
function ajustarAoTeclado() {
    const vv = window.visualViewport;
    const el = raiz.value;
    if (!vv || !el) return;
    el.style.height = `${vv.height}px`;
    el.style.transform = vv.offsetTop ? `translateY(${vv.offsetTop}px)` : '';
    teclado.value = window.innerHeight - vv.height > 120;
    if (teclado.value && pertoDoFim()) rolarParaBaixo();
}

// ---------- Instalar e avisos ----------

const instalado = ref(false);
const ehIphone = /iPhone|iPad|iPod/i.test(navigator.userAgent) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
const pedidoInstalar = ref(null);
const avisoInstalarFechado = ref(lerPreferencia('kz-app-instalar-fechado', '') === '1');
const ajudaIphone = ref(false);
const pushEstado = ref('verificando'); // verificando | indisponivel | instalar-iphone | desligado | ligado | bloqueado
const pushOcupado = ref(false);
const pushMensagem = ref(null);
const menuAberto = ref(false);

const mostrarInstalar = computed(() => !instalado.value && !avisoInstalarFechado.value && (pedidoInstalar.value || ehIphone));

function aoPedirInstalacao(event) {
    event.preventDefault();
    pedidoInstalar.value = event;
}

async function instalar() {
    if (pedidoInstalar.value) {
        pedidoInstalar.value.prompt();
        const escolha = await pedidoInstalar.value.userChoice.catch(() => null);
        if (escolha?.outcome === 'accepted') instalado.value = true;
        pedidoInstalar.value = null;
    } else if (ehIphone) {
        ajudaIphone.value = true;
    }
}

function fecharAvisoInstalar() {
    avisoInstalarFechado.value = true;
    gravarPreferencia('kz-app-instalar-fechado', '1');
}

async function registrarServiceWorker() {
    if (!('serviceWorker' in navigator)) return null;
    try {
        return await navigator.serviceWorker.register(`${ESCOPO}/sw.js`, { scope: ESCOPO === '/kora-zap' ? `${ESCOPO}/` : ESCOPO });
    } catch {
        return null;
    }
}

async function verificarPush() {
    if (!props.push.chavePublica) {
        pushEstado.value = 'indisponivel';
        return;
    }
    const suporta = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;
    if (!suporta) {
        // iPhone só tem Web Push no app instalado na Tela de Início (iOS 16.4+).
        pushEstado.value = ehIphone && !instalado.value ? 'instalar-iphone' : 'indisponivel';
        return;
    }
    if (Notification.permission === 'denied') {
        pushEstado.value = 'bloqueado';
        return;
    }
    try {
        const registro = await navigator.serviceWorker.ready;
        const inscricao = await registro.pushManager.getSubscription();
        if (inscricao && Notification.permission === 'granted') {
            pushEstado.value = 'ligado';
            // Reenvia para o servidor: garante a inscrição deste aparelho (ex.: depois de limpar o banco).
            request(`${ESCOPO}/aviso`, { method: 'POST', body: inscricao.toJSON() }).catch(() => {});
        } else {
            pushEstado.value = 'desligado';
        }
    } catch {
        pushEstado.value = 'desligado';
    }
}

async function ativarAvisos() {
    if (pushOcupado.value) return;
    pushMensagem.value = null;
    if (pushEstado.value === 'instalar-iphone') {
        ajudaIphone.value = true;
        return;
    }
    pushOcupado.value = true;
    try {
        const permissao = await Notification.requestPermission();
        if (permissao !== 'granted') {
            pushEstado.value = permissao === 'denied' ? 'bloqueado' : 'desligado';
            return;
        }
        const registro = (await registrarServiceWorker()) && (await navigator.serviceWorker.ready);
        if (!registro) throw new Error('Não deu para ligar o serviço do app neste navegador.');
        let inscricao = await registro.pushManager.getSubscription();
        if (!inscricao) {
            inscricao = await registro.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: chaveParaBytes(props.push.chavePublica) });
        }
        await request(`${ESCOPO}/aviso`, { method: 'POST', body: inscricao.toJSON() });
        pushEstado.value = 'ligado';
        pushMensagem.value = 'Pronto: este celular avisa quando um cliente escrever.';
    } catch (e) {
        pushMensagem.value = e.message || 'Não consegui ligar os avisos.';
    } finally {
        pushOcupado.value = false;
    }
}

async function desativarAvisos() {
    if (pushOcupado.value) return;
    pushOcupado.value = true;
    try {
        const registro = await navigator.serviceWorker.ready;
        const inscricao = await registro.pushManager.getSubscription();
        if (inscricao) {
            await request(`${ESCOPO}/aviso`, { method: 'DELETE', body: { endpoint: inscricao.endpoint } }).catch(() => {});
            await inscricao.unsubscribe();
        }
        pushEstado.value = 'desligado';
        pushMensagem.value = 'Avisos desligados neste celular.';
    } catch (e) {
        pushMensagem.value = e.message || 'Não consegui desligar os avisos.';
    } finally {
        pushOcupado.value = false;
    }
}

function chaveParaBytes(base64) {
    const padding = '='.repeat((4 - (base64.length % 4)) % 4);
    const bruto = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'));
    return Uint8Array.from([...bruto].map((c) => c.charCodeAt(0)));
}

// Toque no aviso com o app já aberto: o service worker pede para abrir a conversa.
function aoMensagemDoServiceWorker(event) {
    if (event.data?.tipo === 'abrir-conversa' && event.data.conversaId) {
        const id = Number(event.data.conversaId);
        poll();
        abrirConversa(id);
    }
}

// ---------- Utilidades ----------

function tratarErro(e, padrao) {
    if (e?.sessao) {
        irParaLogin();
        return;
    }
    erro.value = e?.message || padrao;
}

function irParaLogin() {
    window.location.href = `${ESCOPO}${window.location.search}`;
}

function ehToque() {
    return window.matchMedia('(pointer: coarse)').matches;
}

function lerPreferencia(chave, padrao) {
    try {
        return localStorage.getItem(chave) ?? padrao;
    } catch {
        return padrao;
    }
}

function gravarPreferencia(chave, valor) {
    try {
        localStorage.setItem(chave, valor);
    } catch {
        // sem armazenamento: só não lembra
    }
}

function verErro(m) {
    if (m.status === 'failed') window.alert(m.error || 'A Meta recusou esta mensagem.');
}

watch(() => naoLidasPorLoja.value.todas, (total) => {
    document.title = total ? `(${total}) Kora Zap` : 'Kora Zap';
    // Número no ícone do app (Android/Chrome e iPhone com o app instalado).
    try {
        if (total && navigator.setAppBadge) navigator.setAppBadge(total).catch(() => {});
        else if (navigator.clearAppBadge) navigator.clearAppBadge().catch(() => {});
    } catch {
        // sem suporte
    }
}, { immediate: true });

onMounted(async () => {
    instalado.value = window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true;
    window.addEventListener('beforeinstallprompt', aoPedirInstalacao);
    window.addEventListener('appinstalled', () => { instalado.value = true; });
    window.addEventListener('popstate', aoVoltarHistorico);
    document.addEventListener('visibilitychange', aoMudarVisibilidade);
    window.visualViewport?.addEventListener('resize', ajustarAoTeclado);
    window.visualViewport?.addEventListener('scroll', ajustarAoTeclado);
    navigator.serviceWorker?.addEventListener('message', aoMensagemDoServiceWorker);

    const daUrl = Number(new URLSearchParams(window.location.search).get('c'));
    if (daUrl) {
        // Entrada direta numa conversa (toque no aviso): o voltar cai na lista.
        const lista = new URL(window.location.href);
        lista.searchParams.delete('c');
        window.history.replaceState({}, '', lista);
        abrirConversa(daUrl);
    }

    agendarPoll(POLL_VISIVEL_MS);
    await registrarServiceWorker();
    verificarPush();
});

onBeforeUnmount(() => {
    clearTimeout(timerPoll);
    pararGravacao(false);
    limparAnexo();
    window.removeEventListener('beforeinstallprompt', aoPedirInstalacao);
    window.removeEventListener('popstate', aoVoltarHistorico);
    document.removeEventListener('visibilitychange', aoMudarVisibilidade);
    window.visualViewport?.removeEventListener('resize', ajustarAoTeclado);
    window.visualViewport?.removeEventListener('scroll', ajustarAoTeclado);
    navigator.serviceWorker?.removeEventListener('message', aoMensagemDoServiceWorker);
});
</script>

<template>
    <Head title="Kora Zap" />

    <div ref="raiz" class="kz-app" :class="{ 'kz-teclado': teclado }">
        <!-- ===================== LISTA ===================== -->
        <section v-show="!ativa" class="kz-tela" aria-label="Conversas">
            <header class="kz-topo">
                <div class="kz-topo-linha">
                    <h1 class="kz-titulo">Kora Zap</h1>
                    <span v-if="semConexao" class="kz-offline" role="status"><i class="fas fa-wifi"></i> sem conexão</span>
                    <div class="ml-auto flex items-center">
                        <button
                            v-if="['desligado', 'instalar-iphone', 'bloqueado'].includes(pushEstado)"
                            type="button"
                            class="kz-btn-icone"
                            aria-label="Ativar notificações"
                            @click="menuAberto = true"
                        >
                            <i class="fas fa-bell-slash"></i>
                        </button>
                        <button type="button" class="kz-btn-icone" aria-label="Menu" @click="menuAberto = true">
                            <i class="fas fa-ellipsis-vertical"></i>
                        </button>
                    </div>
                </div>
                <label class="kz-busca">
                    <i class="fas fa-magnifying-glass" aria-hidden="true"></i>
                    <input v-model="busca" type="search" inputmode="search" placeholder="Buscar nome, telefone ou pedido" aria-label="Buscar conversa" enterkeyhint="search">
                    <button v-if="busca" type="button" class="kz-busca-limpar" aria-label="Limpar busca" @click="busca = ''"><i class="fas fa-xmark"></i></button>
                </label>
                <nav class="kz-chips" aria-label="Filtrar por loja">
                    <button
                        v-for="f in filtros"
                        :key="f.chave"
                        type="button"
                        class="kz-chip"
                        :class="[loja === f.chave ? 'kz-chip-ativo' : '', `kz-chip-${f.chave}`]"
                        :aria-pressed="loja === f.chave"
                        @click="loja = f.chave"
                    >
                        {{ f.nome }}
                        <span v-if="naoLidasPorLoja[f.chave]" class="kz-chip-num">{{ naoLidasPorLoja[f.chave] }}</span>
                    </button>
                    <button type="button" class="kz-chip" :class="soNaoLidas ? 'kz-chip-ativo' : ''" :aria-pressed="soNaoLidas" @click="soNaoLidas = !soNaoLidas">
                        Não lidas
                    </button>
                </nav>
            </header>

            <div class="kz-lista">
                <div v-if="mostrarInstalar" class="kz-cartao">
                    <img src="/images/app-whatsapp/icon-192.png" alt="" width="44" height="44" class="kz-cartao-icone">
                    <div class="min-w-0 flex-1">
                        <p class="kz-cartao-titulo">Instale o Kora Zap</p>
                        <p class="kz-cartao-texto">Abre direto do ícone, em tela cheia, e recebe aviso de mensagem nova.</p>
                        <div class="mt-2 flex gap-2">
                            <button type="button" class="kz-btn-primario" @click="instalar">{{ pedidoInstalar ? 'Instalar' : 'Como instalar' }}</button>
                            <button type="button" class="kz-btn-texto" @click="fecharAvisoInstalar">Agora não</button>
                        </div>
                    </div>
                </div>

                <div v-if="pushEstado === 'desligado'" class="kz-cartao">
                    <span class="kz-cartao-simbolo"><i class="fas fa-bell"></i></span>
                    <div class="min-w-0 flex-1">
                        <p class="kz-cartao-titulo">Avisar quando um cliente escrever?</p>
                        <p class="kz-cartao-texto">Notificação com o nome do cliente, a loja e o começo da mensagem.</p>
                        <button type="button" class="kz-btn-primario mt-2" :disabled="pushOcupado" @click="ativarAvisos">
                            {{ pushOcupado ? 'Ativando…' : 'Ativar notificações' }}
                        </button>
                    </div>
                </div>
                <div v-else-if="pushEstado === 'instalar-iphone' && !mostrarInstalar" class="kz-cartao">
                    <span class="kz-cartao-simbolo"><i class="fas fa-bell"></i></span>
                    <div class="min-w-0 flex-1">
                        <p class="kz-cartao-titulo">Notificação no iPhone</p>
                        <p class="kz-cartao-texto">Só funciona com o app instalado na Tela de Início (iOS 16.4 ou mais novo). Instale e abra pelo ícone.</p>
                        <button type="button" class="kz-btn-primario mt-2" @click="ajudaIphone = true">Como instalar</button>
                    </div>
                </div>
                <p v-if="pushMensagem" class="kz-aviso-linha" role="status">{{ pushMensagem }}</p>

                <p v-if="!visiveis.length" class="kz-vazio">
                    {{ busca ? 'Nenhuma conversa encontrada.' : soNaoLidas ? 'Nenhuma conversa não lida.' : 'Nenhuma conversa por aqui.' }}
                </p>

                <ul>
                    <li v-for="c in visiveis" :key="c.id">
                        <button type="button" class="kz-item" @click="abrirConversa(c.id)">
                            <span class="kz-avatar" :style="{ background: avatarColor(c) }" aria-hidden="true">
                                <template v-if="initials(c)">{{ initials(c) }}</template>
                                <i v-else class="fas fa-user"></i>
                            </span>
                            <span class="kz-item-corpo">
                                <span class="kz-item-linha">
                                    <span class="kz-item-nome">{{ displayName(c) }}</span>
                                    <span class="kz-item-hora" :class="c.unread ? 'kz-item-hora-nova' : ''">{{ listTime(c.lastMessageAt) }}</span>
                                </span>
                                <span class="kz-item-linha mt-0.5">
                                    <span class="kz-marca" :class="`kz-marca-${c.loja}`">{{ c.lojaNome || nomeLoja(c.loja) }}</span>
                                    <span class="kz-item-previa">
                                        <i v-if="c.previewDirection === 'outbound' && ['read', 'played'].includes(c.previewStatus)" class="fas fa-check-double text-[#53bdeb]" aria-label="Lida"></i>
                                        <i v-else-if="c.previewDirection === 'outbound' && c.previewStatus === 'delivered'" class="fas fa-check-double kz-cinza" aria-label="Entregue"></i>
                                        <i v-else-if="c.previewDirection === 'outbound' && c.previewStatus === 'sent'" class="fas fa-check kz-cinza" aria-label="Enviada"></i>
                                        {{ c.preview }}
                                    </span>
                                    <span class="kz-item-selos">
                                        <i v-if="c.needsHuman" class="fas fa-circle-exclamation text-[#ea0038]" title="Precisa de humano" aria-label="Precisa de humano"></i>
                                        <i v-else-if="c.aiEnabled" class="fas fa-robot kz-verde" :title="`${attendant} atendendo`" :aria-label="`${attendant} atendendo`"></i>
                                        <span v-if="c.unread" class="kz-nao-lidas" :aria-label="`${c.unread} não lidas`">{{ c.unread }}</span>
                                    </span>
                                </span>
                            </span>
                        </button>
                    </li>
                </ul>
            </div>
        </section>

        <!-- ===================== CONVERSA ===================== -->
        <section v-if="ativa" class="kz-tela" :aria-label="`Conversa com ${displayName(ativa)}`">
            <header class="kz-topo kz-topo-conversa">
                <div class="kz-topo-linha">
                    <button type="button" class="kz-btn-icone -ml-1" aria-label="Voltar para a lista" @click="voltar">
                        <i class="fas fa-arrow-left"></i>
                    </button>
                    <span class="kz-avatar kz-avatar-pequeno" :style="{ background: avatarColor(ativa) }" aria-hidden="true">
                        <template v-if="initials(ativa)">{{ initials(ativa) }}</template>
                        <i v-else class="fas fa-user"></i>
                    </span>
                    <div class="min-w-0 flex-1">
                        <p class="kz-conversa-nome">{{ displayName(ativa) }}</p>
                        <p class="kz-conversa-sub">
                            <span class="kz-marca kz-marca-topo" :class="`kz-marca-${ativa.loja}`">{{ ativa.lojaNome || nomeLoja(ativa.loja) }}</span>
                            <span class="truncate">{{ formatPhone(ativa.phone) }}<template v-if="ativa.pedidoId"> · #{{ ativa.pedidoId }}</template></span>
                        </p>
                    </div>
                    <button
                        type="button"
                        class="kz-chave"
                        :class="ativa.aiEnabled ? 'kz-chave-ligada' : ''"
                        :disabled="!podeEnviar || alternando.has(ativa.id)"
                        role="switch"
                        :aria-checked="ativa.aiEnabled"
                        :aria-label="ativa.aiEnabled ? `${attendant} atendendo. Tocar para assumir.` : `Humanos atendendo. Tocar para devolver à ${attendant}.`"
                        @click="alternarManuela"
                    >
                        <i :class="ativa.aiEnabled ? 'fas fa-robot' : 'fas fa-headset'"></i>
                        <span>{{ ativa.aiEnabled ? attendant : 'Humano' }}</span>
                    </button>
                </div>
            </header>

            <div class="kz-parede">
                <div ref="caixaMensagens" class="kz-mensagens" @scroll.passive="aoRolar">
                    <div v-if="temMais" class="my-2 flex justify-center">
                        <button type="button" class="kz-sistema kz-sistema-botao" :disabled="carregandoAntigas" @click="carregarAntigas">
                            {{ carregandoAntigas ? 'Carregando…' : 'Ver mensagens anteriores' }}
                        </button>
                    </div>
                    <div v-if="carregando" class="my-6 flex justify-center"><span class="kz-sistema">Carregando…</span></div>

                    <template v-for="item in linhaDoTempo" :key="item.chave">
                        <div v-if="item.tipo === 'dia'" class="my-3 flex justify-center">
                            <span class="kz-sistema">{{ item.rotulo }}</span>
                        </div>
                        <div v-else class="flex" :class="[item.m.direction === 'outbound' ? 'justify-end' : 'justify-start', item.primeira ? 'mt-2.5' : 'mt-[2px]']">
                            <div class="relative flex min-w-0 max-w-[86%] flex-col">
                                <BarraDeReacoes
                                    v-if="reacaoAberta === item.m.id"
                                    :atual="item.m.myReaction"
                                    :lado="item.m.direction === 'outbound' ? 'out' : 'in'"
                                    @escolher="reagir(item.m, $event)"
                                    @fechar="reacaoAberta = null"
                                />
                                <div
                                    class="kz-balao"
                                    @contextmenu="podeReagir(item.m) && ($event.preventDefault(), abrirReacao(item.m))"
                                    @touchstart.passive="podeReagir(item.m) && toqueInicio(item.m)"
                                    @touchmove.passive="toqueFim"
                                    @touchend="toqueFim"
                                    @touchcancel="toqueFim"
                                    @dblclick="abrirReacao(item.m)"
                                    :class="[
                                        item.m.direction === 'outbound' ? 'kz-balao-sai' : 'kz-balao-entra',
                                        item.primeira && (item.m.direction === 'outbound' ? 'rounded-tr-none' : 'rounded-tl-none'),
                                        item.m.reactions?.length ? 'mb-4' : '',
                                    ]"
                                >
                                    <p v-if="item.primeira && item.m.direction === 'outbound' && item.m.sentBy" class="kz-remetente" :class="item.m.sentBy === 'manuela' ? 'kz-verde' : 'kz-roxo'">
                                        <i v-if="item.m.sentBy === 'manuela'" class="fas fa-robot mr-1"></i>{{ item.m.sentBy === 'manuela' ? attendant : item.m.sentBy }}
                                    </p>

                                    <template v-if="item.m.template_render">
                                        <img v-if="item.m.template_render.cabecalho_imagem" :src="item.m.template_render.cabecalho_imagem" loading="lazy" alt="Imagem do modelo" class="mb-1 max-h-[260px] w-full rounded-md object-cover">
                                        <span v-if="item.m.template_render.cabecalho_texto" class="mb-1 block font-semibold">{{ item.m.template_render.cabecalho_texto }}</span>
                                        <span class="kz-texto" v-html="item.m.template_render.corpo_formatado"></span>
                                        <span v-if="item.m.template_render.rodape" class="kz-rodape-modelo">{{ item.m.template_render.rodape }}</span>
                                    </template>

                                    <template v-if="item.m.hasMedia">
                                        <a v-if="item.m.type === 'image' || item.m.type === 'sticker'" :href="mediaUrl(item.m)" target="_blank" rel="noopener" class="-mx-0.5 mb-1 block">
                                            <img :src="mediaUrl(item.m)" loading="lazy" :alt="item.m.direction === 'outbound' ? 'Imagem enviada' : 'Imagem recebida'" class="max-h-[300px] rounded-md object-cover" :class="item.m.type === 'sticker' ? 'w-32' : 'w-[280px] max-w-full'">
                                        </a>
                                        <audio v-else-if="item.m.type === 'audio'" :src="mediaUrl(item.m)" controls preload="none" class="mb-1 h-11 w-[250px] max-w-full"></audio>
                                        <video v-else-if="item.m.type === 'video'" :src="mediaUrl(item.m)" controls playsinline preload="metadata" class="mb-1 max-h-[300px] w-[280px] max-w-full rounded-md"></video>
                                        <a v-else :href="mediaUrl(item.m)" target="_blank" rel="noopener" class="kz-doc">
                                            <i class="fas fa-file-lines text-2xl kz-cinza"></i>
                                            <span class="min-w-0 truncate">{{ item.m.fileName || 'Documento' }}</span>
                                        </a>
                                    </template>
                                    <p v-else-if="!['text', 'button', 'interactive', 'template'].includes(item.m.type)" class="kz-cinza italic">
                                        <i class="fas fa-paperclip mr-1"></i>Mensagem do tipo "{{ item.m.type }}"
                                    </p>

                                    <span v-if="item.m.type === 'audio' && item.m.transcription" class="kz-cinza block text-[12px]"><i class="fas fa-closed-captioning mr-1"></i>Transcrição do áudio</span>
                                    <span v-if="item.m.body && !item.m.template_render && !(item.m.hasMedia && item.m.type === 'document')" class="kz-texto" v-html="linkify(item.m.body)"></span>
                                    <span class="inline-block" :class="item.m.direction === 'outbound' ? 'w-[70px]' : 'w-[46px]'"></span>

                                    <span class="kz-hora">
                                        {{ hourMinute(item.m.at) }}
                                        <button
                                            v-if="item.m.direction === 'outbound'"
                                            type="button"
                                            class="inline-flex"
                                            :aria-label="tickTitle(item.m)"
                                            :title="tickTitle(item.m)"
                                            @click="verErro(item.m)"
                                        >
                                            <i v-if="['read', 'played'].includes(item.m.status)" class="fas fa-check-double text-[#53bdeb]"></i>
                                            <i v-else-if="item.m.status === 'delivered'" class="fas fa-check-double"></i>
                                            <i v-else-if="item.m.status === 'sent'" class="fas fa-check"></i>
                                            <i v-else-if="item.m.status === 'failed'" class="fas fa-circle-exclamation text-[#ea0038]"></i>
                                            <i v-else class="far fa-clock" :class="item.m.status === 'draft_no_token' ? 'text-amber-500' : ''"></i>
                                        </button>
                                    </span>

                                    <button v-if="item.m.reactions?.length" type="button" class="kz-reacao" :class="item.m.direction === 'outbound' ? 'right-2' : 'left-2'" :aria-label="'Reações: ' + item.m.reactions.join(' ')" @click="abrirReacao(item.m)">{{ item.m.reactions.join('') }}</button>
                                </div>
                                <div v-if="item.m.template_render?.botoes?.length" class="mt-[2px] flex flex-col gap-[2px]">
                                    <span v-for="(botao, i) in item.m.template_render.botoes" :key="i" class="kz-botao-modelo" :class="item.m.direction === 'outbound' ? 'kz-balao-sai' : 'kz-balao-entra'">{{ botao.texto }}</span>
                                </div>
                            </div>
                        </div>
                    </template>
                </div>

                <button v-if="novasAbaixo" type="button" class="kz-descer" aria-label="Ir para as mensagens novas" @click="rolarParaBaixo">
                    <i class="fas fa-chevron-down"></i>
                </button>
            </div>

            <footer class="kz-rodape">
                <p v-if="erro" class="kz-erro" role="alert">
                    <span class="flex-1">{{ erro }}</span>
                    <button type="button" class="kz-btn-icone kz-btn-icone-escuro" aria-label="Fechar aviso" @click="erro = null"><i class="fas fa-xmark"></i></button>
                </p>

                <div v-if="bloqueio" class="kz-bloqueio">
                    <span>{{ bloqueio }}</span>
                    <button v-if="podeEnviar && !ativa.insideWindow" type="button" class="kz-btn-primario" @click="abrirModelos">Mandar modelo</button>
                </div>

                <div v-if="anexo" class="kz-anexo">
                    <img v-if="anexoPrevia" :src="anexoPrevia" alt="Prévia da foto" class="h-14 w-14 rounded-md object-cover">
                    <i v-else class="fas fa-file-lines text-2xl kz-cinza"></i>
                    <span class="min-w-0 flex-1 truncate text-sm">{{ anexo.name }}</span>
                    <button type="button" class="kz-btn-icone kz-btn-icone-escuro" aria-label="Tirar anexo" @click="limparAnexo"><i class="fas fa-xmark"></i></button>
                </div>

                <div v-if="gravando" class="kz-composer">
                    <button type="button" class="kz-btn-redondo kz-btn-perigo" aria-label="Descartar áudio" @click="pararGravacao(false)"><i class="fas fa-trash"></i></button>
                    <div class="kz-gravando" role="status"><span class="kz-ponto"></span> Gravando {{ formatDuration(segundosGravados) }}</div>
                    <button type="button" class="kz-btn-redondo kz-btn-enviar" aria-label="Enviar áudio" @click="pararGravacao(true)"><i class="fas fa-paper-plane"></i></button>
                </div>

                <div v-else-if="podeDigitar" class="kz-composer">
                    <div class="kz-caixa-texto">
                        <textarea
                            ref="campo"
                            v-model="rascunho"
                            rows="1"
                            :placeholder="anexo ? 'Legenda (opcional)' : 'Mensagem'"
                            aria-label="Mensagem"
                            enterkeyhint="enter"
                            @input="ajustarCampo"
                            @keydown="aoTeclar"
                        ></textarea>
                        <button type="button" class="kz-btn-icone kz-btn-icone-escuro" aria-label="Anexar arquivo" :disabled="enviando" @click="escolherArquivo(false)"><i class="fas fa-paperclip"></i></button>
                        <button v-if="!rascunho && !anexo" type="button" class="kz-btn-icone kz-btn-icone-escuro" aria-label="Tirar foto" :disabled="enviando" @click="escolherArquivo(true)"><i class="fas fa-camera"></i></button>
                    </div>
                    <button
                        v-if="rascunho.trim() || anexo"
                        type="button"
                        class="kz-btn-redondo kz-btn-enviar"
                        aria-label="Enviar"
                        :disabled="enviando"
                        @click="enviar"
                    >
                        <i :class="enviando ? 'fas fa-spinner fa-spin' : 'fas fa-paper-plane'"></i>
                    </button>
                    <button
                        v-else
                        type="button"
                        class="kz-btn-redondo kz-btn-enviar"
                        :class="ativa.aiEnabled ? 'opacity-50' : ''"
                        :aria-label="ativa.aiEnabled ? `Áudio só no modo humano` : 'Gravar áudio'"
                        :disabled="enviando"
                        @click="iniciarGravacao"
                    >
                        <i :class="enviando ? 'fas fa-spinner fa-spin' : 'fas fa-microphone'"></i>
                    </button>
                </div>

                <input ref="arquivoInput" type="file" class="hidden" accept="image/jpeg,image/png,video/mp4,application/pdf,audio/*,.doc,.docx,.xls,.xlsx" @change="aoEscolherArquivo">
                <input ref="cameraInput" type="file" class="hidden" accept="image/*" capture="environment" @change="aoEscolherArquivo">
            </footer>
        </section>

        <!-- ===================== MENU / AVISOS ===================== -->
        <div v-if="menuAberto" class="kz-fundo" @click.self="menuAberto = false">
            <div class="kz-folha" role="dialog" aria-label="Menu do app">
                <div class="kz-folha-alca"></div>
                <h2 class="kz-folha-titulo">Notificações</h2>
                <p v-if="pushEstado === 'ligado'" class="kz-folha-texto"><i class="fas fa-circle-check kz-verde mr-1"></i>Ligadas neste celular.</p>
                <p v-else-if="pushEstado === 'desligado'" class="kz-folha-texto">Desligadas neste celular.</p>
                <p v-else-if="pushEstado === 'bloqueado'" class="kz-folha-texto">Bloqueadas. Libere em Ajustes do celular › Notificações › Kora Zap (ou nas permissões do site no navegador) e abra o app de novo.</p>
                <p v-else-if="pushEstado === 'instalar-iphone'" class="kz-folha-texto">No iPhone, a notificação só funciona com o app instalado na Tela de Início (iOS 16.4 ou mais novo).</p>
                <p v-else-if="pushEstado === 'indisponivel'" class="kz-folha-texto">Este celular ou navegador não recebe notificação do app<template v-if="!push.chavePublica"> (ainda não configurado no servidor)</template>.</p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <button v-if="pushEstado === 'desligado'" type="button" class="kz-btn-primario" :disabled="pushOcupado" @click="ativarAvisos">Ativar notificações</button>
                    <button v-if="pushEstado === 'ligado'" type="button" class="kz-btn-secundario" :disabled="pushOcupado" @click="desativarAvisos">Desligar notificações</button>
                    <button v-if="pushEstado === 'instalar-iphone'" type="button" class="kz-btn-primario" @click="ajudaIphone = true; menuAberto = false">Como instalar</button>
                </div>
                <p v-if="pushMensagem" class="kz-folha-texto mt-2">{{ pushMensagem }}</p>

                <h2 class="kz-folha-titulo mt-5">App</h2>
                <button v-if="!instalado && (pedidoInstalar || ehIphone)" type="button" class="kz-folha-item" @click="menuAberto = false; instalar()"><i class="fas fa-mobile-screen"></i> Instalar na tela inicial</button>
                <a href="/admin/whatsapp/conversas" class="kz-folha-item"><i class="fas fa-desktop"></i> Abrir a tela completa de Conversas</a>
                <a href="/admin" class="kz-folha-item"><i class="fas fa-table-columns"></i> Painel admin</a>
                <button type="button" class="kz-folha-item" @click="menuAberto = false"><i class="fas fa-xmark"></i> Fechar</button>
            </div>
        </div>

        <div v-if="ajudaIphone" class="kz-fundo" @click.self="ajudaIphone = false">
            <div class="kz-folha" role="dialog" aria-label="Instalar no iPhone">
                <div class="kz-folha-alca"></div>
                <h2 class="kz-folha-titulo">Instalar no iPhone</h2>
                <ol class="kz-passos">
                    <li>Abra esta página no <strong>Safari</strong>.</li>
                    <li>Toque em <strong>Compartilhar</strong> <i class="fas fa-arrow-up-from-bracket"></i> na barra de baixo.</li>
                    <li>Role e toque em <strong>Adicionar à Tela de Início</strong> <i class="far fa-square-plus"></i>.</li>
                    <li>Toque em <strong>Adicionar</strong>. Depois abra o <strong>Kora Zap</strong> pelo ícone e toque em <strong>Ativar notificações</strong>.</li>
                </ol>
                <p class="kz-folha-texto">Notificação no iPhone precisa do iOS 16.4 ou mais novo e só funciona no app aberto pelo ícone.</p>
                <button type="button" class="kz-btn-primario mt-3 w-full" @click="ajudaIphone = false">Entendi</button>
            </div>
        </div>

        <div v-if="modeloAberto" class="kz-fundo" @click.self="!modeloEnviando && (modeloAberto = false)">
            <div class="kz-folha kz-folha-alta" role="dialog" aria-label="Mandar modelo aprovado">
                <div class="kz-folha-alca"></div>
                <div class="flex items-center gap-2">
                    <button v-if="modeloEscolhido" type="button" class="kz-btn-icone kz-btn-icone-escuro -ml-2" aria-label="Voltar aos modelos" @click="modeloEscolhido = null"><i class="fas fa-arrow-left"></i></button>
                    <h2 class="kz-folha-titulo flex-1">{{ modeloEscolhido ? modeloEscolhido.nome : 'Modelos aprovados' }}</h2>
                    <button type="button" class="kz-btn-icone kz-btn-icone-escuro" aria-label="Fechar" :disabled="modeloEnviando" @click="modeloAberto = false"><i class="fas fa-xmark"></i></button>
                </div>
                <p v-if="modelosCarregando" class="kz-folha-texto">Buscando os modelos na Meta…</p>
                <p v-if="modelosErro" class="kz-erro mt-2">{{ modelosErro }}</p>

                <ul v-if="!modeloEscolhido && !modelosCarregando" class="mt-2 overflow-y-auto">
                    <li v-for="m in modelos" :key="m.nome + m.idioma">
                        <button type="button" class="kz-modelo" :disabled="!m.suportado" @click="escolherModelo(m)">
                            <span class="font-medium">{{ m.nome }}</span>
                            <span class="kz-cinza line-clamp-2 text-[13px]">{{ m.suportado ? m.corpo : m.motivo }}</span>
                        </button>
                    </li>
                    <li v-if="!modelos.length && !modelosErro" class="kz-folha-texto">Nenhum modelo aprovado nesse número.</li>
                </ul>

                <form v-else-if="modeloEscolhido" class="mt-2 flex flex-col gap-3 overflow-y-auto" @submit.prevent="enviarModelo">
                    <p class="kz-modelo-previa">{{ modeloEscolhido.corpo }}</p>
                    <label v-for="v in modeloEscolhido.variaveis" :key="v" class="kz-rotulo">
                        Campo {{ '{' + '{' + v + '}' + '}' }}
                        <input v-model="modeloValores[v]" type="text" class="kz-entrada">
                    </label>
                    <label v-for="b in modeloBotoesVariaveis" :key="b.indice" class="kz-rotulo">
                        Final do link do botão "{{ b.texto }}"
                        <input v-model="modeloBotoes[b.indice]" type="text" class="kz-entrada">
                    </label>
                    <label v-if="modeloPedeArquivo" class="kz-rotulo">
                        Link (https) do arquivo do cabeçalho
                        <input v-model="modeloLink" type="url" inputmode="url" class="kz-entrada" placeholder="https://">
                    </label>
                    <button type="submit" class="kz-btn-primario w-full" :disabled="!modeloPronto || modeloEnviando">{{ modeloEnviando ? 'Enviando…' : 'Enviar modelo' }}</button>
                </form>
            </div>
        </div>
    </div>
</template>

<style scoped>
.kz-app {
    --kz-verde: #008069;
    --kz-verde-claro: #25d366;
    --kz-fundo: #ffffff;
    --kz-texto: #111b21;
    --kz-cinza: #667781;
    --kz-borda: #e9edef;
    --kz-parede: #efeae2;
    --kz-entra: #ffffff;
    --kz-sai: #d9fdd3;
    --kz-campo: #ffffff;
    --kz-sombra: 0 1px 0.5px rgba(11, 20, 26, 0.13);
    position: fixed;
    inset: 0 0 auto 0;
    height: 100dvh;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    background: var(--kz-fundo);
    color: var(--kz-texto);
    font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
    -webkit-tap-highlight-color: transparent;
    overscroll-behavior: none;
    z-index: 40;
}
:global(.dark) .kz-app {
    --kz-fundo: #111b21;
    --kz-texto: #e9edef;
    --kz-cinza: #8696a0;
    --kz-borda: #222d34;
    --kz-parede: #0b141a;
    --kz-entra: #202c33;
    --kz-sai: #005c4b;
    --kz-campo: #2a3942;
}
.kz-tela { display: flex; min-height: 0; flex: 1; flex-direction: column; }

.kz-topo {
    flex-shrink: 0;
    background: var(--kz-verde);
    color: #fff;
    padding: env(safe-area-inset-top) max(env(safe-area-inset-right), 8px) 8px max(env(safe-area-inset-left), 8px);
}
.kz-topo-conversa { padding-bottom: 4px; }
.kz-topo-linha { display: flex; min-height: 56px; align-items: center; gap: 6px; }
.kz-titulo { padding-left: 8px; font-size: 21px; font-weight: 600; }
.kz-offline { border-radius: 999px; background: rgba(0, 0, 0, 0.25); padding: 2px 10px; font-size: 12px; }
.kz-btn-icone {
    display: inline-flex; min-width: 44px; min-height: 44px; align-items: center; justify-content: center;
    border-radius: 999px; font-size: 19px; color: inherit;
}
.kz-btn-icone:active { background: rgba(255, 255, 255, 0.18); }
.kz-btn-icone-escuro { color: var(--kz-cinza); font-size: 20px; }
.kz-btn-icone-escuro:active { background: rgba(11, 20, 26, 0.08); }

.kz-busca {
    margin: 2px 4px 8px; display: flex; min-height: 44px; align-items: center; gap: 10px;
    border-radius: 999px; background: rgba(255, 255, 255, 0.16); padding: 0 6px 0 16px; color: rgba(255, 255, 255, 0.85);
}
.kz-busca input { min-width: 0; flex: 1; border: 0; background: transparent; padding: 0; color: #fff; font-size: 16px; outline: none; box-shadow: none; }
.kz-busca input::placeholder { color: rgba(255, 255, 255, 0.75); }
.kz-busca-limpar { min-width: 40px; min-height: 40px; }

.kz-chips { display: flex; gap: 8px; overflow-x: auto; padding: 0 4px 2px; scrollbar-width: none; }
.kz-chips::-webkit-scrollbar { display: none; }
.kz-chip {
    display: inline-flex; flex-shrink: 0; min-height: 36px; align-items: center; gap: 6px; border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.35); padding: 0 14px; font-size: 14px; font-weight: 600; color: #fff;
}
.kz-chip-ativo { background: #fff; color: var(--kz-verde); border-color: #fff; }
.kz-chip-ativo.kz-chip-kazakora { background: #f26a1c; color: #fff; border-color: #f26a1c; }
.kz-chip-ativo.kz-chip-ferrakora { background: #2b2a86; color: #a7f36b; border-color: #2b2a86; }
.kz-chip-num { min-width: 20px; border-radius: 999px; background: var(--kz-verde-claro); padding: 0 6px; font-size: 12px; line-height: 20px; color: #fff; text-align: center; }

.kz-lista { flex: 1; overflow-y: auto; -webkit-overflow-scrolling: touch; padding-bottom: env(safe-area-inset-bottom); overscroll-behavior: contain; }
.kz-vazio { padding: 48px 24px; text-align: center; color: var(--kz-cinza); }
.kz-item {
    display: flex; width: 100%; min-height: 72px; align-items: center; gap: 12px; text-align: left;
    padding: 8px max(env(safe-area-inset-right), 14px) 8px max(env(safe-area-inset-left), 14px);
}
.kz-item:active { background: rgba(11, 20, 26, 0.06); }
.kz-avatar {
    display: inline-flex; height: 50px; width: 50px; flex-shrink: 0; align-items: center; justify-content: center;
    border-radius: 999px; font-size: 17px; font-weight: 600; color: #fff;
}
.kz-avatar-pequeno { height: 40px; width: 40px; font-size: 15px; }
.kz-item-corpo { display: flex; min-width: 0; flex: 1; flex-direction: column; border-bottom: 1px solid var(--kz-borda); padding: 6px 0 10px; }
.kz-item-linha { display: flex; min-width: 0; align-items: center; gap: 6px; }
.kz-item-nome { min-width: 0; flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 16.5px; font-weight: 500; }
.kz-item-hora { flex-shrink: 0; font-size: 12px; color: var(--kz-cinza); }
.kz-item-hora-nova { color: var(--kz-verde-claro); font-weight: 600; }
.kz-item-previa { min-width: 0; flex: 1; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 14px; color: var(--kz-cinza); }
.kz-item-selos { display: inline-flex; flex-shrink: 0; align-items: center; gap: 6px; }
.kz-nao-lidas { min-width: 22px; border-radius: 999px; background: var(--kz-verde-claro); padding: 0 6px; font-size: 12px; font-weight: 700; line-height: 22px; color: #fff; text-align: center; }

/* Marca da conversa: bem visível na lista e no topo */
.kz-marca { flex-shrink: 0; border-radius: 6px; padding: 1px 7px; font-size: 11.5px; font-weight: 800; letter-spacing: 0.01em; line-height: 18px; }
.kz-marca-kazakora { background: #f26a1c; color: #fff; }
.kz-marca-ferrakora { background: #2b2a86; color: #a7f36b; }
.kz-marca-topo { box-shadow: 0 0 0 1px rgba(255, 255, 255, 0.5); }

.kz-cartao {
    margin: 10px 12px 2px; display: flex; gap: 12px; border-radius: 14px; border: 1px solid var(--kz-borda);
    background: var(--kz-fundo); padding: 12px; box-shadow: 0 1px 3px rgba(11, 20, 26, 0.08);
}
.kz-cartao-icone { height: 44px; width: 44px; flex-shrink: 0; border-radius: 11px; }
.kz-cartao-simbolo { display: inline-flex; height: 44px; width: 44px; flex-shrink: 0; align-items: center; justify-content: center; border-radius: 999px; background: #e7f8f1; color: var(--kz-verde); font-size: 18px; }
.kz-cartao-titulo { font-weight: 600; }
.kz-cartao-texto { font-size: 13.5px; color: var(--kz-cinza); }
.kz-aviso-linha { margin: 8px 16px 0; font-size: 13px; color: var(--kz-cinza); }

.kz-btn-primario { min-height: 44px; border-radius: 999px; background: var(--kz-verde); padding: 0 18px; font-size: 15px; font-weight: 600; color: #fff; }
.kz-btn-primario:disabled { opacity: 0.5; }
.kz-btn-secundario { min-height: 44px; border-radius: 999px; border: 1px solid var(--kz-borda); padding: 0 18px; font-size: 15px; font-weight: 600; }
.kz-btn-texto { min-height: 44px; padding: 0 12px; font-size: 15px; font-weight: 600; color: var(--kz-cinza); }

/* Conversa */
.kz-conversa-nome { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: 16.5px; font-weight: 600; line-height: 21px; }
.kz-conversa-sub { display: flex; min-width: 0; align-items: center; gap: 6px; font-size: 12.5px; line-height: 19px; color: rgba(255, 255, 255, 0.85); }
.kz-chave {
    display: inline-flex; min-height: 44px; flex-shrink: 0; align-items: center; gap: 6px; border-radius: 999px;
    border: 1px solid rgba(255, 255, 255, 0.5); padding: 0 12px; font-size: 13px; font-weight: 600; color: #fff;
}
.kz-chave-ligada { background: #fff; color: var(--kz-verde); }
.kz-chave:disabled { opacity: 0.6; }

.kz-parede { position: relative; min-height: 0; flex: 1; background-color: var(--kz-parede); }
.kz-parede::before {
    content: ''; position: absolute; inset: 0; pointer-events: none;
    background-image: url('./assets/wallpaper.svg'); background-size: 412px; opacity: 0.06;
}
:global(.dark) .kz-parede::before { filter: invert(1); }
.kz-mensagens {
    position: relative; height: 100%; overflow-y: auto; -webkit-overflow-scrolling: touch; overscroll-behavior: contain;
    padding: 6px max(env(safe-area-inset-right), 10px) 10px max(env(safe-area-inset-left), 10px);
}
.kz-sistema { border-radius: 8px; background: var(--kz-fundo); padding: 5px 12px; font-size: 12.5px; color: var(--kz-cinza); box-shadow: var(--kz-sombra); }
.kz-sistema-botao { min-height: 40px; }
.kz-balao { position: relative; border-radius: 9px; padding: 6px 8px 8px 9px; font-size: 15.5px; line-height: 21px; box-shadow: var(--kz-sombra); overflow-wrap: anywhere; }
.kz-balao-entra { background: var(--kz-entra); }
.kz-balao-sai { background: var(--kz-sai); }
.kz-remetente { margin-bottom: 2px; font-size: 13px; font-weight: 600; }
.kz-verde { color: var(--kz-verde); }
:global(.dark) .kz-verde { color: #21c063; }
.kz-roxo { color: #7f66ff; }
.kz-cinza { color: var(--kz-cinza); }
.kz-texto { white-space: pre-wrap; }
.kz-texto :deep(.wa-link) { color: #027eb5; }
.kz-rodape-modelo { display: block; margin-top: 4px; font-size: 13px; color: var(--kz-cinza); }
.kz-botao-modelo { display: flex; min-height: 40px; align-items: center; justify-content: center; border-radius: 9px; font-size: 14.5px; color: #027eb5; box-shadow: var(--kz-sombra); }
.kz-hora { position: absolute; bottom: 3px; right: 8px; display: inline-flex; align-items: center; gap: 4px; font-size: 11px; color: var(--kz-cinza); white-space: nowrap; }
.kz-reacao { position: absolute; bottom: -18px; border-radius: 999px; background: var(--kz-entra); padding: 0 5px; font-size: 14px; box-shadow: var(--kz-sombra); }
.kz-doc { margin-bottom: 4px; display: flex; min-height: 52px; align-items: center; gap: 10px; border-radius: 8px; background: rgba(11, 20, 26, 0.05); padding: 8px 12px; font-size: 14px; }
.kz-descer {
    position: absolute; bottom: 12px; right: 14px; display: flex; height: 44px; width: 44px; align-items: center; justify-content: center;
    border-radius: 999px; background: var(--kz-fundo); color: var(--kz-cinza); box-shadow: 0 1px 4px rgba(11, 20, 26, 0.25);
}

.kz-rodape {
    flex-shrink: 0; background: var(--kz-parede);
    padding: 4px max(env(safe-area-inset-right), 6px) max(env(safe-area-inset-bottom), 6px) max(env(safe-area-inset-left), 6px);
}
/* Teclado aberto no iPhone: a faixa do "home" some, não precisa da folga de baixo. */
.kz-teclado .kz-rodape { padding-bottom: 6px; }
.kz-composer { display: flex; align-items: flex-end; gap: 6px; }
.kz-caixa-texto { display: flex; min-width: 0; min-height: 48px; flex: 1; align-items: flex-end; border-radius: 24px; background: var(--kz-campo); padding: 2px 4px 2px 16px; box-shadow: var(--kz-sombra); }
.kz-caixa-texto textarea {
    min-width: 0; flex: 1; resize: none; border: 0; background: transparent; padding: 12px 0; color: var(--kz-texto);
    font-size: 16px; line-height: 22px; max-height: 132px; outline: none; box-shadow: none;
}
.kz-btn-redondo { display: inline-flex; height: 48px; width: 48px; flex-shrink: 0; align-items: center; justify-content: center; border-radius: 999px; font-size: 19px; color: #fff; }
.kz-btn-enviar { background: var(--kz-verde); }
.kz-btn-enviar:disabled { opacity: 0.6; }
.kz-btn-perigo { background: #ea0038; }
.kz-gravando { display: flex; min-height: 48px; flex: 1; align-items: center; gap: 10px; border-radius: 24px; background: var(--kz-campo); padding: 0 16px; font-size: 15px; }
.kz-ponto { height: 10px; width: 10px; border-radius: 999px; background: #ea0038; animation: kz-pisca 1s infinite; }
@keyframes kz-pisca { 50% { opacity: 0.2; } }
.kz-erro { margin-bottom: 6px; display: flex; align-items: center; gap: 6px; border-radius: 10px; background: #fde8ec; padding: 4px 4px 4px 12px; font-size: 13.5px; color: #8a0021; }
.kz-bloqueio { margin-bottom: 6px; display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 8px; border-radius: 10px; background: var(--kz-fundo); padding: 10px 12px; text-align: center; font-size: 13.5px; color: var(--kz-cinza); }
.kz-anexo { margin-bottom: 6px; display: flex; align-items: center; gap: 10px; border-radius: 12px; background: var(--kz-fundo); padding: 6px 6px 6px 10px; }

/* Folhas de baixo (menu, instalar, modelos) */
.kz-fundo { position: fixed; inset: 0; z-index: 60; display: flex; align-items: flex-end; background: rgba(11, 20, 26, 0.45); }
.kz-folha {
    width: 100%; max-height: 85%; display: flex; flex-direction: column; border-radius: 18px 18px 0 0; background: var(--kz-fundo);
    padding: 8px max(env(safe-area-inset-right), 18px) max(env(safe-area-inset-bottom), 18px) max(env(safe-area-inset-left), 18px);
}
.kz-folha-alta { height: 85%; }
.kz-folha-alca { margin: 0 auto 10px; height: 4px; width: 40px; flex-shrink: 0; border-radius: 999px; background: var(--kz-borda); }
.kz-folha-titulo { font-size: 17px; font-weight: 700; }
.kz-folha-texto { margin-top: 4px; font-size: 14px; color: var(--kz-cinza); }
.kz-folha-item { display: flex; min-height: 48px; width: 100%; align-items: center; gap: 14px; font-size: 15.5px; text-align: left; }
.kz-folha-item i { width: 22px; text-align: center; color: var(--kz-cinza); }
.kz-passos { margin: 10px 0 6px; list-style: decimal; padding-left: 22px; font-size: 15px; line-height: 1.6; }
.kz-modelo { display: flex; min-height: 56px; width: 100%; flex-direction: column; gap: 2px; border-bottom: 1px solid var(--kz-borda); padding: 10px 0; text-align: left; }
.kz-modelo:disabled { opacity: 0.5; }
.kz-modelo-previa { white-space: pre-wrap; border-radius: 10px; background: var(--kz-sai); padding: 10px 12px; font-size: 14.5px; }
.kz-rotulo { display: flex; flex-direction: column; gap: 4px; font-size: 13.5px; color: var(--kz-cinza); }
.kz-entrada { min-height: 44px; border-radius: 10px; border: 1px solid var(--kz-borda); background: var(--kz-campo); padding: 0 12px; font-size: 16px; color: var(--kz-texto); }
</style>
