<script setup>
import { novoEventId, rastrearAddToCart } from '@/Shared/pixelMeta';
import { abrirEstoqueSessao, salvarEstoqueSessao } from '@/Shared/estoqueSessao';
// Página de produto v2 (pedido 2026-10-09): mesmo layout da página de
// produto da izeshop que o Lira mandou como referência — faixa amarela,
// galeria + box de compra fixo à direita (60/40), cards brancos arredondados,
// avaliações com barras por estrela e perguntas em sanfona. Só o miolo: topo
// e rodapé continuam os da loja (AppLayout). Ficou de fora o que a KazaKora
// não oferece (desconto no Pix, boleto, sorteio, brindes). A v1
// (ProductDetail.vue) segue no código; o CatalogController escolhe qual mostrar.
import '../../../css/fontes-poppins.css';
import '../../../css/fontes-manrope.css';
import AppLayout from '@/Shared/Layouts/AppLayout.vue';
import Modal from '@/Shared/Modal.vue';
import CarrosselProdutos from '@/Shared/Components/CarrosselProdutos.vue';
import SeloConfianca from '@/Shared/Components/SeloConfianca.vue';
import { COMPANY } from '@/Shared/company';
import { fotoAvaliacaoAmpliada, miniaturaAvaliacao } from '@/Shared/fotoAvaliacao';
import { formatPrice, toggleFavorite } from '@/Shared/productCard';
import { parcelaMaxima } from '@/Shared/parcelas';
import { ehFavorito } from '@/Shared/favoritos';
import { maskCep } from '@/Shared/useCep';
import { Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue';
// Página de brinquedo (pedido do Lira 24/11/2026): kits em cartões, seções coloridas e o "aeee".
import '../../../css/fontes-brinquedo.css';
import '../../../css/pagina-brinquedo.css';
import KitsEscada from './KitsEscada.vue';
import OpcoesEmCartoes from './OpcoesEmCartoes.vue';
import '../../../css/opcoes-cartoes.css';
import KitsBrinquedo from './brinquedo/KitsBrinquedo.vue';
import SecoesBrinquedo from './brinquedo/SecoesBrinquedo.vue';
import SomComemoracao from './brinquedo/SomComemoracao.vue';
import Cubo from './brinquedo/Cubo.vue';
import Icone from './brinquedo/Icone.vue';
import { aplicarKits, composicaoDoKit, kitRecomendado, nomeCurtoDoKit, precoDoKit, semEmoji } from './brinquedo/kits';
import { ligarEntradas, tabelaDeParcelas, vigiarBotaoCompra } from './brinquedo/efeitos';

const props = defineProps({
    product: { type: Object, required: true },
    variations: { type: Array, default: () => [] },
    // Prazo do fornecedor por id do produto/variação (28/11/2026): { min, max, de, ate, chega } ou null.
    prazosFornecedor: { type: Object, default: null },
    // Prévia do produto inativo (só a equipe logada vê, 28/11/2026).
    previa: { type: Boolean, default: false },
    galeria: { type: Array, default: null },
    // Modelos ligados (2026-10-21): anúncios separados do mesmo grupo.
    modelos: { type: Array, default: () => [] },
    reviews: { type: Array, default: () => [] },
    // Total, média e quantidade por estrela de todas as avaliações (a lista
    // vem em partes desde a tarefa 3878, 06/11).
    reviewsResumo: { type: Object, default: null },
    // Fotos dos clientes para o carrossel da seção de avaliações (01/12/2026), cada uma com a avaliação dela.
    fotosAvaliacoes: { type: Array, default: () => [] },
    shippingMethods: { type: Array, default: () => [] },
    isFavorite: { type: Boolean, default: false },
    canReview: { type: Boolean, default: false },
    hasReviewed: { type: Boolean, default: false },
    relatedProducts: { type: Array, default: () => [] },
    relatedFavoriteIds: { type: Array, default: () => [] },
    relatedReviewableIds: { type: Array, default: () => [] },
    relatedReviewedIds: { type: Array, default: () => [] },
    // Entregáveis do admin (pedido 2026-10-20).
    sorteios: { type: Array, default: () => [] },
    livrosDigitais: { type: Array, default: () => [] },
    // Imagem dos tablets do grupo de livros (admin); null = padrão (dor nas costas).
    livrosQuadro: { type: String, default: null },
    // Card de Black Friday padrão (14/11/2026), para o produto sem oferta própria: { tipo, selo, titulo, texto, ate } ou null.
    ofertaPadrao: { type: Object, default: null },
    // Condições e botão de cada quadro, definidos em Promoções (2026-10-21): { airfryer: {condicoes, botao}, pdfs: {...} }.
    quadrosPromocao: { type: Object, default: () => ({}) },
    // Unidades vendidas de verdade, todos os canais (pedido 2026-10-23).
    salesCount: { type: Number, default: 0 },
    // "brinquedo" ou "padrao" (LayoutDaPagina, 24/11/2026).
    layout: { type: String, default: 'padrao' },
    // Conteúdo próprio da página de brinquedo (products.pagina_brinquedo, 25/11/2026) ou null.
    paginaBrinquedo: { type: Object, default: null },
    // Escada de kits entre produtos (26/11/2026, oferta do Compressor 4 em 1): EscadaDeKits::paraKazaKora; null sem escada.
    kits: { type: Object, default: null },
    // Opção já escolhida ao abrir (?opcao=<id>, links antigos das opções do anúncio, 26/11/2026).
    opcaoInicial: { type: Number, default: null },
    // Opções do anúncio em cartões, no formato dos kits do Livro Falante (26/11/2026): CartoesDeOpcoes; null = seletor de sempre.
    cartoesOpcoes: { type: Object, default: null },
    // "Compre 1, o 2º sai por R$ X" (LeveDois, 27/11/2026): { code, precos: { id da opção: X } } ou null.
    leveDois: { type: Object, default: null },
    // Pagamento pelo Mercado Pago (PaymentGateway::active()): só então o selo diz "Compra protegida pelo Mercado Pago".
    mercadoPago: { type: Boolean, default: false },
});
const brinquedo = computed(() => props.layout === 'brinquedo');
// Cartões de opção (pedido do Lira 26/11/2026, Compressor 4 em 1): como o "Escolha seu kit" do livro, no
// lugar do seletor de variação e do bloco de preço; o Pix e as parcelas da opção ficam embaixo dos cartões.
const cartoes = computed(() => (!brinquedo.value && props.variations.length && props.cartoesOpcoes?.itens?.length >= 2 ? props.cartoesOpcoes : null));
// Logo do cabeçalho nas páginas de brinquedo (pedido do Lira 24/11/2026): KoraKids by KazaKora.
const LOGO_KORAKIDS = { href: '/?categoria=brinquedos-e-games#produtos', alt: 'KoraKids by KazaKora', png: '/images/marca/logo-korakids-arco.png?v=1', webp: '/images/marca/logo-korakids-arco.webp?v=1', largura: 335, altura: 144, classe: 'h-[52px] w-auto object-contain lg:h-[72px]' };
// Na página de brinquedo um kit já abre marcado, como na referência (o recomendado).
const kitInicial = () => (props.layout === 'brinquedo' && props.variations.length
    ? kitRecomendado([props.product, ...props.variations])
    : null);

const page = usePage();
const isAuthenticated = computed(() => !!page.props.auth?.user);

const PARCELAS = 12;
// Desconto no Pix: "Desconto Checkout" do produto, em % ou R$ (2026-10-18).
// Só o desconto da forma de pagamento (2% OFF), sem o cupom automático
// (pedido 2026-10-24, revendo o 2% + 3% do mesmo dia).
const DESCONTO_PIX = Number(props.product.checkout_discount_percentage ?? 0) > 0
    ? `${Number(Number(props.product.checkout_discount_percentage).toFixed(2)).toLocaleString('pt-BR')}%`
    : (Number(props.product.checkout_discount_amount ?? 0) > 0
        ? Number(props.product.checkout_discount_amount).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })
        : '');
// Bandeiras do bloco de formas de pagamento (mesmas imagens do rodapé, pedido 2026-10-14).
const BANDEIRAS_FORMAS = ['mastercard', 'visa', 'elo', 'amex', 'hiper', 'boleto', 'pix'];

// Página de brinquedo: frete não é argumento (pedido do Lira 25/11/2026); fica só o selo pequeno.
// FAQ curto (até ~8 perguntas com as do produto): fica prazo, troca e pagamento.
const faqSemFrete = () => FAQ.value.filter(([pergunta]) => !/frete|acompanho/i.test(pergunta));
// Prazo do fornecedor (pedido do Lira 28/11/2026, projetor do AliExpress): com ele, prazo e
// frete do FAQ e o quadro do frete falam a data real, sem "7 dias úteis" nem Entrega Expressa.
const prazoFornecedor = computed(() => props.prazosFornecedor?.[selecionada.value?.id] ?? props.prazosFornecedor?.[props.product.id] ?? null);
const textoPrazoFornecedor = (prazo) => `Este produto é enviado direto do fornecedor e chega em ${prazo.min === prazo.max ? `até ${prazo.max}` : `${prazo.min} a ${prazo.max}`} dias úteis depois da aprovação do pagamento: comprando hoje, ${prazo.chega.replace(/^Chega/, 'chega')}. O código de rastreio aparece em "Meus Pedidos".`;
// Perguntas sobre a loja, com as regras reais (política de trocas e checkout).
const FAQ = computed(() => [
    ['Como acompanho o meu pedido?', 'Assim que o pedido é postado, o código de rastreio aparece em "Meus Pedidos", no menu da sua conta.'],
    ['Qual é o prazo de entrega?', prazoFornecedor.value
        ? textoPrazoFornecedor(prazoFornecedor.value)
        : 'O prazo é calculado pelo seu CEP e aparece no checkout antes de você finalizar a compra.'],
    ['O frete é grátis?', prazoFornecedor.value
        ? `Sim. O frete é grátis para todo o Brasil. ${textoPrazoFornecedor(prazoFornecedor.value)}`
        : 'Sim. O frete é grátis para todo o Brasil, em todos os produtos. O pedido é enviado em até 1 dia útil após a aprovação do pagamento e entregue em até 7 dias úteis; onde a Entrega Rápida atende, chega mais rápido. Quem tem pressa pode escolher a Entrega Expressa, paga, na hora de calcular o frete.'],
    ['Posso trocar ou devolver?', 'Sim. Você tem 7 dias após o recebimento para desistir da compra e 30 dias para trocar um produto com defeito.'],
    // Sem citar desconto no Pix (pedido do Lira 25/11/2026).
    ['Quais são as formas de pagamento?', `Pix, com aprovação imediata, cartão de crédito em até ${PARCELAS}x ou boleto bancário.`],
]);
const FAQ_BRINQUEDO = computed(faqSemFrete);

const ratingAvg = computed(() => Number(props.product.reviews_avg_rating ?? 0));
// Uma nota só, com 1 casa, no topo e no quadro de avaliações (auditoria 04/12/2026: topo 5.0 e quadro 4.95).
const notaTexto = computed(() => ratingAvg.value.toLocaleString('pt-BR', { minimumFractionDigits: 1, maximumFractionDigits: 1 }));
const reviewsCount = computed(() => Number(props.product.reviews_count ?? props.reviews.length));
const stars = (value) => Math.round(value);

// Foto grande no celular baixa a de 512px quando ela basta (PageSpeed
// 2026-10-21); `sizes` é a largura da área da foto. O mesmo par vai no
// <link rel="preload"> do app.blade.php: mudar aqui, mudar lá.
const FOTO_SIZES = '(max-width: 767px) calc(100vw - 40px), (max-width: 900px) 75vw, (max-width: 1320px) 48vw, 600px';
const srcsetFoto = (image) => (image?.thumb_url && image.media_url && image.thumb_url !== image.media_url
    ? `${image.thumb_url} 512w, ${image.media_url} 1200w`
    : null);

// Padrão da página de produto da FerraKora (ProdutoPage.jsx), trazido para cá a pedido do Lira em
// 14/11/2026 ("aplica as mesmas características no KazaKora também"). Mudou lá? Espelhe aqui.
// Quantos blocos da descrição aparecem: "padrão 4 para todos os produtos" (anotação da mentoria).
// Com vídeo, o primeiro bloco mostra o vídeo e os outros 3, fotos.
const BLOCOS_NA_DESCRICAO = 4;
// Com um bloco de vídeo próprio (26/11/2026: o vídeo do Kit Macaco Elétrico depois de "Bateria arriada"), 5 blocos.
const blocosDaDescricao = computed(() => {
    const blocos = props.product.ad_content?.blocos ?? [];
    return blocos.slice(0, blocos.some((bloco) => bloco?.video_url) ? BLOCOS_NA_DESCRICAO + 1 : BLOCOS_NA_DESCRICAO);
});
// Vídeo do produto: desde 14/11/2026 sai do carrossel e abre a descrição, mostrando o produto em uso.
// Anúncio com opções (26/11/2026, Compressor 4 em 1): o vídeo da opção escolhida, se ela tiver.
const videoDescricao = computed(() => escolhida.value?.video_url || props.product.video_url || null);

// Galeria do topo: só fotos (sem o vídeo), em ordem, e sem repetir as que ilustram a descrição
// (pedido do Lira 14/11/2026: carrossel com o produto em vários ângulos; a descrição reforça com
// outras imagens). A primeira foto (capa) fica sempre, e a foto de uma variação também (escolher a
// variação troca a foto grande pela dela). Se a regra deixasse o carrossel com menos de 2 fotos, ele
// mostra todas, como antes. `src` é a foto média (1200px; pedido 2026-10-15, página lenta) e `full`
// a original, só no zoom.
const mediaItems = computed(() => {
    // Variações: galeria única do grupo (mesmas fotos e ordem em toda variação);
    // a foto da variação escolhida só ganha borda, não muda de lugar.
    const fotos = props.galeria?.length ? props.galeria : (props.product.images ?? []);
    // Com vídeo, a foto do 1º bloco não aparece na descrição (o vídeo entra no lugar): ela continua no carrossel.
    const naDescricao = new Set(blocosDaDescricao.value.slice(videoDescricao.value ? 1 : 0)
        .map((bloco) => (bloco.imagem === null || bloco.imagem === undefined ? null : props.product.images?.[bloco.imagem]?.url))
        .filter(Boolean));
    // Página de brinquedo: a galeria mostra todas as fotos, mesmo as que ilustram as seções (pedido do Lira 24/11/2026).
    const semRepetir = props.layout === 'brinquedo' ? fotos : fotos.filter((foto, indice) => indice === 0 || foto.variant_id || !naDescricao.has(foto.url));
    return (semRepetir.length >= 2 ? semRepetir : fotos)
        .map((image) => ({ type: 'image', src: image.media_url ?? image.url, srcset: srcsetFoto(image), full: image.url, thumb: image.thumb_url, mini: image.mini_url, variantId: image.variant_id }));
});

// Variação escolhida (pedido 2026-10-15): trocar de modelo é na própria
// página, sem recarregar e sem mudar a URL. Preço, estoque, SKU e a compra
// seguem a escolhida; cada uma mantém o próprio SKU.
// Desde 2026-11-24 (pedido do Lira) a página já abre com uma variação escolhida e
// o COMPRAR AGORA sempre verde: a da URL quando o link aponta para uma variação
// (anúncio de um SKU) com estoque; senão a primeira com estoque, na ordem em que
// aparecem os botões ("1 unidade" antes de "Kit 2 unidades"). Tudo esgotado: nenhuma.
const variacaoInicial = (produto, variacoes) => {
    if (!variacoes.length) return produto;
    const daUrl = props.opcaoInicial ? [produto, ...variacoes].find((variant) => variant.id === props.opcaoInicial && variant.stock > 0) : null;
    if (daUrl) return daUrl;
    if (produto.parent_product_id && produto.stock > 0) return produto;
    return [produto, ...variacoes]
        .sort((a, b) => String(a.variation || a.name).localeCompare(String(b.variation || b.name), 'pt-BR', { numeric: true }))
        .find((variant) => variant.stock > 0) ?? null;
};
// Página de brinquedo: abre no kit recomendado (kitInicial); nas outras, a variação de sempre.
const escolhida = ref(props.layout === 'brinquedo' && props.variations.length ? kitInicial() : variacaoInicial(props.product, props.variations));
const selecionada = computed(() => escolhida.value ?? props.product);
const faltaVariacao = computed(() => props.variations.length > 0 && !escolhida.value);

// Texto do botão de compra de cada produto (pedido do Lira 2026-11-24: "Quero meu Livro Falante"
// no lugar do "Comprar agora"). Vem do cadastro; vazio = o texto de sempre.
const textoBotaoCompra = computed(() => props.product.texto_botao_compra || 'Comprar agora');
// Texto comprido não cabe numa linha da barra fixa do celular: letra menor.
const botaoCompraLongo = computed(() => textoBotaoCompra.value.length > 18);
const alertaVariacao = ref(0); // conta os avisos: cada clique sem variação treme o alerta de novo
const variacoesEl = ref(null);
// Quantidade ou COMPRAR sem variação: alerta vermelho ao lado de "Escolha a variação".
const exigirVariacao = () => {
    if (!faltaVariacao.value) return false;
    alertaVariacao.value += 1;
    variacoesEl.value?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    return true;
};
// "Cor: Verde" quando cada opção é só a cor (variação igual à cor cadastrada); senão "Variação: ...".
const rotuloVariacao = computed(() => (opcoesVariacao.value.length && opcoesVariacao.value.every((variant) => variant.color
    && String(variant.variation || variant.color).trim().toLowerCase() === String(variant.color).trim().toLowerCase()) ? 'Cor' : 'Variação'));
// "2 unidades" com a economia na hora (auditoria 04/12/2026): N vezes o preço de 1 unidade menos o preço do kit.
const unidadesDa = (v) => Number((/^(\d+)\s*unidades?\b/i.exec(String(v?.variation ?? '')) || [])[1] || 0);
const economiaVariacao = (variant) => {
    const n = unidadesDa(variant);
    if (n < 2) return 0;
    const uma = opcoesVariacao.value.find((v) => unidadesDa(v) === 1);
    if (!uma) return 0;
    const economia = Math.round((n * Number(uma.final_price) - Number(variant.final_price)) * 100) / 100;
    return economia >= 1 ? economia : 0;
};
const opcoesVariacao = computed(() => (props.variations.length
    ? [props.product, ...props.variations].sort((a, b) => String(a.variation || a.name).localeCompare(String(b.variation || b.name), 'pt-BR', { numeric: true }))
    : []));
// Kits da página de brinquedo com o nome de oferta do conteúdo da página (pagina_brinquedo.kits); sem
// variações, o próprio produto vira o cartão da oferta única.
const opcoesKits = computed(() => {
    if (!brinquedo.value) return opcoesVariacao.value;
    // Produto único (sem variações): sem kits em lugar nenhum (pedido do Lira 25/11/2026).
    return aplicarKits(opcoesVariacao.value, props.paginaBrinquedo?.kits);
});
const kitEscolhido = computed(() => {
    if (!brinquedo.value) return null;
    if (!props.variations.length) return null;
    return opcoesKits.value.find((kit) => kit.id === escolhida.value?.id) ?? null;
});
// Antes de escolher, o preço é o da variação mais barata (pedido 2026-10-16,
// ex.: Árvore de Natal), contando só as com estoque quando houver alguma.
// Ficha, estoque e SKU continuam do produto da página.
const maisBarata = computed(() => {
    if (!opcoesVariacao.value.length) return props.product;
    const comEstoque = opcoesVariacao.value.filter((variant) => variant.stock > 0);
    return (comEstoque.length ? comEstoque : opcoesVariacao.value)
        .reduce((menor, variant) => (Number(variant.final_price) < Number(menor.final_price) ? variant : menor));
});
const precoBase = computed(() => escolhida.value ?? maisBarata.value);
const aPartirDe = computed(() => !escolhida.value && opcoesVariacao.value.length > 0
    && new Set(opcoesVariacao.value.map((variant) => Number(variant.final_price))).size > 1);
const variantIndex = (id) => {
    const index = mediaItems.value.findIndex((item) => item.variantId === id);
    return index >= 0 ? index : 0;
};
// A página abre sempre na primeira foto do carrossel (pedido 2026-10-18,
// Árvore de Natal; antes abria na foto do modelo da página, o 303). Escolher
// a variação troca a foto principal pela dela, sem recarregar.
// Link de uma opção (?opcao=<id>): abre já na foto dela.
const activeIndex = ref(props.opcaoInicial && escolhida.value?.id === props.opcaoInicial ? Math.max(0, variantIndex(props.opcaoInicial)) : 0);
const escolherVariacao = (variant) => {
    escolhida.value = variant;
    alertaVariacao.value = 0;
    activeIndex.value = variantIndex(variant.id);
    quantity.value = 1;
    prazo.value = null;
};
const activeMedia = computed(() => mediaItems.value[activeIndex.value] ?? null);

// Modelos ligados (pedido 2026-10-21, Caixa Sanfonada 85/168 peças): cada
// modelo é outro anúncio. O clique troca na hora a foto grande pela foto
// principal do outro (nunca o vídeo) e o <Link> leva para a página dele.
// Clique com Ctrl/Shift/botão do meio abre outra aba: aí a foto não troca.
const fotoModelo = ref(null);
const escolherModelo = (modelo, event) => {
    if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
    if (modelo.foto_url) fotoModelo.value = modelo.foto_url;
};
const isLightboxOpen = ref(false);

// Vídeo sem autoplay (pedido 2026-10-15): mostra a primeira foto como capa com
// um botão de play; o vídeo só começa quando o cliente clica.
const videoPoster = computed(() => props.product.images?.[0]?.media_url ?? props.product.images?.[0]?.url ?? null);
const videoPosterSrcset = computed(() => srcsetFoto(props.product.images?.[0]));
const videoEl = ref(null);
const isVideoStarted = ref(false);
const startVideo = async () => {
    isVideoStarted.value = true;
    await nextTick();
    videoEl.value?.play().catch(() => {});
};
watch(activeIndex, () => { isVideoStarted.value = false; });

// Vídeo que não é o principal (avaliações, capa sem foto) não baixa nada ao
// abrir a página (pedido 2026-10-21, celular): nasce com preload="none" e só
// pede o começo do arquivo (1º quadro) quando chega perto da tela.
const vVideoPreguicoso = {
    mounted(el) {
        if (!('IntersectionObserver' in window)) { el.preload = 'metadata'; return; }
        el._observador = new IntersectionObserver(([entrada]) => {
            if (!entrada.isIntersecting) return;
            el._observador.disconnect();
            el.preload = 'metadata';
            el.load();
        }, { rootMargin: '200px' });
        el._observador.observe(el);
    },
    unmounted(el) { el._observador?.disconnect(); },
};

// A miniatura da foto ativa fica à vista na faixa (as fotos das variações
// estão no fim). Rola só a faixa, nunca a página.
const miniaturasEl = ref(null);
watch(activeIndex, async (index) => {
    await nextTick();
    const faixa = miniaturasEl.value;
    const botao = faixa?.children[index];
    if (!botao) return;
    const f = faixa.getBoundingClientRect();
    const b = botao.getBoundingClientRect();
    if (b.top < f.top || b.bottom > f.bottom) faixa.scrollBy({ top: b.top - f.top - (f.height - b.height) / 2, behavior: 'smooth' });
    if (b.left < f.left || b.right > f.right) faixa.scrollBy({ left: b.left - f.left - (f.width - b.width) / 2, behavior: 'smooth' });
});

const goPrev = () => {
    if (mediaItems.value.length < 2) return;
    activeIndex.value = (activeIndex.value - 1 + mediaItems.value.length) % mediaItems.value.length;
};
const goNext = () => {
    if (mediaItems.value.length < 2) return;
    activeIndex.value = (activeIndex.value + 1) % mediaItems.value.length;
};

const touchStartX = ref(null);
const onTouchStart = (event) => { touchStartX.value = event.touches[0]?.clientX ?? null; };
const onTouchEnd = (event) => {
    if (touchStartX.value === null) return;
    const deltaX = (event.changedTouches[0]?.clientX ?? touchStartX.value) - touchStartX.value;
    if (Math.abs(deltaX) > 40) deltaX > 0 ? goPrev() : goNext();
    touchStartX.value = null;
};

const onKeydown = (event) => {
    const tag = event.target?.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA') return;
    if (event.key === 'ArrowLeft') goPrev();
    if (event.key === 'ArrowRight') goNext();
    if (event.key === 'Escape') isLightboxOpen.value = false;
};

watch(isLightboxOpen, (open) => { document.body.style.overflow = open ? 'hidden' : ''; });
// Recarga da mesma página (preço pelo CEP) mantém a variação escolhida com
// os valores novos; outro produto volta para a foto do modelo dele.
watch(() => [props.product, props.variations], ([novo], [antigo]) => {
    if (novo.id === antigo?.id) {
        if (escolhida.value) escolhida.value = [novo, ...props.variations].find((item) => item.id === escolhida.value.id) ?? novo;
        return;
    }
    escolhida.value = props.layout === 'brinquedo' && props.variations.length ? kitInicial() : variacaoInicial(novo, props.variations);
    alertaVariacao.value = 0;
    activeIndex.value = 0;
    isLightboxOpen.value = false;
    quantity.value = 1;
});
onMounted(() => document.addEventListener('keydown', onKeydown));
onUnmounted(() => {
    document.removeEventListener('keydown', onKeydown);
    document.body.style.overflow = '';
});

const variantThumbnail = (item) => {
    const images = item?.images ?? [];
    // Miniatura leve (a foto cheia de 2048 px pesa até 700 KB); a de 320 px quando existe.
    const image = images.find((i) => i.is_variant) ?? images.find((i) => i.is_primary) ?? images[0];
    return image?.mini_url ?? image?.thumb_url ?? image?.url ?? null;
};


// Desconto por quantidade: mesma conta do backend (CartManager/CheckoutController).
const quantityDiscounts = computed(() =>
    [...(precoBase.value.quantity_discounts ?? [])].sort((a, b) => a.min_quantity - b.min_quantity)
);
// Oferta do Dia e Relâmpago não acumulam com o desconto por quantidade
// (Product::unitPriceForQuantity): aí as faixas não aparecem.
const emOferta = computed(() => !!(precoBase.value.oferta_do_dia || precoBase.value.oferta_relampago));
const faixasVisiveis = computed(() => (emOferta.value ? [] : quantityDiscounts.value));
const unitPriceForQuantity = (qty) => {
    const tier = emOferta.value ? null : [...quantityDiscounts.value].reverse().find((row) => row.min_quantity <= qty);
    if (!tier) return Number(precoBase.value.final_price);
    return Math.max(0, Math.round(Number(precoBase.value.final_price) * (1 - Number(tier.discount_percentage) / 100) * 100) / 100);
};

const quantity = ref(1);
const currentTotal = computed(() => unitPriceForQuantity(quantity.value) * quantity.value);
// Bloco de preço com a mesma conta do card (ProductCard): "por" = preço de
// venda, "de" = preço sem a promoção. O desconto do Pix só entra no checkout,
// quando o cliente escolhe Pix (pedido 2026-10-18: card 4% e página 9%).
// Black Friday automática (pedido do Lira 2026-11-24): preço com o cupom pronto do servidor
// (BlackFriday::precos, a mesma conta do checkout). preco_cupom = 1 unidade; precos_cupom =
// cada quantidade até o maior kit, com o desconto do kit. Null fora da BF: tudo como antes.
const cupomBf = computed(() => precoBase.value.preco_cupom ?? null);
// Preço da 2ª unidade da opção escolhida com o cupom do dia (null = fora da promoção).
const leveDoisPreco = computed(() => {
    const valor = props.leveDois?.precos?.[precoBase.value.id];
    return valor != null && !emOferta.value ? Number(valor) : null;
});
const cupomBfQtd = computed(() => precoBase.value.precos_cupom?.[quantity.value] ?? null);
// principal 'venda' (Compressor 4 em 1, 26/11/2026): grande = preço de venda, riscado = "de" do
// cadastro, e o com cupom vai para a linha de baixo.
const cupomSecundario = computed(() => cupomBf.value?.principal === 'venda');
const precoPor = computed(() => Number(cupomBf.value && !cupomSecundario.value ? cupomBf.value.por : precoBase.value.final_price));
const precoDe = computed(() => {
    if (cupomSecundario.value) return cupomBf.value.antes ? Number(cupomBf.value.antes) : null;
    if (cupomBf.value) return Number(cupomBf.value.de);
    if ((precoBase.value.oferta_do_dia || precoBase.value.oferta_relampago) && precoBase.value.preco_sem_oferta) return Number(precoBase.value.preco_sem_oferta);
    return precoBase.value.has_discount ? Number(precoBase.value.preco_de ?? precoBase.value.price) : null;
});
const percentualTotal = computed(() => (precoDe.value ? Math.max(1, Math.round((1 - precoPor.value / precoDe.value) * 100)) : 0));
// Parcela real, com os juros do Mercado Pago (pedido do Lira 2026-11-02).
const parcela = computed(() => parcelaMaxima(cupomBf.value ? Number(cupomBf.value.por) : precoPor.value, page.props.parcelamento));

