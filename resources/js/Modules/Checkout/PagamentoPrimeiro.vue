<script setup>
// Checkout "pagamento primeiro" (V2 experimental, pedido do Lira 15/12/2026):
// "já selecionar como vai pagar, dá sensação de checkout rápido". Uma tela:
// resumo + Pix ou Cartão + "Leve junto" + cupom. Pix pede só CPF e e-mail;
// cartão é o formulário do Mercado Pago (número, nome, validade, CVV, CPF do
// titular, parcelas) + e-mail. Pagou → "Seus dados e entrega" (2º e último passo).
//
// Preço sempre do servidor (CheckoutController::storePagamentoPrimeiro →
// processarPagamento, o mesmo do checkout atual); a tela só mostra. Sem CEP:
// o preço é o da página do produto, frete grátis (sem Entrega Expressa na V2).
import { centavos } from '@/Shared/centavos';
import { novoEventId, rastrearAddPaymentInfo, rastrearAddToCart, rastrearPurchase } from '@/Shared/pixelMeta';
import { rastrearCompraGoogle } from '@/Shared/tagGoogle';
import { variacaoDoItem } from '@/Shared/variacaoDoItem';
import CheckoutLayout from '@/Shared/Layouts/CheckoutLayout.vue';
import PaymentProcessingModal from '@/Shared/Components/PaymentProcessingModal.vue';
import PassosPagamentoPrimeiro from './Partes/PassosPagamentoPrimeiro.vue';
import { loadMercadoPagoSdk, mensagemDoMotivoCartao, mensagemErroCartao, motivoDoErroCartao, motivoNaTelaDoCartao } from '@/Shared/useMercadoPagoSdk';
import { isValidEmail, maskCpf } from '@/Shared/useMasks';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, onUnmounted, reactive, ref, watch } from 'vue';

const props = defineProps({
    items: { type: Array, default: () => [] },
    avaliacaoItens: { type: Object, default: null },
    subtotal: { type: Number, default: 0 },
    productsDiscount: { type: Number, default: 0 },
    couponCode: { type: String, default: null },
    discountAmount: { type: Number, default: 0 },
    couponPixDepois: { type: Boolean, default: false },
    pixDiscountPercentage: { type: Number, default: 0 },
    descontoPlataforma: { type: Number, default: 0 },
    livrosBrinde: { type: [Object, Array], default: null },
    leveDoisOferta: { type: Object, default: null },
    orderBump: { type: Object, default: null },
    customer: { type: Object, default: null },
    mercadoPagoPublicKey: { type: String, default: null },
    cupomFaixa: { type: Object, default: null },
    metaInitiateCheckout: { type: Object, default: null },
    checkoutAtualUrl: { type: String, default: '/finalizacao?dados_primeiro=1' },
    // Depois do POST: pedido criado (QR do Pix ou cartão aprovado, esperando a confirmação).
    order: { type: Object, default: null },
    methodType: { type: String, default: null },
    mercadoPagoPix: { type: Object, default: null },
    mercadoPagoCardConfirmed: { type: Boolean, default: false },
});

const page = usePage();
const serverErrors = computed(() => page.props.errors ?? {});
const formatPrice = (valor) => new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(Number(valor) || 0);
const round2 = centavos;
const xsrf = () => decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/) ?? [])[1] ?? '');
const pixPercentualTexto = computed(() => Number(Number(props.pixDiscountPercentage).toFixed(2)).toLocaleString('pt-BR'));

// ---------- Dados mínimos ----------
const logado = computed(() => !!props.customer);
const cpfDoCadastroValido = computed(() => String(props.customer?.cpf ?? '').replace(/\D/g, '').length === 11);
const pessoa = reactive({
    email: props.customer?.email ?? page.props.old?.email ?? '',
    cpf: '',
});
const metodo = ref(props.methodType === 'card' ? 'card' : 'pix');
const pedeCpfNoPix = computed(() => !logado.value || !cpfDoCadastroValido.value);
const pedeEmail = computed(() => !logado.value);

// ---------- Valores (mesma conta do servidor; quem decide é ele) ----------
const subtotal = computed(() => Number(props.subtotal) || 0);
const descontoPlataforma = computed(() => Number(props.descontoPlataforma) || 0);
const cupomAplicado = ref(props.couponCode);
const descontoCupom = ref(Number(props.discountAmount) || 0);
const pixDepoisDoCupom = ref(!!props.couponPixDepois);
watch(() => [props.couponCode, props.discountAmount, props.couponPixDepois], ([codigo, valor, pixDepois]) => {
    cupomAplicado.value = codigo;
    descontoCupom.value = Number(valor) || 0;
    pixDepoisDoCupom.value = !!pixDepois;
});

