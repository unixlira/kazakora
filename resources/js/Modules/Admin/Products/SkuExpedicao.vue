<script setup>
/**
 * Produtos › SKU de expedição (Lira 21/12/2026: "não quero planilha, quero
 * na tela do admin"). A auditoria inteira, calculada ao vivo do banco
 * (App\Modules\Catalog\Support\AuditoriaSkuExpedicao), com a ação em cada
 * linha. Tudo que grava pede confirmação e fica no log de auditoria; o que
 * é respondido some da lista.
 */
import AdminLayout from '@/Shared/Layouts/AdminLayout.vue';
import EscolherProduto from './Partials/EscolherProduto.vue';
import { confirmDelete } from '@/Shared/notify';
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

const props = defineProps({
    secoes: { type: Object, required: true },
    catalogo: { type: Array, default: () => [] },
    podeEditar: { type: Boolean, default: false },
});

const brl = (v) => (v == null ? '—' : new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(v));
const canais = { mercado_livre: 'ML', mercadolivre: 'ML', shopee: 'Shopee', tiktok_shop: 'TikTok', tiktok: 'TikTok', amazon: 'Amazon', magalu: 'Magalu', loja: 'Site', site: 'Site' };
const canal = (c) => canais[c] || c || '—';
const nomeCanais = (lista) => (lista || []).map(canal).join(' · ') || 'sem anúncio';

const SECOES = [
    { id: 'duvidosos', titulo: 'É o mesmo produto?', icone: 'fa-circle-question', cor: 'amber' },
    { id: 'sku_automatico', titulo: 'SKU automático sem SKU legível', icone: 'fa-barcode', cor: 'red' },
    { id: 'variacao', titulo: 'Variação do anúncio ≠ cadastro', icone: 'fa-palette', cor: 'red' },
    { id: 'kits', titulo: 'Kit sem composição', icone: 'fa-boxes-packing', cor: 'amber' },
    { id: 'anuncio_errado', titulo: 'Anúncio no produto errado', icone: 'fa-link-slash', cor: 'red' },
    { id: 'variacao_solta', titulo: 'Devia ser variação', icone: 'fa-code-branch', cor: 'amber' },
    { id: 'sem_produto', titulo: 'Item de pedido sem produto', icone: 'fa-box-open', cor: 'red' },
    { id: 'produto_excluido', titulo: 'Produto excluído em pedido aberto', icone: 'fa-trash-can', cor: 'red' },
];
const contagem = computed(() => props.secoes.contagem || {});
const total = computed(() => props.secoes.total || 0);
const ligados = computed(() => props.secoes.ligados || []);
const kitsMostrar = ref(false);
const kits = computed(() => (props.secoes.kits || []).filter((k) => kitsMostrar.value || k.provavel));

const enviando = ref(false);
const enviar = async (url, dados, pergunta, texto = '') => {
    const ok = await confirmDelete({
        icon: 'question',
        title: pergunta,
        text: texto || 'Fica registrado no log de auditoria.',
        confirmButtonText: 'Sim, confirmar',
        confirmButtonColor: '#059669',
    });
    if (!ok) return;
    enviando.value = true;
    router.post(url, dados, { preserveScroll: true, onFinish: () => (enviando.value = false) });
};