// Preço no Pix (pedido 2026-10-23): pagando o pedido todo no Pix. O de 1
// unidade vem pronto do backend (preco_pix, DescontoPix::precoPix); kits e
// total usam a mesma conta: % com 4 casas (R$ fixo vira % sobre a unidade)
// e desconto arredondado no centavo, sobre o subtotal.
const percentualPix = (item, unitario) => {
    const pct = Number(item?.checkout_discount_percentage ?? 0);
    if (pct > 0) return Math.min(100, pct);
    const valor = Number(item?.checkout_discount_amount ?? 0);
    if (valor > 0 && unitario > 0) return Math.min(100, Math.round(((valor * 100) / unitario) * 10000) / 10000);
    return 0;
};
const precoPixPara = (item, unitario, qtd = 1) => {
    const pct = percentualPix(item, unitario);
    if (pct <= 0 || unitario <= 0) return null;
    const subtotal = Math.round(unitario * qtd * 100) / 100;
    return Math.round((subtotal - Math.round(subtotal * pct) / 100) * 100) / 100;
};
// Pix em destaque no bloco de preço (auditoria 04/12/2026); com cupom de Black Friday fica a linha própria do cupom.
const pixDestaque = computed(() => !cupomBf.value && precoPix.value !== null && precoPix.value < precoPor.value);
const precoPix = computed(() => {
    if (cupomBf.value) return cupomBf.value.pix === null ? null : Number(cupomBf.value.pix);
    const doBackend = precoBase.value.preco_pix;
    if (doBackend !== undefined) return doBackend === null ? null : Number(doBackend);
    return precoPixPara(precoBase.value, precoPor.value);
});
// Selo ao lado do valor no Pix: o % real do produto ou "R$ N OFF" quando é valor fixo.
const seloPix = computed(() => {
    const pct = Number(precoBase.value.checkout_discount_percentage ?? 0);
    if (pct > 0) return `${Number(pct.toFixed(2)).toLocaleString('pt-BR')}% OFF`;
    const valor = Number(precoBase.value.checkout_discount_amount ?? 0);
    return valor > 0 ? `${formatPrice(valor).replace(/,00$/, '')} OFF` : '';
});
// Total com a quantidade escolhida no Pix (kits).
const totalPix = computed(() => precoPixPara(precoBase.value, unitPriceForQuantity(quantity.value), quantity.value));
// Vendidos: texto fixo "+1.538 vendidos" em todo produto (tarefa 2704 do
// Lira em 2026-10-23, corrigindo o "mais de 1.538" da 2697; ele foi avisado
// do risco de publicidade enganosa e manteve). props.salesCount, o total
// real, segue vindo do servidor. "EXCLUSIVO" e "POR TEMPO LIMITADO!" em todo produto, como na Mavo (decisão
// do Lira em 2026-10-23 22h; antes só com Oferta do Dia ou Relâmpago no ar).
const ESTOQUE_BAIXO = 50;
// Auditoria 04/12/2026: nada de número fixo igual em todo produto. Vendidos só o total real, a partir de 10.
// T1.1 (plano 04/12/2026): vendidos reais arredondados para baixo na centena ("+1.500 vendidos"); abaixo de 100 não aparece.
const vendidosLegenda = computed(() => {
    const centenas = Math.floor(Number(props.salesCount || 0) / 100) * 100;
    return centenas >= 100 ? `+${centenas.toLocaleString('pt-BR')} vendidos` : '';
});
// Selo "Novo" só nos primeiros 60 dias do cadastro.
const produtoNovo = computed(() => {
    const criado = Date.parse(props.product.created_at ?? '');
    return Number.isFinite(criado) && Date.now() - criado < 60 * 86400000;
});
// "Só N unidades" só com o estoque real e baixo (até 10); acima disso a barra não aparece.
const ESTOQUE_REAL_MAX = 20;
// "Só N unidades!" no fluxo que o Lira corrigiu (2026-10-23, decisão dele,
// no lugar do estoque real do #1020):
//   0 s    barra 100% cheia e um número sorteado entre 7 e 36, em preto, que
//          fica FIXO enquanto a barra desce (não conta para baixo);
//   0,06 s a barra recolhe até o tamanho proporcional ao número (de 50);
//   +3 s   parada; o número cai uma unidade e a barra perde o pedaço dessa
//          unidade. No momento da queda o fundo do número fica vermelho com a
//          fonte branca e some em 1 s (fade out); a fonte fica vermelha e
//          continua vermelha (correção do Lira em 2026-10-23).
// O sorteio é novo a cada carregamento da página e fica OBRIGATORIAMENTE
// entre 7 e 36 (tarefa #2809, Lira em 2026-10-24; antes 19 a 37). O estoque
// real não limita mais o número (Lira em 2026-10-24, teste no homolog; antes
// o sorteio não passava do estoque e um produto com 10 mostrava sempre 10):
// ele só esconde a barra quando a variação está esgotada. Antes de escolher a
// variação vale o maior estoque entre elas (antes era 0 e a barra sumia em
// todo produto com variação, ex.: Árvore de Natal; Lira, 2026-10-23: "sumiu novamente").
const ESTOQUE_SORTEIO_MIN = 7;
const ESTOQUE_SORTEIO_MAX = 36;
const estoqueReal = computed(() => (faltaVariacao.value
    ? Math.max(0, ...opcoesVariacao.value.map((variant) => Number(variant.stock) || 0))
    : Number(selecionada.value.stock) || 0));
const estoqueBaixo = ref(null);
const estoqueBarra = ref(ESTOQUE_BAIXO);
const estoqueFundo = ref(false);
const estoqueVermelho = ref(false);
let estoqueTimers = [];
const pararEstoque = () => {
    estoqueTimers.forEach((id) => clearTimeout(id));
    estoqueTimers = [];
};
const depois = (ms, fn) => estoqueTimers.push(setTimeout(fn, ms));
const ESTOQUE_DESCIDA_MS = 1200;
// No celular a barra fica abaixo da dobra e a animação acabava antes de a
// pessoa chegar nela (Lira, 2026-10-23: "não aparece"). Lá ela espera cheia,
// com o número sorteado, e só roda quando a barra chega na faixa do meio da
// tela (30% centrais). Uma vez por página; trocar a variação depois roda na hora.
const estoqueEl = ref(null);
const ESTOQUE_ESPERA_MEIO = '(max-width: 900px)';
let estoqueVisto = false;
let observadorEstoque = null;
const esperaMeio = () => !estoqueVisto && 'IntersectionObserver' in window && window.matchMedia?.(ESTOQUE_ESPERA_MEIO).matches;
const rodarEstoque = (numero) => {
    pararEstoque();
    const produto = props.product.id;
    depois(60, () => {
        estoqueBarra.value = numero;
        salvarEstoqueSessao(produto, { numero, barra: numero, vermelho: false });
    });
    if (numero < 2) return;
    const parada = 60 + ESTOQUE_DESCIDA_MS + 3000;
    depois(parada, () => {
        const salvo = salvarEstoqueSessao(produto, { numero: numero - 1, barra: numero - 1, vermelho: true });
        estoqueFundo.value = true;
        estoqueVermelho.value = true;
        estoqueBaixo.value = salvo.numero;
        estoqueBarra.value = salvo.barra;
    });
};
const pararObservadorEstoque = () => {
    observadorEstoque?.disconnect();
    observadorEstoque = null;
};
watch(estoqueEl, (el) => {
    pararObservadorEstoque();
    if (!el || !esperaMeio()) return;
    observadorEstoque = new IntersectionObserver(([entrada]) => {
        // Também dispara se a barra já passou do meio (rolagem rápida ou link com âncora).
        const passou = entrada.rootBounds && entrada.boundingClientRect.top < entrada.rootBounds.top;
        if (estoqueVisto || !(entrada.isIntersecting || passou)) return;
        estoqueVisto = true;
        pararObservadorEstoque();
        if (estoqueBaixo.value) rodarEstoque(estoqueBaixo.value);
    }, { rootMargin: '-35% 0px -35% 0px', threshold: 0 });
    observadorEstoque.observe(el);
});
const animarEstoque = () => {
    pararEstoque();
    pararObservadorEstoque();
    estoqueVisto = false;
    estoqueFundo.value = false;
    if (estoqueReal.value < 1 || estoqueReal.value > ESTOQUE_REAL_MAX) {
        estoqueBaixo.value = null;
        return;
    }
    // Estoque real, sem sorteio e sem a "queda" encenada de uma unidade (auditoria 04/12/2026).
    const estado = { numero: estoqueReal.value, vermelho: false, novo: false };
    const numero = estado.numero;
    estoqueBaixo.value = numero;
    estoqueVermelho.value = estado.vermelho;
    if (!estado.novo || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
        estoqueVisto = true;
        estoqueBarra.value = numero;
        salvarEstoqueSessao(props.product.id, { ...estado, barra: numero });
        return;
    }
    estoqueBarra.value = ESTOQUE_BAIXO;
    if (esperaMeio()) return;
    rodarEstoque(numero);
};
onMounted(animarEstoque);
onUnmounted(() => { pararEstoque(); pararObservadorEstoque(); });
watch([() => props.product.id, () => estoqueReal.value > 0], animarEstoque);
const barraEstoque = computed(() => Math.max(4, Math.round((estoqueBarra.value / ESTOQUE_BAIXO) * 100)));
// Só cita o que vale para o produto: frete grátis e desconto do Pix.
const complementoEstoque = computed(() => {
    if (isFreeShipping.value && DESCONTO_PIX) return 'Frete grátis + desconto no checkout.';
    if (isFreeShipping.value) return 'Frete grátis.';
    return DESCONTO_PIX ? 'Desconto no checkout.' : '';
});

// Antes de escolher, vale o estoque de qualquer variação (o pai pode estar zerado).
const inStock = computed(() => (faltaVariacao.value
    ? opcoesVariacao.value.some((variant) => variant.stock > 0)
    : selecionada.value.stock > 0));

const setQuantity = (value) => {
    if (exigirVariacao()) return;
    quantity.value = Math.min(Math.max(1, Number(value) || 1), Math.max(1, selecionada.value.stock));
};

// Descrição livre em seções, como os blocos do modelo: linha terminada em
// ":" vira título; "- item" vira lista; linha curta sem ponto final
// ("Material: Bambu", "Cesto Grande") entra numa lista sem marcador; o resto
// é parágrafo.
const descriptionSections = computed(() => {
    if (!props.product.description) return [];
    const sections = [];
    let section = null;
    const current = () => section ?? (sections.push(section = { heading: null, parts: [] }), section);
    const lastPart = (type) => {
        const parts = current().parts;
        const last = parts[parts.length - 1];
        if (last?.type === type) return last;
        parts.push({ type, items: [] });
        return parts[parts.length - 1];
    };

    for (const raw of props.product.description.split('\n')) {
        const line = raw.trim();
        if (!line) {
            if (section) section.parts.push({ type: 'gap' });
            continue;
        }
        if (line.endsWith(':') && line.length <= 120) {
            sections.push(section = { heading: line.slice(0, -1), parts: [] });
        } else if (/^[-•]/.test(line)) {
            lastPart('ul').items.push(line.replace(/^[-•]\s*/, ''));
        } else if (line.length <= 40 && !/[.!?]$/.test(line)) {
            lastPart('linhas').items.push(line);
        } else {
            current().parts.push({ type: 'p', items: [line] });
        }
    }

    return sections
        .map((item) => ({ ...item, parts: item.parts.filter((part) => part.type !== 'gap') }))
        .filter((item) => item.heading || item.parts.length);
});

// Destaques do box de compra: os 3 primeiros itens da primeira lista da
// própria descrição (nada inventado à parte).
// Conteúdo do anúncio gerado (Gemini ou regra automática) — pedido
// 2026-10-09. Sem ele, a página usa a descrição como está (nunca fica vazia).
const anuncio = computed(() => props.product.ad_content ?? null);
// No máximo 4 blocos na descrição (BLOCOS_NA_DESCRICAO, 14/11/2026).
const blocosAnuncio = computed(() => blocosDaDescricao.value);
// Vídeo de cada bloco: o próprio (video_url, com a capa poster_url) ou, no 1º, o vídeo do produto. A capa
// com o play abre o vídeo inteiro no lightbox, como no FerraKora (26/11/2026).
const videoDoBloco = (bloco, index) => {
    if (bloco?.video_url) return { src: bloco.video_url, capa: bloco.poster_url || null };
    if (index === 0 && videoDescricao.value) return { src: videoDescricao.value, capa: imagemDoBloco(bloco?.imagem) || videoPoster.value || null };
    return null;
};
const abrirVideoDoBloco = (video) => abrirFoto([{ image_url: video.src, alt: 'Vídeo do produto' }], 0);
// Oferta do produto cadastrada no conteúdo do anúncio (14/11/2026), dentro do comparativo:
// { selo, titulo, texto, ate }. Só aparece com título e até a data "ate" (AAAA-MM-DD, fim do dia no
// horário de Brasília); sem data, fica até tirarem do cadastro. "faixas" (opcional) lista vantagens por
// quantidade: [{ rotulo: 'Levando 1', valor: '...' }]. Desde 14/11/2026 (pedido do Lira: o card em TODOS os
// produtos) quem não tem oferta própria mostra a padrão que vem do servidor (OfertaBlackFriday::padrao):
// só o que o checkout dá de verdade para este produto. Sem nenhuma das duas, não aparece nada.
const ofertaNoAr = (oferta) => {
    if (!oferta?.titulo) return null;
    if (oferta.ate && Date.now() > Date.parse(`${oferta.ate}T23:59:59-03:00`)) return null;
    return oferta;
};
// Card padrão de livros (Natal, 01/12/2026): soma o frete grátis às vantagens quando o produto tem.
const ofertaPadraoComFrete = () => {
    const padrao = ofertaNoAr(props.ofertaPadrao);
    if (!padrao || padrao.tipo !== 'livros' || !isFreeShipping.value) return padrao;
    return { ...padrao, faixas: [...(padrao.faixas || []), { rotulo: 'Frete', valor: 'Grátis' }] };
};
// "Presente em dobro" com 1 brinde não fecha (auditoria 04/12/2026): o título vira "Brinde incluso: {nome}",
// com o nome do cadastro (comparativo.brinde_nome); sem nome, "BRINDE ESPECIAL" (regra do Lira: nunca "livro digital").
const nomeBrinde = computed(() => anuncio.value?.comparativo?.brinde_nome || 'BRINDE ESPECIAL');
const comBrinde = (o) => (o && (o.tipo === 'livros' || /presente em dobro|brinde|livros? digita/i.test(o.titulo || ''))
    ? { ...o, titulo: `Brinde incluso: ${nomeBrinde.value}` }
    : o);
// Quadro do brinde só como "BRINDE ESPECIAL" (regra do Lira, travesseiro 09/12/2026): com comparativo.quadro_brinde
// cadastrado, o quadro não mostra a imagem dos tablets nem os títulos dos livros, só o título e o texto do cadastro.
const soBrindeEspecial = computed(() => Boolean(anuncio.value?.comparativo?.quadro_brinde?.titulo));
// Garantia perto do botão de compra (comparativo.garantia_compra, texto simples do cadastro; travesseiro 09/12/2026).
// O que vem na caixa e tabela de medidas (Kit Herói Aranha, 09/12/2026), do cadastro do anúncio.
const naCaixa = computed(() => (anuncio.value?.comparativo?.na_caixa?.itens?.length ? anuncio.value.comparativo.na_caixa : null));
const tabelaMedidas = computed(() => {
    const tabela = anuncio.value?.comparativo?.tabela_medidas;
    return tabela?.colunas?.length && tabela?.linhas?.length ? tabela : null;
});
const garantiaCompra = computed(() => (typeof anuncio.value?.comparativo?.garantia_compra === 'string' ? anuncio.value.comparativo.garantia_compra.trim() : '') || null);
const oferta = computed(() => comBrinde(ofertaNoAr(anuncio.value?.comparativo?.oferta) ?? ofertaPadraoComFrete()));
// Fotos do "Por que escolher": comparativo.imagens[linha] = [foto da solução comum, foto com o produto].
// Sem foto cadastrada, o quadro aparece só com o ícone e o texto.
const fotosComparativo = computed(() => (Array.isArray(anuncio.value?.comparativo?.imagens) ? anuncio.value.comparativo.imagens : []));
const fotoComparativo = (linha, lado) => (Array.isArray(fotosComparativo.value[linha]) ? fotosComparativo.value[linha][lado] || null : null);
const imagemDoBloco = (indice) => (indice === null || indice === undefined ? null : props.product.images?.[indice]?.media_url ?? props.product.images?.[indice]?.url ?? null);
const srcsetDoBloco = (indice) => (indice === null || indice === undefined ? null : srcsetFoto(props.product.images?.[indice]));

const highlights = computed(() => {
    // Até 4 checks (mentoria, 18/11/2026: "4 benefícios").
    if (anuncio.value?.destaques?.length) return anuncio.value.destaques.slice(0, 4);
    for (const section of descriptionSections.value) {
        const list = section.parts.find((part) => part.type === 'ul');
        if (list) return list.items.slice(0, 3);
    }
    return [];
});

// Medidas da embalagem no fim da descrição (pedido 2026-10-25), no lugar da
// tabela Informação adicional; seguem a variação escolhida.
// Especificações (auditoria 04/12/2026): tabela própria, do cadastro (products.especificacoes, pares [rótulo, valor])
// mais a ficha do servidor (dimensões e peso da embalagem), sem repetir rótulo.
const especificacoes = computed(() => {
    const doCadastro = Array.isArray(selecionada.value.especificacoes) && selecionada.value.especificacoes.length
        ? selecionada.value.especificacoes
        : (Array.isArray(props.product.especificacoes) ? props.product.especificacoes : []);
    const ficha = Array.isArray(selecionada.value.ficha_tecnica) ? selecionada.value.ficha_tecnica : (props.product.ficha_tecnica ?? []);
    const linhas = [...doCadastro, ...ficha].filter((l) => Array.isArray(l) && l[0] && l[1]);
    const vistos = new Set();
    return linhas.filter(([rotulo]) => !vistos.has(rotulo.toLowerCase()) && vistos.add(rotulo.toLowerCase()));
});
const medidasEmbalagem = computed(() => selecionada.value.medidas_embalagem ?? props.product.medidas_embalagem ?? null);
const dimensoesEmbalagem = computed(() => selecionada.value.dimensoes_embalagem ?? props.product.dimensoes_embalagem ?? null);

const isFreeShipping = computed(() => props.shippingMethods.length > 0);
// Garantia (auditoria 04/12/2026): a legal de 90 dias em todo produto; garantia_meses no cadastro oferece mais.
const garantiaMeses = computed(() => Number(props.product.garantia_meses ?? 0));
const textoGarantia = computed(() => 'Garantia legal de 90 dias' + (garantiaMeses.value > 0 ? ` + Garantia KazaKora de ${garantiaMeses.value} meses` : ''));

// Prazo pelo CEP (pedido 2026-10-09): na área da entrega expressa da Grande
// SP mostra "Chega hoje até as 21h" (até 13h) ou "Chega amanhã"; fora dela,
// a data pelo prazo dos Correios. O servidor já manda o dia certo (sábado à
// noite, domingo e feriado não contam) em entregas[].chega.
const cep = ref('');
const prazo = ref(null); // null = não consultado; { entregas, endereco } depois da consulta
// "Rua - Cidade - UF" do CEP, abaixo do campo e do botão (pedido do Lira 2026-10-24).
const enderecoPrazo = computed(() => {
    const endereco = prazo.value?.endereco;
    if (!endereco) return '';
    return [endereco.rua, endereco.cidade, endereco.uf].filter(Boolean).join(' - ');
});
const consultandoPrazo = ref(false);
const erroPrazo = ref('');
const resultadoPrazoEl = ref(null);
// Opções de frete da página do produto, em caixas de rádio. Nomes que o cliente vê
// (pedido do Lira 2026-11-24): "Entrega Rápida" (ou "Entrega Normal") grátis e
// "Entrega Expressa" paga, sempre com o "Chega ..."; o servidor manda a lista pronta
// em `entregas` (EntregasDaLoja): motoboy em até 4 horas na Grande SP ou SEDEX pela
// diferença no resto. Nasce no grátis; a finalização continua nascendo no grátis.
const opcoesEntrega = computed(() => (prazo.value?.entregas ?? []).filter((opcao) => !opcao.excedente || isFreeShipping.value));
const escolhaFrete = ref('gratis');
// Pedido do Lira 2026-11-24: sem cálculo de frete na página de produto (só no checkout).
const MOSTRAR_CALCULO_FRETE = false;
const onCepPrazo = (event) => {
    cep.value = maskCep(event.target.value);
    prazo.value = null;
    erroPrazo.value = '';
};

// Rolagem até o resultado (pedido 2026-10-23): no celular o resultado ficava
// abaixo da dobra e o cliente não via que o frete foi calculado. Desce só o
// que falta para o resultado inteiro aparecer, com ele no pé da tela.
const rolarSuave = () => !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
const MARGEM_PE = 16;
// O que fica preso no pé da tela e cobre o fim dela: a barra do rodapé (celular)
// ou o COMPRAR AGORA preso na caixa (computador). Conta o maior dos dois.
const barraEl = ref(null);
const alturaBarraRodape = () => Math.max(barraEl.value?.offsetHeight ?? 0, botaoCompraEl.value?.offsetHeight ?? 0);
const mostrarResultadoPrazo = async () => {
    await nextTick();
    const el = resultadoPrazoEl.value;
    if (!el) return;
    const caixa = el.getBoundingClientRect();
    const pe = window.innerHeight - alturaBarraRodape() - MARGEM_PE;
    if (caixa.top >= 0 && caixa.bottom <= pe) return;
    const falta = caixa.bottom - pe;
    // Resultado maior que a tela: o topo dele fica visível.
    window.scrollBy({ top: Math.min(falta, caixa.top - MARGEM_PE), behavior: rolarSuave() ? 'smooth' : 'auto' });
};

// Primeira rolagem da página (pedido 2026-10-23): quando o cliente para de rolar
// pela primeira vez, a tela completa a descida até o "Calcular o prazo" ficar
// no pé da área visível. Só uma vez, só para baixo e só se o campo ainda não
// apareceu inteiro; se o cliente já passou do campo, não mexe.
const prazoCepEl = ref(null);
let ajusteFeito = false;
let esperaFimRolagem = null;
const ajustarAoCep = () => {
    if (ajusteFeito || !prazoCepEl.value) return;
    ajusteFeito = true;
    pararAjusteCep();
    if (window.scrollY < 40) { ajusteFeito = false; ligarAjusteCep(); return; }
    const caixa = prazoCepEl.value.getBoundingClientRect();
    const pe = window.innerHeight - alturaBarraRodape() - MARGEM_PE;
    if (caixa.bottom <= pe || caixa.top < 0) return;
    window.scrollBy({ top: caixa.bottom - pe, behavior: rolarSuave() ? 'smooth' : 'auto' });
};
const aoRolar = () => {
    clearTimeout(esperaFimRolagem);
    esperaFimRolagem = setTimeout(ajustarAoCep, 180);
};
const ligarAjusteCep = () => window.addEventListener('scroll', aoRolar, { passive: true });
const pararAjusteCep = () => { window.removeEventListener('scroll', aoRolar); clearTimeout(esperaFimRolagem); };
onMounted(() => { if (!window.location.hash) ligarAjusteCep(); });
onUnmounted(pararAjusteCep);

const consultarPrazo = async () => {
    ajusteFeito = true;
    pararAjusteCep();
    if (cep.value.replace(/\D/g, '').length !== 8) {
        erroPrazo.value = 'Digite um CEP com 8 números.';
        return;
    }
    consultandoPrazo.value = true;
    erroPrazo.value = '';
    try {
        const response = await fetch(`/frete/prazo?cep=${encodeURIComponent(cep.value)}&produto=${selecionada.value.id}`, { headers: { Accept: 'application/json' } });
        if (!response.ok) throw new Error();
        const data = await response.json();
        prazo.value = { entregas: data.entregas ?? [], endereco: data.endereco ?? null };
        escolhaFrete.value = 'gratis';
        mostrarResultadoPrazo();
        // Frete embutido (2026-10-12): o CEP mudou o frete que está no preço;
        // recarrega os preços da página para o CEP digitado. Sem aviso de
        // "preço atualizado de X para Y" (removido a pedido do Lira 2026-10-25).
        if (data.final_price !== undefined && Number(data.final_price) !== Number(selecionada.value.final_price)) {
            router.reload({ preserveScroll: true, preserveState: true });
        }
    } catch {
        erroPrazo.value = 'Não foi possível consultar o prazo agora.';
    } finally {
        consultandoPrazo.value = false;
    }
};

// Mapa de cliques (pedido do Lira 2026-11-19): /js/kzm.js, sem cookie e sem
// dado pessoal; desde 2026-11-26 vem no HTML de toda página (Shared/medicao.js).
// Os elementos levam data-kzm com nome estável; troca de foto e de variação
// viram ação nomeada. Leitura: admin › Publicidade › Comportamento.
const nomeKzm = (prefixo, texto) => `${prefixo}:${String(texto ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 30)}`;
const kzmAcao = (nome) => { try { window.kzm?.acao(nome); } catch { /* medição nunca quebra a página */ } };
watch(activeIndex, (i) => kzmAcao(`galeria:${i + 1}`));

const buyingNow = ref(false);

// "Comprar": finalização só com este produto, sem colocar no carrinho
// (pedido 2026-10-11). O carrinho continua com o que já tinha.
// Leve 2 (Lira 01/12/2026): um clique leva 2 unidades ao checkout, que aplica o cupom do dia sozinho.
const levarDois = () => {
    quantity.value = 2;
    buyNow();
};

const buyNow = () => {
    if (exigirVariacao()) return;
    buyingNow.value = true;
    // AddToCart da Meta (2026-10-18): mesmo event_id no Pixel e no servidor.
    // Sai no clique (2026-10-25): desde 23/10 o "Comprar" vai para o
    // seguro.<loja> numa página nova e o onSuccess nunca roda.
    const eventId = novoEventId();
    const item = { id: selecionada.value.id, preco: selecionada.value.final_price, quantidade: quantity.value };
    rastrearAddToCart(item, eventId);
    router.post('/comprar-agora', { product_id: selecionada.value.id, quantity: quantity.value, meta_event_id: eventId }, {
        onFinish: () => { buyingNow.value = false; },
    });
};

// Barras por estrela (5 → 1) a partir das avaliações reais, contadas no servidor.
const ratingRows = computed(() => {
    const total = props.reviewsResumo?.total ?? props.reviews.length;
    return [5, 4, 3, 2, 1].map((star) => {
        const count = props.reviewsResumo
            ? Number(props.reviewsResumo.estrelas?.[star] ?? 0)
            : props.reviews.filter((review) => Number(review.rating) === star).length;
        return { star, count, percent: total ? Math.round((count / total) * 100) : 0 };
    });
});

// 3 melhores avaliações para o quadro "Quem comprou aprova" (antes da oferta): nota 5, com comentário, com foto primeiro.
// Nota 5 com reclamação no texto ("não carrega nada", 06/12/2026) não entra no quadro (review.reclamacao vem do servidor).
// Avaliação importada da Shopee vem com "Conforto: ...", "Materiais: ..." no começo da linha: o rótulo sai do texto exibido.
const textoAvaliacao = (review) => String(review.comment ?? '')
    .replace(/(^|\n)[ \t]*[A-ZÀ-Ú][A-Za-zÀ-ÿ\- ]{2,30}:[ \t]*/g, '$1')
    .trim();
// Saúde: avaliação que fala de apneia ou ronco não vai para o destaque (auditoria 04/12/2026, risco Conar/Anvisa).
const FORA_DO_DESTAQUE = /apneia|apn[eé]ia|ronc/i;
// Nota 5 com reclamação no texto ("não carrega nada", 06/12/2026) não entra no quadro (review.reclamacao vem do servidor).
const avaliacoesDestaque = computed(() => props.reviews
    .filter((review) => Number(review.rating) >= 5 && !review.reclamacao && textoAvaliacao(review).length >= 25 && !FORA_DO_DESTAQUE.test(review.comment ?? ''))
    .sort((a, b) => (b.images?.length ? 1 : 0) - (a.images?.length ? 1 : 0))
    .slice(0, 3));
// Fotos de clientes perto do preço (pedido do Lira 05/12/2026, prova contra a desconfiança): só fotos de
// avaliações reais já carregadas (4 e 5 estrelas, sem vídeo, sem as de saúde acima); o toque abre a foto.
const fotosClientes = computed(() => props.reviews
    .filter((review) => Number(review.rating) >= 4 && !FORA_DO_DESTAQUE.test(review.comment ?? ''))
    .flatMap((review) => (review.images ?? []).filter((image) => !ehVideo(image)))
    .slice(0, 8));
const showReviews = computed(() => props.reviews.length > 0 || (props.canReview && !props.hasReviewed));

// Lista de avaliações (pedido 2026-10-11): já vem ordenada do servidor (mais
// estrelas primeiro, com foto antes). Mostra 20 no computador e 6 no celular;
// "Carregar mais" traz de 12 em 12 até a última.
const ehCelular = typeof window !== 'undefined' && window.matchMedia?.('(max-width: 767px)').matches;
// A página traz só as 20 primeiras (tarefa 3878, 06/11: antes iam todas, 700 KB
// na árvore de Natal); o "Carregar mais" busca as próximas 12 no servidor.
const avaliacoesVisiveis = ref(ehCelular ? 6 : 20);
const listaAvaliacoes = ref([...props.reviews]);
// Seletor de ordem da seção (01/12/2026): "relevantes" é a ordem de sempre (com foto e comentário
// primeiro) e já vem na página; "recentes" e "com_fotos" vêm do servidor, com o total de cada uma.
const ordemAvaliacoes = ref('relevantes');
const totalDaOrdem = ref(null);
const totalAvaliacoes = computed(() => (ordemAvaliacoes.value === 'relevantes' ? null : totalDaOrdem.value)
    ?? props.reviewsResumo?.total ?? listaAvaliacoes.value.length);