// "Leve junto" (order bump, PR #1959): só id e quantidade vão ao servidor, mais o total visto.
const leveJuntoOferta = computed(() => props.orderBump ?? null);
const leveJuntoMarcado = ref(false);
const leveJuntoQuantidade = ref(1);
const leveJuntoOpcao = computed(() => leveJuntoOferta.value?.opcoes?.find((o) => o.quantidade === leveJuntoQuantidade.value) ?? leveJuntoOferta.value?.opcoes?.[0] ?? null);
const valorLeveJunto = computed(() => (leveJuntoMarcado.value && leveJuntoOpcao.value && !props.order ? Number(leveJuntoOpcao.value.total) || 0 : 0));
const rastrearLeveJunto = () => {
    const opcao = leveJuntoOpcao.value;
    if (leveJuntoMarcado.value && opcao) rastrearAddToCart({ id: leveJuntoOferta.value.produto_id, preco: opcao.unitario, quantidade: opcao.quantidade }, novoEventId());
};
const alternarLeveJunto = () => { leveJuntoMarcado.value = !leveJuntoMarcado.value; rastrearLeveJunto(); };
const escolherQuantidadeLeveJunto = (quantidade) => {
    if (leveJuntoQuantidade.value === quantidade && leveJuntoMarcado.value) return;
    leveJuntoQuantidade.value = quantidade;
    leveJuntoMarcado.value = true;
    rastrearLeveJunto();
};

// Pix: % sobre os produtos ANTES do cupom, sem passar do que sobrou (DescontoPix::descontoSobreCupom).
const descontoPixCalculado = computed(() => {
    if (pixDepoisDoCupom.value) {
        const sobra = round2(Math.max(0, subtotal.value - descontoPlataforma.value - descontoCupom.value));
        return Math.min(round2(sobra * props.pixDiscountPercentage / 100), sobra);
    }
    const base = Math.max(0, subtotal.value - descontoPlataforma.value);
    return Math.min(round2(base * props.pixDiscountPercentage / 100), round2(Math.max(0, base - descontoCupom.value)));
});
const descontoPix = computed(() => (metodo.value === 'pix' && props.pixDiscountPercentage > 0 ? descontoPixCalculado.value : 0));
const totalCartao = computed(() => round2(subtotal.value - descontoCupom.value - descontoPlataforma.value + valorLeveJunto.value));
const totalNoPix = computed(() => round2(totalCartao.value - (props.pixDiscountPercentage > 0 ? descontoPixCalculado.value : 0)));
const totalAPagar = computed(() => (props.order ? Number(props.order.total) : (metodo.value === 'pix' ? totalNoPix.value : totalCartao.value)));

// ---------- Cupom ----------
const cupom = ref('');
const cupomCarregando = ref(false);
const cupomErro = ref(page.props.errors?.code ?? null);
watch(() => page.props.errors?.code, (mensagem) => { if (mensagem) cupomErro.value = mensagem; });
const chamarCupom = (method, body) => fetch('/finalizacao/cupom', {
    method,
    credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
    body: body ? JSON.stringify(body) : undefined,
});
const aplicarCupom = async (codigoDado = null) => {
    if (cupomCarregando.value || cupomAplicado.value) return;
    const codigo = String(codigoDado ?? cupom.value).replace(/\s+/g, '').toUpperCase();
    if (!codigo) { cupomErro.value = 'Digite o código do cupom.'; return; }
    cupomCarregando.value = true;
    cupomErro.value = null;
    try {
        const resposta = await chamarCupom('POST', { code: codigo });
        const dados = await resposta.json().catch(() => ({}));
        if (!resposta.ok) {
            cupomErro.value = dados.errors?.code?.[0] ?? dados.message ?? 'Não foi possível aplicar o cupom agora.';
            return;
        }
        cupomAplicado.value = dados.code;
        descontoCupom.value = Number(dados.discount_amount) || 0;
        pixDepoisDoCupom.value = !!dados.pix_depois_do_cupom;
        cupom.value = '';
    } catch {
        cupomErro.value = 'Sem conexão. Tente de novo.';
    } finally {
        cupomCarregando.value = false;
    }
};
const tirarCupom = async () => {
    if (cupomCarregando.value || props.order) return;
    cupomCarregando.value = true;
    try {
        await chamarCupom('DELETE');
        cupomAplicado.value = null;
        descontoCupom.value = 0;
        pixDepoisDoCupom.value = false;
    } finally {
        cupomCarregando.value = false;
    }
};

// ---------- Lead (carrinho abandonado): e-mail e CPF gravados assim que digitados ----------
let esperaLead = null;
let ultimoLead = '';
const gravarLead = (campo) => {
    clearTimeout(esperaLead);
    esperaLead = setTimeout(() => {
        const campos = { email: pessoa.email, cpf: pessoa.cpf };
        const assinatura = JSON.stringify(campos);
        if (assinatura === ultimoLead || !Object.values(campos).some((v) => String(v ?? '').trim())) return;
        ultimoLead = assinatura;
        try {
            fetch('/finalizacao/lead-campo', {
                method: 'POST',
                credentials: 'same-origin',
                keepalive: true,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
                body: JSON.stringify({ ...campos, campo }),
            }).catch(() => {});
        } catch {
            // nunca atrapalha o pagamento
        }
    }, 800);
};
if (!props.order) {
    watch(() => pessoa.email, () => gravarLead('email'));
    watch(() => pessoa.cpf, () => gravarLead('cpf'));
}

