<script setup>
// Kits da página de brinquedo (pedido do Lira 24/11/2026), com a estrutura e as medidas da referência:
// "lista" na caixa de compra (cartão com caixinha de marcar, selo no canto, nome, itens, de/por e
// pílulas de preço por brinquedo e economia) e "cartoes" na seção "Escolha o tamanho da diversão"
// (selo no alto, foto quadrada, nome, itens, preço, pílulas e botão verde de largura total).
import { computed } from 'vue';
import { formatPrice } from '@/Shared/productCard';
import Icone from './Icone.vue';
import { ICONES } from './icones';
import { acrescimoDoKit, argumentoDoKit, composicaoDoKit, economia, unidadesDoKit, fotoDoKit, itensDoKit, nomeCurtoDoKit, economiaVsBase, ordenarKits, porPeca, porUnidade, precoDeDoKit, precoDoKit, rotuloPeca, selosDosKits, srcsetDoKit } from './kits';

const props = defineProps({
    opcoes: { type: Array, required: true },
    // Nota curta abaixo dos cartões (ex.: de onde vem a economia), do conteúdo da página (kits.nota).
    nota: { type: String, default: '' },
    escolhidaId: { type: Number, default: null },
    formato: { type: String, default: 'lista' },
    // Rótulo das bolinhas de cor dentro do cartão (kits.rotulo_cor do conteúdo; ex.: "Cor do livro").
    rotuloCor: { type: String, default: 'Cor' },
});
// "cor": escolheu a cor dentro do cartão (pedido do Lira 09/12/2026); a variação daquela cor vem junto.
const emit = defineEmits(['escolher', 'cor']);
const escolherCor = (opcao) => { if (opcao.stock > 0) emit('cor', opcao.variante); };
// Teclado no cartão da lista (div com papel de rádio, para caber as bolinhas de cor dentro).
const teclaNoCartao = (evento, kit) => { if (evento.target === evento.currentTarget) { evento.preventDefault(); emit('escolher', kit); } };

const kits = computed(() => ordenarKits(props.opcoes));
const selos = computed(() => selosDosKits(props.opcoes));
// Partes do kit para a faixa da foto: "Livro + Lousa Mágica LED" → ["Livro", "Lousa Mágica LED"].
// Com partes no conteúdo da página (kit_partes), cada uma traz o próprio ícone.
const iconeDaParte = (parte) => (/livro/i.test(parte) ? 'book-open' : /lousa|desenh/i.test(parte) ? 'palette' : /quebra|puzzle|cabe/i.test(parte) ? 'puzzle' : 'gift');
const partesDoKit = (kit) => (kit.kit_partes?.length
    ? kit.kit_partes.map((p) => ({ texto: p.texto, icone: ICONES[p.icone] ? p.icone : 'gift' }))
    : composicaoDoKit(kit).split(/\s\+\s/).map((p) => p.trim()).filter(Boolean).map((texto) => ({ texto, icone: iconeDaParte(texto) })));
// Economia: a do preço "de" cadastrado; sem ele, a comparação com kits do primeiro degrau (economia_vs).
const economiaDoKit = (kit) => economia(kit) || economiaVsBase(kit, props.opcoes);
// "R$ X por brinquedo" só faz sentido com 2 ou mais brinquedos no kit (com 1 repetiria o preço).
</script>