const buscandoAvaliacoes = ref(false);
watch(() => props.reviews, (lista) => {
    listaAvaliacoes.value = [...lista];
    avaliacoesVisiveis.value = ehCelular ? 6 : 20;
    ordemAvaliacoes.value = 'relevantes';
    totalDaOrdem.value = null;
});
const opcoesDeOrdem = computed(() => [
    { valor: 'relevantes', rotulo: 'Mais relevantes' },
    { valor: 'recentes', rotulo: 'Mais recentes' },
    ...(Number(props.reviewsResumo?.comFotos ?? 0) > 0 ? [{ valor: 'com_fotos', rotulo: 'Com fotos' }] : []),
]);
const trocarOrdem = async () => {
    const ordem = ordemAvaliacoes.value;
    avaliacoesVisiveis.value = ehCelular ? 6 : 20;
    avaliacoesAbertas.value = {};
    if (ordem === 'relevantes') {
        listaAvaliacoes.value = [...props.reviews];
        totalDaOrdem.value = null;
        return;
    }
    buscandoAvaliacoes.value = true;
    try {
        const response = await fetch(`/produtos/${props.product.slug}/avaliacoes?ordem=${ordem}&pular=0&quantidade=20`, { headers: { Accept: 'application/json' } });
        if (!response.ok) return;
        const dados = await response.json();
        if (ordemAvaliacoes.value !== ordem) return;
        listaAvaliacoes.value = dados.avaliacoes ?? [];
        totalDaOrdem.value = Number(dados.total ?? listaAvaliacoes.value.length);
    } catch {
        return;
    } finally {
        buscandoAvaliacoes.value = false;
    }
};
const reviewsNaTela = computed(() => listaAvaliacoes.value.slice(0, avaliacoesVisiveis.value));
const avaliacoesRestantes = computed(() => Math.max(0, totalAvaliacoes.value - avaliacoesVisiveis.value));
const carregarMaisAvaliacoes = async () => {
    if (buscandoAvaliacoes.value) return;
    const faltam = Math.min(avaliacoesVisiveis.value + 12, totalAvaliacoes.value) - listaAvaliacoes.value.length;
    if (faltam > 0) {
        buscandoAvaliacoes.value = true;
        try {
            const ordem = ordemAvaliacoes.value === 'relevantes' ? '' : `&ordem=${ordemAvaliacoes.value}`;
            const response = await fetch(`/produtos/${props.product.slug}/avaliacoes?pular=${listaAvaliacoes.value.length}${ordem}`, { headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            const dados = await response.json();
            const ids = new Set(listaAvaliacoes.value.map((review) => review.id));
            listaAvaliacoes.value.push(...(dados.avaliacoes ?? []).filter((review) => !ids.has(review.id)));
        } catch {
            return;
        } finally {
            buscandoAvaliacoes.value = false;
        }
    }
    avaliacoesVisiveis.value += 12;
};

// Cartão compacto (pedido do Lira 14/11/2026, igual ao da FerraKora): texto da avaliação cortado em
// 4 linhas, com "ver mais"; uma avaliação comprida ocupava a tela inteira do celular.
const TEXTO_CURTO = 110;
const avaliacoesAbertas = ref({});
const textoComprido = (review) => String(review.comment ?? '').length > TEXTO_CURTO;

// No celular o vídeo da avaliação não baixa nada até o toque (pedido 2026-10-23):
// a miniatura é só o quadrado com o play; o 1º quadro custava ~2 MB por página.

// Foto da avaliação ampliada dentro da loja (antes abria o site da Shopee).
const ehVideo = (midia) => /\.(mp4|mov|webm|m4v)(\?|$)/i.test(midia?.image_url ?? '');
const fotoAberta = ref(null);
// `largo`: imagem horizontal (quadro dos livros) abre maior que a foto da avaliação.
const abrirFoto = (imagens, indice, largo = false) => { fotoAberta.value = { imagens, indice, largo }; };
// Foto de um cartão de avaliação: o lightbox mostra junto o nome, as estrelas e o texto dela.
const comAvaliacao = (review) => (review.images ?? []).map((image) => ({
    ...image,
    avaliacao: { id: review.id, nome: review.reviewer_display_name, rating: Number(review.rating), comment: review.comment },
}));
const abrirFotoDaAvaliacao = (review, indice) => abrirFoto(comAvaliacao(review), indice);
// Carrossel de fotos dos clientes (01/12/2026): cada foto já vem com a avaliação de onde saiu.
const fotosCarrossel = computed(() => props.fotosAvaliacoes ?? []);
const legendaAberta = computed(() => fotoAberta.value?.imagens?.[fotoAberta.value.indice]?.avaliacao ?? null);
// "Escrever avaliação": quem comprou e ainda não avaliou abre o formulário daqui; os outros vão para
// "Avaliar compras" (login e a lista do que comprou). Quem já avaliou não vê o botão.
const podeEscrever = computed(() => props.canReview && !props.hasReviewed);
const linkEscrever = computed(() => (props.hasReviewed || podeEscrever.value ? null : '/avaliar'));
// Nota com vírgula, como no resto da loja ("5,0").
const notaFormatada = computed(() => ratingAvg.value.toFixed(1).replace('.', ','));

// Quadro dos livros: imagem do grupo (admin) ou a padrão das costas.
const livrosQuadroSrc = computed(() => props.livrosQuadro || '/images/promocoes/livros-revista-cama.webp');
const livrosQuadroAlt = computed(() => (props.livrosQuadro
    ? `Guias digitais da KazaKora em tablets: ${props.livrosDigitais.map((l) => l.titulo).join(', ')}`
    : 'Três guias digitais grátis da KazaKora em tablets, com capa de revista: Sentou, doeu? Dor nas costas de quem trabalha sentado; Travou a lombar? O que fazer nas primeiras 48 horas; Acordou com dor? O problema pode estar na sua noite'));
const fecharFoto = () => { fotoAberta.value = null; };
const passarFoto = (passo) => {
    if (!fotoAberta.value) return;
    const total = fotoAberta.value.imagens.length;
    fotoAberta.value = { ...fotoAberta.value, indice: (fotoAberta.value.indice + passo + total) % total };
};
const teclaFoto = (evento) => {
    if (!fotoAberta.value) return;
    if (evento.key === 'Escape') fecharFoto();
    if (evento.key === 'ArrowRight') passarFoto(1);
    if (evento.key === 'ArrowLeft') passarFoto(-1);
};
onMounted(() => window.addEventListener('keydown', teclaFoto));
onUnmounted(() => window.removeEventListener('keydown', teclaFoto));

// COMPRAR AGORA da caixa (ou o aviso de esgotado). A barra do rodapé é só do
// celular (pedido 2026-10-24); no computador quem fica preso é este botão.
const botaoCompraEl = ref(null);

// Caixa de compra como na Mavo (pedido 2026-10-23): no computador ela rola com a
// página até o fim dela aparecer e trava com o pé no rodapé da tela, enquanto a
// coluna da esquerda segue rolando. Caixa menor que a tela fica presa embaixo do
// cabeçalho. O topo do sticky é recalculado quando a caixa muda de altura (CEP,
// variação) ou a janela muda de tamanho.
const MARGEM_CAIXA = 16;
const compraEl = ref(null);
const topoCompra = ref(null);
const alturaAcao = ref(0);
let observadorCaixa = null;
const ajustarTopoCompra = () => {
    const caixa = compraEl.value;
    if (!caixa) return;
    const cabecalho = document.querySelector('.loja-topo')?.offsetHeight ?? 0;
    topoCompra.value = Math.min(cabecalho + MARGEM_CAIXA, window.innerHeight - caixa.offsetHeight - MARGEM_CAIXA);
    // Altura do COMPRAR preso no rodapé: as cores ficam presas logo acima dele (06/12/2026).
    const acao = caixa.querySelector(':scope > .acao');
    alturaAcao.value = acao && getComputedStyle(acao).position === 'sticky' ? acao.offsetHeight : 0;
};
onMounted(() => {
    ajustarTopoCompra();
    window.addEventListener('resize', ajustarTopoCompra, { passive: true });
    if ('ResizeObserver' in window && compraEl.value) {
        observadorCaixa = new ResizeObserver(ajustarTopoCompra);
        observadorCaixa.observe(compraEl.value);
    }
});
onUnmounted(() => {
    window.removeEventListener('resize', ajustarTopoCompra);
    observadorCaixa?.disconnect();
});
const showReviewModal = ref(false);
const reviewForm = useForm({ rating: 5, comment: '' });
const submitReview = () => {
    reviewForm.post(`/produtos/${props.product.id}/avaliacoes`, {
        preserveScroll: true,
        onSuccess: () => {
            showReviewModal.value = false;
            reviewForm.reset();
        },
    });
};

// Página de brinquedo (pedido do Lira 24/11/2026) ------------------------------
// Sem título próprio, o nome do anúncio sem o "+ PDF para Colorir" do fim: na página de brinquedo o PDF
// só aparece no checkout (PaginaBrinquedo::PROIBIDAS).
const semBrindeNoNome = (nome) => String(nome ?? '').replace(/\s*\+\s*(livro\s+)?pdf\b.*$/i, '').trim() || nome;
// Quatro "chips" coloridos abaixo das estrelas: os benefícios do anúncio (título + texto curto).
const chipsBrinquedo = computed(() => {
    // Chips curtos próprios (comparativo.chips) quando o anúncio tiver; senão, os benefícios.
    const fonte = props.paginaBrinquedo?.chips?.length ? props.paginaBrinquedo.chips
        : (anuncio.value?.comparativo?.chips?.length ? anuncio.value.comparativo.chips : (anuncio.value?.beneficios ?? []));
    const beneficios = fonte.map((item) => [semEmoji(item[0]), semEmoji(item[1] ?? '')]);
    const base = beneficios.length ? beneficios : highlights.value.map((item) => [semEmoji(item), '']);
    return base.slice(0, 4).map(([titulo, texto]) => ({ titulo, texto: texto.length > 42 ? `${texto.slice(0, 40).replace(/\s+\S*$/, '')}…` : texto }));
});
// Cronômetro do card de oferta (dias, horas e minutos até o fim da data "ate" da oferta).
const agora = ref(Date.now());
let relogio = null;
onMounted(() => { if (brinquedo.value) relogio = setInterval(() => { agora.value = Date.now(); }, 1000); });
onUnmounted(() => clearInterval(relogio));
const contagem = computed(() => {
    if (!oferta.value?.ate) return null;
    const falta = Date.parse(`${oferta.value.ate}T23:59:59-03:00`) - agora.value;
    if (!(falta > 0)) return null;
    const segundos = Math.floor(falta / 1000);
    const minutos = Math.floor(segundos / 60);
    // Segundos sempre à mostra (pedido do Lira 25/11/2026): o cliente vê o relógio andando.
    return { dias: Math.floor(minutos / 1440), horas: String(Math.floor((minutos % 1440) / 60)).padStart(2, '0'), min: String(minutos % 60).padStart(2, '0'), seg: String(segundos % 60).padStart(2, '0') };
});
// Black Friday real na caixa de kits (pedido do Lira 29/11/2026, como a faixa da referência, mas verdadeira):
// o preço do kit com o cupom automático e o cronômetro até o fim cadastrado do cupom (loja.blackfriday_ate).
const fimCupomBf = computed(() => (cupomBf.value?.fim ? Date.parse(cupomBf.value.fim) : NaN));
const contagemBf = computed(() => {
    const falta = fimCupomBf.value - agora.value;
    if (!(falta > 0)) return null;
    const segundos = Math.floor(falta / 1000);
    const minutos = Math.floor(segundos / 60);
    return { dias: Math.floor(minutos / 1440), horas: String(Math.floor((minutos % 1440) / 60)).padStart(2, '0'), min: String(minutos % 60).padStart(2, '0'), seg: String(segundos % 60).padStart(2, '0') };
});
const cartaoBfCupom = computed(() => (brinquedo.value && cupomBf.value && !cupomSecundario.value && contagemBf.value ? cupomBf.value : null));
// Aviso de entrega do conteúdo da página (pagina_brinquedo.avisos, 29/11/2026): o primeiro ainda no prazo
// ("ate" = último dia, inclusive, horário de Brasília). Passou a data, some sozinho.
// Fora da página de brinquedo, os avisos vêm do conteúdo do anúncio (comparativo.avisos, mesmo formato; travesseiro
// 09/12/2026: "Chega antes do Natal: peça até 15/12").
const avisoEntrega = computed(() => {
    const doConteudo = brinquedo.value ? props.paginaBrinquedo?.avisos : anuncio.value?.comparativo?.avisos;
    const lista = Array.isArray(doConteudo) ? doConteudo : [];
    return lista.find((a) => a?.texto && (!a.ate || Date.parse(`${a.ate}T23:59:59-03:00`) > agora.value)) ?? null;
});
// Botões das seções (pedido do Lira 25/11/2026, como na Plopp): na página de brinquedo a tela para
// com a faixa da oferta no alto, os kits, o Comprar e os cartões de garantia logo abaixo, à vista.
const irParaCompra = () => {
    const caixa = document.getElementById('comprar');
    const alvo = (brinquedo.value && (caixa?.querySelector('.pb-bf') || caixa?.querySelector('.kb-lista, .kb-kit'))) || caixa;
    if (!alvo) return;
    const topo = document.querySelector('header')?.getBoundingClientRect().height ?? 0;
    const y = alvo.getBoundingClientRect().top + window.scrollY - topo - 12;
    window.scrollTo({ top: Math.max(0, y), behavior: rolarSuave() ? 'smooth' : 'auto' });
};
// Maior desconto real entre os kits (preço "de" x "por"), para o card de campanha da página de brinquedo.
const maiorDescontoKits = computed(() => {
    const lista = opcoesVariacao.value.length ? opcoesVariacao.value : [props.product];
    return lista.reduce((maior, item) => {
        const de = Number(item.preco_de ?? 0);
        const por = Number(item.final_price ?? 0);
        return de > por && por > 0 ? Math.max(maior, Math.floor((1 - por / de) * 100)) : maior;
    }, 0);
});
// Efeitos de entrada ao rolar e barra fixa escura de compra (só na página de brinquedo).
const barraBrinquedo = ref(false);
const parcelasAbertas = ref(false);
const tabelaParcelas = computed(() => tabelaDeParcelas(precoPor.value, page.props.parcelamento));
let pararEntradas = null;
let pararBarra = null;
onMounted(async () => {
    if (!brinquedo.value) return;
    await nextTick();
    pararEntradas = ligarEntradas(document.querySelector('.pg-brinquedo'));
    pararBarra = vigiarBotaoCompra(() => botaoCompraEl.value, (passou) => { barraBrinquedo.value = passou; });
});
onUnmounted(() => { pararEntradas?.(); pararBarra?.(); });
// Computador: a foto grande termina na mesma linha que a base dos 4 selos da caixa (como a referência);
// a foto preenche a altura (object-fit). Acompanha quando a caixa muda de altura. No celular, empilhado.
let observadorAltura = null;
const alinharGaleria = () => {
    // Galeria igual à da página normal da KazaKora (pedido do Lira 07/12/2026): sem esticar a foto.
    return;
    const foto = document.querySelector('.pg-brinquedo .galeria .foto');
    const selos = compraEl.value?.querySelector('.pb-selos');
    if (!foto || !selos) return;
    if (window.innerWidth <= 900) { foto.style.height = ''; foto.style.aspectRatio = ''; return; }
    foto.style.height = '';
    const altura = selos.getBoundingClientRect().bottom - foto.getBoundingClientRect().top;
    if (altura > 200) { foto.style.aspectRatio = 'auto'; foto.style.height = `${Math.round(altura)}px`; }
};
onMounted(async () => {
    if (!brinquedo.value) return;
    await nextTick();
    alinharGaleria();
    window.addEventListener('resize', alinharGaleria, { passive: true });
    if ('ResizeObserver' in window && compraEl.value) { observadorAltura = new ResizeObserver(alinharGaleria); observadorAltura.observe(compraEl.value); }
    document.fonts?.ready?.then(alinharGaleria);
});
onUnmounted(() => { window.removeEventListener('resize', alinharGaleria); observadorAltura?.disconnect(); });
// Cartões "Monte o kit" no fim da página: marca o kit e sobe para a oferta (faixa, kits,
// Comprar e cartões de garantia), como na Plopp (pedido do Lira 25/11/2026).
const escolherKit = (kit, rolar = false) => {
    escolherVariacao(kit);
    kzmAcao(`kit:${kit.id}`);
    if (rolar) nextTick(() => irParaCompra());
};

</script>

<template>
    <Head :title="`${product.nome_produto || product.seo_title || product.name} | KazaKora`">
        <meta v-if="previa" head-key="robots" name="robots" content="noindex, nofollow">
    </Head>

    <AppLayout :sem-faixa-topo="brinquedo" :logo-topo="null" :listra-topo="brinquedo">
        <div class="pd2" :class="{ 'pg-brinquedo': brinquedo }">
            <div v-if="previa" class="bg-gray-900 px-4 py-2 text-center text-sm font-semibold text-white" role="status">
                Prévia: produto desligado. Só a equipe logada vê esta página.
            </div>
            <!-- Faixa amarela do topo -->
            <div class="faixa">
                <span><i class="fas fa-truck-fast"></i> FRETE GRÁTIS</span>
                <span class="sep">|</span>
                <span><i class="fas fa-lock"></i> COMPRA 100% SEGURA</span>
            </div>

            <div class="wrap">
                <nav class="migalhas" aria-label="Você está em">
                    <Link href="/">Início</Link>
                    <template v-if="product.category">
                        &nbsp;/&nbsp;<Link :href="`/?search=${encodeURIComponent(product.category.name)}`">{{ product.category.name }}</Link>
                    </template>
                    &nbsp;/&nbsp;<span>{{ product.nome_produto || product.name }}</span>
                </nav>

                <div class="grade">
                    <!-- COLUNA PRINCIPAL (60%) -->
                    <main class="col-principal">
                        <section class="card galeria-card">
                            <div class="galeria" :class="{ 'sem-miniaturas': mediaItems.length < 2 }">
                                <div class="foto" data-kzm="foto" @click="activeMedia && (isLightboxOpen = true)" @touchstart="onTouchStart" @touchend="onTouchEnd">
                                    <!-- Favorito no canto da foto desligado (pedido do Lira 2026-10-23); para voltar, descomente.
                                    <button type="button" class="fav fav-foto" :class="{ 'favorito-ativo': ehFavorito(product.id) }" :aria-pressed="ehFavorito(product.id)"
                                        :aria-label="ehFavorito(product.id) ? 'Tirar dos favoritos' : 'Adicionar aos favoritos'" @click.stop="toggleFavorite(product.id)">
                                        <i :class="ehFavorito(product.id) ? 'fas fa-check' : 'far fa-heart'"></i>
                                    </button>
                                    -->
                                    <img v-if="fotoModelo" :src="fotoModelo" :alt="`${product.name} — outro modelo`">
                                    <template v-else-if="activeMedia?.type === 'video'">
                                        <video v-if="isVideoStarted" ref="videoEl" :src="activeMedia.src" :poster="videoPoster" controls playsinline preload="auto" @click.stop></video>
                                        <button v-else type="button" class="capa-video" data-kzm="video" aria-label="Assistir ao vídeo do produto" @click.stop="startVideo">
                                            <img v-if="videoPoster" :src="videoPoster" :srcset="videoPosterSrcset" :sizes="videoPosterSrcset ? FOTO_SIZES : null" :alt="`${product.name} — vídeo`" fetchpriority="high">
                                            <video v-else v-video-preguicoso :src="activeMedia.src" muted playsinline preload="none"></video>
                                            <span class="play grande"><i class="fas fa-play"></i></span>
                                        </button>
                                    </template>
                                    <img v-else-if="activeMedia" :src="activeMedia.src" :srcset="activeMedia.srcset" :sizes="activeMedia.srcset ? FOTO_SIZES : null" :alt="`${product.name} — foto ${activeIndex + 1}`" fetchpriority="high">
                                    <div v-else class="vazio"><i class="fas fa-box-open"></i></div>
                                    <span v-if="false" class="pb-contador" aria-hidden="true">{{ activeIndex + 1 }} / {{ mediaItems.length }}</span>

                                    <template v-if="mediaItems.length > 1">
                                        <button type="button" class="seta esq" data-kzm="galeria-seta" aria-label="Mídia anterior" @click.stop="goPrev"><i class="fas fa-chevron-left"></i></button>
                                        <button type="button" class="seta dir" data-kzm="galeria-seta" aria-label="Próxima mídia" @click.stop="goNext"><i class="fas fa-chevron-right"></i></button>
                                    </template>
                                </div>
                                <div v-if="mediaItems.length > 1" ref="miniaturasEl" class="miniaturas">
                                    <button v-for="(item, index) in mediaItems" :key="index" type="button"
                                        :aria-label="`Ver ${item.type === 'video' ? 'vídeo' : 'foto ' + (index + 1)}`"
                                        :aria-current="index === activeIndex" :data-kzm="`galeria:${index + 1}`" :class="{ 'da-variacao': escolhida && item.variantId === escolhida.id }" @click="activeIndex = index">
                                        <template v-if="item.type === 'video'">
                                            <img v-if="videoPoster" :src="videoPoster" alt="">
                                            <video v-else v-video-preguicoso :src="item.src" muted preload="none"></video>
                                            <span class="play"><i class="fas fa-play"></i></span>
                                        </template>
                                        <img v-else :src="item.mini || item.thumb || item.src" alt="" loading="lazy">
                                    </button>
                                </div>
                            </div>
                        </section>

                        <!-- BOX DE COMPRA (fica à direita no computador; no celular entra aqui, logo depois da galeria) -->
                        <aside id="comprar" ref="compraEl" class="card compra" :style="{ ...(topoCompra !== null ? { top: `${topoCompra}px` } : {}), '--altura-acao': `${alturaAcao}px` }">
                            <!-- Caixa de compra no formato da Mavo (tarefa 2656, print de 23/10 21h), com
                                 os números reais: vendidos, oferta no ar, nota, estoque e desconto do Pix. -->
                            <div class="condicao">
                                <!-- T1.1 (04/12/2026): sem EXCLUSIVO e sem POR TEMPO LIMITADO fixos; só dado real. -->
                                <span v-if="produtoNovo || vendidosLegenda" class="cond-texto"><template v-if="produtoNovo">Novo</template><template v-if="produtoNovo && vendidosLegenda"> | </template>{{ vendidosLegenda }}</span>
                            </div>

                            <!-- H1 com o nome do produto (auditoria 04/12/2026, SEO); a headline emocional vira o subtítulo. -->
                            <h1>{{ brinquedo ? (paginaBrinquedo?.titulo || semBrindeNoNome(selecionada.name)) : (product.nome_produto || selecionada.name) }}</h1>
                            <p v-if="!brinquedo && product.nome_produto" class="lead">{{ selecionada.name }}</p>

                            <!-- Três checks logo abaixo do título, antes das estrelas e do preço (pedido 2026-10-23). -->
                            <ul v-if="!brinquedo && highlights.length" class="checks">
                                <li v-for="(item, index) in highlights" :key="index"><i class="fas fa-check"></i> {{ item }}</li>
                            </ul>

                            <!-- Linha de estrelas abaixo do título e dos checks, como na Mavo (tarefa 2656, print
                                 das 21h22). Sem avaliação real a linha não aparece (pedido do Lira 26/11/2026: nada de
                                 estrelas vazias nem "(0 Avaliações)"), e nunca nota inventada. -->
                            <component v-if="reviewsCount > 0" :is="showReviews ? 'a' : 'span'" :href="showReviews ? '#avaliacoes' : undefined" class="nota" :class="{ 'sem-aval': reviewsCount === 0 }">
                                <span class="estrelas" aria-hidden="true"><i v-for="n in 5" :key="n" :class="n <= stars(ratingAvg) ? 'fas fa-star' : 'far fa-star'"></i></span>
                                <span v-if="reviewsCount > 0" class="media">{{ notaTexto }}</span>
                                <span class="qtd-aval-topo">({{ reviewsCount }} {{ reviewsCount === 1 ? 'Avaliação' : 'Avaliações' }})</span>
                            </component>

                            <!-- Fotos de clientes (05/12/2026): faixa curta com as fotos das avaliações reais, perto do preço. -->
                            <div v-if="!brinquedo && fotosClientes.length" class="fotos-clientes" data-fotos-clientes>
                                <a v-if="showReviews" href="#avaliacoes" class="fotos-clientes-titulo">Fotos de clientes <span>ver avaliações</span></a>
                                <span v-else class="fotos-clientes-titulo">Fotos de clientes</span>
                                <div class="fotos-clientes-lista">
                                    <button v-for="(image, indice) in fotosClientes" :key="image.id" type="button" class="foto-btn"
                                        :aria-label="`Ver foto ${indice + 1} de cliente`" @click="abrirFoto(fotosClientes, indice)">
                                        <img :src="image.thumb_url || miniaturaAvaliacao(image.image_url)" alt="" width="56" height="56" loading="lazy" decoding="async">
                                    </button>
                                </div>
                            </div>

                            <ul v-if="brinquedo && chipsBrinquedo.length" class="pb-chips">
                                <li v-for="(chip, index) in chipsBrinquedo" :key="index" :class="`cor-${['verde', 'azul', 'laranja', 'amarelo'][index % 4]}`">
                                    <Cubo class="pb-chip-cubo" :cor="['verde', 'azul', 'laranja', 'amarelo'][index % 4]" :tamanho="26" />
                                    <span><strong>{{ chip.titulo }}</strong><small v-if="chip.texto">{{ chip.texto }}</small></span>
                                </li>
                            </ul>

                            <hr class="divisor">

                            <!-- Oferta do produto em destaque, acima do preço (pedido do Lira 14/11/2026). Uma caixa só,
                                 lida do cadastro (comparativo.oferta); sem oferta no ar não aparece nada. -->
                            <!-- Página de brinquedo em dezembro (pedido do Lira 01/12/2026): card de Natal falando com quem
                                 compra presente; o % é o maior desconto REAL entre os kits (de/por). -->
                            <div v-if="brinquedo" class="pb-bf pb-natal" data-oferta-produto>
                                <div class="pb-bf-txt">
                                    <!-- Texto próprio do conteúdo da página (pagina_brinquedo.natal = {tag, titulo, texto}, 07/12/2026):
                                         palavras de oferta, sem "% OFF" (regra das páginas de brinquedo). Sem ele, o card de sempre. -->
                                    <template v-if="paginaBrinquedo?.natal?.titulo">
                                        <span class="pb-natal-tag">{{ paginaBrinquedo.natal.tag || 'Presente de Natal' }}</span>
                                        <b>{{ paginaBrinquedo.natal.titulo }}</b>
                                        <small v-if="paginaBrinquedo.natal.texto">{{ paginaBrinquedo.natal.texto }}</small>
                                    </template>
                                    <template v-else>
                                        <span class="pb-natal-tag">Oferta de Natal</span>
                                        <b>Garanta o seu antes do Natal</b>
                                        <small>Ofertas de Natal<template v-if="maiorDescontoKits > 0">: até {{ maiorDescontoKits }}% OFF {{ variations.length ? 'nos kits' : 'neste brinquedo' }}</template></small>
                                    </template>
                                </div>
                                <svg class="pb-natal-presente" viewBox="0 0 48 48" aria-hidden="true">
                                    <rect x="6" y="20" width="36" height="24" rx="3" fill="#ef4136" />
                                    <rect x="3" y="13" width="42" height="10" rx="3" fill="#ff5a4e" />
                                    <rect x="21" y="13" width="6" height="31" fill="#ffc21a" />
                                    <path d="M24 13c-3-7-12-9-12-3 0 3 6 3 12 3zm0 0c3-7 12-9 12-3 0 3-6 3-12 3z" fill="#21a346" />
                                </svg>
                            </div>
                            <!-- Mesmo formato do card de Natal dos brinquedos (pedido do Lira 04/12/2026: "coloca assim"):
                                 faixa listrada, selo piscando, título e uma linha só (as faixas da oferta), presente à direita. -->
                            <div v-if="oferta && !brinquedo" class="oferta-bf" data-oferta-produto>
                                <div class="oferta-bf-txt">
                                    <span class="oferta-bf-tag">{{ oferta.tag && !/estoque|acaband|limitad|exclusiv/i.test(oferta.tag) ? oferta.tag : 'Oferta de Natal' }}</span>
                                    <b>{{ oferta.titulo }}</b>
                                    <small v-if="oferta.faixas?.length">{{ oferta.faixas.map((faixa) => `${faixa.rotulo}: ${faixa.valor}`).join(' · ') }}</small>
                                    <small v-else-if="oferta.texto">{{ oferta.texto }}</small>
                                </div>
                                <svg class="oferta-bf-presente" viewBox="0 0 48 48" aria-hidden="true">
                                    <rect x="6" y="20" width="36" height="24" rx="3" fill="#ef4136" />
                                    <rect x="3" y="13" width="42" height="10" rx="3" fill="#ff5a4e" />
                                    <rect x="21" y="13" width="6" height="31" fill="#ffc21a" />
                                    <path d="M24 13c-3-7-12-9-12-3 0 3 6 3 12 3zm0 0c3-7 12-9 12-3 0 3-6 3-12 3z" fill="#21a346" />
                                </svg>
                            </div>

                            <!-- Hierarquia do preço (auditoria pedida pelo Lira 04/12/2026): o preço no Pix em destaque,
                                 depois "ou R$ X em até 12x de R$ Y" e por último o "de" pequeno e riscado. -->
                            <div v-if="!(brinquedo && variations.length) && !cartoes" class="preco">
                                <span v-if="cupomSecundario" class="a-partir">Por</span>
                                <span v-if="aPartirDe" class="a-partir">A partir de</span>
                                <div class="linha-por">
                                    <span v-if="pixDestaque" class="por por-pix" data-preco-pix-destaque>{{ formatPrice(precoPix) }} <small>no Pix</small></span>
                                    <span v-else class="por">{{ formatPrice(precoPor) }}</span>
                                    <span v-if="percentualTotal > 0" class="selo-desconto" :aria-label="`${percentualTotal}% de desconto`"><i class="fas fa-arrow-down" aria-hidden="true"></i>{{ percentualTotal }}%</span>
                                </div>
                                <div v-if="cupomSecundario" class="linha-cupom-bf" data-preco-cupom>com cupom <b>{{ cupomBf.code }}</b>: <b>{{ formatPrice(cupomBf.por) }}</b></div>
                                <div v-else-if="cupomBf" class="linha-cupom-bf" data-preco-cupom>com cupom <b>{{ cupomBf.code }}</b></div>
                                <div v-if="pixDestaque" class="a-vista" data-preco-a-vista>ou <b>{{ formatPrice(precoPor) }}</b><template v-if="parcela"> em até {{ parcela.parcelas }}x de <b>{{ formatPrice(parcela.valor) }}</b></template></div>
                                <div v-else-if="parcela" class="parc"><i class="far fa-credit-card" aria-hidden="true"></i> em até {{ parcela.parcelas }}x de <strong>{{ formatPrice(parcela.valor) }}</strong></div>
                                <div v-else-if="!page.props.parcelamento?.length" class="parc"><i class="far fa-credit-card" aria-hidden="true"></i> em até {{ PARCELAS }}x</div>
                                <div v-if="cupomBf && precoPix !== null" class="linha-pix" data-preco-pix-cupom>
                                    <i class="fa-brands fa-pix" aria-hidden="true"></i> No Pix: <b>{{ formatPrice(precoPix) }}</b>
                                </div>
                                <span v-if="precoDe" class="de de-pequeno"><template v-if="cupomBf">De </template><template v-else>de </template>{{ formatPrice(precoDe) }}</span>
                            </div>

                            <div v-if="leveDoisPreco !== null" class="leve-dois" data-leve-dois>
                                <i class="fa-solid fa-tags" aria-hidden="true"></i>
                                <span>Compre 1, o 2º sai por <b>{{ formatPrice(leveDoisPreco) }}</b>. O desconto entra sozinho no checkout.</span>
                                <button type="button" class="leve-dois-botao" :disabled="buyingNow" @click="levarDois">Quero 2</button>
                            </div>

                            <div v-if="modelos.length > 1" class="variacoes modelos">
                                <span class="subtitulo">Modelo: <span class="valor-escolhido">{{ modelos.find((modelo) => modelo.atual)?.rotulo }}</span></span>
                                <div class="opcoes">
                                    <template v-for="modelo in modelos" :key="modelo.id">
                                        <span v-if="modelo.atual" class="opcao atual" aria-current="page">{{ modelo.rotulo }}</span>
                                        <Link v-else :href="modelo.url" class="opcao" @click="escolherModelo(modelo, $event)">{{ modelo.rotulo }}</Link>
                                    </template>
                                </div>
                            </div>

                            <!-- Página de brinquedo: as variações viram kits em cartões (selo, de/por, por brinquedo, economia). -->
                            <div v-if="brinquedo && variations.length" ref="variacoesEl" class="pb-escolha">
                                <span class="subtitulo">Escolha seu kit</span>
                                <KitsBrinquedo :opcoes="opcoesKits" :escolhida-id="escolhida?.id ?? null" :nota="semEmoji(paginaBrinquedo?.kits?.nota ?? '')" @escolher="escolherKit" />
                                <div class="pb-pagamento">
                                    <span v-if="precoPix !== null && seloPix"><i class="pb-pag-icone pix" aria-hidden="true"><i class="fa-brands fa-pix"></i></i><small>No Pix</small><b>{{ formatPrice(precoPix) }}</b></span>
                                    <span v-else><i class="pb-pag-icone pix" aria-hidden="true"><i class="fa-brands fa-pix"></i></i><small>Aceitamos</small><b>Pix</b></span>
                                    <button type="button" class="pb-pag-parcelas" :aria-expanded="parcelasAbertas" aria-controls="pb-parcelas" @click="parcelasAbertas = !parcelasAbertas"><i class="pb-pag-icone cartao" aria-hidden="true"><Icone nome="credit-card" :tamanho="18" /></i><small>Parcele em até</small><b v-if="parcela">{{ parcela.parcelas }}x {{ formatPrice(parcela.valor) }}</b><b v-else>{{ PARCELAS }}x</b><Icone class="pb-pag-seta" nome="chevron-down" :tamanho="16" /></button>
                                    <div v-if="parcelasAbertas" id="pb-parcelas" class="pb-parcelas">
                                        <div v-for="linha in tabelaParcelas" :key="linha.parcelas"><span>{{ linha.parcelas }}x de {{ formatPrice(linha.valor) }}</span><span>{{ linha.juros ? `total ${formatPrice(linha.total)}` : 'sem juros' }}</span></div>
                                    </div>
                                </div>
                            </div>

                            <!-- Opções em cartões (pedido do Lira 26/11/2026): o mesmo formato do "Escolha seu kit" do livro. -->
                            <div v-else-if="cartoes" ref="variacoesEl" class="oc-escolha" data-opcoes-cartoes>
                                <span class="subtitulo">{{ cartoes.titulo }}</span>
                                <OpcoesEmCartoes :opcoes="opcoesVariacao" :cartoes="cartoes" :escolhida-id="escolhida?.id ?? null" @escolher="escolherVariacao" />
                                <div class="oc-pagamento">
                                    <span v-if="precoPix !== null"><i class="oc-pag-icone pix" aria-hidden="true"><i class="fa-brands fa-pix"></i></i><small>No Pix</small><b data-oc-pix>{{ formatPrice(precoPix) }}</b></span>
                                    <span v-else><i class="oc-pag-icone pix" aria-hidden="true"><i class="fa-brands fa-pix"></i></i><small>Aceitamos</small><b>Pix</b></span>
                                    <button type="button" class="oc-pag-parcelas" :aria-expanded="parcelasAbertas" aria-controls="oc-parcelas" @click="parcelasAbertas = !parcelasAbertas"><i class="oc-pag-icone cartao" aria-hidden="true"><Icone nome="credit-card" :tamanho="18" /></i><small>Parcele em até</small><b v-if="parcela">{{ parcela.parcelas }}x {{ formatPrice(parcela.valor) }}</b><b v-else>{{ PARCELAS }}x</b><Icone class="oc-pag-seta" nome="chevron-down" :tamanho="16" /></button>
                                    <div v-if="parcelasAbertas" id="oc-parcelas" class="oc-parcelas">
                                        <div v-for="linha in tabelaParcelas" :key="linha.parcelas"><span>{{ linha.parcelas }}x de {{ formatPrice(linha.valor) }}</span><span>{{ linha.juros ? `total ${formatPrice(linha.total)}` : 'sem juros' }}</span></div>
                                    </div>
                                </div>
                            </div>

                            <div v-else-if="variations.length" ref="variacoesEl" class="variacoes" :class="{ 'com-alerta': alertaVariacao }">
                                <span class="subtitulo">{{ rotuloVariacao }}: <span class="valor-escolhido">{{ escolhida ? (escolhida.variation || escolhida.name) : '' }}</span>
                                    <span v-if="alertaVariacao" :key="alertaVariacao" class="alerta-variacao" role="alert"><i class="fas fa-circle-exclamation"></i> Escolha a sua variação</span>
                                </span>
                                <div class="opcoes">
                                    <button v-for="variant in opcoesVariacao" :key="variant.id" type="button"
                                        class="opcao" :class="{ atual: variant.id === escolhida?.id, esgotada: variant.stock < 1 }"
                                        :aria-pressed="variant.id === escolhida?.id" :data-kzm="nomeKzm('variacao', variant.variation || variant.name)" @click="escolherVariacao(variant)">
                                        {{ variant.variation || variant.name }}
                                        <small v-if="economiaVariacao(variant)" class="economia-variacao">{{ formatPrice(Math.round(Number(variant.final_price) / unidadesDa(variant) * 100) / 100) }} cada · economize {{ formatPrice(economiaVariacao(variant)) }}</small>
                                    </button>
                                </div>
                            </div>

                            <!-- Escada de kits (26/11/2026): os kits da oferta, cada um com a página dele. -->
                            <KitsEscada v-if="kits" :kits="kits" formato="lista" />

                            <!-- Kits (pedido 2026-10-23): "2 unidades · 9% OFF" com o desconto já
                                 cadastrado; o clique escolhe a quantidade e o total atualiza. -->
                            <div v-if="faixasVisiveis.length" class="leve-mais">
                                <span class="subtitulo">Leve mais, pague menos</span>
                                <ul>
                                    <li v-for="tier in faixasVisiveis" :key="tier.id">
                                        <button type="button" class="kit" :aria-pressed="quantity === tier.min_quantity" :data-kzm="`variacao:kit-${tier.min_quantity}`" @click="setQuantity(tier.min_quantity)">
                                            <span>{{ tier.min_quantity }} unidades · <b class="kit-off">{{ Math.round(Number(tier.discount_percentage)) }}% OFF</b></span>
                                            <strong>{{ formatPrice(unitPriceForQuantity(tier.min_quantity)) }}/un.</strong>
                                        </button>
                                    </li>
                                </ul>
                            </div>

                            <template v-if="inStock">
                                <div v-if="estoqueBaixo" ref="estoqueEl" class="estoque-baixo">
                                    <p><b>Só <span class="num" :class="{ fundo: estoqueFundo, vermelho: estoqueVermelho }">{{ estoqueBaixo }}</span> {{ estoqueBaixo === 1 ? 'unidade' : 'unidades' }}!</b> {{ complementoEstoque }}</p>
                                    <div class="estoque-barra" role="progressbar" :aria-valuenow="estoqueBaixo" aria-valuemin="0" :aria-valuemax="ESTOQUE_BAIXO":aria-label="`Estoque: ${estoqueBaixo} unidades`">
                                        <span :style="{ width: `${barraEstoque}%` }"></span>
                                    </div>
                                </div>
                                <!-- Kit na Black Friday: o total com o cupom somado ao desconto do kit (conta do servidor). -->
                                <p v-if="faixasVisiveis.length && quantity > 1 && cupomBfQtd" class="total" data-total-cupom>Total: <s>{{ formatPrice(cupomBfQtd.de) }}</s> <strong>{{ formatPrice(cupomBfQtd.por) }}</strong> com cupom {{ cupomBfQtd.code }}<span v-if="cupomBfQtd.pix !== null" class="total-pix"> ou <b>{{ formatPrice(cupomBfQtd.pix) }}</b> no Pix</span></p>
                                <p v-else-if="faixasVisiveis.length && quantity > 1" class="total">Total: <strong>{{ formatPrice(currentTotal) }}</strong><span v-if="totalPix !== null" class="total-pix"> ou <b>{{ formatPrice(totalPix) }}</b> no Pix</span></p>
                            </template>
                            <p v-else ref="botaoCompraEl" class="esgotado">Produto esgotado</p>


                            <!-- Dois quadros, Frete e Devoluções, no lugar dos quatro selos (pedido do Lira 2026-10-26):
                                 "Frete Grátis para todo o Brasil." e, em verde, "Entrega Expressa para todas as regiões do Brasil";
                                 caminhão verde inclinado (fa-truck-fast) no círculo, igual ao do homolog. -->
                                                        <ul v-if="brinquedo" class="pb-selos">
                                <li><span class="cor-verde"><Icone nome="shield-check" :tamanho="22" /></span>{{ textoGarantia }}</li>
                                <li><span class="cor-azul"><Icone nome="truck" :tamanho="22" /></span>{{ isFreeShipping ? 'Frete grátis' : 'Envio com rastreio' }}</li>
                                <li><span class="cor-laranja"><Icone nome="arrow-left-right" :tamanho="22" /></span>Troca fácil</li>
                                <li><span class="cor-amarelo"><Icone nome="lock" :tamanho="22" /></span>Compra segura</li>
                            </ul>
                            <!-- Garantia e aviso de entrega do conteúdo do anúncio, junto do preço e do botão de compra, antes do frete (travesseiro 09/12/2026). -->
                            <div v-if="!brinquedo && (garantiaCompra || avisoEntrega)" class="perto-compra">
                                <p v-if="avisoEntrega" class="perto-compra-item natal" data-aviso-entrega><i :class="['fa-solid', avisoEntrega.icone_fa || 'fa-truck-fast']" aria-hidden="true"></i><span><b v-if="avisoEntrega.titulo">{{ avisoEntrega.titulo }}</b> {{ avisoEntrega.texto }}</span></p>
                                <p v-if="garantiaCompra" class="perto-compra-item" data-garantia-compra><i class="fa-solid fa-shield-heart" aria-hidden="true"></i><span>{{ garantiaCompra }}</span></p>
                            </div>
                            <!-- v-if próprio: o bloco perto-compra acima tem v-if, então v-else aqui se prenderia a ele. -->
                            <ul v-if="!brinquedo" class="fretefundo">
                                <li>
                                    <span class="selo-icone carrinho"><i class="fas fa-truck-fast" aria-hidden="true"></i></span>
                                    <span v-if="isFreeShipping && prazoFornecedor" data-prazo-fornecedor><b>Frete Grátis</b> para todo o Brasil.<br><span class="frete-regiao">{{ prazoFornecedor.chega }}</span></span>
                                    <span v-else-if="isFreeShipping"><b>Frete Grátis</b> para todo o Brasil.<br><span class="frete-regiao">Entrega Expressa para todas as regiões do Brasil</span></span>
                                    <span v-else><b>Entrega</b> para todo o Brasil.</span>
                                </li>
                                <li>
                                    <span class="selo-icone escudo"><i class="fas fa-shield-halved" aria-hidden="true"></i><i class="fas fa-check" aria-hidden="true"></i></span>
                                    <span><b>Devolução Grátis</b><br>Em até 7 dias após o recebimento<br>Estorno de 100% do seu dinheiro<br><b data-garantia>{{ textoGarantia }}</b></span>
                                </li>
                            </ul>

                            <!-- Calcular o prazo logo abaixo das bandeiras de pagamento (pedido do Lira 2026-10-23;
                                 antes ficava depois dos cards, na posição da Mavo); os selos ficam entre os dois. -->
                            <!-- Cálculo de frete/prazo escondido em todas as páginas de produto (pedido do Lira 2026-11-24):
                                 o frete aparece só no checkout. Para voltar, troque MOSTRAR_CALCULO_FRETE para true. -->
                            <form v-if="MOSTRAR_CALCULO_FRETE" ref="prazoCepEl" class="prazo-cep" @submit.prevent="consultarPrazo()">
                                <label for="cep-prazo">Calcular o prazo de entrega</label>
                                <div class="linha">
                                    <input id="cep-prazo" data-kzm="frete" :value="cep" type="text" inputmode="numeric" maxlength="9" placeholder="00000-000" autocomplete="postal-code" @input="onCepPrazo">
                                    <button type="submit" :disabled="consultandoPrazo">{{ consultandoPrazo ? '...' : 'calcular' }}</button>
                                </div>
                                <p v-if="enderecoPrazo && !erroPrazo" class="rua"><i class="fas fa-location-dot" aria-hidden="true"></i> {{ enderecoPrazo }}</p>
                                <p v-if="erroPrazo" class="erro">{{ erroPrazo }}</p>
                                <!-- Resposta na largura toda, centralizada e com "• GRÁTIS" (pedido do Lira 2026-10-24). -->
                                <div v-else-if="prazo" ref="resultadoPrazoEl">
                                    <!-- Opções em caixas de rádio, uma por linha, centralizadas (pedido do Lira 2026-10-24):
                                         grátis em verde, Entrega Expressa em laranja da logo; marcar uma desmarca as outras. -->
                                    <label v-for="opcao in opcoesEntrega" :key="opcao.id" class="opcao-frete" :class="[opcao.preco > 0 ? 'expressa' : 'verde', { marcado: escolhaFrete === opcao.id }]">
                                        <input v-model="escolhaFrete" type="radio" name="frete-produto" :value="opcao.id">
                                        <i class="fas" :class="['normal', 'fornecedor'].includes(opcao.tipo) ? 'fa-truck' : 'fa-truck-fast'" aria-hidden="true"></i><b class="nome">{{ opcao.nome }}</b><span>{{ opcao.chega }}</span>
                                        <span v-if="opcao.preco > 0 && opcao.excedente" class="valor">por <b>+ {{ formatPrice(opcao.preco) }}</b></span>
                                        <span v-else-if="opcao.preco > 0" class="valor"><span aria-hidden="true">•</span> <b>{{ formatPrice(opcao.preco) }}</b></span>
                                        <span v-else-if="isFreeShipping" class="valor"><span aria-hidden="true">•</span> <b>GRÁTIS</b></span>
                                    </label>
                                </div>
                            </form>

                            <!-- COMPRAR AGORA no fim da caixa, depois do frete/prazo (pedido do Lira 2026-10-23):
                                 no computador fica preso no rodapé da tela enquanto a caixa rola e encaixa aqui no fim.
                                 Sem variação escolhida o botão fica apagado, mas o clique mostra o alerta (por isso não usa disabled). -->
                            <div v-if="inStock" ref="botaoCompraEl" class="acao" :class="{ 'sem-variacao': faltaVariacao }">
                                <div v-if="brinquedo" class="pb-qtd" role="group" aria-label="Quantidade">
                                    <button type="button" aria-label="Diminuir quantidade" @click="setQuantity(quantity - 1)"><Icone nome="minus" :tamanho="16" :traco="3" /></button>
                                    <span aria-live="polite">{{ quantity }}</span>
                                    <button type="button" aria-label="Aumentar quantidade" @click="setQuantity(quantity + 1)"><Icone nome="plus" :tamanho="16" :traco="3" /></button>
                                </div>
                                <button type="button" class="btn comprar-agora" data-kzm="comprar" :aria-disabled="faltaVariacao" :disabled="buyingNow" @click="buyNow">{{ brinquedo ? 'Comprar' : textoBotaoCompra }}</button>
                            </div>
                            <!-- Selo de confiança e WhatsApp logo abaixo do botão de compra (pedido do Lira 05/12/2026). -->
                            <SeloConfianca :produto="product.nome_produto || selecionada.name" :mercado-pago="mercadoPago" origem="produto" />
                            <!-- Aviso de entrega do conteúdo da página (ex.: "Chega antes do Natal"), com data para sumir. -->
                            <div v-if="brinquedo && avisoEntrega" class="pb-aviso" data-aviso-entrega>
                                <span class="pb-aviso-ico" aria-hidden="true"><Icone :nome="avisoEntrega.icone || 'truck'" :tamanho="20" /></span>
                                <p><b v-if="avisoEntrega.titulo">{{ avisoEntrega.titulo }}</b> {{ avisoEntrega.texto }}</p>
                            </div>
                        </aside>

                        <!-- Descrição: visual da v1 (cabeçalho centralizado; sem a faixa roxa, pedido 2026-10-10) com o
                             conteúdo no formato da referência: blocos de título + imagem + texto
                             persuasivo, comparativo, benefícios e dúvidas. -->
                        <!-- Cartões da escada de kits (26/11/2026): foto e o que vem em cada kit, antes da descrição. -->
                        <KitsEscada v-if="kits" :kits="kits" formato="cartoes" />

                        <section v-if="!brinquedo && (blocosAnuncio.length || descriptionSections.length)" class="card descricao-card">
                            <header class="desc-cabecalho">
                                <!-- Sem "Por que esse produto merece atenção?" (pedido 2026-10-20, definitivo). -->
                                <h2>{{ anuncio?.chamada || 'Descrição' }}</h2>
                            </header>

                            <div v-if="blocosAnuncio.length" class="descricao">
                                <!-- Foto pequena ao lado do texto, alternando o lado a cada bloco, na
                                     estrutura da página do FerraKora (pedido 2026-10-19). -->
                                <!-- São no máximo 4 blocos (padrão de 14/11/2026). No primeiro, o vídeo do produto em uso
                                     entra no lugar da foto; produto sem vídeo mostra a foto, como nos outros. -->
                                <article v-for="(bloco, index) in blocosAnuncio" :key="index" class="bloco-anuncio"
                                    :class="{ 'com-foto': imagemDoBloco(bloco.imagem) || videoDoBloco(bloco, index), 'foto-direita': index % 2 === 1 }">
                                    <button v-if="videoDoBloco(bloco, index)" type="button" class="foto-desc video-desc-capa" data-video-descricao data-kzm="video:tela-cheia"
                                        aria-label="Assistir ao vídeo em tela cheia" @click="abrirVideoDoBloco(videoDoBloco(bloco, index))">
                                        <video class="video-desc" :src="videoDoBloco(bloco, index).src" :poster="videoDoBloco(bloco, index).capa" playsinline muted preload="metadata" tabindex="-1" aria-hidden="true"></video>
                                        <span class="video-desc-play"><i class="fas fa-play"></i></span>
                                    </button>
                                    <img v-else-if="imagemDoBloco(bloco.imagem)" class="foto-desc" :src="imagemDoBloco(bloco.imagem)" :srcset="srcsetDoBloco(bloco.imagem)" :sizes="srcsetDoBloco(bloco.imagem) ? '320px' : null" :alt="bloco.titulo" loading="lazy" decoding="async">
                                    <div>
                                        <h3>{{ bloco.titulo }}</h3>
                                        <p>{{ bloco.texto }}</p>
                                        <Link v-if="bloco.link?.url" :href="bloco.link.url" class="btn bloco-link" :data-kzm="`bloco-link:${index + 1}`">{{ bloco.link.texto }}</Link>
                                    </div>
                                </article>

                                <!-- O que vem na caixa (Kit Herói Aranha, 09/12/2026): comparativo.na_caixa =
                                     {titulo, itens: [{nome, detalhe, brinde}]}; brinde = true põe o selo "Brinde" ao lado. -->
                                <div v-if="naCaixa" class="bloco-anuncio na-caixa" data-na-caixa>
                                    <h3>{{ naCaixa.titulo || 'O que vem na caixa' }}</h3>
                                    <ul>
                                        <li v-for="(item, index) in naCaixa.itens" :key="index">
                                            <i class="fas fa-circle-check" aria-hidden="true"></i>
                                            <span><strong>{{ item.nome }}</strong><span v-if="item.brinde" class="na-caixa-brinde">Brinde</span><template v-if="item.detalhe">: {{ item.detalhe }}</template></span>
                                        </li>
                                    </ul>
                                </div>

                                <!-- Tabela de medidas (Kit Herói Aranha, 09/12/2026): comparativo.tabela_medidas =
                                     {titulo, intro, colunas: [...], linhas: [[...]], nota}. No celular a tabela rola de lado
                                     com a primeira coluna presa. -->
                                <div v-if="tabelaMedidas" class="bloco-anuncio tabela-medidas" data-tabela-medidas>
                                    <h3>{{ tabelaMedidas.titulo || 'Tabela de medidas' }}</h3>
                                    <p v-if="tabelaMedidas.intro">{{ tabelaMedidas.intro }}</p>
                                    <div class="tabela-medidas-rolagem" tabindex="0" role="region" :aria-label="tabelaMedidas.titulo || 'Tabela de medidas'">
                                        <table>
                                            <thead><tr><th v-for="(coluna, index) in tabelaMedidas.colunas" :key="index" scope="col">{{ coluna }}</th></tr></thead>
                                            <tbody>
                                                <tr v-for="(linha, index) in tabelaMedidas.linhas" :key="index">
                                                    <template v-for="(celula, coluna) in linha" :key="coluna">
                                                        <th v-if="coluna === 0" scope="row">{{ celula }}</th>
                                                        <td v-else>{{ celula }}</td>
                                                    </template>
                                                </tr>
                                            </tbody>
                                        </table>
                                    </div>
                                    <p v-if="tabelaMedidas.nota" class="tabela-medidas-nota">{{ tabelaMedidas.nota }}</p>
                                </div>

                                <!-- "Por que escolher" e os benefícios num bloco só (pedido do Lira 14/11/2026, anotação da
                                     mentoria): cada linha põe lado a lado, também no celular, a solução comum (foto e X
                                     vermelho) e a solução com este produto (foto e sinal verde). Embaixo, os benefícios em
                                     quadros curtos. Sem foto cadastrada, os quadros aparecem só com o ícone e o texto. -->
                                <div v-if="anuncio.comparativo?.linhas?.length || anuncio.beneficios?.length" class="bloco-anuncio porque" data-porque-escolher>
                                    <h3>{{ anuncio.comparativo?.titulo || 'Benefícios que fazem diferença na rotina' }}</h3>
                                    <p v-if="anuncio.comparativo?.intro">{{ anuncio.comparativo.intro }}</p>
                                    <div v-if="anuncio.comparativo?.linhas?.length" class="porque-linhas">
                                        <div class="porque-cabecalho" aria-hidden="true">
                                            <span class="ruim">Solução comum</span>
                                            <span class="bom">Com este produto</span>
                                        </div>
                                        <div v-for="(linha, index) in anuncio.comparativo.linhas" :key="index" class="porque-linha">
                                            <p class="porque-criterio">{{ linha[0] }}</p>
                                            <div class="porque-par">
                                                <figure class="porque-lado ruim">
                                                    <img v-if="fotoComparativo(index, 0)" :src="fotoComparativo(index, 0)" alt="" loading="lazy" decoding="async">
                                                    <figcaption>
                                                        <i class="fas fa-xmark porque-x" aria-hidden="true"></i>
                                                        <span><span class="sr-only">Solução comum: </span>{{ linha[1] }}</span>
                                                    </figcaption>
                                                </figure>
                                                <figure class="porque-lado bom">
                                                    <img v-if="fotoComparativo(index, 1)" :src="fotoComparativo(index, 1)" alt="" loading="lazy" decoding="async">
                                                    <figcaption>
                                                        <i class="fas fa-circle-check" aria-hidden="true"></i>
                                                        <span><span class="sr-only">Com este produto: </span>{{ linha[2] }}</span>
                                                    </figcaption>
                                                </figure>
                                            </div>
                                        </div>
                                    </div>
                                    <ul v-if="anuncio.beneficios?.length" class="beneficios beneficios-quadros">
                                        <li v-for="(item, index) in anuncio.beneficios" :key="index">
                                            <i class="fas fa-circle-check"></i>
                                            <span><strong>{{ item[0] }}</strong><template v-if="item[1]">: {{ item[1] }}</template></span>
                                        </li>
                                    </ul>
                                </div>

                                <div v-if="anuncio.duvidas?.length" class="bloco-anuncio">
                                    <h3>Dúvidas comuns antes de escolher o seu</h3>
                                    <!-- Dropdown (pedido do Lira 14/11/2026): pergunta em negrito na cor do tema, resposta abre no toque. -->
                                    <details v-for="(duvida, index) in anuncio.duvidas" :key="index" class="duvida">
                                        <summary><span>{{ duvida[0] }}</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
                                        <p>{{ duvida[1] }}</p>
                                    </details>
                                </div>

                                <!-- Sem o quadro CTA no fim da descrição (pedido do Lira 2026-10-26, print do
                                     "Facilite seus reparos agora mesmo!"): em todos os produtos e nos próximos.
                                     O texto continua gravado em product_ad_contents.cta; só a página não mostra. -->
                            </div>

                            <div v-else class="descricao">
                                <div v-for="(section, index) in descriptionSections" :key="index" class="bloco">
                                    <h3 v-if="section.heading">{{ section.heading }}</h3>
                                    <template v-for="(part, partIndex) in section.parts" :key="partIndex">
                                        <ul v-if="part.type === 'ul'" class="lista">
                                            <li v-for="(item, itemIndex) in part.items" :key="itemIndex">{{ item }}</li>
                                        </ul>
                                        <ul v-else-if="part.type === 'linhas'" class="linhas">
                                            <li v-for="(item, itemIndex) in part.items" :key="itemIndex">{{ item }}</li>
                                        </ul>
                                        <p v-else>{{ part.items[0] }}</p>
                                    </template>
                                </div>
                            </div>

                            <!-- Quadro de medidas (pedido 2026-11-17: "3C x 25L x 25A CM" corrido ficava feio). -->
                            <div v-if="!especificacoes.length && medidasEmbalagem?.comprimento && medidasEmbalagem?.largura && medidasEmbalagem?.altura" class="medidas-embalagem">
                                <p class="medidas-titulo">
                                    <svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 8l-9-5-9 5 9 5 9-5z" /><path d="M3 8v8l9 5 9-5V8" /><path d="M12 13v8" /></svg>
                                    Dimensões da embalagem
                                </p>
                                <dl class="medidas-grade">
                                    <div><dt>Comprimento</dt><dd>{{ medidasEmbalagem.comprimento }}<span>cm</span></dd></div>
                                    <div><dt>Largura</dt><dd>{{ medidasEmbalagem.largura }}<span>cm</span></dd></div>
                                    <div><dt>Altura</dt><dd>{{ medidasEmbalagem.altura }}<span>cm</span></dd></div>
                                </dl>
                            </div>
                            <p v-else-if="!especificacoes.length && dimensoesEmbalagem" class="dimensoes-embalagem"><strong>Dimensões da embalagem:</strong> {{ dimensoesEmbalagem }}</p>
                        </section>

                        <section v-if="!brinquedo && especificacoes.length" class="card especificacoes" data-especificacoes>
                            <h2>Especificações</h2>
                            <table>
                                <tbody>
                                    <tr v-for="[rotulo, valor] in especificacoes" :key="rotulo"><th scope="row">{{ rotulo }}</th><td>{{ valor }}</td></tr>
                                </tbody>
                            </table>
                        </section>

                        <!-- Prova antes da oferta (pedido do Lira 22/11/2026): depois de entender o produto e o
                             "Por que escolher", o cliente vê quem já comprou, e só então os brindes e a garantia.
                             Mostra as 3 melhores avaliações com comentário (com foto primeiro); o resto fica embaixo. -->
                        <!-- Na página de brinquedo (KoraKids) este quadro e a garantia abaixo saem: ela já tem os seus (pedido do Lira 25/11/2026). -->
                        <section v-if="avaliacoesDestaque.length && !brinquedo" class="card prova-social" data-kzm="prova">
                            <h2>Quem comprou aprova</h2>
                            <div class="prova-nota">
                                <span class="caixa-nota">{{ notaTexto }}</span>
                                <span class="estrelas"><i v-for="n in 5" :key="n" :class="n <= stars(ratingAvg) ? 'fas fa-star' : 'far fa-star'"></i></span>
                                <span class="base">{{ reviewsCount }} avaliaç{{ reviewsCount === 1 ? 'ão' : 'ões' }} de clientes</span>
                            </div>
                            <div class="prova-lista">
                                <div v-for="review in avaliacoesDestaque" :key="`d-${review.id}`" class="prova-item">
                                    <span class="estrelas"><i v-for="n in 5" :key="n" :class="n <= review.rating ? 'fas fa-star' : 'far fa-star'"></i></span>
                                    <p>“{{ textoAvaliacao(review) }}”</p>
                                    <div v-if="review.images?.length" class="fotos-avaliacao">
                                        <button v-for="(image, indice) in review.images.slice(0, 3)" :key="image.id" type="button" class="foto-btn"
                                            :aria-label="`Ver foto ${indice + 1} da avaliação`" @click="abrirFoto(review.images, indice)">
                                            <img v-if="!ehVideo(image)" :src="image.thumb_url || miniaturaAvaliacao(image.image_url)" alt="" width="60" height="60" loading="lazy" decoding="async">
                                            <template v-else>
                                                <img v-if="image.thumb_url" :src="image.thumb_url" alt="" width="60" height="60" loading="lazy" decoding="async">
                                                <span class="play-video" aria-hidden="true"><i class="fas fa-play"></i></span>
                                            </template>
                                        </button>
                                    </div>
                                    <span class="autor">{{ review.reviewer_display_name }}<template v-if="review.compra_verificada && !review.de_outra_loja"> · Compra verificada · {{ review.origem_publica }}</template></span>
                                </div>
                            </div>
                            <a href="#avaliacoes" class="prova-todas">Ver todas as {{ reviewsCount }} avaliações</a>
                        </section>

                        <!-- Banners promocionais no formato da referência (izeshop), cadastrados no admin em
                             Entregáveis › Sorteios e Livros Digitais (pedido 2026-10-20; antes eram fixos). Logo depois
                             da descrição, antes de Garantia, Pagamento Seguro e Informação adicional (teste pedido 2026-10-21). -->
                        <!-- Página de brinquedo: sem quadros de brinde/PDF (os PDFs aparecem só no checkout, regra do Lira 24/11/2026). -->
                        <section v-for="sorteio in (brinquedo ? [] : sorteios)" :key="`sorteio-${sorteio.id}`" class="card promo" data-kzm="brinde">
                            <div class="promo-texto">
                                <h2>{{ quadrosPromocao.airfryer?.titulo || sorteio.titulo }}</h2>
                                <!-- Texto do quadro (admin › Promoções, 2026-10-21) no lugar dos parágrafos do sorteio. -->
                                <p v-for="(paragrafo, i) in quadrosPromocao.airfryer?.texto ?? []" :key="`st-${i}`" class="promo-texto-livre"
                                   :class="{ 'sem-margem': i === quadrosPromocao.airfryer.texto.length - 1 && !quadrosPromocao.airfryer.condicoes && !quadrosPromocao.airfryer.botao }">{{ paragrafo }}</p>
                                <!-- Condições da Promoção Airfryer (admin › Promoções) no lugar do texto do sorteio. -->
                                <p v-if="quadrosPromocao.airfryer?.condicoes" class="promo-condicoes" :class="{ 'sem-margem': !quadrosPromocao.airfryer?.botao }">{{ quadrosPromocao.airfryer.condicoes }}</p>
                                <template v-else-if="!quadrosPromocao.airfryer?.texto?.length">
                                    <p :class="{ 'sem-margem': !sorteio.paragrafo_2 && !quadrosPromocao.airfryer?.botao }">{{ sorteio.paragrafo_1 }}</p>
                                    <p v-if="sorteio.paragrafo_2" :class="{ 'sem-margem': !quadrosPromocao.airfryer?.botao }">{{ sorteio.paragrafo_2 }}</p>
                                </template>
                                <Link v-if="quadrosPromocao.airfryer?.botao" :href="quadrosPromocao.airfryer.botao.url" class="promo-botao">
                                    {{ quadrosPromocao.airfryer.botao.texto }} <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                                </Link>
                            </div>
                            <img class="promo-img promo-sorteio" :src="sorteio.imagem_url" :alt="sorteio.titulo" loading="lazy">
                        </section>

                        <!-- Quadro dos livros no formato da referência do Lira (2026-10-21): título e imagem pronta
                             com os 3 tablets e capas estilo revista coloridas (entregas/capas-revista-livros-2026-10-21 do Homer) à esquerda, oferta à
                             direita. Sem "preço vendido separadamente": os guias não são vendidos, seria preço inventado. -->
                        <section v-if="!brinquedo && livrosDigitais.length" class="card promo-livros" :class="{ 'so-brinde': soBrindeEspecial }">
                            <div class="livros-vitrine">
                                <!-- Título próprio do produto (comparativo.quadro_brinde.titulo, Lira 03/12/2026: no compressor
                                     o quadro chama "GANHE 1 BRINDE ESPECIAL", nunca "livro digital") vence o geral da promoção. -->
                                <h2 v-if="anuncio?.comparativo?.quadro_brinde?.titulo">{{ anuncio.comparativo.quadro_brinde.titulo }}</h2>
                                <h2 v-else-if="quadrosPromocao.pdfs?.titulo">{{ quadrosPromocao.pdfs.titulo }}</h2>
                                <h2 v-else>Compre Hoje E Receba {{ livrosDigitais.length === 1 ? '1 Livro Digital' : `${livrosDigitais.length} Livros Digitais` }} GRÁTIS!</h2>
                                <!-- Clique amplia a imagem no mesmo lightbox das fotos de avaliação (pedido 2026-10-21).
                                     Com quadro_brinde (BRINDE ESPECIAL, 09/12/2026) a imagem dos tablets com "guia em PDF" não aparece. -->
                                <span v-if="soBrindeEspecial" class="brinde-especial-ico" aria-hidden="true"><i class="fa-solid fa-gift"></i></span>
                                <button v-else type="button" class="livros-zoom" aria-label="Ampliar imagem dos livros"
                                        @click="abrirFoto([{ image_url: livrosQuadroSrc, alt: livrosQuadroAlt }], 0, true)">
                                    <img class="livros-img" :src="livrosQuadroSrc" :alt="livrosQuadroAlt" width="1200" height="600" loading="lazy">
                                </button>
                            </div>
                            <div class="livros-oferta">
                                <!-- Texto das costas só com a imagem padrão; grupo com imagem própria (ferramentas, Natal) usa texto neutro. -->
                                <!-- Texto do quadro (admin › Promoções, 2026-10-21) no lugar do texto de sempre. -->
                                <p v-if="anuncio?.comparativo?.quadro_brinde?.texto" class="promo-texto-livre">{{ anuncio.comparativo.quadro_brinde.texto }}</p>
                                <template v-else-if="quadrosPromocao.pdfs?.texto?.length">
                                    <p v-for="(paragrafo, i) in quadrosPromocao.pdfs.texto" :key="`lt-${i}`" class="promo-texto-livre">{{ paragrafo }}</p>
                                </template>
                                <p v-else-if="livrosQuadro">Guias em PDF com orientações práticas para você aproveitar melhor a sua compra.</p>
                                <p v-else>Guias em PDF com orientações práticas para cuidar das costas no trabalho, nas crises e na hora de dormir.</p>
                                <p v-if="!soBrindeEspecial" class="livros-lista">
                                    <span v-for="livro in livrosDigitais" :key="`t-${livro.id}`"><i class="fa-solid fa-check" aria-hidden="true"></i> {{ livro.titulo }}</span>
                                </p>
                                <p v-if="quadrosPromocao.pdfs?.destaque" class="livros-gratis">{{ quadrosPromocao.pdfs.destaque }}</p>
                                <p v-else class="livros-gratis">Adquirindo hoje: <b>100% GRÁTIS</b></p>
                                <p v-if="quadrosPromocao.pdfs?.condicoes" class="promo-condicoes livros-condicoes">{{ quadrosPromocao.pdfs.condicoes }}</p>
                                <Link v-if="quadrosPromocao.pdfs?.botao" :href="quadrosPromocao.pdfs.botao.url" class="promo-botao livros-botao">
                                    {{ quadrosPromocao.pdfs.botao.texto }} <i class="fa-solid fa-arrow-right" aria-hidden="true"></i>
                                </Link>
                            </div>
                        </section>

                        <section v-if="!brinquedo" class="card">
                            <h2>Garantia Total De Satisfação</h2>
                            <div class="garantia">
                                <img class="selo-garantia" src="/images/selo-garantia-100-satisfacao.webp" alt="Garantia de 100% de satisfação" loading="lazy">
                                <p>
                                    Você tem 7 dias após o recebimento para desistir da compra, com o frete da devolução por nossa conta e o estorno de 100% do valor pago.
                                </p>
                                <p data-garantia-secao><b>Garantia legal de 90 dias</b> contra defeito<template v-if="garantiaMeses > 0"> e <b>Garantia KazaKora de {{ garantiaMeses }} meses</b></template>.</p>
                            </div>
                        </section>

                    </main>
                </div>

                <SecoesBrinquedo v-if="brinquedo" :product="product" :anuncio="anuncio" :pagina="paginaBrinquedo" :opcoes="opcoesKits" :escolhida-id="escolhida?.id ?? (variations.length ? null : product.id)"
                    :description-sections="descriptionSections" :dimensoes="dimensoesEmbalagem" :livros-digitais="livrosDigitais" :livros-quadro="livrosDigitais.length ? livrosQuadroSrc : null" :faq-loja="FAQ_BRINQUEDO" :parcelas="PARCELAS"
                    @escolher="escolherKit" @comprar="irParaCompra" />
                <!-- PERGUNTAS FREQUENTES (largura total), acima das avaliações (pedido do Lira 21/11/2026) -->
                <section v-if="!brinquedo" class="card largura-total">
                    <h2>Perguntas Frequentes</h2>
                    <details v-for="[pergunta, resposta] in FAQ" :key="pergunta">
                        <summary><i class="fas fa-caret-right fechado"></i><i class="fas fa-caret-up aberto"></i> {{ pergunta }}</summary>
                        <p>{{ resposta }}</p>
                    </details>
                </section>

                <!-- AVALIAÇÕES (largura total). Seção no estilo da página do fornecedor dos Blocos Magnéticos
                     (pedido do Lira 01/12/2026): sobretítulo, "Quem comprou, aprovou", carrossel com as fotos dos
                     clientes, nota grande, barras por estrela, botão e ordem, resumo e os cartões (sem data). -->
                <section v-if="showReviews" id="avaliacoes" class="card largura-total av-sec" data-kzm="avaliacoes">
                    <header class="av-cab">
                        <p class="av-sobre">
                            <span v-if="brinquedo" class="av-icones" aria-hidden="true"><Cubo cor="laranja" :tamanho="16" /><Cubo cor="amarelo" :tamanho="16" /><Cubo cor="azul" :tamanho="16" /></span>
                            <span v-else class="av-icones av-icones-estrela" aria-hidden="true"><i class="fas fa-star"></i><i class="fas fa-star"></i><i class="fas fa-star"></i></span>
                            Avaliações reais de clientes
                        </p>
                        <h2 class="av-titulo">Quem comprou, <em>aprovou</em></h2>
                    </header>

                    <!-- Fotos dos clientes: rolam de lado com o dedo (só o carrossel rola); o toque abre a foto grande com a avaliação. -->
                    <div v-if="fotosCarrossel.length" class="av-carrossel" role="list" aria-label="Fotos dos clientes">
                        <button v-for="(foto, indice) in fotosCarrossel" :key="foto.id" type="button" class="av-foto" role="listitem"
                            :aria-label="`${ehVideo(foto) ? 'Assistir vídeo' : 'Ver foto'} de ${foto.avaliacao?.nome ?? 'cliente'}`" @click="abrirFoto(fotosCarrossel, indice)">
                            <img v-if="!ehVideo(foto) || foto.thumb_url" :src="foto.thumb_url || miniaturaAvaliacao(foto.image_url)" alt="" width="120" height="120" loading="lazy" decoding="async">
                            <span v-else class="video-sem-capa"></span>
                            <span v-if="ehVideo(foto)" class="play-video" aria-hidden="true"><i class="fas fa-play"></i></span>
                        </button>
                    </div>

                    <div v-if="reviews.length" class="av-painel">
                        <div class="av-nota">
                            <strong>{{ notaFormatada }}</strong>
                            <span class="av-estrelas" :aria-label="`Nota ${notaFormatada} de 5`"><i v-for="n in 5" :key="n" :class="n <= stars(ratingAvg) ? 'fas fa-star' : 'far fa-star'"></i></span>
                            <span class="av-qtd">{{ reviewsCount }} avaliaç{{ reviewsCount === 1 ? 'ão' : 'ões' }}</span>
                        </div>
                        <div class="av-barras">
                            <div v-for="row in ratingRows" :key="row.star" class="av-linha">
                                <span class="av-n">{{ row.star }} <i class="fas fa-star" aria-hidden="true"></i></span>
                                <span class="av-trilho"><span :style="{ width: row.percent + '%' }"></span></span>
                                <span class="av-cont">{{ row.count }}</span>
                            </div>
                        </div>
                        <div class="av-acoes">
                            <button v-if="podeEscrever" type="button" class="av-btn" @click="showReviewModal = true">Escrever avaliação</button>
                            <a v-else-if="linkEscrever" :href="linkEscrever" class="av-btn">Escrever avaliação</a>
                            <label class="av-ordem">
                                <span class="sr-only">Ordenar avaliações</span>
                                <select v-model="ordemAvaliacoes" :disabled="buscandoAvaliacoes" @change="trocarOrdem">
                                    <option v-for="opcao in opcoesDeOrdem" :key="opcao.valor" :value="opcao.valor">{{ opcao.rotulo }}</option>
                                </select>
                            </label>
                        </div>
                    </div>
                    <div v-else-if="podeEscrever" class="av-acoes av-acoes-so">
                        <button type="button" class="av-btn" @click="showReviewModal = true">Escrever avaliação</button>
                    </div>

                    <!-- Resumo escrito a partir das avaliações reais (products.resumo_avaliacoes); sem texto, some. -->
                    <div v-if="reviews.length && reviewsResumo?.texto" class="av-resumo">
                        <strong>Resumo das avaliações</strong>
                        <p>{{ reviewsResumo.texto }}</p>
                    </div>

                    <div v-if="reviews.length" class="aval-grade av-grade" :aria-busy="buscandoAvaliacoes">
                        <div v-for="review in reviewsNaTela" :key="review.id" class="aval-item av-card">
                            <span v-if="brinquedo && review.produto_rotulo" class="pb-aval-produto">{{ review.produto_rotulo }}</span>
                            <div class="autor">{{ review.reviewer_display_name }}
                                <!-- Avaliação do mesmo modelo trazida de outro marketplace (outra_loja = 1 no banco):
                                     linha de origem para não parecer compra na KazaKora (OK do Lira 19/11, tarefa 4215). -->
                                <!-- Página de brinquedo sem o selo "outro marketplace" (pedido do Lira 25/11/2026, para ver o cartão sem ele). -->
                                <!-- T1.7 (04/12/2026): origem da avaliação; "Compra verificada" só para compra na KazaKora. -->
                                <span v-if="review.compra_verificada && !review.de_outra_loja && !brinquedo" class="selo-verificada"><i class="fas fa-circle-check" aria-hidden="true"></i> Compra verificada · {{ review.origem_publica }}</span>
                            </div>
                            <!-- Sem data no cartão (pedido do Lira 01/12/2026: "tira data"). -->
                            <span class="av-estrelas pequenas" :aria-label="`Nota ${review.rating} de 5`"><i v-for="n in 5" :key="n" :class="n <= review.rating ? 'fas fa-star' : 'far fa-star'"></i></span>
                            <template v-if="review.comment">
                                <p :class="{ 'texto-cortado': textoComprido(review) && !avaliacoesAbertas[review.id] }">{{ textoAvaliacao(review) }}</p>
                                <button v-if="textoComprido(review)" type="button" class="ver-mais" :aria-expanded="!!avaliacoesAbertas[review.id]"
                                    @click="avaliacoesAbertas[review.id] = !avaliacoesAbertas[review.id]">{{ avaliacoesAbertas[review.id] ? 'ver menos' : 'ver mais' }}</button>
                            </template>
                            <div v-if="review.images?.length" class="fotos-avaliacao">
                                <button v-for="(image, indice) in review.images" :key="image.id" type="button" class="foto-btn" :class="{ 'av-foto-grande': indice === 0 }"
                                    :aria-label="`${ehVideo(image) ? 'Assistir vídeo' : 'Ver foto'} ${indice + 1} da avaliação`" @click="abrirFotoDaAvaliacao(review, indice)">
                                    <img v-if="ehVideo(image) && image.thumb_url" :src="image.thumb_url" alt="" width="60" height="60" loading="lazy" decoding="async">
                                    <span v-else-if="ehVideo(image) && ehCelular" class="video-sem-capa"></span>
                                    <video v-else-if="ehVideo(image)" v-video-preguicoso :src="image.image_url + '#t=0.1'" muted playsinline preload="none"></video>
                                    <img v-else :src="image.thumb_url || miniaturaAvaliacao(image.image_url)" alt="" width="60" height="60" loading="lazy" decoding="async">
                                    <span v-if="ehVideo(image)" class="play-video" aria-hidden="true"><i class="fas fa-play"></i></span>
                                </button>
                            </div>
                        </div>
                    </div>
                    <div v-if="avaliacoesRestantes > 0" class="aval-mais">
                        <button type="button" class="btn-sec" :disabled="buscandoAvaliacoes" @click="carregarMaisAvaliacoes">
                            Carregar mais avaliações <span>({{ avaliacoesRestantes }} restantes)</span>
                        </button>
                    </div>
                    <!-- Só quando não há nenhuma: antes aparecia também depois de carregar a última avaliação. -->
                    <p v-else-if="!reviews.length" class="sem-margem">Este produto ainda não recebeu avaliações. Seja o primeiro a avaliar.</p>
                </section>

                <!-- Foto da avaliação ampliada -->
                <Teleport to="body">
                    <div v-if="fotoAberta" class="aval-lightbox" :class="{ 'lb-largo': fotoAberta.largo }" role="dialog" aria-modal="true" :aria-label="fotoAberta.largo ? 'Imagem ampliada' : 'Foto da avaliação'" @click.self="fecharFoto">
                        <button type="button" class="lb-fechar" aria-label="Fechar" @click="fecharFoto"><i class="fas fa-xmark"></i></button>
                        <button v-if="fotoAberta.imagens.length > 1" type="button" class="lb-seta lb-esq" aria-label="Foto anterior" @click="passarFoto(-1)"><i class="fas fa-chevron-left"></i></button>
                        <video v-if="ehVideo(fotoAberta.imagens[fotoAberta.indice])" :key="fotoAberta.indice" :src="fotoAberta.imagens[fotoAberta.indice].image_url" autoplay controls playsinline></video>
                        <img v-else :src="fotoAvaliacaoAmpliada(fotoAberta.imagens[fotoAberta.indice].image_url)" :alt="fotoAberta.imagens[fotoAberta.indice].alt ?? 'Foto da avaliação'" @click.self="fotoAberta.largo && fecharFoto()">
                        <button v-if="fotoAberta.imagens.length > 1" type="button" class="lb-seta lb-dir" aria-label="Próxima foto" @click="passarFoto(1)"><i class="fas fa-chevron-right"></i></button>
                        <span v-if="fotoAberta.imagens.length > 1" class="lb-contador">{{ fotoAberta.indice + 1 }} / {{ fotoAberta.imagens.length }}</span>
                        <!-- Foto de cliente: nome, estrelas e texto da avaliação de onde ela veio (01/12/2026). -->
                        <div v-if="legendaAberta" class="lb-legenda">
                            <b>{{ legendaAberta.nome }}</b>
                            <span class="lb-estrelas" :aria-label="`Nota ${legendaAberta.rating} de 5`"><i v-for="n in 5" :key="n" :class="n <= legendaAberta.rating ? 'fas fa-star' : 'far fa-star'"></i></span>
                            <p v-if="legendaAberta.comment">{{ legendaAberta.comment }}</p>
                        </div>
                    </div>
                </Teleport>

                <!-- FAIXA DE CONFIANÇA (card do frete sem os raios e o FULL e FLEX, pedido 2026-10-25) -->
                <!-- Também na página de brinquedo (pedido do Lira 25/11/2026: sumiu e ele quer de volta). -->
                <div class="confianca">
                    <div><i class="fas fa-truck-fast"></i><span><strong>Frete Grátis</strong>Entrega em todo Brasil</span></div>
                    <div><i class="fas fa-credit-card"></i><span><strong>Parcelamento</strong>Em {{ PARCELAS }}x nos cartões</span></div>
                    <div><i class="fas fa-lock"></i><span><strong>Compra Segura</strong>Ambiente seguro para pagamentos online</span></div>
                    <div><i class="far fa-face-smile"></i><span><strong>Satisfação Garantida</strong>Troca ou reembolso garantido</span></div>
                </div>

            </div>

            <!-- Barra fixa no rodapé (pedido 2026-10-23): valor no Pix à esquerda, botão à direita.
                 Só no celular (pedido 2026-10-24); no computador fica escondida. -->
            <div ref="barraEl" class="barra">
                <div class="barra-preco">
                    <span v-if="kitEscolhido" class="pb-barra-kit">{{ nomeCurtoDoKit(kitEscolhido) }}</span>
                    <strong>{{ formatPrice(precoPix ?? precoPor) }}</strong>
                    <span v-if="precoPix !== null">no Pix</span>
                </div>
                <button type="button" class="btn" :class="{ 'texto-longo': inStock && botaoCompraLongo }" data-kzm="comprar:barra" :disabled="!inStock || buyingNow" @click="buyNow">{{ inStock ? textoBotaoCompra : 'ESGOTADO' }}</button>
            </div>
        </div>

        <SomComemoracao v-if="brinquedo" />

        <!-- Barra escura de compra da página de brinquedo: entra de baixo quando o botão "Comprar" da
             caixa sai da tela (celular e computador), com o kit escolhido e o preço. -->
        <div v-if="brinquedo" class="pb-barra" :class="{ 'is-on': barraBrinquedo }" :aria-hidden="!barraBrinquedo">
            <div class="pb-barra-info">
                <b>{{ kitEscolhido ? nomeCurtoDoKit(kitEscolhido) : (paginaBrinquedo?.titulo || semBrindeNoNome(product.name)) }}</b>
                <small v-if="kitEscolhido && composicaoDoKit(kitEscolhido) !== nomeCurtoDoKit(kitEscolhido)">{{ composicaoDoKit(kitEscolhido) }}</small>
            </div>
            <!-- Mesmo preço do cartão do kit (29/11/2026: a barra mostrava o com cupom e o cartão o sem). -->
            <span class="pb-barra-preco">{{ formatPrice(kitEscolhido ? precoDoKit(kitEscolhido) : precoPor) }}</span>
            <button type="button" class="pb-btn" data-kzm="comprar:barra-brinquedo" :tabindex="barraBrinquedo ? 0 : -1" :disabled="!inStock || buyingNow" @click="buyNow">{{ inStock ? 'Comprar agora' : 'Esgotado' }}</button>
        </div>

        <Modal :open="showReviewModal" max-width="max-w-[480px]" @close="showReviewModal = false">
            <h3 class="font-display text-xl font-semibold">Avaliar {{ product.name }}</h3>
            <div class="mt-4 flex gap-1">
                <button v-for="star in 5" :key="star" type="button" @click="reviewForm.rating = star"><i class="text-2xl" :class="star <= reviewForm.rating ? 'fas fa-star text-amber-400' : 'far fa-star text-store-fg-faint'"></i></button>
            </div>
            <textarea v-model="reviewForm.comment" rows="3" placeholder="Conte como foi sua experiência (opcional)" class="mt-4 w-full rounded-lg border border-store-border-strong bg-store-bg px-3 py-2 text-sm"></textarea>
            <p v-if="reviewForm.errors.review" class="mt-2 text-sm text-red-600">{{ reviewForm.errors.review }}</p>
            <button type="button" :disabled="reviewForm.processing" class="mt-4 rounded-lg bg-store-accent px-5 py-2.5 text-sm font-semibold text-store-accent-contrast hover:opacity-90 disabled:opacity-50" @click="submitReview">Enviar avaliação</button>
        </Modal>

        <Teleport to="body">
            <div v-if="isLightboxOpen" class="fixed inset-0 z-[110] flex items-center justify-center p-4">
                <div class="absolute inset-0 bg-black/82 backdrop-blur-sm" @click="isLightboxOpen = false"></div>
                <button type="button" class="absolute right-4 top-4 z-10 flex h-11 w-11 items-center justify-center rounded-full bg-white/10 text-white hover:bg-white/20" aria-label="Fechar" @click="isLightboxOpen = false"><i class="fas fa-xmark text-lg"></i></button>
                <template v-if="mediaItems.length > 1">
                    <button type="button" class="absolute left-3 top-1/2 z-10 flex h-12 w-12 -translate-y-1/2 items-center justify-center rounded-full bg-white/10 text-white hover:bg-white/20 md:left-8" aria-label="Mídia anterior" @click="goPrev"><i class="fas fa-chevron-left"></i></button>
                    <button type="button" class="absolute right-3 top-1/2 z-10 flex h-12 w-12 -translate-y-1/2 items-center justify-center rounded-full bg-white/10 text-white hover:bg-white/20 md:right-8" aria-label="Próxima mídia" @click="goNext"><i class="fas fa-chevron-right"></i></button>
                </template>
                <div class="relative z-0 flex max-h-[90vh] max-w-[90vw] items-center justify-center" @touchstart="onTouchStart" @touchend="onTouchEnd">
                    <video v-if="activeMedia?.type === 'video'" :src="activeMedia.src" :poster="videoPoster" controls playsinline preload="metadata" class="max-h-[90vh] max-w-[90vw] rounded-[2px]"></video>
                    <img v-else-if="activeMedia" :src="activeMedia.full ?? activeMedia.src" :alt="product.name" class="max-h-[90vh] max-w-[90vw] rounded-[2px] object-contain shadow-2xl">
                </div>
            </div>
        </Teleport>
    </AppLayout>
</template>

<style>
/* Tudo preso em .pd2 pra não vazar pro resto da loja. Medidas e cores
   tiradas da página de referência (izeshop): fundo #F7F7F7, cards brancos
   raio 20px, amarelo #FCBD10, verde #00AB21, azul #0044C3 / #002F88
   (azul escuro trocado pelo azul claro #2563EB, pedido 2026-10-23).
   Verde fechado para #00851C (4,8:1 com branco; o #00AB21 dava 3,1 no PageSpeed, 2026-10-21);
   no tema escuro volta o #00AB21, que passa no fundo escuro. Cinza --muted #767676 → #6b6b6b
   (4,2 → 5,0:1 no fundo #F7F7F7). */
.pd2 {
    --bg: #f7f7f7; --card: #fff; --ink: #18212e; --text: #575757; --muted: #6b6b6b; --line: #ebebeb; --soft: #f9f9f9; --sunk: #f3f3f3;
    --yellow: #fcbd10; --yellow-edge: #5a4200; --green: #00851c; --green-edge: #006915; --blue: #2563eb; --navy: #2563eb; --star: #fcbd10;
    --shadow: 0 0 10px 0 rgba(218, 218, 218, .24); --shadow-strong: 0 17px 10px 0 rgba(218, 218, 218, .24);
    background: var(--bg); color: var(--text); font: 400 16px/1.5 Poppins, system-ui, sans-serif; -webkit-font-smoothing: antialiased;
    padding-bottom: 40px;
}
.dark .pd2 {
    --bg: #0b0f17; --card: #141a24; --ink: #f3f4f6; --text: #c4c9d2; --muted: #9ca3af; --line: #273042; --soft: #1a2130; --sunk: #1f2736;
    --blue: #7aa2ff; --green: #00ab21; --shadow: none; --shadow-strong: none;
}
/* Os estilos gerais da página não entram no card de produto (.card-produto, pedido
   2026-10-22): no "Você também pode gostar de" ele ficava diferente do resto da loja
   (título apertado, margem embaixo do "Frete grátis" e "Detalhes" cinza). */
.pd2 img:not(.card-produto *) { max-width: 100%; display: block; }
.pd2 a:not(.card-produto *) { color: inherit; }
.pd2 :is(h1, h2, h3):not(.card-produto *) { color: var(--ink); font-family: inherit; margin: 0; line-height: 1.2; }
.pd2 h2 { font-size: 28px; font-weight: 500; margin-bottom: 16px; }
.pd2 p:not(.card-produto *) { margin: 0 0 14px; }
.pd2 .sem-margem { margin: 0; }
/* Mesma largura do cabeçalho e do resto da loja (max-w-[1320px] px-6): com 1400px o produto passava do menu. */
.pd2 .wrap { max-width: 1320px; margin: 0 auto; padding: 0 24px; }
.pd2 .card { background: var(--card); border-radius: 20px; box-shadow: var(--shadow); padding: 20px; }
.pd2 :focus-visible { outline: 3px solid var(--blue); outline-offset: 2px; }

/* faixa amarela */
.pd2 .faixa { background: #F37021; color: #111; display: flex; justify-content: center; align-items: center; gap: 14px; flex-wrap: wrap; padding: 10px 16px; font-weight: 600; font-size: 14px; letter-spacing: .5px; }
.pd2 .faixa i { margin-right: 6px; }
.pd2 .selo-full i { margin: 0 1px 0 0; font-size: 0.9em; width: auto; color: inherit; }
/* Faixa laranja (cor da logo): ⚡FULL em preto só aqui (pedido 2026-10-10). */
.pd2 .faixa .selo-full { color: #111; }
/* Faixa laranja com a mesma fonte do "⚡FULL" (itálico 800), pedido do Lira 2026-10-23. */
.pd2 .faixa > span:not(.sep) { font-style: italic; font-weight: 800; }
.pd2 .faixa .sep { opacity: .4; }

.pd2 .migalhas { font-size: 14.5px; color: var(--muted); padding: 18px 0 12px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pd2 .migalhas a { color: var(--muted); text-decoration: none; }
.pd2 .migalhas a:hover { text-decoration: underline; }

/* grade 60/40: o box de compra ocupa a coluna da direita, fixo */
.pd2 .col-principal { display: grid; grid-template-columns: minmax(0, 60fr) minmax(0, 40fr); gap: 20px; align-items: start; }
.pd2 .col-principal > .card { grid-column: 1; }
/* Caixa presa como na Mavo (pedido 2026-10-23): rola até o fim e trava no rodapé da tela;
   o top vem do script (ajustarTopoCompra). Abaixo de 900px vira static. */
.pd2 .col-principal > .compra { grid-column: 2; grid-row: 1 / span 7; position: sticky; box-shadow: var(--shadow-strong); }
.pd2 .galeria-card { box-shadow: var(--shadow-strong); padding: 10px; }

/* galeria: miniaturas à esquerda (20%), foto à direita (80%) */
.pd2 .galeria { display: flex; flex-direction: row-reverse; gap: 20px; }
.pd2 .foto { position: relative; flex: 0 0 calc(80% - 10px); aspect-ratio: 1; border-radius: 14px; overflow: hidden; background: var(--card); cursor: zoom-in; user-select: none; }
.pd2 .galeria.sem-miniaturas .foto { flex-basis: 100%; }
.pd2 .foto img, .pd2 .foto video { width: 100%; height: 100%; object-fit: contain; }
.pd2 .foto .vazio { height: 100%; display: grid; place-items: center; font-size: 56px; color: var(--muted); opacity: .4; }
.pd2 .miniaturas { flex: 1; display: flex; flex-direction: column; gap: 20px; max-height: 640px; overflow-y: auto; scrollbar-width: thin; }
.pd2 .miniaturas button { position: relative; display: block; width: 100%; flex: 0 0 auto; padding: 0; border: 2px solid transparent; border-radius: 10px; overflow: hidden; background: none; cursor: pointer; aspect-ratio: 1; transition: border-color .2s; }
.pd2 .miniaturas button:hover { border-color: var(--line); }
.pd2 .miniaturas button[aria-current=true] { border-color: var(--yellow); }
/* Foto da variação escolhida: borda azul, sem sair do lugar na galeria. */
.pd2 .miniaturas button.da-variacao { border-color: var(--blue); }
.pd2 .miniaturas button.da-variacao[aria-current=true] { box-shadow: 0 0 0 2px var(--yellow); }
/* Foto e vídeo presos no quadrado da miniatura (o <video> tem altura própria
   e ficava maior que as fotos). */
.pd2 .miniaturas img, .pd2 .miniaturas video { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; border-radius: 0; background: #000; }
.pd2 .miniaturas img { background: none; }
.pd2 .play { position: absolute; inset: 0; display: grid; place-items: center; background: rgba(0, 0, 0, .35); color: #fff; font-size: 12px; pointer-events: none; }
.pd2 .play.grande { background: rgba(0, 0, 0, .18); }
.pd2 .play.grande i { width: 84px; height: 84px; border-radius: 50%; background: rgba(0, 0, 0, .6); border: 3px solid #fff; display: grid; place-items: center; font-size: 30px; padding-left: 6px; box-shadow: 0 6px 24px rgba(0, 0, 0, .35); transition: transform .2s, background .2s; }
.pd2 .capa-video { position: absolute; inset: 0; display: block; width: 100%; height: 100%; padding: 0; border: 0; background: none; cursor: pointer; }
.pd2 .capa-video:hover .play.grande i, .pd2 .capa-video:focus-visible .play.grande i { transform: scale(1.08); background: rgba(0, 0, 0, .75); }
.pd2 .seta { position: absolute; top: 50%; transform: translateY(-50%); width: 38px; height: 38px; border: 0; border-radius: 50%; background: rgba(0, 0, 0, .3); color: #fff; cursor: pointer; }
.pd2 .seta.esq { left: 10px; }
.pd2 .seta.dir { right: 10px; }

/* box de compra */
.pd2 .compra { padding: 20px 20px 24px; }
.pd2 .titulo { display: flex; gap: 12px; align-items: flex-start; justify-content: space-between; }
.pd2 .compra h1 { font-size: 26px; font-weight: 500; text-transform: capitalize; }
.pd2 .fav { flex: 0 0 auto; width: 40px; height: 40px; border-radius: 50%; border: 1px solid var(--line); background: var(--card); display: grid; place-items: center; color: var(--muted); cursor: pointer; text-decoration: none; }
.pd2 .fav.favorito-ativo { background: #f2540d; border-color: #f2540d; color: #fff; }
.pd2 .nota { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin: 12px 0 4px; font-size: 16px; font-weight: 500; color: var(--ink); line-height: 1.7; }
.pd2 .nota a { text-decoration: none; }
.pd2 .condicao { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; margin: 0 0 4px; font-size: 14px; color: var(--text); }
.pd2 .condicao + .nota { margin: 4px 0 8px; }
/* Tags copiadas da Mavo no ar (2026-10-23): mesmas cores (#fff600/#000), 3px 5px, cantos de 3px, 13px e 10px.
   POR TEMPO LIMITADO! = degradê amarelo que corre em 3s sem parar (featureAnimation da Mavo). */
.pd2 .tag-novo, .pd2 .tag-exclusivo, .pd2 .tag-tempo { display: inline-block; padding: 3px 5px; border-radius: 3px; font-size: 10px; font-weight: 400; line-height: 1.3; white-space: nowrap; }
.pd2 .tag-novo { background: #fff600; color: #000; font-size: 13px; }
.pd2 .tag-exclusivo { background: #000; color: #fff600; }
.pd2 .tag-tempo { color: #000; background: linear-gradient(90deg, #fff600 0, #dca201 50%, #fef777 100%); background-size: 300% 100%; animation: tag-tempo-corre 3s linear infinite; }
@keyframes tag-tempo-corre { 0% { background-position: 0 center; } 50% { background-position: 150% center; } 100% { background-position: 300% center; } }
/* "Só N unidades!" no formato da Mavo com as cores da loja (azul e marinho). */
.pd2 .estoque-baixo { margin: 12px 0 0; }
.pd2 .estoque-baixo p { margin: 0 0 6px; font-size: 15px; color: var(--navy); }
.pd2 .estoque-baixo b { color: var(--blue); font-weight: 700; }
.pd2 .estoque-baixo i { color: #f97316; }
.dark .pd2 .estoque-baixo p { color: var(--text); }
.pd2 .estoque-barra { height: 8px; border-radius: 9999px; background: #dbe4f7; overflow: hidden; }
.dark .pd2 .estoque-barra { background: rgba(255, 255, 255, .15); }
/* Barra abre cheia, recolhe até o número (1,2 s) e depois perde uma unidade; as listras correm por cima. */
.pd2 .estoque-barra span { display: block; height: 100%; border-radius: inherit; background: linear-gradient(90deg, var(--navy), var(--blue)); position: relative; overflow: hidden; transition: width 1.2s ease-in-out; }
.pd2 .estoque-barra span::after { content: ''; position: absolute; inset: 0; background: repeating-linear-gradient(45deg, rgba(255, 255, 255, .28) 0 8px, transparent 8px 16px); background-size: 22.6px 100%; animation: estoque-listras 1s linear infinite; }
@keyframes estoque-listras { to { background-position: 22.6px 0; } }
.dark .pd2 .estoque-barra span { background: var(--blue); }
.pd2 .nota .media { font-size: 15px; }
.pd2 .estrelas { color: var(--star); font-size: 15px; letter-spacing: 1px; white-space: nowrap; }
.pd2 .checks { list-style: none; margin: 14px 0 0; padding: 0; font-size: 16px; color: var(--text); }
/* Check sempre verde (o emoji ✔️ mudava de cor conforme o aparelho) — pedido 2026-10-10. */
.pd2 .checks li i { color: #00a650; margin-right: 6px; font-size: 1.1em; -webkit-text-stroke: 0.8px #00a650; }
.pd2 .divisor { border: 0; border-top: 1px solid #777; margin: 16px 0; opacity: .6; }

/* Preço em largura cheia (pedido 2026-10-23): riscado + −N%, preço, Pix, parcela. */
.pd2 .preco { display: flex; flex-direction: column; align-items: flex-start; gap: 6px; margin-bottom: 15px; }
.pd2 .a-partir { font-size: 14px; color: #575757; }
.pd2 .linha-de { display: flex; align-items: center; gap: 8px; }
.pd2 .de { color: #8a8a8a; font-size: 16px; font-weight: 400; text-decoration: line-through; }
.pd2 .selo-off { display: inline-block; background: #c2410c; color: #fff; border-radius: 999px; padding: 2px 8px; font-size: 12px; font-weight: 700; line-height: 1.4; }
.pd2 .linha-cupom-bf { font-size: 14px; color: var(--ink); margin-top: -4px; }
.pd2 .leve-dois { display: flex; align-items: flex-start; gap: 8px; margin: -4px 0 15px; padding: 10px 12px; border: 1px dashed #F2691C; border-radius: 10px; background: #FFF4EC; color: #18212e; font-size: 14px; line-height: 1.4; }
.pd2 .leve-dois i { color: #F2691C; margin-top: 2px; }
.pd2 .leve-dois b { color: #C2410C; }
.pd2 .leve-dois { align-items: center; }
.pd2 .leve-dois > span { flex: 1; }
.pd2 .leve-dois .leve-dois-botao { flex-shrink: 0; border: 0; border-radius: 999px; background: #F2691C; color: #fff; font-weight: 700; font-size: 13px; padding: 8px 14px; cursor: pointer; }
.pd2 .leve-dois .leve-dois-botao:hover { background: #D9550C; }
.pd2 .leve-dois .leve-dois-botao:disabled { opacity: .6; cursor: default; }
.pd2 .leve-dois .leve-dois-cupom { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; letter-spacing: .02em; }
.dark .pd2 .leve-dois { background: transparent; color: var(--text); }
.pd2 .por { color: var(--green); font-size: 36px; font-weight: 700; line-height: 1.1; font-variant-numeric: tabular-nums; }
.pd2 .linha-pix { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; color: #00851c; }
.pd2 .linha-pix i { font-size: 18px; width: 18px; color: #00851c; }
.pd2 .valor-pix { font-size: 20px; font-weight: 700; line-height: 1.2; font-variant-numeric: tabular-nums; }
.pd2 .selo-pix { display: inline-block; background: #00851c; color: #fff; border-radius: 999px; padding: 2px 8px; font-size: 12px; font-weight: 700; line-height: 1.4; }
.pd2 .nota-pix { margin: -4px 0 0; font-size: 12px; color: #575757; }
.dark .pd2 .linha-pix, .dark .pd2 .linha-pix i { color: var(--green); }
.dark .pd2 .nota-pix, .dark .pd2 .a-partir { color: var(--text); }
.pd2 .parc { color: #18212e; font-size: 16px; }
.pd2 .parc strong { font-weight: 700; }
.dark .pd2 .parc { color: var(--ink); }

.pd2 .subtitulo { display: block; font-size: 16px; font-weight: 600; color: var(--ink); margin-bottom: 10px; }
.pd2 .variacoes, .pd2 .leve-mais { margin: 6px 0 16px; }
.pd2 .opcoes { display: flex; flex-wrap: wrap; gap: 8px; }
.pd2 .opcao { display: inline-flex; align-items: center; gap: 8px; border: 1px solid #b9b9b9; border-radius: 10px; padding: 6px 12px; font: inherit; font-size: 14px; text-align: left; text-decoration: none; color: var(--ink); background: #fff; cursor: pointer; }
.pd2 .opcao img { width: 34px; height: 34px; border-radius: 2px; object-fit: cover; }
.pd2 .opcao:hover { border-color: var(--ink); }
.pd2 .opcao.atual { border: 2px solid var(--yellow); font-weight: 600; }
.pd2 span.opcao.atual { cursor: default; }
.pd2 .opcao.esgotada { opacity: .5; text-decoration: line-through; }
/* Variação obrigatória (pedido 2026-10-15): alerta vermelho ao lado do título. */
.pd2 .alerta-variacao { display: inline-flex; align-items: center; gap: 6px; margin-left: 10px; padding: 3px 10px; border-radius: 999px; background: #dc2626; color: #fff; font-size: 13px; font-weight: 600; vertical-align: middle; animation: pd2-tremer .35s; }
.pd2 .variacoes.com-alerta .opcao { border-color: #dc2626; }
.pd2 .acao.sem-variacao .btn, .pd2 .acao.sem-variacao .qtd button[aria-label="Aumentar quantidade"] { opacity: .5; }
@keyframes pd2-tremer { 0%, 100% { transform: translateX(0); } 25% { transform: translateX(-4px); } 75% { transform: translateX(4px); } }
.pd2 .leve-mais ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 6px; font-size: 14px; }
.pd2 .leve-mais .kit { width: 100%; display: flex; justify-content: space-between; gap: 10px; align-items: center; border: 1px solid #b9b9b9; border-radius: 10px; padding: 8px 12px; background: transparent; color: var(--ink); font: inherit; font-size: 14px; text-align: left; cursor: pointer; }
.pd2 .leve-mais .kit:hover { border-color: var(--ink); }
.pd2 .leve-mais .kit[aria-pressed=true] { border: 2px solid var(--yellow); padding: 7px 11px; }
.pd2 .leve-mais .kit-off { color: #00851c; font-weight: 700; }
.dark .pd2 .leve-mais .kit-off { color: var(--green); }
.pd2 .leve-mais strong { color: var(--ink); }
.pd2 .total-pix { color: #00851c; }

.pd2 .acao { display: flex; gap: 10px; margin: 6px 0 10px; }
.pd2 .qtd { display: inline-flex; align-items: center; gap: 4px; border-radius: 10px; background: var(--soft); border: 1px solid var(--line); padding: 5px; flex: 0 0 auto; }
.pd2 .qtd button { width: 34px; height: 100%; min-height: 40px; border: 0; border-radius: 10px; background: #e8e9ef; color: #000; font-weight: 700; font-size: 16px; cursor: pointer; }
.dark .pd2 .qtd button { background: var(--sunk); color: var(--ink); }
.pd2 .qtd button:hover { background: var(--soft); }
.pd2 .qtd button:disabled { opacity: .4; cursor: not-allowed; }
.pd2 .qtd input { width: 44px; border: 0; background: transparent; text-align: center; font: inherit; color: var(--ink); -moz-appearance: textfield; }
.pd2 .qtd input::-webkit-inner-spin-button, .pd2 .qtd input::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
.pd2 .btn { flex: 1; display: flex; align-items: center; justify-content: center; background: var(--green); color: #fff; font: 600 24px Poppins, sans-serif; text-transform: uppercase; border: 0; border-bottom: 2px solid var(--green-edge); border-radius: 10px; min-height: 54px; padding: 0 20px; cursor: pointer; transition: all .2s; }
.pd2 .btn:hover { background: var(--green-edge); border-color: #004f10; color: #fff; }
.pd2 .btn:disabled { opacity: .5; cursor: not-allowed; }
.pd2 .btn-sec { width: 100%; display: flex; align-items: center; justify-content: center; gap: 8px; background: transparent; color: var(--ink); border: 1px solid #b9b9b9; border-radius: 10px; min-height: 44px; font: 500 15px Poppins, sans-serif; cursor: pointer; }
.pd2 .btn-sec:hover { background: var(--soft); }
.pd2 .btn-sec:disabled { opacity: .5; cursor: not-allowed; }
.pd2 .btn-sec.pequeno { width: auto; min-height: 38px; padding: 0 16px; font-size: 14px; margin-top: 12px; }
.pd2 .total { font-size: 14px; margin: 0 0 10px; }
.pd2 .total strong { color: var(--ink); }
.pd2 .esgotado { margin: 10px 0; color: #dc2626; font-weight: 600; }
.pd2 .bandeiras { display: flex; flex-wrap: wrap; justify-content: center; align-items: center; gap: 8px; margin: 18px 0; }
.pd2 .bandeiras.esquerda { justify-content: flex-start; margin-top: 0; }
/* Bandeiras sem a sombra embutida (era a linha à direita): borda fina nos 4 lados e cantos de 4px, como no rodapé (pedido 2026-10-14). */
/* As 7 bandeiras sempre numa linha: cada uma ocupa 1/7 da largura, no máximo 67px (45px de altura). */
.pd2 .bandeiras img { width: calc((100% - 6 * 8px) / 7); max-width: 67px; height: auto; box-sizing: border-box; border: 1px solid rgba(0, 0, 0, .12); border-radius: 4px; }

.pd2 .fretefundo { list-style: none; margin: 0; padding: 5px 15px; border-radius: 7px; background: var(--soft); border: 1px solid var(--line); }
.pd2 .fretefundo li { display: grid; grid-template-columns: 44px 1fr; gap: 12px; align-items: center; padding: 10px 0; font-size: 15px; line-height: 22px; color: #545454; }
.dark .pd2 .fretefundo li { color: var(--text); }
.pd2 .fretefundo li + li { border-top: 1px solid var(--line); }
.pd2 .fretefundo i { font-size: 22px; color: #000; text-align: center; margin-top: 2px; }
.dark .pd2 .fretefundo i { color: var(--ink); }
.pd2 .fretefundo b { color: var(--blue); }
.pd2 .fretefundo .selo-img { width: 44px; height: 44px; object-fit: contain; }
.pd2 .fretefundo .selo-icone { display: flex; width: 44px; height: 44px; align-items: center; justify-content: center; border-radius: 9999px; background: #e7f8ec; }
.pd2 .fretefundo .selo-icone i { margin: 0; color: #00a650; }
.pd2 .fretefundo .escudo { position: relative; }
.pd2 .fretefundo .escudo .fa-check { position: absolute; font-size: 10px; color: #fff; margin-top: 1px; }
.pd2 .fretefundo .selo-full i { font-size: 0.9em; margin: 0 1px 0 0; color: inherit; text-align: left; }
.pd2 .fretefundo a { color: var(--blue); text-decoration: underline; }

.pd2 .prazo-cep { margin: 0 0 14px; background: #f8f9fb; border-radius: 14px; padding: 14px 12px; }
.pd2 .prazo-cep label { display: block; font-size: 16px; font-weight: 500; color: #111; margin-bottom: 10px; text-align: center; }
.pd2 .prazo-cep .linha { display: flex; gap: 10px; }
.pd2 .prazo-cep input { flex: 1; min-width: 0; height: 46px; border: 1px solid #cdd5e1; border-radius: 16px; padding: 0 14px; font: inherit; font-size: 16px; background: #e8f0fe; color: #000; }
/* Fonte preta no campo do CEP, inclusive o "00000-000", que ficava transparente (pedido do Lira 2026-10-28). */
html:not(.dark) .pd2 .prazo-cep input:not([type="radio"])::placeholder { color: #000; opacity: 1; }
.pd2 .prazo-cep button { height: 46px; padding: 0 26px; border: 0; border-radius: 16px; background: #13bce6; color: #fff; font: 600 19px Poppins, sans-serif; cursor: pointer; }
.pd2 .prazo-cep button:disabled { opacity: .6; }
.pd2 .prazo-cep p { margin: 8px 0 0; font-size: 14px; }
.dark .pd2 .prazo-cep { background: #141a24; }
.dark .pd2 .prazo-cep label { color: #f3f4f6; }
.dark .pd2 .prazo-cep input { background: #1f2736; border-color: #3f3f46; color: #f3f4f6; }
.pd2 .prazo-cep .erro { color: #dc2626; }
/* Endereço do CEP no mesmo azul do botão "calcular", também no tema escuro. */
.pd2 .prazo-cep .rua { color: #111827; font-weight: 600; font-size: 16px; margin: 10px 0 0; }
.pd2 .prazo-cep .rua i { margin-right: 4px; color: #F27A2A; }
/* descrição no visual da v1 */
.pd2 .descricao-card { position: relative; overflow: hidden; padding-top: 34px; }
.pd2 .desc-cabecalho { text-align: center; max-width: 640px; margin: 0 auto 26px; }
/* Definição fixa do Lira (2026-10-20): ícone branco no círculo laranja claro e frase em negrito no laranja
   oficial do logo da KazaKora (#F1691B). Não trocar por amarelo nem por cor do tema. */
.pd2 .desc-icone { display: inline-flex; width: 48px; height: 48px; border-radius: 50%; align-items: center; justify-content: center; font-size: 18px; background: #f59a62; color: #fff; }
.pd2 .desc-eyebrow { margin: 12px 0 6px; font-size: 13px; font-weight: 800; letter-spacing: .22em; text-transform: uppercase; color: #f1691b; }
.pd2 .desc-cabecalho h2 { margin: 0; font-size: 28px; }
.pd2 .bloco-anuncio + .bloco-anuncio { margin-top: 30px; padding-top: 26px; border-top: 1px solid var(--line); }
.pd2 .bloco-anuncio h3 { font-size: 22px; font-weight: 600; margin: 0 0 14px; }
.pd2 .bloco-anuncio p { font-size: 16px; line-height: 1.7; }
.pd2 .bloco-anuncio > div > :last-child { margin-bottom: 0; }
.pd2 .com-foto { display: grid; grid-template-columns: minmax(0, 320px) 1fr; gap: 32px; align-items: center; }
.pd2 .com-foto.foto-direita { grid-template-columns: 1fr minmax(0, 320px); }
.pd2 .com-foto.foto-direita .foto-desc { order: 2; }
.pd2 .foto-desc { width: 100%; aspect-ratio: 1; object-fit: cover; border-radius: 12px; background: #fff; border: 1px solid var(--line); }
.pd2 .beneficios { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
.pd2 .beneficios li { display: flex; gap: 10px; align-items: flex-start; }
.pd2 .beneficios i { color: #10b981; margin-top: 4px; }
.pd2 .beneficios strong { color: var(--ink); }
/* Dúvidas comuns em dropdown (14/11/2026): pergunta em negrito na cor do tema da página (--blue), resposta abre no toque. */
.pd2 .na-caixa ul { list-style: none; margin: 0; padding: 0; display: grid; gap: 10px; }
.pd2 .na-caixa li { display: flex; gap: 10px; align-items: flex-start; font-size: 15px; line-height: 1.45; }
.pd2 .na-caixa li > i { color: #16a34a; margin-top: 3px; }
.pd2 .na-caixa-brinde { display: inline-block; margin-left: 8px; padding: 1px 8px; border-radius: 999px; background: #dc2626; color: #fff; font-size: 11px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; vertical-align: 2px; }
.pd2 .tabela-medidas-rolagem { overflow-x: auto; -webkit-overflow-scrolling: touch; border: 1px solid var(--line); border-radius: 12px; }
.pd2 .tabela-medidas table { width: 100%; border-collapse: collapse; font-size: 14px; white-space: nowrap; }
.pd2 .tabela-medidas th, .pd2 .tabela-medidas td { padding: 9px 12px; text-align: center; border-bottom: 1px solid var(--line); }
.pd2 .tabela-medidas thead th { background: var(--blue); color: #fff; font-weight: 700; }
.pd2 .tabela-medidas tbody th { position: sticky; left: 0; background: var(--card); font-weight: 800; }
.pd2 .tabela-medidas tbody tr:nth-child(even) td { background: rgba(0, 0, 0, .03); }
.pd2 .tabela-medidas-nota { margin-top: 8px; font-size: 13px; opacity: .8; }
.pd2 .duvida { margin-top: 10px; border: 1px solid var(--line); border-radius: 12px; background: var(--card); overflow: hidden; }
.pd2 .duvida summary { display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 13px 14px; cursor: pointer; list-style: none; color: var(--blue); font-weight: 800; font-size: 15px; line-height: 1.35; }
.pd2 .duvida summary i { flex: none; width: auto; font-size: 13px; color: var(--blue); transition: transform .2s; }
.pd2 .duvida[open] summary i { transform: rotate(180deg); }
.pd2 .duvida[open] summary { border-bottom: 1px solid var(--line); }
.pd2 .bloco-anuncio .duvida p { margin: 0; padding: 12px 14px 14px; }

/* conteúdo */
.pd2 .descricao { color: #000; }
.pd2 .dimensoes-embalagem { margin: 16px 0 0; font-size: 15px; color: #000; }
.pd2 .medidas-embalagem { margin: 24px 0 0; padding: 16px 18px; border: 1px solid var(--line); border-radius: 12px; background: #f7f8fa; }
.pd2 .medidas-titulo { display: flex; align-items: center; gap: 8px; margin: 0 0 12px; font-size: 14px; font-weight: 600; color: #000; }
.pd2 .medidas-grade { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin: 0; }
.pd2 .medidas-grade > div { min-width: 0; padding: 10px 6px; border-radius: 10px; background: #fff; border: 1px solid var(--line); text-align: center; }
.pd2 .medidas-grade dt { font-size: 12px; color: #6b7280; }
.pd2 .medidas-grade dd { margin: 2px 0 0; font-size: 20px; font-weight: 700; color: #000; font-variant-numeric: tabular-nums; }
.pd2 .medidas-grade dd span { margin-left: 3px; font-size: 13px; font-weight: 500; color: #6b7280; }
.dark .pd2 .medidas-embalagem, .dark .pd2 .medidas-grade > div { background: transparent; }
.dark .pd2 .medidas-titulo, .dark .pd2 .medidas-grade dd { color: var(--text); }
.dark .pd2 .dimensoes-embalagem { color: var(--text); }
.dark .pd2 .descricao { color: var(--text); }
.pd2 .descricao h3 { font-size: 20px; font-weight: 600; margin: 0 0 10px; }
.pd2 .bloco + .bloco { margin-top: 22px; }
.pd2 .lista { margin: 0 0 14px; padding-left: 22px; list-style: disc; }
.pd2 .lista li { margin-bottom: 4px; }
.pd2 .linhas { list-style: none; margin: 0 0 14px; padding: 0; }
.pd2 .bloco > :last-child { margin-bottom: 0; }
/* banners promocionais (sorteio AirFryer e livros digitais) */
.pd2 .promo { display: flex; align-items: center; gap: 24px; }
.pd2 .promo h2 { margin-bottom: 12px; }
.pd2 .promo-texto { flex: 1 1 auto; }
.pd2 .promo-img { flex: 0 0 auto; height: auto; border-radius: 12px; }
.pd2 .promo-sorteio { width: 190px; }
.pd2 .promo-condicoes, .pd2 .promo-texto-livre { white-space: pre-line; }
.pd2 .livros-oferta .livros-condicoes { margin: 10px 0 0; font-size: 14px; color: var(--muted); }
.pd2 .promo-botao { display: inline-flex; align-items: center; gap: 8px; margin-top: 4px; padding: 10px 18px; border-radius: 999px; background: var(--green); color: #fff; font-size: 14px; font-weight: 700; text-decoration: none; }
.pd2 .promo-botao:hover { background: var(--green-edge); color: #fff; }
.pd2 .promo-botao:focus-visible { outline: 2px solid var(--green); outline-offset: 3px; }
.pd2 .livros-botao { margin-top: 14px; }
.pd2 .promo-livros { display: grid; grid-template-columns: minmax(0, 1fr) 240px; gap: 32px; align-items: center; }
.pd2 .promo-livros h2 { margin-bottom: 18px; }
.pd2 .promo-livros.so-brinde { grid-template-columns: minmax(0, 1fr) minmax(0, 1.4fr); }
.pd2 .brinde-especial-ico { display: grid; place-items: center; width: 96px; height: 96px; border-radius: 24px; background: #eefaf1; color: #21a346; font-size: 46px; }
.pd2 .perto-compra { display: flex; flex-direction: column; gap: 8px; margin: 0 0 12px; }
.pd2 .perto-compra-item { display: flex; align-items: center; gap: 10px; margin: 0; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--line); background: var(--soft); font-size: 14px; line-height: 1.35; color: var(--ink); }
.pd2 .perto-compra-item i { flex: 0 0 auto; color: #21a346; font-size: 18px; }
.pd2 .perto-compra-item.natal { border-color: #21a346; background: #eefaf1; }
.pd2 .perto-compra-item.natal b { color: #157a33; }
.pd2 .livros-img { display: block; width: 100%; height: auto; }
.pd2 .livros-zoom { display: block; width: 100%; padding: 0; border: 0; background: none; cursor: zoom-in; line-height: 0; }
.pd2 .livros-zoom:focus-visible { outline: 2px solid var(--green); outline-offset: 4px; }
.pd2 .livros-oferta p { margin: 0 0 14px; font-size: 17px; line-height: 1.5; }
.pd2 .livros-lista { display: flex; flex-direction: column; gap: 6px; font-size: 14px !important; color: var(--ink); }
.pd2 .livros-lista i { color: var(--green); }
.pd2 .livros-oferta .livros-gratis { margin: 0; color: var(--ink); }
.pd2 .livros-gratis b { color: var(--green); font-weight: 700; white-space: nowrap; }
.pd2 .garantia { display: grid; grid-template-columns: 20% 80%; gap: 10px; align-items: center; }
.pd2 .garantia p { margin: 0 0 0 10px; }
.pd2 .selo-garantia { width: 100%; max-width: 160px; height: auto; }

/* avaliações e FAQ em largura total */
.pd2 .largura-total { margin-top: 20px; }
.pd2 .aval-topo { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 30px; align-items: center; padding-bottom: 30px; }
.pd2 .aval-media { display: flex; align-items: center; gap: 10px; }
.pd2 .caixa-nota { background: var(--green); color: #fff; font-weight: 700; border-radius: 3px; padding: 15px 10px; font-size: 16px; }
.pd2 .base { font-size: 14px; color: var(--text); white-space: nowrap; }
.pd2 .barra-linha { display: grid; grid-template-columns: 7.5em 1fr 40px; gap: 10px; align-items: center; height: 22px; font-size: 14px; }
.pd2 .barra-linha .estrelas { font-size: 13px; }
.pd2 .trilho { position: relative; height: 6px; background: rgba(0, 0, 0, .1); border-radius: 3px; overflow: hidden; }
.dark .pd2 .trilho { background: var(--line); }
.pd2 .trilho span { position: absolute; inset: 0 auto 0 0; background: var(--blue); border-radius: 3px; }
.pd2 .trilho em { position: absolute; left: -9999px; }
.pd2 .qtd-aval { text-align: right; color: var(--ink); }
.pd2 .aval-grade { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 20px; align-items: start; }
.pd2 .aval-item { background: var(--sunk); border-radius: 15px; padding: 14px 15px 10px; box-shadow: 3px 4px 8px rgba(0, 0, 0, .2); color: #000; font-size: 14px; transition: box-shadow .2s; }
.pd2 .aval-item:hover { box-shadow: 3px 4px 15px rgba(0, 0, 0, .4); }
.dark .pd2 .aval-item { color: var(--text); box-shadow: none; }
.pd2 .aval-item .autor { font-weight: 700; color: var(--ink); }
.pd2 .aval-item .autor i { margin-right: 5px; font-size: 12px; }
.pd2 .aval-item .selo-outra-loja { display: inline-block; margin-left: 6px; padding: 1px 8px; border-radius: 999px; background: #eef2f7; color: #475569; font-size: 11px; font-weight: 600; vertical-align: middle; }
.pd2 .aval-item p { margin: 6px 0; font-weight: 300; line-height: 1.5; }
.pd2 .aval-item .nota-data { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 2px 10px; }
.pd2 .aval-item small { color: var(--muted); font-size: 12px; white-space: nowrap; }
.pd2 .fotos-avaliacao { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 6px; }
.pd2 .video-sem-capa { display: block; }
.pd2 .fotos-avaliacao img, .pd2 .fotos-avaliacao video, .pd2 .video-sem-capa { width: 60px; height: 60px; border-radius: 6px; object-fit: cover; background: #000; }
/* Cartão compacto (14/11/2026): texto em até 4 linhas com "ver mais"; no celular, letra e fotos menores. */
.pd2 .aval-item .texto-cortado { display: -webkit-box; -webkit-box-orient: vertical; -webkit-line-clamp: 4; line-clamp: 4; overflow: hidden; }
.pd2 .aval-item .ver-mais { display: inline-block; margin: -2px 0 6px; padding: 0; border: 0; background: none; color: var(--muted); font: inherit; font-size: 12px; font-weight: 700; text-decoration: underline; cursor: pointer; }
@media (max-width: 767px) {
    .pd2 .aval-item { padding: 10px 11px 6px; border-radius: 12px; font-size: 12.5px; box-shadow: 1px 2px 5px rgba(0, 0, 0, .14); }
    .pd2 .aval-item p { margin: 4px 0; line-height: 1.4; }
    .pd2 .aval-item small { font-size: 11px; }
    .pd2 .fotos-avaliacao img, .pd2 .fotos-avaliacao video, .pd2 .video-sem-capa { width: 44px; height: 44px; }
}
.pd2 .fotos-clientes { margin: 10px 0 2px; }
.pd2 .fotos-clientes-titulo { display: flex; align-items: baseline; gap: 8px; margin-bottom: 6px; color: #111827; font-size: 13px; font-weight: 700; text-decoration: none; }
.pd2 .fotos-clientes-titulo span { color: #2563eb; font-size: 12px; font-weight: 600; }
.pd2 .fotos-clientes-lista { display: flex; gap: 6px; overflow-x: auto; scrollbar-width: none; -webkit-overflow-scrolling: touch; }
.pd2 .fotos-clientes-lista::-webkit-scrollbar { display: none; }
.pd2 .fotos-clientes-lista .foto-btn { flex: 0 0 56px; }
.pd2 .fotos-clientes-lista img { width: 56px; height: 56px; border-radius: 10px; object-fit: cover; border: 1px solid #e5e7eb; }
.pd2 .foto-btn { position: relative; padding: 0; border: 0; background: none; cursor: zoom-in; line-height: 0; }
.pd2 .play-video { position: absolute; inset: 0; display: flex; align-items: center; justify-content: center; pointer-events: none; }
.pd2 .play-video i { display: flex; align-items: center; justify-content: center; width: 24px; height: 24px; border-radius: 999px; background: rgba(0,0,0,.6); color: #fff; font-size: 10px; padding-left: 2px; box-shadow: 0 0 0 1.5px rgba(255,255,255,.9); }
.pd2 .aval-mais { margin-top: 18px; text-align: center; }
.pd2 .aval-mais .btn-sec { display: inline-flex; width: auto; min-width: 260px; padding: 0 22px; }
.pd2 .aval-mais span { opacity: .7; font-weight: 400; }
@media (max-width: 767px) { .pd2 .aval-mais .btn-sec { width: 100%; min-width: 0; } }
.aval-lightbox { position: fixed; inset: 0; z-index: 100; display: flex; align-items: center; justify-content: center; background: rgba(0,0,0,.88); padding: 48px 12px; }
.aval-lightbox img, .aval-lightbox video { max-width: min(92vw, 900px); max-height: 82vh; border-radius: 8px; object-fit: contain; }
.aval-lightbox.lb-largo img { max-width: min(96vw, 1400px); max-height: 88vh; cursor: zoom-out; }
.aval-lightbox button { position: absolute; display: flex; align-items: center; justify-content: center; width: 44px; height: 44px; border: 0; border-radius: 999px; background: rgba(255,255,255,.14); color: #fff; font-size: 18px; cursor: pointer; }
.aval-lightbox button:hover { background: rgba(255,255,255,.28); }
.aval-lightbox .lb-fechar { top: 14px; right: 14px; }
.aval-lightbox .lb-esq { left: 10px; top: 50%; transform: translateY(-50%); }
.aval-lightbox .lb-dir { right: 10px; top: 50%; transform: translateY(-50%); }
.aval-lightbox .lb-contador { position: absolute; bottom: 18px; left: 50%; transform: translateX(-50%); color: #fff; font-size: 13px; opacity: .85; }
/* Legenda da foto de cliente no lightbox: nome, estrelas e texto da avaliação (01/12/2026). */
.aval-lightbox:has(.lb-legenda) { padding-bottom: 150px; }
.aval-lightbox:has(.lb-legenda) img, .aval-lightbox:has(.lb-legenda) video { max-height: calc(100vh - 220px); }
.aval-lightbox:has(.lb-legenda) .lb-contador { top: 26px; bottom: auto; }
.aval-lightbox .lb-legenda { position: absolute; left: 50%; bottom: 16px; transform: translateX(-50%); width: min(92vw, 620px); max-height: 124px; overflow-y: auto; padding: 12px 14px; border-radius: 12px; background: rgba(255, 255, 255, .96); color: #1a1a1a; font: 400 14px/1.45 Nunito, Poppins, system-ui, sans-serif; text-align: left; }
.aval-lightbox .lb-legenda b { display: block; font-weight: 700; }
.aval-lightbox .lb-legenda p { margin: 4px 0 0; }
.aval-lightbox .lb-estrelas { color: #f5a623; font-size: 12px; letter-spacing: 1px; }

/* ---------- Seção de avaliações no estilo da referência (pedido do Lira 01/12/2026) ----------
   Medidas da referência em 1440 px: fotos de 120 px com 8 px entre elas, nota de 130 px, barras de
   8 px, botão e seletor de 170 px, resumo em caixa clara e cartões com borda e cantos de 18 px.
   No celular os blocos empilham e só o carrossel rola de lado. */
.pd2 .av-sec {
    --av-ink: #1a1a1a; --av-muted: #6b7280; --av-linha: #ececec; --av-borda: #e3e3e3; --av-claro: #fafafa; --av-cinza: #efefef;
    --av-estrela: #f5a623; --av-verde: #21a346; --av-sombra: #17182c; --av-vermelho: #ef4136; --av-btn: #1a1a1a; --av-btn-txt: #fff;
    --av-display: Fredoka, 'Fredoka One', Poppins, system-ui, sans-serif;
    min-width: 0; color: var(--av-ink);
}
.dark .pd2:not(.pg-brinquedo) .av-sec {
    --av-ink: #f3f4f6; --av-muted: #9ca3af; --av-linha: #273042; --av-borda: #2c3548; --av-claro: #1a2130; --av-cinza: #1f2736;
    --av-sombra: #000; --av-vermelho: #ff7a70; --av-btn: #f3f4f6; --av-btn-txt: #111827;
}
.pd2 .av-cab { display: flex; flex-direction: column; align-items: center; width: fit-content; max-width: 100%; margin: 0 0 18px; text-align: center; }
.pd2 .av-sobre { display: inline-flex; align-items: center; gap: 8px; margin: 0 0 8px !important; color: var(--av-vermelho); font: 800 12px/1 Nunito, Poppins, system-ui, sans-serif; letter-spacing: .16em; text-transform: uppercase; }
.pd2 .av-icones { display: inline-flex; gap: 0; }
.pd2 .av-icones-estrela { gap: 2px; font-size: 11px; }
.pd2 .av-icones-estrela i:nth-child(1) { color: var(--av-vermelho); }
.pd2 .av-icones-estrela i:nth-child(2) { color: #ffc21a; }
.pd2 .av-icones-estrela i:nth-child(3) { color: #2f80ed; }
.pd2 h2.av-titulo { margin: 0 !important; color: var(--av-ink); font: 600 clamp(28px, 4.2vw, 46px)/1.15 var(--av-display); letter-spacing: -.015em; }
.pd2 .av-titulo em { display: inline-block; margin: 0 .04em; padding: 0 .2em .04em; border-radius: .22em; background: var(--av-verde); color: #fff; font-style: normal; box-shadow: 0 .1em 0 var(--av-sombra); transform: rotate(-1.5deg); }

.pd2 .av-carrossel { display: flex; gap: 8px; margin: 0 0 24px; overflow-x: auto; overscroll-behavior-x: contain; scroll-snap-type: x proximity; -webkit-overflow-scrolling: touch; scrollbar-width: none; padding-bottom: 2px; }
.pd2 .av-carrossel::-webkit-scrollbar { display: none; }
.pd2 .av-foto { position: relative; flex: 0 0 120px; width: 120px; height: 120px; padding: 0; border: 0; border-radius: 8px; overflow: hidden; background: var(--av-cinza); cursor: zoom-in; scroll-snap-align: start; line-height: 0; }
.pd2 .av-foto img, .pd2 .av-foto .video-sem-capa { width: 100%; height: 100%; object-fit: cover; border-radius: 0; }
.pd2 .av-foto:focus-visible { outline-offset: -3px; }

.pd2 .av-painel { display: grid; grid-template-columns: 130px minmax(0, 1fr) 170px; gap: 32px; align-items: center; margin: 0 0 20px; }
.pd2 .av-nota { display: flex; flex-direction: column; align-items: center; gap: 4px; padding-right: 32px; border-right: 1px solid var(--av-linha); box-sizing: content-box; }
.pd2 .av-nota strong { color: var(--av-ink); font: 700 48px/1 Nunito, Poppins, system-ui, sans-serif; }
.pd2 .av-estrelas { color: var(--av-estrela); font-size: 18px; letter-spacing: 1px; white-space: nowrap; }
.pd2 .av-estrelas.pequenas { font-size: 12px; }
.pd2 .av-qtd { color: var(--av-muted); font-size: 13.6px; white-space: nowrap; }
.pd2 .av-barras { display: flex; flex-direction: column; gap: 6px; min-width: 0; }
.pd2 .av-linha { display: grid; grid-template-columns: 30px minmax(0, 1fr) 34px; gap: 8px; align-items: center; color: var(--av-ink); font-size: 13px; }
.pd2 .av-n { white-space: nowrap; }
.pd2 .av-n i { font-size: 9px; }
.pd2 .av-trilho { position: relative; height: 8px; border-radius: 4px; background: var(--av-linha); overflow: hidden; }
.pd2 .av-trilho > span { position: absolute; inset: 0 auto 0 0; border-radius: 4px; background: var(--av-estrela); }
.pd2 .av-cont { text-align: left; }
.pd2 .av-acoes { display: flex; flex-direction: column; gap: 10px; }
.pd2 .av-acoes-so { max-width: 220px; margin: 0 0 20px; }
.pd2 .av-btn { display: flex; align-items: center; justify-content: center; min-height: 40px; padding: 9px 16px; border: 0; border-radius: 8px; background: var(--av-btn); color: var(--av-btn-txt) !important; font: 600 14.4px/1.2 Nunito, Poppins, system-ui, sans-serif; text-decoration: none; cursor: pointer; transition: opacity .15s; }
.pd2 .av-btn:hover { opacity: .88; }
.pd2 .av-ordem select { width: 100%; min-height: 40px; padding: 8px 32px 8px 14px; border: 0; border-radius: 8px; background-color: var(--av-cinza); color: var(--av-ink); font: 400 14px/1.2 Nunito, Poppins, system-ui, sans-serif; cursor: pointer; }
.pd2 .av-ordem select:disabled { opacity: .6; cursor: progress; }

.pd2 .av-resumo { margin: 0 0 18px; padding: 12px 14px; border: 1px solid var(--av-linha); border-radius: 8px; background: var(--av-claro); color: var(--av-ink); font-size: 14.4px; line-height: 1.5; }
.pd2 .av-resumo strong { display: block; margin-bottom: 2px; font-weight: 700; }
.pd2 .av-resumo p { margin: 0 !important; }

/* Cartões: borda clara, cantos de 18 px, nome, estrelas, texto e fotos (a primeira grande). */
.pd2 .av-sec .aval-grade.av-grade { grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; align-items: start; }
.pd2 .av-sec .aval-item.av-card { display: flex; flex-direction: column; gap: 6px; padding: 16px; border: 1px solid var(--av-borda); border-radius: 18px; background: var(--av-claro); box-shadow: none; color: var(--av-ink); font-size: 14.7px; }
.pd2 .av-sec .aval-item.av-card:hover { box-shadow: none; }
.pd2 .av-card .autor { color: var(--av-ink); font-weight: 600; }
/* Selo de outro marketplace numa linha própria, alinhado ao nome (nas páginas que mostram o selo). */
.pd2 .av-card .selo-outra-loja { display: table; margin: 4px 0 0; font-weight: 600; }
.pd2 .av-card p { margin: 0 !important; font-weight: 400; line-height: 1.5; }
.pd2 .av-card .fotos-avaliacao { margin: 4px 0 0; }
.pd2 .av-card .foto-btn.av-foto-grande { flex: 0 0 100%; border-radius: 8px; overflow: hidden; background: var(--av-cinza); }
.pd2 .av-card .av-foto-grande img, .pd2 .av-card .av-foto-grande video, .pd2 .av-card .av-foto-grande .video-sem-capa { width: 100%; height: 200px; object-fit: contain; border-radius: 0; background: var(--av-cinza); }
.pd2 .av-card .fotos-avaliacao .foto-btn:not(.av-foto-grande) img, .pd2 .av-card .fotos-avaliacao .foto-btn:not(.av-foto-grande) video { width: 64px; height: 64px; border-radius: 6px; }

@media (max-width: 1023px) {
    .pd2 .av-painel { grid-template-columns: 120px minmax(0, 1fr) 160px; gap: 20px; }
    .pd2 .av-nota { padding-right: 20px; }
    .pd2 .av-sec .aval-grade.av-grade { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
@media (max-width: 767px) {
    .pd2 .av-cab { width: 100%; }
    .pd2 h2.av-titulo { font-size: clamp(26px, 7.6vw, 32px); }
    .pd2 .av-sobre { font-size: 11px; letter-spacing: .12em; }
    /* O carrossel vai até a borda do cartão e só ele rola de lado. */
    .pd2 .av-carrossel { margin-left: -20px; margin-right: -20px; padding: 0 20px 2px; scroll-padding: 0 20px; }
    .pd2 .av-foto { flex-basis: 112px; width: 112px; height: 112px; }
    .pd2 .av-painel { grid-template-columns: 1fr; gap: 16px; }
    .pd2 .av-nota { padding: 0; border: 0; }
    .pd2 .av-nota strong { font-size: 64px; }
    .pd2 .av-estrelas { font-size: 28px; }
    .pd2 .av-qtd { font-size: 15px; }
    .pd2 .av-linha { font-size: 14px; }
    .pd2 .av-acoes-so { max-width: none; }
    .pd2 .av-sec .aval-grade.av-grade { grid-template-columns: minmax(0, 1fr); gap: 12px; }
    .pd2 .av-sec .aval-item.av-card { padding: 14px; font-size: 14.5px; }
    .pd2 .av-card .av-foto-grande img, .pd2 .av-card .av-foto-grande video, .pd2 .av-card .av-foto-grande .video-sem-capa { height: 220px; }
    .pd2 .av-card .fotos-avaliacao .foto-btn:not(.av-foto-grande) img, .pd2 .av-card .fotos-avaliacao .foto-btn:not(.av-foto-grande) video { width: 64px; height: 64px; }
}

.pd2 details { border-bottom: 1px solid #d5d8dc; }
.dark .pd2 details { border-color: var(--line); }
.pd2 summary { list-style: none; cursor: pointer; padding: 15px; font-size: 20px; font-weight: 500; color: var(--ink); line-height: 1.3; }
.pd2 summary::-webkit-details-marker { display: none; }
.pd2 summary i { width: 1em; }
.pd2 summary .aberto, .pd2 details[open] summary .fechado { display: none; }
.pd2 details[open] summary .aberto { display: inline-block; }
.pd2 details[open] summary { color: var(--blue); }
.pd2 details p { padding: 0 15px 15px; margin: 0; }

/* Faixa de confiança no mesmo tamanho da FerraKora (pedido do Lira 21/11/2026): círculo laranja
   da KazaKora (#F37021) com ícone preto, título laranja em negrito e texto em preto. */
.pd2 .confianca { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); gap: 16px; align-items: stretch; margin: 20px 0; }
.pd2 .confianca div { display: flex; align-items: center; justify-content: center; gap: 14px; padding: 16px 18px; border-radius: 12px; background: #fff; box-shadow: 0 8px 24px rgb(0 0 0 / .08); color: #000; font-size: 14px; line-height: 1.35; }
.pd2 .confianca i { display: flex; align-items: center; justify-content: center; width: 48px; height: 48px; flex: 0 0 48px; border-radius: 999px; background: #f37021; color: #fff; font-size: 22px; }
.dark .pd2 .confianca i { color: #fff; } /* ícone branco no círculo laranja (pedido do Lira 25/11/2026) */
.pd2 .confianca strong { display: block; font-size: 16px; font-weight: 700; line-height: 1.2; color: #f37021; margin-bottom: 2px; }
.pd2 .confianca span { color: #000; }
.pd2 .relacionados h2 { margin-top: 10px; }

/* Barra presa no rodapé: só no celular (pedido 2026-10-24). No computador o
   COMPRAR AGORA preso na caixa já faz esse papel. O estilo dela está no
   bloco de até 767px. */
.pd2 .barra { display: none; }

@media (max-width: 1024px) {
    .pd2 .card { padding: 30px; }
    .pd2 .galeria-card { padding: 10px; }
    .pd2 .confianca { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .pd2 .aval-grade { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 900px) {
    .pd2 .col-principal { grid-template-columns: minmax(0, 1fr); }
    .pd2 .col-principal > .compra { grid-column: 1; grid-row: auto; position: static; }
}
@media (max-width: 767px) {
    /* Faixa amarela do topo numa linha só no celular (pedido 2026-10-10). */
    .pd2 .faixa { flex-wrap: nowrap; gap: 6px; padding: 8px 10px; font-size: 11px; letter-spacing: 0; white-space: nowrap; }
    .pd2 .faixa i { margin-right: 3px; }
    /* Bandeiras menores no celular: as 7 cabem numa linha (pedido 2026-10-10). */
    .pd2 .bandeiras { flex-wrap: nowrap; gap: 5px; }
    .pd2 .bandeiras img { width: calc((100% - 6 * 5px) / 7); }
    .pd2 .wrap { padding: 0 10px; }
    .pd2 .migalhas { display: none; }
    .pd2 .col-principal { padding-top: 10px; }
    .pd2 .card { padding: 20px; }
    .pd2 h2 { font-size: 24px; }
    .pd2 .desc-cabecalho h2 { font-size: 22px; }
    .pd2 .bloco-anuncio h3 { font-size: 19px; }
    .pd2 .com-foto, .pd2 .com-foto.foto-direita { grid-template-columns: 1fr; gap: 14px; }
    .pd2 .com-foto.foto-direita .foto-desc { order: 0; }
    .pd2 .foto-desc { max-width: 320px; margin: 0 auto; }
    .pd2 .compra h1 { font-size: 20px; }
    .pd2 .nota { font-size: 14px; }
    .pd2 .galeria { flex-direction: column; gap: 10px; }
    .pd2 .foto { flex-basis: auto; width: 100%; }
    .pd2 .miniaturas { flex-direction: row; gap: 8px; max-height: none; overflow-x: auto; }
    .pd2 .miniaturas button { flex: 0 0 calc(25% - 6px); }
    .pd2 .btn { font-size: 20px; }
    .pd2 .fretefundo li { font-size: 14px; }
    .pd2 .fretefundo i { color: #7b7b7b; }
    .pd2 .garantia { grid-template-columns: 30% 70%; }
    .pd2 .promo { flex-direction: column; align-items: flex-start; }
    .pd2 .promo-sorteio { width: 160px; align-self: center; }
    .pd2 .promo-livros { grid-template-columns: 1fr; gap: 20px; }
    .pd2 .aval-topo { grid-template-columns: 1fr; gap: 16px; }
    .pd2 .aval-grade { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .pd2 summary { font-size: 17px; padding: 12px; }
    .pd2 .confianca { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 12px; }
    .pd2 .confianca div { flex-direction: column; align-items: center; text-align: center; gap: 8px; padding: 14px 10px; font-size: 12.5px; }
    .pd2 .confianca i { width: 44px; height: 44px; flex-basis: 44px; font-size: 20px; }
    .pd2 .confianca strong { font-size: 14.5px; }
    .pd2 .barra { display: flex; align-items: center; gap: 12px; position: fixed; inset: auto 0 0 0; z-index: 40; background: var(--card); padding: 10px 16px; box-shadow: 0 0 10px 1px rgba(0, 0, 0, .35); transform: none; visibility: visible; transition: none; }
    .pd2 .barra-preco { flex: 1 1 auto; min-width: 0; display: flex; flex-direction: column; line-height: 1.2; }
    .pd2 .barra-preco strong { font-size: 17px; font-weight: 700; color: #00851c; font-variant-numeric: tabular-nums; white-space: nowrap; }
    .pd2 .barra-preco span { font-size: 11px; color: #575757; }
    .dark .pd2 .barra-preco strong { color: var(--green); }
    .dark .pd2 .barra-preco span { color: var(--text); }
    /* Pílula como no computador (pedido do Lira 2026-10-23). */
    .pd2 .barra .btn { flex: 0 0 60%; width: 60%; font-size: 17px; min-height: 46px; padding: 0 12px; border-radius: 999px; }
    .pd2 .barra .btn.texto-longo { font-size: 13.5px; line-height: 1.15; }
    .pd2 { padding-bottom: 80px; }
}
@media (prefers-reduced-motion: reduce) {
    .pd2 * { transition: none !important; }
    .pd2 .tag-tempo, .pd2 .estoque-barra span, .pd2 .estoque-barra span::after { animation: none; }
}

/* Caixa de compra no formato da Mavo (tarefa 2656, print de 23/10 21h; medidas
   conferidas na página da Mavo no ar em 23/10 22h: Manrope, caixa com borda fina
   #f1f1f1 e cantos de 10px, preço 28px/600, botão 64px). Vem por último para valer sobre as regras
   antigas da caixa (e as do celular). */
.pd2 .compra { padding: 30px; color: #1c1c1c; font-family: Manrope, 'DM Sans', system-ui, sans-serif; border: 1px solid #f1f1f1; border-radius: 10px; box-shadow: none; }
/* Faixa "Novo | +N vendidos / EXCLUSIVO / POR TEMPO LIMITADO!" com os valores lidos da Mavo
   no ar (2026-10-23 21h45): Manrope 400, 13px #a7a5a5 no texto, tags 10px com 3px 5px. */
.pd2 .compra .condicao { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; margin: 0 0 8px; font-size: 13px; line-height: 1.4; }
.pd2 .compra .cond-texto { color: #a7a5a5; font-weight: 400; margin-right: 2px; }
.pd2 .compra .tag-exclusivo, .pd2 .compra .tag-tempo { padding: 3px 5px; border-radius: 3px; font-size: 10px; font-weight: 400; line-height: 1.2; letter-spacing: -.1px; }
.pd2 .compra .tag-exclusivo { background: #000; color: #fff600; }
.pd2 .compra h1 { font-size: 20px; font-weight: 700; line-height: 1.45; color: #1c1c1c; text-transform: none; letter-spacing: -.1px; margin: 0; }
.pd2 .compra .nota { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 0 8px; margin: 12px 0 0; font-size: 15px; font-weight: 400; color: #555; line-height: 1.4; text-decoration: none; }
.pd2 .compra .nota .estrelas { color: #fcbd10; font-size: 16px; letter-spacing: 2px; }
.pd2 .compra .nota .media { font-size: 15px; font-weight: 400; color: #555; }
.pd2 .compra .divisor { border: 0; border-top: 1px solid #e9e9e9; opacity: 1; margin: 14px 0 18px; }
.pd2 .compra .preco { display: flex; flex-direction: column; align-items: flex-start; gap: 4px; margin: 0 0 28px; }
.pd2 .compra .a-partir { font-size: 13px; color: #777; }
.pd2 .compra .linha-por { display: flex; align-items: baseline; flex-wrap: wrap; gap: 0 10px; }
.pd2 .compra .por { color: #000; font-size: 28px; font-weight: 600; line-height: 1.15; letter-spacing: 0; }
.pd2 .compra .de { color: #9a9a9a; font-size: 15px; font-weight: 400; line-height: 1.2; text-decoration: line-through; }
.pd2 .compra .parc { display: flex; align-items: center; gap: 4px; color: #1c1c1c; font-size: 15px; line-height: 1.35; }
.pd2 .compra .parc i { color: #1c1c1c; font-size: 14px; margin: 0; }
.pd2 .compra .parc strong { color: #0aac48; font-weight: 700; }
.pd2 .compra .linha-pix { display: flex; align-items: center; gap: 6px; margin-top: 4px; color: #1c1c1c; font-size: 15px; font-weight: 700; line-height: 1.35; }
.pd2 .compra .linha-pix i { color: #0aac48; font-size: 17px; width: 18px; }
.pd2 .compra .linha-pix b { color: #0aac48; font-weight: 600; }
.pd2 .compra .variacoes, .pd2 .compra .leve-mais { margin: 0 0 22px; }
.pd2 .compra .subtitulo { display: flex; flex-wrap: wrap; align-items: center; gap: 4px; font-size: 14px; font-weight: 400; color: #555; margin: 0 0 12px; }
.pd2 .compra .valor-escolhido { color: #555; }
.pd2 .compra .opcoes { gap: 10px; }
.pd2 .compra .opcao { min-height: 44px; padding: 0 18px; border: 1px solid #d4d4d4; border-radius: 999px; background: #fff; color: #333; font-size: 15px; font-weight: 400; }
.pd2 .compra .opcao:hover { border-color: #888; }
.pd2 .compra .opcao.atual { border: 2px solid #2b2b2b; background: #f2f2f2; font-weight: 400; padding: 0 17px; }
/* Cores numa linha só (Power Bank, pedido do Lira 06/12/2026): 5 cores sem quebrar linha; a fonte diminui no lugar de pular para baixo. */
.pd2 .compra .variacoes:not(.modelos) .opcoes { flex-wrap: nowrap; gap: 6px; }
.pd2 .compra .variacoes:not(.modelos) .opcao { flex: 1 1 0; min-width: 0; justify-content: center; min-height: 40px; padding: 0 6px; font-size: 13px; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; }
.pd2 .compra .variacoes:not(.modelos) .opcao.atual { padding: 0 5px; }
.pd2 .compra .variacoes.com-alerta .opcao { border-color: #dc2626; }
.pd2 .compra .estoque-baixo { margin: 34px 0 10px; }
.pd2 .compra .estoque-baixo p { margin: 0 0 6px; text-align: center; font-size: 13.5px; color: #111; line-height: 1.4; }
.pd2 .compra .estoque-baixo b { color: #111; font-weight: 700; }
.pd2 .compra .estoque-baixo p { font-weight: 700; }
/* Número em preto; ao cair uma unidade, fundo vermelho com fonte branca que some em 1 s e deixa a fonte vermelha. */
.pd2 .compra .estoque-baixo .num { display: inline-block; padding: 0 3px; border-radius: 4px; color: inherit; }
.pd2 .compra .estoque-baixo .num.fundo { animation: estoque-fundo 1s ease-in; }
@keyframes estoque-fundo { from { background-color: #e11d2a; color: #fff; } to { background-color: transparent; color: #e11d2a; } }
.pd2 .compra .estoque-baixo .num.vermelho { color: #e11d2a; }
.pd2 .compra .estoque-barra { height: 9px; border-radius: 999px; background: #dedede; }
.pd2 .compra .estoque-barra span { background: #000; }
.pd2 .compra .estoque-barra span::after { background: repeating-linear-gradient(45deg, rgba(255, 255, 255, .1) 0 8px, transparent 8px 16px); background-size: 22.6px 100%; }
.pd2 .compra .acao { margin: 0; }
/* Preso no rodapé da tela enquanto a caixa rola; encaixa no fim do card, depois do frete/prazo.
   No celular a barra fixa já faz esse papel. */
@media (max-width: 767px) {
    /* No celular o COMPRAR AGORA da caixa sai: o da barra fixa já está sempre na tela (pedido do Lira 2026-10-23). */
    .pd2 .compra .acao { display: none; }
}
@media (min-width: 768px) {
    .pd2 .compra .acao { position: sticky; bottom: 0; z-index: 2; margin: 0 0 -12px; padding: 12px 0; background: var(--card); }
    /* Botões de cor no computador (Power Bank, 06/12/2026): o COMPRAR preso no rodapé cobria as cores
       em telas de até ~900px de altura (no celular a barra fixa fica fora da caixa, por isso lá aparecia).
       As cores ficam presas logo acima do botão enquanto o lugar delas está abaixo dele e voltam
       para o lugar, perto do preço, quando a caixa rola. --altura-acao vem do ajustarTopoCompra. */
    .pd2 .compra:has(> .acao) > .variacoes:not(.modelos) { position: sticky; bottom: var(--altura-acao, 0px); z-index: 2; margin: 0 0 10px; padding: 8px 0 12px; background: var(--card); }
}
.pd2 .compra .comprar-agora { width: 100%; min-height: 64px; padding: 0 14px; border: 0; border-radius: 50px; background: #0aac48; color: #fff; font: 600 17px/1.2 Manrope, 'DM Sans', system-ui, sans-serif; letter-spacing: 0; text-transform: uppercase; }
.pd2 .compra .comprar-agora:hover { background: #089a3f; }
.pd2 .compra .acao.sem-variacao .comprar-agora { opacity: .55; }
.pd2 .compra .total { margin: 10px 0 0; text-align: center; }
.pd2 .compra .checks { margin: 10px 0 0; font-size: 14px; line-height: 1.6; }
/* Selos em caixinhas separadas, como "Frete Grátis" e "Devoluções Gratuitas" da Mavo:
   borda #f5f5f5, cantos de 6px, título 13px em negrito preto e texto 12px. */
.pd2 .compra .fretefundo { display: flex; flex-direction: column; gap: 10px; margin: 0 0 10px; padding: 0; border: 0; border-radius: 0; background: none; }
.pd2 .compra .fretefundo li { grid-template-columns: 38px 1fr; gap: 9px; padding: 10px 10px 10px 8px; border: 1px solid #f5f5f5; border-radius: 6px; background: #fff; font-size: 12px; line-height: 1.4; color: #1c1c1c; }
.pd2 .compra .fretefundo li + li { border-top: 1px solid #f5f5f5; }
.pd2 .compra .fretefundo b { color: #1c1c1c; font-size: 13px; font-weight: 600; }
.pd2 .compra .fretefundo .selo-img { width: 38px; height: 38px; }
.pd2 .compra .fretefundo .selo-icone { width: 38px; height: 30px; border-radius: 6px; background: #0d1b3e; }
.pd2 .compra .fretefundo .selo-icone i { color: #fff; font-size: 17px; }
.pd2 .compra .fretefundo :is(.escudo, .carrinho) { width: 32px; height: 32px; margin-left: 3px; border: 1.5px solid #0aac48; border-radius: 50%; background: #fff; }
.pd2 .compra .fretefundo :is(.escudo, .carrinho) i { color: #0aac48; font-size: 16px; }
.pd2 .compra .fretefundo .escudo .fa-check { color: #fff; font-size: 7px; }
.pd2 .compra .fretefundo .frete-regiao { color: #0aac48; font-size: 13px; }
.dark .pd2 .compra .fretefundo .frete-regiao { color: #4ade80; }
.pd2 .compra .selos-compra { list-style: none; margin: 0 0 10px; padding: 4px 14px; border: 1px solid #ebebeb; border-radius: 8px; background: #f9f9f9; }
.pd2 .compra .selos-compra li { display: grid; grid-template-columns: 40px 1fr; gap: 12px; align-items: center; padding: 12px 0; font-size: 14px; line-height: 1.5; color: #545454; }
.pd2 .compra .selos-compra li + li { border-top: 1px solid #e6e6e6; }
.pd2 .compra .selos-compra img { width: 40px; height: 40px; object-fit: contain; }
.pd2 .compra .selos-compra b { color: #1846c7; font-weight: 700; }
.pd2 .compra .selos-compra .selo-full { color: #0aac48; font-style: italic; font-weight: 800; }
.pd2 .compra .selos-compra .selo-full i { margin: 0 2px 0 0; font-size: .95em; color: inherit; }
.pd2 .compra .selos-compra .aviso-frete { display: block; margin-top: 2px; font-size: 12px; line-height: 1.4; color: #777; }
.dark .pd2 .compra .selos-compra { background: var(--card); border-color: var(--line); }
.dark .pd2 .compra .selos-compra li { color: var(--text); }
.dark .pd2 .compra .selos-compra li + li { border-color: var(--line); }
.dark .pd2 .compra .selos-compra b { color: var(--blue); }
.pd2 .compra .prazo-cep { margin: 0 0 10px; padding: 14px 10px; border: 1px solid #f5f5f5; border-radius: 6px; background: #fff; }
.pd2 .compra .prazo-cep label { font-size: 14px; font-weight: 600; color: #1c1c1c; }
.pd2 .compra .prazo-cep input { height: 40px; border: 1px solid #e3e3e3; border-radius: 50px; background: #fff; padding: 0 16px; font-size: 15px; }
.pd2 .compra .prazo-cep button { height: 40px; padding: 0 20px; border-radius: 50px; background: #111; font: 600 17px Manrope, 'DM Sans', sans-serif; }
/* Endereço do CEP no azul do botão "calcular" desta caixa (#00c3ee, pedido do Lira 2026-10-24). */
.pd2 .compra .prazo-cep .rua { color: #111827; }
/* Selo de desconto ao lado do preço (pedido 2026-10-26): seta para baixo + "9%" quando o preço caiu. */
.pd2 .selo-desconto { align-self: center; display: inline-flex; align-items: center; gap: 5px; padding: 7px 14px; border-radius: 50px; background: #e11d2a; color: #fff; font: 800 21px/1 Manrope, 'DM Sans', sans-serif; letter-spacing: .2px; box-shadow: 0 2px 6px rgba(225, 29, 42, .3); }
.pd2 .selo-desconto i { font-size: 16px; }
.pd2 .compra .por-pix { color: #0aac48; font-size: 32px; font-weight: 800; }
.pd2 .compra .por-pix small { font-size: 15px; font-weight: 700; color: #0aac48; }
.pd2 .compra .de-pequeno { font-size: 13px; margin-top: 2px; }
.pd2 .especificacoes table { width: 100%; border-collapse: collapse; font-size: 15px; }
.pd2 .especificacoes th, .pd2 .especificacoes td { padding: 10px 12px; text-align: left; vertical-align: top; border-bottom: 1px solid #ececec; }
.pd2 .especificacoes th { width: 42%; font-weight: 600; color: #4a4a4a; background: #fafafa; }
.pd2 .compra .lead { margin: -4px 0 10px; font-size: 16px; line-height: 1.4; color: #4a4a4a; }
.pd2 .economia-variacao { display: block; margin-top: 2px; font-size: 12px; font-weight: 700; color: #0aac48; }
.pd2 .selo-verificada { display: inline-flex; align-items: center; gap: 4px; margin-left: 6px; font-size: 12px; font-weight: 600; color: #0a8a3c; }
.pd2 .compra .a-vista { color: #4a4a4a; font-size: 15px; line-height: 1.35; }
.pd2 .compra .a-vista b { color: #1c1c1c; font-weight: 700; }
.dark .pd2 .compra .a-vista, .dark .pd2 .compra .a-vista b { color: var(--ink); }
.dark .pd2 .compra .por.por-pix, .dark .pd2 .compra .por-pix small { color: #22c55e; }
.pd2 .fav-foto { position: absolute; top: 10px; right: 10px; z-index: 2; width: 40px; height: 40px; box-shadow: 0 1px 4px rgba(0, 0, 0, .12); }
.dark .pd2 .compra, .dark .pd2 .compra h1, .dark .pd2 .compra .por, .dark .pd2 .compra .parc, .dark .pd2 .compra .parc i, .dark .pd2 .compra .linha-pix,
.dark .pd2 .compra .estoque-baixo p, .dark .pd2 .compra .estoque-baixo b { color: var(--ink); }
.dark .pd2 .compra .nota, .dark .pd2 .compra .nota .media, .dark .pd2 .compra .subtitulo, .dark .pd2 .compra .valor-escolhido { color: var(--text); }
.dark .pd2 .compra .divisor { border-top-color: var(--line); }
.dark .pd2 .compra .opcao { background: var(--card); color: var(--ink); border-color: var(--line); }
.dark .pd2 .compra .opcao.atual { background: var(--sunk); border-color: var(--ink); }
.dark .pd2 .compra .estoque-barra { background: rgba(255, 255, 255, .15); }
.dark .pd2 .compra .estoque-barra span { background: #e5e7eb; }
.dark .pd2 .compra { border-color: var(--line); }
.dark .pd2 .compra .fretefundo li, .dark .pd2 .compra .prazo-cep { background: var(--card); border-color: var(--line); color: var(--text); }
.dark .pd2 .compra .fretefundo b, .dark .pd2 .compra .prazo-cep label { color: var(--ink); }
.dark .pd2 .compra .prazo-cep input { background: var(--sunk); border-color: var(--line); }
@media (max-width: 767px) {
    .pd2 .compra { padding: 18px 18px 20px; }
    .pd2 .compra h1 { font-size: 19px; }
    /* "Só N unidades! Frete grátis + desconto no checkout." numa linha, como no print. */
    .pd2 .compra .estoque-baixo p { font-size: clamp(11px, 3.1vw, 13.5px); }
}
/* Opções de frete (pedido do Lira 2026-10-24): uma caixa por linha, largura toda, conteúdo
   numa linha só e centralizado (fonte acompanha a tela do celular; só abaixo de 360px o valor desce); Full/Flex em verde, Turbo em laranja. Marcada = borda mais grossa.
   No fim do estilo para valer sobre o label/input do .compra .prazo-cep. */
.pd2 .prazo-cep label.opcao-frete { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; column-gap: 4px; row-gap: 2px; width: 100%; box-sizing: border-box; margin: 8px 0 0; padding: 10px 8px; border: 1px solid; border-radius: 8px; font-size: clamp(11px, 3.2vw, 15px); font-weight: 500; line-height: 1.3; text-align: center; cursor: pointer; }
.pd2 .prazo-cep .opcao-frete input[type="radio"] { flex: 0 0 auto; width: 16px; height: 16px; margin: 0 2px 0 0; padding: 0; border: 0; border-radius: 50%; background: none; cursor: pointer; }
.pd2 .prazo-cep .opcao-frete .nome { font-weight: 800; font-style: italic; }
.pd2 .prazo-cep .opcao-frete > * { white-space: nowrap; }
.pd2 .prazo-cep .opcao-frete .valor b { font-weight: 800; }
.pd2 .prazo-cep .opcao-frete.verde { background: #e7f8ec; border-color: #00a650; color: #00801a; }
.pd2 .prazo-cep .opcao-frete.verde input[type="radio"] { accent-color: #00801a; }
/* Turbo (Lira, 2026-10-24): fundo e borda no laranja oficial da logo (#FF7F00), como o verde do
   Full/Flex; o texto vai num laranja mais escuro para ler bem sobre o fundo claro. */
.pd2 .prazo-cep .opcao-frete.expressa { background: #fff2e5; border-color: #FF7F00; color: #a34f00; }
.pd2 .prazo-cep .opcao-frete.expressa input[type="radio"] { accent-color: #FF7F00; }
.pd2 .prazo-cep .opcao-frete.marcado { box-shadow: 0 0 0 1px currentColor; }
.pd2 .prazo-cep .opcao-frete:focus-within { outline: 2px solid currentColor; outline-offset: 2px; }
.dark .pd2 .prazo-cep .opcao-frete.verde { background: rgba(0, 171, 33, .15); border-color: #22c55e; color: #4ade80; }
.dark .pd2 .prazo-cep .opcao-frete.verde input[type="radio"] { accent-color: #4ade80; }
.dark .pd2 .prazo-cep .opcao-frete.expressa { background: rgba(255, 127, 0, .15); border-color: #FF7F00; color: #ffa04d; }
.dark .pd2 .prazo-cep .opcao-frete.expressa input[type="radio"] { accent-color: #ffa04d; }
/* Celular: menos sobra nas laterais para o Turbo do motoboy caber numa linha a partir de 360px. */
@media (max-width: 480px) { .pd2 .compra .prazo-cep { padding-left: 6px; padding-right: 6px; } .pd2 .prazo-cep label.opcao-frete { padding: 10px 4px; } }

/* Padrão da página de produto da FerraKora (produto.css), trazido em 14/11/2026 com as cores da KazaKora. */
/* Vídeo do produto em uso no primeiro bloco da descrição: ocupa o lugar da foto do bloco. */
.pd2 .video-desc { object-fit: cover; background: #000; cursor: pointer; }
/* Capa do vídeo da descrição com o play; o clique abre o vídeo inteiro no lightbox (26/11/2026, igual ao FerraKora). */
.pd2 .video-desc-capa { position: relative; display: block; padding: 0; border: 0; overflow: hidden; cursor: pointer; background: #000; }
.pd2 .video-desc-capa .video-desc { width: 100%; height: 100%; display: block; pointer-events: none; }
.pd2 .video-desc-play { position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); width: 60px; height: 60px; border-radius: 999px; background: rgba(0, 0, 0, .55); color: #fff; display: flex; align-items: center; justify-content: center; font-size: 22px; padding-left: 4px; box-shadow: 0 4px 14px rgba(0, 0, 0, .3); }
.pd2 .video-desc-capa:hover .video-desc-play { background: rgba(0, 0, 0, .75); }
.pd2 .bloco-link { display: inline-flex; flex: 0 0 auto; margin-top: 12px; min-height: 44px; padding: 0 18px; font-size: 14px; text-decoration: none; }

/* "Por que escolher" unido aos benefícios: solução comum (X vermelho) ao lado da solução com o produto (verde). */
.pd2 .porque-linhas { display: grid; gap: 18px; margin: 14px 0 20px; }
.pd2 .porque-cabecalho, .pd2 .porque-par { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
.pd2 .porque-cabecalho span { text-align: center; font-size: 13px; font-weight: 800; text-transform: uppercase; letter-spacing: .4px; padding: 7px 8px; border-radius: 999px; }
.pd2 .porque-cabecalho .ruim { background: #fdecea; color: #b42318; }
.pd2 .porque-cabecalho .bom { background: #e7f6ec; color: #16803c; }
.pd2 .bloco-anuncio .porque-criterio { margin: 0 0 8px; font-size: 15px; line-height: 1.4; font-weight: 700; color: var(--ink); }
.pd2 .porque-lado { margin: 0; border-radius: 14px; overflow: hidden; border: 2px solid var(--line); background: var(--card); display: flex; flex-direction: column; }
.pd2 .porque-lado.ruim { border-color: #f3b5ad; }
.pd2 .porque-lado.bom { border-color: #8fd6a6; }
.pd2 .porque-lado img { width: 100%; aspect-ratio: 1; object-fit: cover; display: block; }
.pd2 .porque-lado.ruim img { filter: saturate(.55); }
.pd2 .porque-lado figcaption { display: flex; gap: 8px; align-items: flex-start; padding: 10px 12px; font-size: 14px; line-height: 1.45; font-weight: 600; }
.pd2 .porque-lado.ruim figcaption { color: #b42318; }
.pd2 .porque-lado.bom figcaption { color: #16803c; }
.pd2 .porque-lado figcaption i { margin-top: 2px; font-size: 16px; }
/* X dentro de bolinha vermelha. */
.pd2 .porque-lado figcaption .porque-x { display: inline-flex; align-items: center; justify-content: center; flex: 0 0 17px; width: 17px; height: 17px; border-radius: 50%; background: #b42318; color: #fff; font-size: 10px; margin-top: 2px; }
.dark .pd2 .porque-cabecalho .ruim { background: rgba(248, 113, 113, .14); }
.dark .pd2 .porque-cabecalho .bom { background: rgba(74, 222, 128, .14); }
.dark .pd2 .porque-lado.ruim figcaption, .dark .pd2 .porque-cabecalho .ruim { color: #f87171; }
.dark .pd2 .porque-lado.bom figcaption, .dark .pd2 .porque-cabecalho .bom { color: #4ade80; }
.pd2 .beneficios-quadros { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px; }
.pd2 .beneficios-quadros li { padding: 10px 12px; border: 1px solid var(--line); border-radius: 12px; font-size: 14px; line-height: 1.45; }
/* Escada de kits (pedido do Lira 26/11/2026, Compressor 4 em 1 também no KazaKora): lista na caixa de compra
   e cartões com foto e o que vem em cada kit. O kit da página fica com a borda verde; o recomendado, amarela. */
.pd2 .kits-escada { display: flex; flex-direction: column; gap: 10px; margin: 4px 0 18px; }
.pd2 .kits-escada .subtitulo { font-weight: 700; color: var(--ink); font-size: 15px; }
.pd2 .kit-opcao { position: relative; display: grid; grid-template-columns: auto auto minmax(0, 1fr) auto; align-items: center; gap: 10px; padding: 14px 12px 12px; border: 1.5px solid #d4d4d4; border-radius: 12px; background: var(--card); color: var(--ink); text-decoration: none; cursor: pointer; transition: border-color .15s; }
.pd2 .kit-opcao:hover { border-color: #888; }
.pd2 .kit-opcao.destaque { border-color: var(--yellow); }
.pd2 .kit-opcao.atual { border: 2px solid var(--green); background: var(--soft); cursor: default; }
.pd2 .kit-opcao.esgotado { opacity: .55; }
.pd2 .kit-marca { width: 22px; height: 22px; border-radius: 50%; border: 1.5px solid #b9b9b9; display: grid; place-items: center; font-size: 11px; color: transparent; }
.pd2 .kit-opcao.atual .kit-marca { background: var(--green); border-color: var(--green); color: #fff; }
.pd2 .kit-foto { width: 48px; height: 48px; border-radius: 8px; object-fit: contain; background: #fff; }
.pd2 .kit-info { display: flex; flex-direction: column; min-width: 0; }
.pd2 .kit-nome { font-weight: 700; font-size: 15px; line-height: 1.25; }
.pd2 .kit-itens { font-size: 12.5px; color: var(--muted); line-height: 1.3; }
.pd2 .kit-lado { display: flex; flex-direction: column; align-items: flex-end; gap: 4px; text-align: right; }
.pd2 .kit-precos { display: flex; flex-direction: column; align-items: flex-end; line-height: 1.15; }
.pd2 .kit-precos s { font-size: 12.5px; color: var(--muted); }
.pd2 .kit-precos b { font-size: 17px; color: var(--ink); white-space: nowrap; }
.pd2 .kit-pilula { display: inline-block; padding: 2px 8px; border-radius: 999px; background: #e7f6ea; color: var(--green-edge); font-size: 11.5px; font-weight: 700; white-space: nowrap; }
.pd2 .kit-selo { position: absolute; top: -10px; right: 12px; display: inline-flex; align-items: center; gap: 4px; padding: 2px 10px; border-radius: 999px; background: var(--ink); color: #fff; font-size: 11.5px; font-weight: 700; line-height: 1.5; }
.pd2 .kit-selo.destaque { background: var(--yellow); color: #1a1a1a; }
.pd2 .kit-selo i { font-size: 10px; }
.pd2 .kits-cartoes h2 { font-size: 22px; margin: 0; }
.pd2 .kits-texto { margin: 6px 0 0; color: var(--text); font-size: 15px; }
.pd2 .kits-grade { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin-top: 18px; }
.pd2 .kit-cartao { position: relative; display: flex; flex-direction: column; gap: 8px; padding: 14px; border: 1.5px solid var(--line); border-radius: 16px; background: var(--card); }
.pd2 .kit-cartao.destaque { border: 2px solid var(--yellow); box-shadow: 0 6px 18px rgba(252, 189, 16, .25); }
.pd2 .kit-cartao.atual { outline: 2px solid var(--green); outline-offset: 2px; }
.pd2 .kit-cartao .kit-selo { top: -11px; left: 14px; right: auto; }
.pd2 .kit-cartao-foto { width: 100%; aspect-ratio: 1; object-fit: contain; border-radius: 12px; background: #fff; }
.pd2 .kit-cartao h3 { font-size: 17px; margin: 0; }
.pd2 .kit-acrescenta { margin: 0; font-size: 13.5px; font-weight: 600; color: var(--green-edge); }
.pd2 .kit-partes { list-style: none; margin: 0; padding: 0; font-size: 13.5px; color: var(--text); flex: 1; }
.pd2 .kit-partes li { display: flex; gap: 6px; align-items: baseline; margin: 3px 0; }
.pd2 .kit-partes i { color: var(--green); font-size: 11px; }
.pd2 .kit-cartao-preco { display: flex; flex-direction: column; align-items: flex-start; gap: 4px; }
.pd2 .kit-cartao-preco .kit-precos { align-items: flex-start; }
.pd2 .kit-cartao-preco .kit-precos b { font-size: 21px; }
.pd2 .kit-botao { flex: 0 0 auto; min-height: 46px; font-size: 13.5px; text-decoration: none; text-align: center; line-height: 1.2; padding: 6px 12px; }
.pd2 .kit-botao.esgotado { background: #9ca3af; border-color: #6b7280; cursor: default; }
.dark .pd2 .kit-pilula { background: rgba(0, 171, 33, .15); color: var(--green); }
.dark .pd2 .kit-opcao { border-color: var(--line); }
@media (max-width: 1280px) { .pd2 .kits-grade { grid-template-columns: minmax(0, 1fr); } .pd2 .kit-cartao { display: grid; grid-template-columns: 120px minmax(0, 1fr); column-gap: 14px; } .pd2 .kit-cartao > :not(.kit-cartao-foto):not(.kit-selo) { grid-column: 2; } .pd2 .kit-cartao-foto { grid-row: 1 / span 5; align-self: start; } .pd2 .kit-cartao .kit-botao { grid-column: 1 / -1; } }
@media (max-width: 520px) { .pd2 .kit-opcao { grid-template-columns: auto 44px minmax(0, 1fr); row-gap: 6px; } .pd2 .kit-foto { width: 44px; height: 44px; } .pd2 .kit-lado { grid-column: 3; flex-direction: row; flex-wrap: wrap; align-items: center; justify-content: flex-start; gap: 4px 8px; text-align: left; } .pd2 .kit-precos { flex-direction: row; align-items: baseline; gap: 6px; } .pd2 .kit-cartao { grid-template-columns: 96px minmax(0, 1fr); } }
@media (max-width: 640px) {
    .pd2 .porque-cabecalho, .pd2 .porque-par { gap: 8px; }
    .pd2 .porque-cabecalho span { font-size: 11px; letter-spacing: 0; }
    .pd2 .porque-lado figcaption { padding: 8px 9px; font-size: 13px; }
    .pd2 .beneficios-quadros { grid-template-columns: 1fr; }
}

/* Oferta do produto acima do preço: caixa escura com o laranja da KazaKora (o da faixa do topo, #F37021).
   Na FerraKora a mesma caixa usa as cores de lá; aqui ficam as da KazaKora.
   As linhas Brinde e Cupom ficam soltas dentro da caixa, sem quadrinho (pedido do Lira 20/11/2026). */
.pd2 .compra .oferta-bf { position: relative; overflow: hidden; display: flex; align-items: center; gap: 12px; margin: 0 0 16px; padding: 18px 14px 13px; border-radius: 16px; background-color: #161a2c; background-image: radial-gradient(rgba(255, 255, 255, .13) 1.2px, transparent 1.6px); background-size: 16px 16px; color: #fff; box-shadow: 0 5px 0 #000; }
.pd2 .compra .oferta-bf::before { content: ''; position: absolute; left: 0; right: 0; top: 0; height: 6px; background: repeating-linear-gradient(-45deg, #ef4136 0 8px, #fff 8px 16px, #21a346 16px 24px, #fff 24px 32px); }
.pd2 .compra .oferta-bf-txt { flex: 1; min-width: 0; display: flex; flex-direction: column; align-items: flex-start; }
.pd2 .compra .oferta-bf-tag { display: inline-flex; align-items: center; gap: 5px; margin-bottom: 6px; padding: 5px 8px; border-radius: 6px; background: #ef4136; color: #fff; font-size: 11px; font-weight: 800; line-height: 1; }
.pd2 .compra .oferta-bf-tag::before { content: ''; width: 6px; height: 6px; border-radius: 50%; background: #fff; animation: ofbf-pisca 1.2s ease-in-out infinite; }
.pd2 .compra .oferta-bf-txt b { font-size: 19px; line-height: 1.15; font-weight: 800; color: #fff; text-wrap: balance; }
.pd2 .compra .oferta-bf-txt small { margin-top: 3px; font-size: 12px; line-height: 1.3; font-weight: 700; color: rgba(255, 255, 255, .7); }
.pd2 .compra .oferta-bf-presente { flex: 0 0 auto; width: 44px; height: 44px; animation: ofbf-balanca 2.5s ease-in-out infinite; }
@keyframes ofbf-pisca { 50% { opacity: .25; } }
@keyframes ofbf-balanca { 0%, 100% { transform: rotate(-6deg); } 50% { transform: rotate(6deg); } }
@media (prefers-reduced-motion: reduce) { .pd2 .compra .oferta-bf-tag::before, .pd2 .compra .oferta-bf-presente { animation: none; } }
@media (max-width: 767px) {
    /* No celular a oferta fica colada ao preço (a caixa de compra é reordenada por `order`). */
    .pd2 .compra > .oferta-bf { order: 3; margin: 12px 0 14px; }
}

/* Quem comprou aprova (prova antes da oferta, 22/11/2026) */
.prova-social h2 { margin-bottom: .5rem; }
.prova-nota { display: flex; align-items: center; gap: .6rem; flex-wrap: wrap; margin-bottom: 1rem; }
.prova-nota .base { color: #555; font-size: .95rem; }
.prova-lista { display: grid; gap: .75rem; }
@media (min-width: 900px) { .prova-lista { grid-template-columns: repeat(3, 1fr); } }
.prova-item { border: 1px solid #eee; border-radius: 12px; padding: .9rem; display: flex; flex-direction: column; gap: .45rem; background: #fffdf8; }
.prova-item p { margin: 0; font-size: .95rem; line-height: 1.45; display: -webkit-box; -webkit-line-clamp: 6; -webkit-box-orient: vertical; overflow: hidden; }
.prova-item .autor { font-size: .85rem; color: #666; font-weight: 600; }
.prova-todas { display: inline-block; margin-top: .9rem; font-weight: 700; text-decoration: underline; }
</style>