// ---------- Cartão: Card Payment Brick do Mercado Pago (o número nunca passa pelo nosso servidor) ----------
let brick = null;
let brickTimer = null;
const brickPronto = ref(false);
const brickErro = ref(null);
let brickErroBruto = null;
const EMAIL_BRICK_NEUTRO = 'pagador@kazakora.com';
const emailDoBrick = () => (isValidEmail(String(pessoa.email ?? '').trim()) ? String(pessoa.email).trim() : EMAIL_BRICK_NEUTRO);
const desmontarBrick = () => { brick?.unmount(); brick = null; brickPronto.value = false; };
const montarBrick = async () => {
    desmontarBrick();
    brickErro.value = null;
    brickErroBruto = null;
    if (!props.mercadoPagoPublicKey || totalCartao.value <= 0) return;
    try {
        const MercadoPago = await loadMercadoPagoSdk();
        const mp = new MercadoPago(props.mercadoPagoPublicKey, { locale: 'pt-BR' });
        await nextTick();
        brick = await mp.bricks().create('cardPayment', 'cartao-brick-pp', {
            // Com payer.email o Brick não mostra o e-mail dele: o nosso campo fica em cima.
            // O CPF do titular é o do próprio Brick (vai para o pedido e o Mercado Pago).
            initialization: { amount: totalCartao.value, payer: { email: emailDoBrick() } },
            customization: {
                visual: { hidePaymentButton: true, hideFormTitle: true, style: { theme: 'default' } },
                paymentMethods: { minInstallments: 1, maxInstallments: 12, types: { excluded: ['debit_card', 'prepaid_card'] } },
            },
            callbacks: {
                onReady: () => { brickPronto.value = true; },
                onBinChange: () => { brickErro.value = null; brickErroBruto = null; },
                onError: (error) => { brickErroBruto = error; brickErro.value = mensagemErroCartao(error); },
                onSubmit: () => Promise.resolve(),
            },
        });
    } catch (error) {
        brickErroBruto = error ?? 'nao_carregou';
        brickErro.value = mensagemErroCartao(error);
    }
};
watch([metodo, totalCartao], ([novo], [antes]) => {
    clearTimeout(brickTimer);
    if (novo !== 'card' || props.order) { desmontarBrick(); return; }
    if (antes === 'card' && brick && brickPronto.value && typeof brick.update === 'function') {
        brickTimer = setTimeout(() => {
            try { if (brick?.update({ amount: totalCartao.value }) === false) montarBrick(); } catch { montarBrick(); }
        }, 400);
        return;
    }
    brickTimer = setTimeout(montarBrick, 300);
});

// Device ID do Mercado Pago (antifraude): o security.js gera window.MP_DEVICE_SESSION_ID.
onMounted(() => {
    if (typeof window === 'undefined' || window.MP_DEVICE_SESSION_ID || document.getElementById('mp-security-js')) return;
    const script = document.createElement('script');
    script.id = 'mp-security-js';
    script.src = 'https://www.mercadopago.com/v2/security.js';
    script.setAttribute('view', 'checkout');
    script.async = true;
    document.head.appendChild(script);
});

// AddPaymentInfo da Meta: uma vez por forma de pagamento nesta tela.
const pagamentosRastreados = new Set();
const rastrearPagamento = (forma) => {
    if (props.order || pagamentosRastreados.has(forma)) return;
    pagamentosRastreados.add(forma);
    rastrearAddPaymentInfo({ metodo: forma, valor: totalAPagar.value, ids: props.items.map((i) => i.product_id ?? i.product?.id ?? i.id) });
};
watch(metodo, (novo) => rastrearPagamento(novo));

// ---------- Pagar ----------
const erros = ref({});
const erroGeral = ref(null);
const processando = ref(false);
const tentouAqui = ref(false);
const erro = (campo) => erros.value[campo]?.[0] ?? erros.value[campo] ?? (tentouAqui.value ? null : serverErrors.value[campo]) ?? null;
const ESPERAS_DA_REPETICAO = [2000, 4000, 6000, 10000, 15000, 20000];
const reenvio = ref(null);
const novaTentativa = () => (window.crypto?.randomUUID?.() ?? `${Date.now()}-${Math.random().toString(36).slice(2)}`);

const errosLocais = () => {
    const lista = {};
    if (pedeEmail.value && !isValidEmail(String(pessoa.email ?? '').trim())) lista.email = 'Digite um e-mail válido para receber o comprovante.';
    if (metodo.value === 'pix' && pedeCpfNoPix.value && String(pessoa.cpf).replace(/\D/g, '').length !== 11) lista.cpf = 'Digite seu CPF com 11 números.';
    return lista;
};

const avisarFalha = (status, tentativas) => {
    try {
        fetch('/finalizacao/pagamento-falhou', {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-XSRF-TOKEN': xsrf() },
            body: JSON.stringify({ status, tentativas, metodo: metodo.value, etapa: 'pagamento_v2' }),
        }).catch(() => {});
    } catch {
        // aviso é bônus
    }
};