// 1. ligados
const desligar = (d, g) => enviar(`/admin/sku-expedicao/${d.id}/desligar`, {}, `Desligar #${d.id} de ${g.canonico.sku_expedicao}?`, 'Ele volta a sair na separação com o próprio SKU.');
// 2. duvidosos
const ligarDuvidoso = (x) => enviar(`/admin/sku-expedicao/${x.outro.id}/ligar`, { canonico_id: x.canonico.id }, 'Ligar como o mesmo produto?', `#${x.outro.id} passa a sair na separação como ${x.canonico.sku_expedicao} — ${x.canonico.nome}.`);
const naoSaoOMesmo = (x) => enviar('/admin/sku-expedicao/nao-sao-o-mesmo', { chave: x.chave }, 'Não são o mesmo produto?', 'O par sai da lista e não volta.');
// 3. SKU automático
const skus = reactive({});
const skuDe = (p) => (skus[p.id] ?? p.sugestao);
const salvarSku = (p) => {
    const sku = (skuDe(p) || '').trim().toUpperCase();
    enviar(`/admin/sku-expedicao/${p.id}/sku`, { sku }, `Salvar ${sku} como SKU de expedição?`, `#${p.id} ${p.nome} passa a sair na separação com ${sku}.`);
};
const ligarParecido = (p, s) => enviar(`/admin/sku-expedicao/${p.id}/ligar`, { canonico_id: s.id }, 'É o mesmo produto?', `#${p.id} passa a sair na separação como ${s.sku_expedicao} — ${s.nome}.`);
// 4. variação
const variacao = (v, certo) => {
    const perguntas = {
        anuncio: v.irma
            ? [`O anúncio está certo (${v.cor_anuncio})?`, `O anúncio e ${v.abertos.length} pedido(s) em aberto vão para a variação #${v.irma.id} ${v.irma.cor}.`]
            : [`O anúncio está certo (${v.cor_anuncio})?`, `A cor do cadastro #${v.produto.id} passa de ${v.cor_cadastro || '—'} para ${v.cor_anuncio}.`],
        cadastro: ['O cadastro está certo?', 'A pendência some; a separação segue pela cor do anúncio do cliente.'],
        ignorar: ['Ignorar esta pendência?', 'Ela some da lista.'],
    }[certo];
    enviar(`/admin/sku-expedicao/${v.produto.id}/variacao`, { chave: v.chave, certo, cor: v.cor_anuncio, anuncios: v.anuncios }, ...perguntas);
};
// 5. kits
const kitForm = reactive({});
const linhasKit = (k) => (kitForm[k.id] ??= k.sugestao.length ? k.sugestao.map((s) => ({ product_id: s.product_id, quantidade: s.quantidade })) : [{ product_id: null, quantidade: 1 }]);
const salvarKit = (k) => {
    const itens = linhasKit(k).filter((i) => i.product_id && i.quantidade > 0);
    if (!itens.length) return;
    const nomes = itens.map((i) => `${i.quantidade}x ${props.catalogo.find((p) => p.id === i.product_id)?.nome || '#' + i.product_id}`).join(' + ');
    enviar(`/admin/sku-expedicao/${k.id}/kit`, { itens }, `Salvar a composição de #${k.id}?`, `Na separação: ${nomes}.`);
};
const naoEKit = (k) => enviar(`/admin/sku-expedicao/${k.id}/kit`, { nao_e_kit: true }, `#${k.id} não é kit montado?`, 'Vem pronto do fornecedor: sai da lista.');
// 6. anúncio errado
const paraAnuncio = reactive({});
const trocarAnuncio = (a) => {
    const para = paraAnuncio[a.chave] ?? a.sugerido.id;
    enviar('/admin/sku-expedicao/anuncio', { chave: a.chave, canal: a.canal, anuncio: a.anuncio, de: a.atual.id, para }, `Trocar o produto do anúncio ${a.anuncio}?`, `De #${a.atual.id} para #${para}; ${a.abertos.length} pedido(s) em aberto vão junto. Pedido já embalado fica como está.`);
};
const anuncioCerto = (a) => enviar('/admin/sku-expedicao/anuncio', { chave: a.chave, canal: a.canal, anuncio: a.anuncio, de: a.atual.id, ignorar: true }, 'O anúncio já está no produto certo?', 'A pendência some.');
// 7. variação solta
const ligarVariacao = (v) => enviar(`/admin/sku-expedicao/${v.produto.id}/variacao-de`, { pai_id: v.pai.id, chave: v.chave }, `Ligar #${v.produto.id} como variação de #${v.pai.id}?`, `${v.produto.nome} (${v.produto.cor || 'sem cor'}) entra na família de ${v.pai.nome}.`);
const ignorarSolta = (v) => enviar('/admin/sku-expedicao/variacao-solta/ignorar', { chave: v.chave }, 'Ignorar esta pendência?', 'Ela some da lista.');
// 8. itens
const itemProduto = reactive({});
const vincularItem = (i) => {
    const p = props.catalogo.find((x) => x.id === itemProduto[i.item_id]);
    if (!p) return;
    enviar(`/admin/sku-expedicao/item/${i.item_id}/produto`, { product_id: p.id }, `Ligar o item do pedido #${i.pedido} a ${p.sku}?`, `${i.titulo} → ${p.nome}.`);
};