<template>
    <div v-if="formato === 'lista'" class="kb-lista" role="radiogroup" aria-label="Escolha o seu kit">
        <div v-for="kit in kits" :key="kit.kit_cores ? `cores-${kit.kit_cores[0].id}` : kit.id" role="radio" tabindex="0" class="kb-kit"
            :class="{ 'is-sel': kit.id === escolhidaId, esgotado: kit.stock < 1 }"
            :aria-checked="kit.id === escolhidaId" :data-kzm="`kit:${kit.id}`" @click="emit('escolher', kit)"
            @keydown.enter="teclaNoCartao($event, kit)" @keydown.space="teclaNoCartao($event, kit)">
            <span v-if="selos[kit.id]" class="kb-selo" :class="`tom-${selos[kit.id].tom}`">
                <Icone v-if="selos[kit.id].estrela" nome="star" :tamanho="12" :traco="2.4" />{{ selos[kit.id].texto }}
            </span>
            <span class="kb-marca" aria-hidden="true"><Icone nome="check" :tamanho="16" :traco="3.4" /></span>
            <span class="kb-info">
                <span class="kb-nome">{{ nomeCurtoDoKit(kit) }}</span>
                <span class="kb-itens">{{ kit.stock < 1 ? 'Esgotado' : itensDoKit(kit) }}</span>
                <span v-if="kit.kit_acrescenta && kit.stock > 0" class="kb-acresc">{{ kit.kit_acrescenta }}</span>
            </span>
            <span class="kb-precos">
                <s v-if="precoDeDoKit(kit)">{{ formatPrice(precoDeDoKit(kit)) }}</s>
                <b>{{ formatPrice(precoDoKit(kit)) }}</b>
            </span>
            <span class="kb-pilulas">
                <span v-if="kit.kit_acrescenta && acrescimoDoKit(kit, opcoes)" class="kb-pilula azul">só + {{ formatPrice(acrescimoDoKit(kit, opcoes)) }}</span>
                <span v-else-if="unidadesDoKit(kit) > 1 && !porPeca(kit)" class="kb-pilula azul">{{ formatPrice(porUnidade(kit)) }} por brinquedo</span>
                <span v-if="porPeca(kit)" class="kb-pilula azul" data-por-peca>{{ formatPrice(porPeca(kit)) }} por {{ rotuloPeca(kit) }}</span>
                <span v-if="economiaDoKit(kit)" class="kb-pilula verde" data-economia>Economize {{ formatPrice(economiaDoKit(kit)) }}</span>
            </span>
            <span v-if="kit.kit_cores" class="kb-cores" role="radiogroup" :aria-label="rotuloCor" data-kb-cores @click.stop>
                <span class="kb-cores-rotulo">{{ rotuloCor }}: <b>{{ kit.kit_cor }}</b></span>
                <button v-for="opcao in kit.kit_cores" :key="opcao.id" type="button" role="radio" class="kb-cor"
                    :class="{ 'is-sel': opcao.id === kit.id, 'sem-estoque': opcao.stock < 1 }" :disabled="opcao.stock < 1"
                    :aria-checked="opcao.id === kit.id" :title="opcao.stock < 1 ? `${opcao.cor} (esgotado)` : opcao.cor" :data-kzm="`kit-cor:${opcao.id}`" :data-cor="opcao.cor" @click="escolherCor(opcao)">
                    <i :style="{ background: opcao.hex }" aria-hidden="true"></i>{{ opcao.cor }}
                </button>
            </span>
        </div>
        <p v-if="nota" class="kb-nota">{{ nota }}</p>
    </div>

    <div v-else class="kb-grid pb-reveal" :class="{ escada: kits.some((k) => k.kit_acrescenta) }">
        <article v-for="kit in kits" :key="kit.kit_cores ? `cores-${kit.kit_cores[0].id}` : kit.id" class="kb-kc" :class="{ 'is-hot': selos[kit.id]?.tom === 'amarelo', 'is-best': selos[kit.id]?.tom === 'verde' }">
            <span v-if="selos[kit.id]" class="kb-kc-selo" :class="`tom-${selos[kit.id].tom}`">
                <Icone v-if="selos[kit.id].estrela" nome="star" :tamanho="12" :traco="2.4" />{{ selos[kit.id].texto }}
            </span>
            <div class="kb-kc-img">
                <img v-if="fotoDoKit(kit)" :src="fotoDoKit(kit)" :srcset="srcsetDoKit(kit)" sizes="(max-width: 900px) 92vw, 340px" width="1200" height="1200" :alt="nomeCurtoDoKit(kit)" loading="lazy" decoding="async">
                <!-- Faixa "o que vem" no alto da foto, com um ícone por brinquedo (como a referência). -->
                <span v-if="!kit.kit_sem_faixa" class="kb-kc-faixa" aria-hidden="true">
                    <template v-for="(item, j) in partesDoKit(kit)" :key="j"><b v-if="j" class="kb-kc-mais">+</b><span><Icone :nome="item.icone" :tamanho="18" :traco="2.4" />{{ item.texto }}</span></template>
                </span>
            </div>
            <h3 class="kb-kc-nome">{{ nomeCurtoDoKit(kit) }}</h3>
            <p class="kb-kc-sub">{{ itensDoKit(kit) }}</p>
            <p v-if="argumentoDoKit(kit)" class="kb-kc-arg">{{ argumentoDoKit(kit) }}</p>
            <div class="kb-kc-preco"><b>{{ formatPrice(precoDoKit(kit)) }}</b><s v-if="precoDeDoKit(kit)">{{ formatPrice(precoDeDoKit(kit)) }}</s></div>
            <div class="kb-kc-chips">
                <span v-if="kit.kit_acrescenta && acrescimoDoKit(kit, opcoes)" class="kb-pilula azul">só + {{ formatPrice(acrescimoDoKit(kit, opcoes)) }}</span>
                <span v-else-if="unidadesDoKit(kit) > 1 && !porPeca(kit)" class="kb-pilula azul">{{ formatPrice(porUnidade(kit)) }} por brinquedo</span>
                <span v-if="porPeca(kit)" class="kb-pilula azul" data-por-peca>{{ formatPrice(porPeca(kit)) }} por {{ rotuloPeca(kit) }}</span>
                <span v-if="economiaDoKit(kit)" class="kb-pilula verde" data-economia>Economize {{ formatPrice(economiaDoKit(kit)) }}</span>
            </div>
            <div v-if="kit.kit_cores" class="kb-cores kb-kc-cores" role="radiogroup" :aria-label="rotuloCor" data-kb-cores>
                <span class="kb-cores-rotulo">{{ rotuloCor }}: <b>{{ kit.kit_cor }}</b></span>
                <button v-for="opcao in kit.kit_cores" :key="opcao.id" type="button" role="radio" class="kb-cor"
                    :class="{ 'is-sel': opcao.id === kit.id, 'sem-estoque': opcao.stock < 1 }" :disabled="opcao.stock < 1"
                    :aria-checked="opcao.id === kit.id" :title="opcao.stock < 1 ? `${opcao.cor} (esgotado)` : opcao.cor" :data-kzm="`kit-cartao-cor:${opcao.id}`" :data-cor="opcao.cor" @click="escolherCor(opcao)">
                    <i :style="{ background: opcao.hex }" aria-hidden="true"></i>{{ opcao.cor }}
                </button>
            </div>
            <button type="button" class="pb-btn kb-kc-btn" :disabled="kit.stock < 1" :data-kzm="`kit-cartao:${kit.id}`" @click="emit('escolher', kit)">
                {{ kit.stock < 1 ? 'Esgotado' : `Quero o ${nomeCurtoDoKit(kit)}` }}
            </button>
        </article>
    </div>
    <p v-if="formato !== 'lista' && nota" class="kb-nota kb-nota-grade">{{ nota }}</p>
</template>