const enviarPagamento = (pagamento, n) => {
    let repetir = null;
    const agendar = (status) => {
        repetir = status;
        if (status === 419 || n >= ESPERAS_DA_REPETICAO.length) {
            reenvio.value = null;
            processando.value = false;
            erroGeral.value = status === 419
                ? 'Sua sessão expirou. Atualize a página e toque em pagar de novo.'
                : `Não conseguimos falar com o banco agora e você não foi cobrado. Toque em pagar para tentar de novo${metodo.value === 'pix' ? '' : ' ou pague no Pix'}.`;
            if (status !== 419) avisarFalha(status, n);
            return;
        }
        reenvio.value = { n: n + 1, total: ESPERAS_DA_REPETICAO.length };
        setTimeout(() => enviarPagamento(pagamento, n + 1), ESPERAS_DA_REPETICAO[n]);
    };

    router.post('/finalizacao/v2/pagamento', pagamento, {
        preserveScroll: true,
        preserveState: true,
        onSuccess: () => { reenvio.value = null; },
        onError: (e) => {
            reenvio.value = null;
            erros.value = e;
            erroGeral.value = e.payment ?? e.cart ?? e.code ?? e.email ?? e.cpf ?? e.mp_card_installments ?? e.mp_card_token ?? 'Não foi possível concluir. Confira os dados.';
        },
        onHttpException: (resposta) => { agendar(resposta?.status ?? 0); return false; },
        onNetworkError: () => { agendar(0); return false; },
        onFinish: () => { if (repetir === null) processando.value = false; },
    });
};

const pagar = async () => {
    if (processando.value || props.order) return;
    rastrearPagamento(metodo.value);
    tentouAqui.value = true;
    erroGeral.value = null;
    erros.value = errosLocais();
    if (Object.keys(erros.value).length) {
        erroGeral.value = 'Confira os campos destacados.';
        return;
    }
    processando.value = true;

    const pagamento = {
        payment_method: metodo.value,
        split: false,
        terms_accepted: true,
        email: pedeEmail.value ? String(pessoa.email).trim() : null,
        cpf: metodo.value === 'pix' && pedeCpfNoPix.value ? pessoa.cpf : null,
        mp_device_id: window.MP_DEVICE_SESSION_ID ?? null,
    };
    if (valorLeveJunto.value > 0) {
        Object.assign(pagamento, {
            leve_junto: leveJuntoOferta.value.id,
            leve_junto_quantidade: leveJuntoOpcao.value.quantidade,
            leve_junto_total: leveJuntoOpcao.value.total,
        });
    }

    if (metodo.value === 'card') {
        const falhaNoCartao = (motivo) => {
            erroGeral.value = mensagemDoMotivoCartao(motivo, props.pixDiscountPercentage > 0 ? `pague no Pix com ${pixPercentualTexto.value}% de desconto` : 'pague no Pix');
            brickErro.value = erroGeral.value;
            processando.value = false;
            document.getElementById('cartao-brick-pp')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        };
        if (!brick || !brickPronto.value || typeof brick.getFormData !== 'function') { falhaNoCartao('nao_carregou'); return; }

        let dados = null;
        let erroDoBrick = null;
        try {
            dados = await Promise.race([
                brick.getFormData(),
                new Promise((_, rejeitar) => { setTimeout(() => rejeitar(new Error('sem_token: tempo esgotado')), 20000); }),
            ]);
        } catch (error) {
            erroDoBrick = error ?? null;
        }
        if (!dados?.token) {
            falhaNoCartao(motivoDoErroCartao(erroDoBrick) ?? motivoDoErroCartao(brickErroBruto) ?? motivoNaTelaDoCartao(document.getElementById('cartao-brick-pp')) ?? (erroDoBrick ? 'outro' : 'sem_token'));
            return;
        }
        if (!Number(dados.installments)) { falhaNoCartao('parcelas'); return; }

        // Nome impresso no cartão, para já vir preenchido no passo 2 (quando o Brick entrega).
        let nomeCartao = null;
        try {
            const extra = typeof brick.getAdditionalData === 'function' ? await brick.getAdditionalData() : null;
            nomeCartao = extra?.cardholderName ?? extra?.cardholder_name ?? null;
        } catch {
            nomeCartao = null;
        }

        Object.assign(pagamento, {
            mp_card_token: dados.token,
            mp_card_installments: dados.installments,
            mp_payment_method_id: dados.payment_method_id,
            mp_issuer_id: dados.issuer_id ?? null,
            // CPF do titular digitado no formulário do Mercado Pago: não pedimos de novo.
            cpf: pedeCpfNoPix.value ? (dados.payer?.identification?.number ?? null) : null,
            nome_cartao: nomeCartao,
        });
    }

    enviarPagamento({ ...pagamento, tentativa: novaTentativa() }, 0);
};

// ---------- Depois do pedido criado: QR do Pix / cartão esperando a confirmação ----------
const estado = ref('idle');
const motivoFalha = ref(null);
const pixImagem = ref(null);
const pixCodigo = ref(null);
const pixSegundos = ref(null);
let pollTimer = null;
let pixTimer = null;
let pollInicio = null;
const pararTimers = () => { clearInterval(pollTimer); clearInterval(pixTimer); pollTimer = null; pixTimer = null; };
onUnmounted(() => { pararTimers(); clearTimeout(brickTimer); desmontarBrick(); clearTimeout(esperaLead); });

const acompanhar = (orderId) => {
    pollInicio = Date.now();
    const consultar = async () => {
        try {
            const resposta = await fetch(`/finalizacao/${orderId}/status`, { headers: { Accept: 'application/json' } });
            const dados = await resposta.json();
            if (dados.status === 'paid') {
                pararTimers();
                rastrearPurchase(dados.meta_purchase);
                rastrearCompraGoogle(dados.google_compra);
                // Pago: vai direto para "Seus dados e entrega".
                router.visit(dados.redirect ?? `/finalizacao/v2/${orderId}/dados`);
                return;
            }
            if (dados.status === 'pending') {
                pararTimers();
                motivoFalha.value = estado.value === 'awaiting_pix'
                    ? 'Não foi possível confirmar esse pagamento Pix.'
                    : 'O pagamento não foi aprovado. Tente outro cartão ou pague com Pix.';
                estado.value = 'failed';
                return;
            }
        } catch {
            // rede instável: continua tentando
        }
        if (estado.value === 'processing' && Date.now() - pollInicio > 60000) estado.value = 'timeout';
    };
    consultar();
    pollTimer = setInterval(consultar, 4000);
};