const corSecao = (s) => (contagem.value[s.id] ? (s.cor === 'red' ? 'border-red-300 bg-red-50 text-red-800 dark:border-red-900 dark:bg-red-950/30 dark:text-red-200' : 'border-amber-300 bg-amber-50 text-amber-900 dark:border-amber-900 dark:bg-amber-950/30 dark:text-amber-200') : 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-900 dark:bg-emerald-950/30 dark:text-emerald-200');
</script>

<template>
    <Head title="SKU de expedição" />

    <AdminLayout>
        <div class="mx-auto max-w-6xl pb-16">
            <div class="flex flex-wrap items-end justify-between gap-2">
                <div>
                    <h1 class="text-2xl font-bold">SKU de expedição</h1>
                    <p class="mt-1 max-w-3xl text-sm text-[var(--texto-suave)]">
                        Auditoria ao vivo: o mesmo produto vendido em qualquer canal sai na separação com <b>um SKU só</b>, nome curto, foto e kit certos.
                        Responda cada linha; o que é resolvido some da lista.
                    </p>
                </div>
                <span class="rounded-full px-3 py-1 text-sm font-bold" :class="total ? 'bg-red-600 text-white' : 'bg-emerald-600 text-white'" data-test="total">
                    {{ total ? `${total} pendência(s)` : 'Tudo certo' }}
                </span>
            </div>

            <!-- Contagem no topo -->
            <nav class="mt-4 grid grid-cols-2 gap-2 sm:grid-cols-4" data-test="contagem">
                <a v-for="s in SECOES" :key="s.id" :href="`#${s.id}`" class="rounded-xl border p-2.5 text-sm leading-tight transition hover:shadow" :class="corSecao(s)">
                    <div class="text-2xl font-extrabold">{{ contagem[s.id] || 0 }}</div>
                    <div class="font-semibold"><i class="fas mr-1" :class="s.icone" />{{ s.titulo }}</div>
                </a>
            </nav>

            <!-- 2. Duvidosos -->
            <section id="duvidosos" class="mt-8 scroll-mt-20" data-test="duvidosos">
                <h2 class="text-lg font-bold"><i class="fas fa-circle-question mr-1 text-amber-500" />É o mesmo produto? <small class="font-medium text-[var(--texto-suave)]">({{ secoes.duvidosos.length }})</small></h2>
                <p class="text-sm text-[var(--texto-suave)]">Dois cadastros parecidos. Se for o mesmo item físico, os dois saem na separação com o SKU da esquerda.</p>
                <p v-if="!secoes.duvidosos.length" class="mt-2 text-sm text-emerald-700">Nenhum par para conferir.</p>
                <article v-for="x in secoes.duvidosos" :key="x.chave" class="mt-3 inline-block w-full rounded-2xl border bg-[var(--surface)] p-3 sm:p-4" :data-test="x.chave">
                    <p class="font-semibold">{{ x.pergunta }}</p>
                    <div class="mt-3 grid grid-cols-2 gap-2 sm:gap-4">
                        <div v-for="(p, lado) in { canonico: x.canonico, outro: x.outro }" :key="lado" class="min-w-0 rounded-xl border p-2">
                            <div class="aspect-square overflow-hidden rounded-lg bg-slate-100 sm:aspect-auto sm:h-44 dark:bg-slate-800">
                                <img v-if="p.foto" :src="p.foto" :alt="p.nome" class="h-full w-full object-contain" loading="lazy" />
                                <div v-else class="flex h-full items-center justify-center text-xs text-[var(--texto-suave)]">sem foto</div>
                            </div>
                            <div class="mt-2 font-mono text-xs font-bold" :class="p.provisorio ? 'text-red-600' : ''">{{ p.sku_expedicao }}</div>
                            <div class="text-sm font-semibold leading-snug">{{ p.nome }}</div>
                            <div class="text-xs text-[var(--texto-suave)]">#{{ p.id }}<span v-if="p.cor"> · {{ p.cor }}</span> · custo {{ brl(p.custo) }}</div>
                            <div class="text-xs text-[var(--texto-suave)]">{{ nomeCanais(p.canais) }} · {{ p.vendas }} pedido(s)</div>
                        </div>
                    </div>
                    <div v-if="podeEditar" class="mt-3 grid grid-cols-2 gap-2">
                        <button type="button" class="rounded-xl bg-emerald-600 px-3 py-2.5 text-sm font-bold text-white hover:bg-emerald-700 disabled:opacity-50" :disabled="enviando" @click="ligarDuvidoso(x)">Sim, ligar</button>
                        <button type="button" class="rounded-xl bg-slate-200 px-3 py-2.5 text-sm font-bold text-slate-800 hover:bg-slate-300 disabled:opacity-50 dark:bg-slate-700 dark:text-slate-100" :disabled="enviando" @click="naoSaoOMesmo(x)">Não são o mesmo</button>
                    </div>
                </article>
            </section>

            <!-- 3. SKU automático -->
            <section id="sku_automatico" class="mt-10 scroll-mt-20" data-test="sku_automatico">
                <h2 class="text-lg font-bold"><i class="fas fa-barcode mr-1 text-red-500" />SKU automático sem SKU legível <small class="font-medium text-[var(--texto-suave)]">({{ secoes.sku_automatico.length }})</small></h2>
                <p class="text-sm text-[var(--texto-suave)]">Chega no KoraSync como “SKU PROVISÓRIO — confira pela foto/nome” (pedido #6111). Salve o SKU sugerido ou ligue ao produto que já existe.</p>
                <p v-if="!secoes.sku_automatico.length" class="mt-2 text-sm text-emerald-700">Todo produto vendido tem SKU legível.</p>
                <article v-for="p in secoes.sku_automatico" :key="p.id" class="mt-3 flex gap-3 rounded-2xl border bg-[var(--surface)] p-3" :data-test="`sku-${p.id}`">
                    <img v-if="p.foto" :src="p.foto" alt="" class="h-16 w-16 shrink-0 rounded-lg object-contain sm:h-20 sm:w-20" loading="lazy" />
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-baseline justify-between gap-1">
                            <b class="leading-snug">{{ p.nome }}</b>
                            <span v-if="p.em_aberto" class="rounded-full bg-red-600 px-2 py-0.5 text-xs font-bold text-white">{{ p.em_aberto }} esperando separação</span>
                        </div>
                        <div class="text-xs text-[var(--texto-suave)]">#{{ p.id }} · hoje <code class="text-red-600">{{ p.sku }}</code> · {{ nomeCanais(p.canais) }}<span v-if="p.cor"> · {{ p.cor }}</span> · {{ p.vendas }} pedido(s) em 60 dias</div>
                        <div v-if="podeEditar" class="mt-2 flex flex-col gap-2 sm:flex-row">
                            <input :value="skuDe(p)" type="text" class="min-w-0 flex-1 rounded-lg border px-2 py-1.5 font-mono text-sm uppercase" maxlength="60" @input="skus[p.id] = $event.target.value.toUpperCase()" />
                            <button type="button" class="rounded-lg bg-emerald-600 px-4 py-1.5 text-sm font-bold text-white disabled:opacity-50" :disabled="enviando || !skuDe(p)" @click="salvarSku(p)">Salvar</button>
                        </div>
                        <div v-if="podeEditar && p.parecidos.length" class="mt-2 text-xs">
                            <span class="font-semibold text-[var(--texto-suave)]">Ou é o mesmo que:</span>
                            <button v-for="s in p.parecidos" :key="s.id" type="button" class="ml-1 mt-1 rounded-full border border-emerald-500 px-2 py-0.5 font-semibold text-emerald-700 hover:bg-emerald-50 dark:text-emerald-300" @click="ligarParecido(p, s)">
                                {{ s.sku_expedicao }} — {{ s.nome }} ({{ Math.round(s.parecido * 100) }}%)
                            </button>
                        </div>
                    </div>
                </article>
            </section>

            <!-- 4. Variação -->
            <section id="variacao" class="mt-10 scroll-mt-20" data-test="variacao">
                <h2 class="text-lg font-bold"><i class="fas fa-palette mr-1 text-red-500" />Variação do anúncio diferente do cadastro <small class="font-medium text-[var(--texto-suave)]">({{ secoes.variacao.length }})</small></h2>
                <p class="text-sm text-[var(--texto-suave)]">Pedidos dos últimos 60 dias em que o cliente escolheu uma cor/modelo e o cadastro diz outra.</p>
                <p v-if="!secoes.variacao.length" class="mt-2 text-sm text-emerald-700">Nenhuma divergência.</p>
                <article v-for="v in secoes.variacao" :key="v.chave" class="mt-3 rounded-2xl border bg-[var(--surface)] p-3" :data-test="v.chave">
                    <div class="flex gap-3">
                        <img v-if="v.produto.foto" :src="v.produto.foto" alt="" class="h-16 w-16 shrink-0 rounded-lg object-contain" loading="lazy" />
                        <div class="min-w-0 flex-1">
                            <b class="leading-snug">{{ v.produto.nome }}</b>
                            <div class="text-xs text-[var(--texto-suave)]">#{{ v.produto.id }} · <span class="font-mono">{{ v.produto.sku_expedicao }}</span> · {{ v.itens }} item(ns) em 60 dias</div>
                            <div class="mt-1 rounded-lg bg-red-50 px-2 py-1 text-sm font-semibold text-red-800 dark:bg-red-950/40 dark:text-red-200">{{ v.motivo }}</div>
                            <div v-if="v.abertos.length" class="mt-1 text-xs">
                                <b>{{ v.abertos.length }} pedido(s) em aberto:</b>
                                <Link v-for="o in v.abertos" :key="o.id" :href="`/admin/pedidos/${o.id}`" class="ml-1 font-semibold text-blue-600 hover:underline">#{{ o.id }}</Link>
                            </div>
                            <div v-if="v.irma" class="mt-1 text-xs text-emerald-700">Existe a variação #{{ v.irma.id }} {{ v.irma.cor }} ({{ v.irma.sku }}).</div>
                        </div>
                    </div>
                    <div v-if="podeEditar" class="mt-3 grid grid-cols-1 gap-2 sm:grid-cols-3">
                        <button v-if="v.pode_corrigir_cor" type="button" class="rounded-xl bg-emerald-600 px-3 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="enviando" @click="variacao(v, 'anuncio')">O anúncio está certo</button>
                        <button type="button" class="rounded-xl bg-slate-700 px-3 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="enviando" @click="variacao(v, 'cadastro')">O cadastro está certo</button>
                        <button type="button" class="rounded-xl bg-slate-200 px-3 py-2 text-sm font-bold text-slate-800 disabled:opacity-50 dark:bg-slate-700 dark:text-slate-100" :disabled="enviando" @click="variacao(v, 'ignorar')">Ignorar</button>
                    </div>
                </article>
            </section>

            <!-- 5. Kits -->
            <section id="kits" class="mt-10 scroll-mt-20" data-test="kits">
                <h2 class="text-lg font-bold"><i class="fas fa-boxes-packing mr-1 text-amber-500" />Kit sem composição <small class="font-medium text-[var(--texto-suave)]">({{ contagem.kits || 0 }} prováveis de {{ secoes.kits.length }})</small></h2>
                <p class="text-sm text-[var(--texto-suave)]">Sem a composição, a separação não sabe que tem que pegar 2 peças. Escolha o produto e a quantidade.</p>
                <label class="mt-1 inline-flex items-center gap-2 text-xs"><input v-model="kitsMostrar" type="checkbox" /> mostrar também os que só têm “kit” no nome</label>
                <p v-if="!kits.length" class="mt-2 text-sm text-emerald-700">Nenhum kit pendente.</p>
                <article v-for="k in kits" :key="k.id" class="mt-3 rounded-2xl border bg-[var(--surface)] p-3" :data-test="`kit-${k.id}`">
                    <div class="flex gap-3">
                        <img v-if="k.foto" :src="k.foto" alt="" class="h-16 w-16 shrink-0 rounded-lg object-contain" loading="lazy" />
                        <div class="min-w-0 flex-1">
                            <b class="leading-snug">{{ k.nome }}</b>
                            <div class="text-xs text-[var(--texto-suave)]">#{{ k.id }} · <span class="font-mono">{{ k.sku_expedicao }}</span> · custo {{ brl(k.custo) }} · {{ k.vendas }} pedido(s)</div>
                            <div class="text-xs" :class="k.sugestao.length ? 'font-semibold text-emerald-700' : 'text-[var(--texto-suave)]'">{{ k.motivo }}</div>
                        </div>
                    </div>
                    <div v-if="podeEditar" class="mt-2 space-y-2">
                        <div v-for="(linha, i) in linhasKit(k)" :key="i" class="flex items-start gap-2">
                            <input v-model.number="linha.quantidade" type="number" min="1" max="99" class="w-16 rounded-lg border px-2 py-1.5 text-sm" aria-label="Quantidade" />
                            <EscolherProduto v-model="linha.product_id" :catalogo="catalogo" class="min-w-0 flex-1" />
                            <button v-if="linhasKit(k).length > 1" type="button" class="px-1 py-1.5 text-red-600" aria-label="Remover" @click="linhasKit(k).splice(i, 1)"><i class="fas fa-xmark" /></button>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <button type="button" class="rounded-lg border px-3 py-1.5 text-xs font-semibold" @click="linhasKit(k).push({ product_id: null, quantidade: 1 })">+ item</button>
                            <button type="button" class="rounded-lg bg-emerald-600 px-4 py-1.5 text-sm font-bold text-white disabled:opacity-50" :disabled="enviando || !linhasKit(k).some((l) => l.product_id)" @click="salvarKit(k)">Salvar composição</button>
                            <button type="button" class="rounded-lg bg-slate-200 px-3 py-1.5 text-sm font-semibold text-slate-800 dark:bg-slate-700 dark:text-slate-100" @click="naoEKit(k)">Não é kit</button>
                        </div>
                    </div>
                </article>
            </section>

            <!-- 6. Anúncio errado -->
            <section id="anuncio_errado" class="mt-10 scroll-mt-20" data-test="anuncio_errado">
                <h2 class="text-lg font-bold"><i class="fas fa-link-slash mr-1 text-red-500" />Anúncio ligado ao produto errado <small class="font-medium text-[var(--texto-suave)]">({{ secoes.anuncio_errado.length }})</small></h2>
                <p class="text-sm text-[var(--texto-suave)]">O título do anúncio não tem nada a ver com o produto ligado. Troque o produto do anúncio; os pedidos em aberto vão junto.</p>
                <p v-if="!secoes.anuncio_errado.length" class="mt-2 text-sm text-emerald-700">Nenhum vínculo suspeito.</p>
                <article v-for="a in secoes.anuncio_errado" :key="a.chave" class="mt-3 rounded-2xl border bg-[var(--surface)] p-3" :data-test="a.chave">
                    <div class="text-sm"><span class="rounded bg-slate-800 px-1.5 py-0.5 text-xs font-bold text-white">{{ canal(a.canal) }}</span> <b>{{ a.titulo }}</b></div>
                    <div class="text-xs text-[var(--texto-suave)]">anúncio {{ a.anuncio }} · {{ a.itens }} item(ns) em 60 dias<span v-if="a.abertos.length"> · em aberto: <Link v-for="o in a.abertos" :key="o" :href="`/admin/pedidos/${o}`" class="ml-1 font-semibold text-blue-600 hover:underline">#{{ o }}</Link></span></div>
                    <div class="mt-2 grid grid-cols-2 gap-2 text-sm">
                        <div class="rounded-xl border border-red-300 p-2">
                            <div class="text-xs font-bold uppercase text-red-600">Ligado hoje</div>
                            <img v-if="a.atual.foto" :src="a.atual.foto" alt="" class="my-1 h-20 w-full rounded object-contain" loading="lazy" />
                            <div class="font-semibold leading-snug">{{ a.atual.nome }}</div>
                            <div class="text-xs text-[var(--texto-suave)]">#{{ a.atual.id }} · custo {{ brl(a.atual.custo) }}</div>
                        </div>
                        <div class="rounded-xl border border-emerald-400 p-2">
                            <div class="text-xs font-bold uppercase text-emerald-700">Provável certo</div>
                            <img v-if="a.sugerido.foto" :src="a.sugerido.foto" alt="" class="my-1 h-20 w-full rounded object-contain" loading="lazy" />
                            <div class="font-semibold leading-snug">{{ a.sugerido.nome }}</div>
                            <div class="text-xs text-[var(--texto-suave)]">#{{ a.sugerido.id }} · custo {{ brl(a.sugerido.custo) }}</div>
                        </div>
                    </div>
                    <div v-if="podeEditar" class="mt-2 space-y-2">
                        <EscolherProduto v-model="paraAnuncio[a.chave]" :catalogo="catalogo" placeholder="Outro produto? Busque aqui (opcional)" />
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" class="rounded-xl bg-emerald-600 px-3 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="enviando" @click="trocarAnuncio(a)">Trocar para #{{ paraAnuncio[a.chave] || a.sugerido.id }}</button>
                            <button type="button" class="rounded-xl bg-slate-200 px-3 py-2 text-sm font-bold text-slate-800 dark:bg-slate-700 dark:text-slate-100" :disabled="enviando" @click="anuncioCerto(a)">Já está certo</button>
                        </div>
                    </div>
                </article>
            </section>

            <!-- 7. Variação solta -->
            <section id="variacao_solta" class="mt-10 scroll-mt-20" data-test="variacao_solta">
                <h2 class="text-lg font-bold"><i class="fas fa-code-branch mr-1 text-amber-500" />Produto que devia ser variação <small class="font-medium text-[var(--texto-suave)]">({{ secoes.variacao_solta.length }})</small></h2>
                <p class="text-sm text-[var(--texto-suave)]">Mesmo anúncio, cadastros separados: a cor vira variação do produto principal.</p>
                <p v-if="!secoes.variacao_solta.length" class="mt-2 text-sm text-emerald-700">Nenhuma variação solta.</p>
                <article v-for="v in secoes.variacao_solta" :key="v.chave" class="mt-3 rounded-2xl border bg-[var(--surface)] p-3" :data-test="v.chave">
                    <div class="grid grid-cols-2 gap-2 text-sm">
                        <div v-for="(p, rotulo) in { 'Solto': v.produto, 'Principal': v.pai }" :key="rotulo" class="rounded-xl border p-2">
                            <div class="text-xs font-bold uppercase text-[var(--texto-suave)]">{{ rotulo }}</div>
                            <img v-if="p.foto" :src="p.foto" alt="" class="my-1 h-20 w-full rounded object-contain" loading="lazy" />
                            <div class="font-semibold leading-snug">{{ p.nome }}</div>
                            <div class="text-xs text-[var(--texto-suave)]">#{{ p.id }}<span v-if="p.cor"> · {{ p.cor }}</span> · <span class="font-mono">{{ p.sku_expedicao }}</span></div>
                            <div v-if="p.variacoes?.length" class="text-xs">Variações: {{ p.variacoes.join(', ') }}</div>
                        </div>
                    </div>
                    <div class="mt-1 text-xs text-[var(--texto-suave)]">{{ canal(v.canal) }} anúncio {{ v.anuncio }} · modelo {{ v.modelo }}</div>
                    <div v-if="podeEditar" class="mt-2 grid grid-cols-2 gap-2">
                        <button type="button" class="rounded-xl bg-emerald-600 px-3 py-2 text-sm font-bold text-white disabled:opacity-50" :disabled="enviando" @click="ligarVariacao(v)">Ligar como variação</button>
                        <button type="button" class="rounded-xl bg-slate-200 px-3 py-2 text-sm font-bold text-slate-800 dark:bg-slate-700 dark:text-slate-100" :disabled="enviando" @click="ignorarSolta(v)">Ignorar</button>
                    </div>
                </article>
            </section>

            <!-- 8. Itens sem produto / produto excluído -->
            <section v-for="sec in ['sem_produto', 'produto_excluido']" :id="sec" :key="sec" class="mt-10 scroll-mt-20" :data-test="sec">
                <h2 class="text-lg font-bold">
                    <i class="fas mr-1 text-red-500" :class="sec === 'sem_produto' ? 'fa-box-open' : 'fa-trash-can'" />
                    {{ sec === 'sem_produto' ? 'Item de pedido sem produto' : 'Produto excluído em pedido aberto' }}
                    <small class="font-medium text-[var(--texto-suave)]">({{ secoes[sec].length }})</small>
                </h2>
                <p v-if="!secoes[sec].length" class="mt-2 text-sm text-emerald-700">Nenhum.</p>
                <article v-for="i in secoes[sec]" :key="i.item_id" class="mt-3 rounded-2xl border bg-[var(--surface)] p-3" :data-test="`item-${i.item_id}`">
                    <div class="flex flex-wrap items-baseline justify-between gap-1 text-sm">
                        <Link :href="`/admin/pedidos/${i.pedido}`" class="font-bold text-blue-600 hover:underline">Pedido #{{ i.pedido }}</Link>
                        <span class="text-xs text-[var(--texto-suave)]">{{ canal(i.canal) }} {{ i.externo }} · {{ i.criado }} · {{ i.embalado ? 'já embalado' : ({ paid: 'pago, a separar', shipped: 'enviado', completed: 'entregue', cancelled: 'cancelado' }[i.status] || i.status) }}</span>
                    </div>
                    <div class="text-sm">{{ i.quantidade }}x {{ i.titulo }}</div>
                    <div v-if="i.produto_excluido" class="text-xs text-red-600">Ligado ao #{{ i.produto_excluido.id }} ({{ i.produto_excluido.sku }}), excluído em {{ i.produto_excluido.excluido_em }}</div>
                    <div v-if="podeEditar" class="mt-2 flex flex-col gap-2 sm:flex-row">
                        <EscolherProduto v-model="itemProduto[i.item_id]" :catalogo="catalogo" class="min-w-0 flex-1" />
                        <button type="button" class="rounded-lg bg-emerald-600 px-4 py-1.5 text-sm font-bold text-white disabled:opacity-50" :disabled="enviando || !itemProduto[i.item_id]" @click="vincularItem(i)">Ligar ao produto</button>
                    </div>
                </article>
            </section>

            <!-- 1. Já unificados -->
            <section id="ligados" class="mt-12 scroll-mt-20" data-test="ligados">
                <h2 class="text-lg font-bold"><i class="fas fa-link mr-1 text-emerald-600" />Já unificados <small class="font-medium text-[var(--texto-suave)]">({{ ligados.length }})</small></h2>
                <p class="text-sm text-[var(--texto-suave)]">Cadastros de outros anúncios que saem na separação com o SKU do produto principal. Desligue se a ligação estiver errada.</p>
                <div v-for="g in ligados" :key="g.canonico.id" class="mt-3 rounded-2xl border bg-[var(--surface)] p-3">
                    <div class="flex flex-wrap items-baseline gap-x-2">
                        <span class="rounded-md bg-slate-900 px-2 py-0.5 font-mono text-sm font-bold text-white dark:bg-slate-200 dark:text-slate-900">{{ g.canonico.sku_expedicao }}</span>
                        <b class="min-w-0">{{ g.canonico.nome }}</b>
                        <span class="text-xs text-[var(--texto-suave)]">#{{ g.canonico.id }} · {{ nomeCanais(g.canonico.canais) }} · {{ g.canonico.vendas }} pedido(s)</span>
                    </div>
                    <ul class="mt-2 divide-y text-sm">
                        <li v-for="d in g.duplicados" :key="d.id" class="flex items-center justify-between gap-2 py-1.5">
                            <span class="min-w-0">#{{ d.id }} <code class="text-xs">{{ d.sku }}</code> — {{ d.nome_cadastro }} <span class="text-xs text-[var(--texto-suave)]">· {{ nomeCanais(d.canais) }} · {{ d.vendas }} pedido(s)</span></span>
                            <button v-if="podeEditar" type="button" class="shrink-0 rounded-lg border border-red-300 px-2 py-1 text-xs font-semibold text-red-600 hover:bg-red-50" @click="desligar(d, g)">Desligar</button>
                        </li>
                    </ul>
                </div>
            </section>
        </div>
    </AdminLayout>
</template>
