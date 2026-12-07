<script setup>
// Selo de confiança perto do botão de comprar e do Finalizar (pedido do Lira 05/12/2026): quem chega
// ao checkout do travesseiro desiste por desconfiança. Só dado real: o CNPJ é o da empresa
// (company.js, o mesmo do rodapé e da NF-e), e "Mercado Pago" só aparece quando ele é o gateway ativo.
// O botão abre o WhatsApp de atendimento da loja com a mensagem pronta e o nome do produto.
import { computed } from 'vue';
import { COMPANY } from '@/Shared/company';

const props = defineProps({
    // Nome do produto que vai na mensagem pronta do WhatsApp; vazio = mensagem sem produto.
    produto: { type: String, default: '' },
    // Só quando o pagamento é de fato pelo Mercado Pago (PaymentGateway::active()).
    mercadoPago: { type: Boolean, default: false },
    // Onde está (para a medição do clique): "produto" ou "checkout".
    origem: { type: String, default: 'produto' },
});

const linkWhatsapp = computed(() => {
    const nome = props.produto.trim();
    const acao = props.origem === 'checkout' ? 'Estou finalizando a compra de' : 'Estou vendo o produto';
    const texto = nome
        ? `Olá! ${acao} "${nome}" no site da KazaKora e quero tirar uma dúvida.`
        : 'Olá! Estou no site da KazaKora e quero tirar uma dúvida.';

    return `${COMPANY.whatsappLink}?text=${encodeURIComponent(texto)}`;
});
</script>

<template>
    <section class="selo-confianca" aria-label="Por que comprar com segurança" data-selo-confianca>
        <ul>
            <li data-selo-cnpj>
                <span class="ico" aria-hidden="true"><i class="fa-solid fa-building"></i></span>
                <span><b>Loja com CNPJ</b><small class="cnpj">{{ COMPANY.cnpj }}</small></span>
            </li>
            <li>
                <span class="ico" aria-hidden="true"><i class="fa-solid fa-file-invoice"></i></span>
                <span><b>Nota fiscal</b><small>em todo pedido</small></span>
            </li>
            <li>
                <span class="ico" aria-hidden="true"><i class="fa-solid fa-truck-fast"></i></span>
                <span><b>Envio com</b><small>código de rastreio</small></span>
            </li>
            <li v-if="mercadoPago" data-selo-mercado-pago>
                <img src="/images/pagamento/mercado-pago.svg" alt="" width="28" height="28" class="ico-mp" decoding="async">
                <span><b>Compra protegida</b><small>pelo Mercado Pago</small></span>
            </li>
        </ul>
        <a :href="linkWhatsapp" target="_blank" rel="noopener" class="whats" :data-kzm="`whatsapp:${origem}`" data-whatsapp-duvida>
            <i class="fa-brands fa-whatsapp" aria-hidden="true"></i>
            Tirar dúvida no WhatsApp
        </a>
    </section>
</template>

<style scoped>
.selo-confianca { margin-top: 14px; padding: 12px; border: 1px solid #e5e7eb; border-radius: 16px; background: #fff; font-family: inherit; }
.selo-confianca ul { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 6px; margin: 0; padding: 0; list-style: none; }
.selo-confianca li { display: flex; align-items: center; gap: 7px; min-width: 0; color: #1f2937; font-size: 12.5px; line-height: 1.25; }
.selo-confianca li > span:last-child { min-width: 0; }
.selo-confianca b { display: block; font-weight: 700; color: #111827; }
.selo-confianca small { display: block; font-size: 12px; color: #4b5563; overflow-wrap: anywhere; }
.selo-confianca small.cnpj { white-space: nowrap; font-size: 11.5px; letter-spacing: -.01em; font-variant-numeric: tabular-nums; }
.selo-confianca .ico { display: flex; align-items: center; justify-content: center; width: 28px; height: 28px; flex: 0 0 28px; border-radius: 999px; background: rgb(0 166 80 / .1); color: #00843f; font-size: 13px; }
.selo-confianca .ico-mp { width: 28px; height: 28px; flex: 0 0 28px; }
.selo-confianca .whats { display: flex; align-items: center; justify-content: center; gap: 8px; width: 100%; min-height: 46px; margin-top: 12px; padding: 0 14px; border: 2px solid #25d366; border-radius: 50px; background: #fff; color: #128c4a; font-size: 15px; font-weight: 700; text-decoration: none; box-sizing: border-box; }
.selo-confianca .whats i { font-size: 20px; color: #25d366; }
.selo-confianca .whats:hover { background: #effcf4; }
.selo-confianca .whats:focus-visible { outline: 2px solid #128c4a; outline-offset: 2px; }
</style>