watch(() => props.mercadoPagoPix, (pix) => {
    if (!pix || !props.order) return;
    pararTimers();
    pixImagem.value = pix.qrCodeBase64 ? `data:image/png;base64,${pix.qrCodeBase64}` : null;
    pixCodigo.value = pix.qrCode ?? null;
    estado.value = 'awaiting_pix';
    if (pix.expiresAt) {
        const expira = new Date(pix.expiresAt).getTime();
        const tick = () => {
            pixSegundos.value = Math.max(0, Math.round((expira - Date.now()) / 1000));
            if (pixSegundos.value === 0 && estado.value === 'awaiting_pix') {
                pararTimers();
                motivoFalha.value = 'O tempo para pagar esse Pix acabou.';
                estado.value = 'failed';
            }
        };
        tick();
        pixTimer = setInterval(tick, 1000);
    }
    acompanhar(props.order.id);
}, { immediate: true });

watch(() => props.mercadoPagoCardConfirmed, (confirmado) => {
    if (!confirmado || !props.order) return;
    pararTimers();
    estado.value = 'processing';
    acompanhar(props.order.id);
}, { immediate: true });

// Cartão recusado ou Pix vencido: volta para a mesma tela (dá para trocar para o Pix).
const tentarDeNovo = () => router.visit('/finalizacao/v2');

// ---------- Visual ----------
const resumoAberto = ref(false);
const fotoDoItem = (item) => {
    const imagens = item.product?.images ?? [];
    const principal = imagens.find((imagem) => imagem.is_primary) ?? imagens[0];
    return principal?.thumb_url ?? principal?.url ?? null;
};
const totalItens = computed(() => props.items.reduce((soma, item) => soma + item.quantity, 0));
const inputClass = 'mt-1 w-full rounded-full border border-transparent bg-[#F1F2F4] px-5 py-3 text-[15px] text-slate-900 outline-none transition placeholder:text-slate-400 focus:border-slate-300 focus:bg-white focus:ring-2 focus:ring-emerald-100';
const inputErroClass = 'border-red-500 bg-red-50 ring-1 ring-red-200';
const caixaClass = 'rounded-[24px] bg-white p-5 shadow-[0_4px_24px_rgba(15,23,42,0.07)] md:p-7';
</script>

<template>
    <Head title="Pagamento" />

    <CheckoutLayout :sem-relogio="!!order">
        <PassosPagamentoPrimeiro :passo="1" />

        <!-- Celular: resumo recolhido com o total; abre ao tocar. -->
        <button type="button" class="flex w-full items-center justify-between gap-3 border-y border-slate-200 bg-white px-4 py-3 text-left lg:hidden"
            :aria-expanded="resumoAberto" aria-controls="resumo-pp" @click="resumoAberto = !resumoAberto">
            <span class="text-sm font-bold text-slate-900">Resumo ({{ totalItens }}) <span class="font-semibold text-sky-700">{{ resumoAberto ? 'fechar' : 'ver' }}</span></span>
            <span class="flex items-center gap-2 text-right">
                <span>
                    <span class="block text-base font-extrabold text-slate-900">{{ formatPrice(totalAPagar) }}</span>
                    <span v-if="!order && descontoPix > 0" class="block text-[11px] font-semibold text-[#00843f]">no Pix</span>
                </span>
                <i class="fa-solid fa-chevron-down text-xs transition" :class="{ 'rotate-180': resumoAberto }" aria-hidden="true"></i>
            </span>
        </button>

        <div class="mx-auto grid w-full max-w-[1100px] grid-cols-1 gap-5 px-3 py-4 md:px-6 lg:grid-cols-[minmax(0,1fr)_360px] lg:items-start lg:gap-6 lg:py-8">
            <main class="order-2 min-w-0 lg:order-1">
                <section :class="caixaClass" aria-labelledby="titulo-pagamento">
                    <h1 id="titulo-pagamento" class="text-xl font-extrabold text-slate-900">Como você quer pagar?</h1>

                    <div v-if="reenvio" role="status" aria-live="polite" class="mt-4 flex items-start gap-3 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-800">
                        <i class="fa-solid fa-spinner mt-0.5 animate-spin" aria-hidden="true"></i>
                        <div><strong>O sistema do banco está instável.</strong> Tentando de novo sozinho ({{ reenvio.n }} de {{ reenvio.total }}). Não feche a página: você não será cobrado duas vezes.</div>
                    </div>
                    <div v-else-if="erroGeral || serverErrors.payment || serverErrors.cart" role="alert" class="mt-4 flex items-start gap-3 rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">
                        <i class="fa-solid fa-circle-exclamation mt-0.5" aria-hidden="true"></i>
                        <div>
                            {{ erroGeral || serverErrors.payment || serverErrors.cart }}
                            <Link v-if="erro('email') && /conta/.test(erro('email'))" href="/entrar" class="ml-1 font-semibold underline">Entrar na minha conta</Link>
                        </div>
                    </div>

                    <!-- Pix ou Cartão -->
                    <div class="mt-4 grid grid-cols-2 gap-2" role="radiogroup" aria-label="Forma de pagamento">
                        <button type="button" role="radio" :aria-checked="metodo === 'pix'" :disabled="processando || !!order"
                            class="relative rounded-2xl border-2 px-3 py-3 text-left transition focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600"
                            :class="metodo === 'pix' ? 'border-[#00843f] bg-emerald-50/50' : 'border-slate-200 bg-white hover:border-slate-300'"
                            @click="metodo = 'pix'">
                            <span v-if="pixDiscountPercentage > 0" class="absolute -top-2 right-2 rounded-full bg-[#00843f] px-2 py-0.5 text-[11px] font-bold text-white">-{{ pixPercentualTexto }}%</span>
                            <span class="flex items-center gap-2 text-[15px] font-bold text-slate-900"><i class="fa-brands fa-pix text-[#32BCAD]" aria-hidden="true"></i>Pix</span>
                            <span class="mt-0.5 block text-xs text-slate-600">{{ pixDiscountPercentage > 0 ? formatPrice(totalNoPix) : 'aprovação imediata' }}</span>
                        </button>
                        <button type="button" role="radio" :aria-checked="metodo === 'card'" :disabled="processando || !!order"
                            class="rounded-2xl border-2 px-3 py-3 text-left transition focus:outline-none focus-visible:ring-2 focus-visible:ring-emerald-600"
                            :class="metodo === 'card' ? 'border-[#00843f] bg-emerald-50/50' : 'border-slate-200 bg-white hover:border-slate-300'"
                            @click="metodo = 'card'">
                            <span class="flex items-center gap-2 text-[15px] font-bold text-slate-900"><i class="fa-solid fa-credit-card text-slate-700" aria-hidden="true"></i>Cartão</span>
                            <span class="mt-0.5 block text-xs text-slate-600">até 12x</span>
                        </button>
                    </div>

                    <!-- E-mail (comprovante) e, no Pix, o CPF. Logado: nada a digitar. -->
                    <div class="mt-4 space-y-3">
                        <label v-if="pedeEmail" class="block">
                            <span class="ml-4 text-xs font-semibold text-slate-600">E-mail <span class="font-normal text-slate-500">(para enviar o comprovante)</span></span>
                            <input v-model="pessoa.email" type="email" autocomplete="email" inputmode="email" placeholder="seuemail@exemplo.com" :disabled="!!order"
                                :class="[inputClass, erro('email') && inputErroClass]" :aria-invalid="!!erro('email')">
                            <small v-if="erro('email')" class="ml-4 text-xs text-red-600">{{ erro('email') }}</small>
                        </label>
                        <label v-if="metodo === 'pix' && pedeCpfNoPix" class="block">
                            <span class="ml-4 text-xs font-semibold text-slate-600">CPF <span class="font-normal text-slate-500">(exigido pelo Pix e pela nota fiscal)</span></span>
                            <input :value="pessoa.cpf" type="text" inputmode="numeric" autocomplete="off" placeholder="000.000.000-00" :disabled="!!order"
                                :class="[inputClass, erro('cpf') && inputErroClass]" :aria-invalid="!!erro('cpf')"
                                @input="pessoa.cpf = maskCpf($event.target.value)">
                            <small v-if="erro('cpf')" class="ml-4 text-xs text-red-600">{{ erro('cpf') }}</small>
                        </label>
                    </div>

                    <!-- Cartão: formulário do Mercado Pago (número, nome, validade, CVV, CPF do titular, parcelas). -->
                    <div v-show="metodo === 'card'" class="mt-4">
                        <div id="cartao-brick-pp"></div>
                        <p v-if="metodo === 'card' && !brickPronto && !brickErro" class="py-6 text-center text-sm text-slate-500"><i class="fa-solid fa-spinner mr-1 animate-spin" aria-hidden="true"></i>Carregando o formulário do cartão…</p>
                        <p v-if="brickErro" class="mt-2 text-sm text-red-600">{{ brickErro }}</p>
                        <small v-if="erro('cpf') && metodo === 'card'" class="ml-4 text-xs text-red-600">{{ erro('cpf') }}</small>
                    </div>

                    <!-- "Leve junto" (order bump) -->
                    <div v-if="leveJuntoOferta && leveJuntoOpcao && !order" class="mt-5 rounded-2xl border-2 border-dashed p-3"
                        :class="leveJuntoMarcado ? 'border-[#00843f] bg-emerald-50/40' : 'border-[#F27A2A] bg-orange-50/40'" data-testid="leve-junto">
                        <button type="button" :aria-pressed="leveJuntoMarcado" :disabled="processando" class="flex w-full items-start gap-3 text-left" @click="alternarLeveJunto">
                            <span class="mt-0.5 flex h-7 w-7 shrink-0 items-center justify-center rounded-lg border-2"
                                :class="leveJuntoMarcado ? 'border-[#00843f] bg-[#00843f]' : 'border-[#F27A2A] bg-white'" aria-hidden="true">
                                <i v-if="leveJuntoMarcado" class="fa-solid fa-check text-base text-white"></i>
                            </span>
                            <img v-if="leveJuntoOferta.imagem" :src="leveJuntoOferta.imagem" :alt="leveJuntoOferta.titulo" width="56" height="56" loading="lazy"
                                class="h-14 w-14 shrink-0 rounded-xl border border-slate-200 bg-white object-cover">
                            <span class="min-w-0 flex-1">
                                <span class="block text-[15px] font-extrabold leading-tight" :class="leveJuntoMarcado ? 'text-[#00843f]' : 'text-[#c2450c]'">Sim, quero levar junto!</span>
                                <span class="mt-0.5 block text-sm font-semibold leading-snug text-slate-900">{{ leveJuntoOferta.titulo }}</span>
                                <span class="mt-1 flex flex-wrap items-baseline gap-x-2">
                                    <s v-if="leveJuntoOpcao.de" class="text-xs text-slate-500">{{ formatPrice(leveJuntoOpcao.de) }}</s>
                                    <span class="text-lg font-extrabold text-slate-900">{{ formatPrice(leveJuntoOpcao.total) }}</span>
                                </span>
                            </span>
                        </button>
                        <div v-if="leveJuntoOferta.opcoes.length > 1" class="mt-3 grid grid-cols-2 gap-2" role="radiogroup" aria-label="Quantas unidades levar junto">
                            <button v-for="opcao in leveJuntoOferta.opcoes" :key="opcao.quantidade" type="button" role="radio"
                                :aria-checked="leveJuntoMarcado && leveJuntoQuantidade === opcao.quantidade" :disabled="processando"
                                class="rounded-xl border-2 bg-white px-2 py-2 text-center text-sm leading-tight"
                                :class="leveJuntoMarcado && leveJuntoQuantidade === opcao.quantidade ? 'border-[#00843f] font-bold text-[#00843f]' : 'border-slate-200 text-slate-700'"
                                @click="escolherQuantidadeLeveJunto(opcao.quantidade)">
                                <span class="block font-bold">{{ opcao.quantidade === 1 ? '1 unidade' : `${opcao.quantidade} unidades` }}</span>
                                <span class="block text-xs">{{ formatPrice(opcao.total) }}</span>
                            </button>
                        </div>
                    </div>

                    <button type="button" data-testid="pagar" :disabled="processando || !!order || (metodo === 'card' && !brickPronto)"
                        class="mt-5 flex w-full items-center justify-center gap-2 rounded-full bg-[#00843f] px-6 py-4 text-lg font-bold text-white shadow-[0_6px_16px_rgba(0,132,63,0.28)] transition hover:brightness-105 active:translate-y-px disabled:cursor-not-allowed disabled:opacity-60"
                        @click="pagar">
                        <i class="fa-solid" :class="processando ? 'fa-spinner animate-spin' : 'fa-lock'" aria-hidden="true"></i>
                        <template v-if="reenvio">Tentando de novo ({{ reenvio.n }} de {{ reenvio.total }})…</template>
                        <template v-else-if="processando">Processando…</template>
                        <template v-else-if="metodo === 'pix'">Pagar {{ formatPrice(totalNoPix) }} no Pix</template>
                        <template v-else>Pagar {{ formatPrice(totalCartao) }} no cartão</template>
                    </button>
                    <p class="mt-2 text-center text-xs text-slate-600">Depois do pagamento, você informa os dados de entrega (leva menos de 1 minuto).</p>
                    <p class="mt-2 text-center text-[11px] leading-snug text-slate-500">
                        Ao pagar, você concorda com os <Link href="/termos-de-uso" target="_blank" class="font-semibold text-slate-600 hover:underline">Termos de Uso</Link>
                        e a <Link href="/politica-de-privacidade" target="_blank" class="font-semibold text-slate-600 hover:underline">Política de Privacidade</Link>
                        e passa a receber o <Link href="/termos-de-uso#newsletter" target="_blank" class="font-semibold text-slate-600 hover:underline">Caderno KazaKora</Link> por e-mail (sai quando quiser).
                    </p>
                    <p class="mt-4 text-center text-[12px]">
                        <a :href="checkoutAtualUrl" class="text-slate-500 underline decoration-slate-300 underline-offset-2 hover:text-slate-700">Prefere preencher os dados primeiro?</a>
                    </p>
                </section>
            </main>

            <!-- Resumo -->
            <aside id="resumo-pp" class="order-1 lg:sticky lg:top-6 lg:order-2" :class="{ 'hidden lg:block': !resumoAberto }">
                <section :class="caixaClass" aria-labelledby="titulo-resumo">
                    <h2 id="titulo-resumo" class="text-lg font-extrabold text-slate-900">Resumo da compra</h2>
                    <ul class="mt-3 divide-y divide-slate-100">
                        <li v-for="item in items" :key="item.product?.id ?? item.id" class="flex items-center gap-3 py-2.5">
                            <img v-if="fotoDoItem(item)" :src="fotoDoItem(item)" :alt="item.product?.name" width="48" height="48" class="h-12 w-12 shrink-0 rounded-lg border border-slate-200 object-cover">
                            <div class="min-w-0 flex-1">
                                <p class="line-clamp-2 text-sm font-semibold leading-snug text-slate-900">{{ item.product?.name }}</p>
                                <p v-if="variacaoDoItem(item.product)" class="text-xs text-slate-500">{{ variacaoDoItem(item.product) }}</p>
                                <p class="text-xs text-slate-500">Qtd.: {{ item.quantity }}</p>
                            </div>
                            <span class="shrink-0 text-sm font-semibold text-slate-900">{{ formatPrice(item.subtotal) }}</span>
                        </li>
                    </ul>

                    <!-- Cupom -->
                    <form v-if="!order" class="mt-3 flex gap-2" @submit.prevent="aplicarCupom()">
                        <label class="relative min-w-0 flex-1">
                            <span class="sr-only">Cupom de desconto</span>
                            <input :value="cupomAplicado || cupom" type="text" placeholder="Cupom de desconto" autocapitalize="characters" :readonly="!!cupomAplicado"
                                class="w-full rounded-full border px-4 py-2.5 text-sm uppercase outline-none placeholder:normal-case"
                                :class="cupomAplicado ? 'border-2 border-[#00843f] bg-white pr-10 font-semibold' : [cupomErro ? 'border-red-400' : 'border-transparent', 'bg-[#F1F2F4]']"
                                @input="cupom = $event.target.value; cupomErro = null">
                            <button v-if="cupomAplicado" type="button" aria-label="Tirar o cupom" :disabled="cupomCarregando"
                                class="absolute right-2 top-1/2 flex h-7 w-7 -translate-y-1/2 items-center justify-center rounded-full text-slate-500 hover:text-red-600" @click="tirarCupom">
                                <i class="fa-solid" :class="cupomCarregando ? 'fa-spinner animate-spin' : 'fa-xmark'" aria-hidden="true"></i>
                            </button>
                        </label>
                        <button v-if="!cupomAplicado" type="submit" :disabled="cupomCarregando"
                            class="shrink-0 rounded-full bg-[#C2410C] px-4 py-2.5 text-sm font-bold text-white hover:bg-[#9A3412] disabled:opacity-60">
                            {{ cupomCarregando ? 'Aplicando…' : 'Aplicar' }}
                        </button>
                    </form>
                    <p v-if="cupomErro" class="ml-3 mt-1 text-xs text-red-600" aria-live="polite">{{ cupomErro }}</p>
                    <p v-else-if="cupomAplicado && descontoCupom > 0" class="ml-3 mt-1 text-xs font-semibold text-[#00843f]" aria-live="polite">Cupom {{ cupomAplicado }} aplicado: {{ formatPrice(descontoCupom) }} de desconto</p>
                    <p v-if="cupomFaixa && !cupomAplicado && !order" class="ml-3 mt-1 text-[11px] text-slate-500">
                        Use o cupom <button type="button" class="font-mono font-bold text-[#C2410C] underline" @click="aplicarCupom(cupomFaixa.code)">{{ cupomFaixa.code }}</button> e ganhe {{ cupomFaixa.descricao }}.
                    </p>

                    <dl class="mt-4 space-y-1.5 text-sm text-slate-700">
                        <div class="flex justify-between"><dt>Produtos</dt><dd>{{ formatPrice(subtotal) }}</dd></div>
                        <div v-if="descontoPlataforma > 0" class="flex justify-between text-[#00843f]"><dt>Desconto de vários itens</dt><dd>-{{ formatPrice(descontoPlataforma) }}</dd></div>
                        <div v-if="descontoCupom > 0" class="flex justify-between text-[#00843f]"><dt>Cupom {{ cupomAplicado }}</dt><dd>-{{ formatPrice(descontoCupom) }}</dd></div>
                        <div v-if="valorLeveJunto > 0" class="flex justify-between"><dt>Leve junto ({{ leveJuntoOpcao.quantidade }}x)</dt><dd>{{ formatPrice(valorLeveJunto) }}</dd></div>
                        <div v-if="descontoPix > 0 && !order" class="flex justify-between text-[#00843f]"><dt>Desconto Pix ({{ pixPercentualTexto }}%)</dt><dd>-{{ formatPrice(descontoPix) }}</dd></div>
                        <div class="flex justify-between"><dt>Entrega</dt><dd class="font-semibold text-[#00843f]">Grátis</dd></div>
                        <div class="flex justify-between border-t border-slate-100 pt-2 text-base font-extrabold text-slate-900"><dt>Total</dt><dd>{{ formatPrice(totalAPagar) }}</dd></div>
                    </dl>
                    <p v-if="livrosBrinde" class="mt-3 text-xs text-slate-600"><i class="fa-solid fa-gift mr-1 text-[#00843f]" aria-hidden="true"></i>Inclui BRINDE ESPECIAL grátis</p>
                    <p class="mt-3 flex items-center gap-1.5 text-xs text-slate-500"><i class="fa-solid fa-lock text-[#00843f]" aria-hidden="true"></i>Pagamento processado com segurança pelo Mercado Pago</p>
                </section>
            </aside>
        </div>

        <PaymentProcessingModal
            :open="estado !== 'idle'"
            :state="estado"
            :order-total="order ? Number(order.total) : totalAPagar"
            :order-code="order?.external_order_id ?? null"
            :pix-qr-image-url="pixImagem"
            :pix-qr-code="pixCodigo"
            :pix-seconds-left="pixSegundos"
            :failure-message="motivoFalha"
            @retry="tentarDeNovo" />
    </CheckoutLayout>
</template>
