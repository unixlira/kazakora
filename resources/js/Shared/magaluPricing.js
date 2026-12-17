/**
 * Precificação da Magalu (pedido do Lira em 16 e 17/12/2026).
 *
 * Regra do Lira: o preço sugerido garante a margem-alvo depois de todas as
 * taxas da Magalu e do custo; o preço "de" fica no máximo 55% acima do
 * sugerido, para dar desconto depois sem exagero.
 *
 * Margem por estágio (17/12/2026): "começar ganhando menos, rankear o
 * anúncio e depois aumentar". O padrão é o Lançamento (18%) com o imposto
 * DENTRO da margem: dos 18% que sobram saem o DAS e o lucro, então
 *   preço = (custo + tarifa + frete) / (1 - comissão - margem)
 * e o lucro final é margem - DAS. Com `impostoDentroDaMargem: false` vale a
 * conta antiga: a margem é lucro líquido depois do DAS.
 *
 * Fontes (conferidas em 17/12/2026):
 * - Comissão: 18% é a referência da própria Magalu ("a taxa de comissão caiu
 *   de 18% para apenas 9,9%" — universo.magalu.com/blog/artigo/comissaonovosvendedores;
 *   os 9,9% valem só para cadastro novo, 90 dias ou R$ 100 mil). Os pedidos
 *   reais da loja #5919 e #5920 (16/12/2026, webcam a R$ 55,97) cobraram
 *   R$ 10,07 = 18,0%, então o padrão é 18% e a tela deixa ajustar.
 * - Tarifa por item: R$ 5,00; R$ 5,50 desde 10/09/2026 nas categorias da
 *   tabela oficial (universo.magalu.com/blog/artigo/atualizacao-tarifa-item-magalu-marketplace).
 *   Os mesmos pedidos #5919/#5920 cobraram R$ 5,00 (informática, fora da lista).
 * - Frete (coparticipação do Magalu Entregas, vigente desde 01/07/2026):
 *   universo.magalu.com/blog/artigo/mudancapoliticacoparticipacao — abaixo de
 *   R$ 79 é um percentual do preço (Coletas 4%, Full 3%); de R$ 79 a R$ 199 e
 *   acima de R$ 199 é uma tabela por peso (maior entre o real e o cubado),
 *   com coluna sem desconto, com 50% de desconto (nível de serviço acima de
 *   97%) e a coluna do Full. Itens de mercado (mercado, suplementos e pet
 *   shop) abaixo de R$ 199 são isentos — a loja não vende essas categorias.
 *
 * A Magalu não tem tipos de anúncio como o Clássico/Premium do Mercado
 * Livre: a taxa muda pela modalidade de envio (Coletas x Full), por isso as
 * duas abas do card são essas.
 */

// Meta antiga (lucro líquido depois do DAS); hoje é o estágio "Maduro".
export const MAGALU_META_LUCRO_PCT = 25;
// Padrão da Magalu desde 17/12/2026: estágio Lançamento, imposto dentro da margem.
export const MAGALU_MARGEM_PADRAO_PCT = 18;
export const MAGALU_IMPOSTO_DENTRO_PADRAO = true;
export const MAGALU_TETO_PRECO_DE_PCT = 55;
export const MAGALU_COMISSAO_PADRAO_PCT = 18;
export const MAGALU_TARIFA_PADRAO = 5;
export const MAGALU_TARIFA_CATEGORIAS = 5.5;

// Faixas de preço da política de coparticipação.
export const MAGALU_FAIXA_1_ATE = 79;
export const MAGALU_FAIXA_2_ATE = 199;

// Abaixo de R$ 79: percentual do preço do produto.
const PCT_ABAIXO_79 = { coleta: 4, full: 3 };

// Limite superior (kg) de cada linha das tabelas. A última é "acima de 200kg".
const PESOS = [0.5, 1, 2, 5, 9, 13, 17, 23, 30, 40, 50, 60, 70, 80, 90, 100, 110, 120, 130, 140, 150, 160, 170, 180, 190, 200, Infinity];

const TABELAS = {
    // De R$ 79 a R$ 199.
    2: {
        coleta: [35.9, 40.9, 42.9, 50.9, 77.9, 98.9, 111.9, 134.9, 148.9, 159.9, 189.9, 197.9, 206.9, 215.9, 225.9, 235.9, 245.9, 256.9, 267.9, 279.9, 291.9, 304.9, 317.9, 331.9, 345.9, 360.9, 375.9],
        full: [8.98, 10.23, 10.73, 12.73, 19.48, 24.73, 27.98, 33.73, 37.23, 39.98, 47.48, 49.48, 51.73, 53.98, 56.48, 58.98, 61.48, 64.23, 66.98, 69.98, 72.98, 76.23, 79.48, 82.98, 86.48, 90.23, 93.98],
    },
    // Acima de R$ 199.
    3: {
        coleta: [38.9, 44.9, 46.9, 54.9, 84.9, 106.9, 120.9, 145.9, 160.9, 172.9, 205.9, 213.9, 223.9, 233.9, 243.9, 254.9, 265.9, 277.9, 289.9, 302.9, 315.9, 329.9, 343.9, 358.9, 373.9, 389.9, 405.9],
        full: [11.67, 13.47, 14.07, 16.47, 25.47, 32.07, 36.27, 43.77, 48.27, 51.87, 61.77, 64.17, 67.17, 70.17, 73.17, 76.47, 79.77, 83.37, 86.97, 90.87, 94.77, 98.97, 103.17, 107.67, 112.17, 116.97, 121.77],
    },
};

// Categorias com tarifa de R$ 5,50 (tabela oficial de 10/09/2026). A busca é
// pelo nome da categoria do produto, sem acento e em minúsculas.
export const CATEGORIAS_TARIFA_550 = [
    'artigos para festas', 'armarinhos', 'automotivo', 'bebe', 'bebidas', 'bike', 'fitness', 'brinquedo',
    'cabelo', 'calcado', 'cuidados pessoais', 'dermocosmetico', 'esporte', 'farmacia', 'fisioterapia',
    'higiene', 'beleza', 'instrumento musical', 'limpeza', 'livro', 'maquiagem', 'mercearia', 'papelaria',
    'pesado industrial', 'perfumaria', 'perfume', 'pet', 'pneu', 'running', 'servico', 'suplemento', 'moda',
    'religioso', 'bem estar sexual',
];

const semAcento = (texto) => String(texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();

export function tarifaPorCategoria(nomeCategoria) {
    const nome = semAcento(nomeCategoria);
    if (!nome) return MAGALU_TARIFA_PADRAO;
    return CATEGORIAS_TARIFA_550.some((c) => nome.includes(c)) ? MAGALU_TARIFA_CATEGORIAS : MAGALU_TARIFA_PADRAO;
}

const centavos = (valor) => Math.round((valor + Number.EPSILON) * 100) / 100;

export function faixaDePreco(preco) {
    if (preco < MAGALU_FAIXA_1_ATE) return 1;
    if (preco <= MAGALU_FAIXA_2_ATE) return 2;
    return 3;
}

export function linhaDePeso(pesoKg) {
    const peso = Math.max(0, Number(pesoKg) || 0);
    return PESOS.findIndex((limite) => peso <= limite);
}

/**
 * Coparticipação no frete para um preço, peso e modalidade.
 * Na faixa 1 devolve o percentual (o valor depende do preço); nas faixas 2
 * e 3 devolve o valor fixo da tabela. O desconto de 50% por nível de serviço
 * só vale para Coletas nas tabelas por peso.
 */
export function regraDeFrete(faixa, { pesoKg = 0, modalidade = 'coleta', descontoNivelServico = false } = {}) {
    const mod = modalidade === 'full' ? 'full' : 'coleta';

    if (faixa === 1) {
        return { pct: PCT_ABAIXO_79[mod], fixo: 0 };
    }

    let valor = TABELAS[faixa][mod][linhaDePeso(pesoKg)];
    if (mod === 'coleta' && descontoNivelServico) {
        valor = centavos(valor / 2);
    }

    return { pct: 0, fixo: valor };
}

export function freteMagalu(preco, opcoes = {}) {
    const regra = regraDeFrete(faixaDePreco(preco), opcoes);
    return centavos(preco * (regra.pct / 100) + regra.fixo);
}

/**
 * Detalhe de uma venda na Magalu a um preço qualquer.
 */
export function vendaMagalu(preco, {
    custo = 0,
    embalagem = 0,
    impostoPct = 0,
    comissaoPct = MAGALU_COMISSAO_PADRAO_PCT,
    tarifa = MAGALU_TARIFA_PADRAO,
    pesoKg = 0,
    modalidade = 'coleta',
    descontoNivelServico = false,
    metaPct = MAGALU_MARGEM_PADRAO_PCT,
    impostoDentroDaMargem = MAGALU_IMPOSTO_DENTRO_PADRAO,
} = {}) {
    const comissao = centavos(preco * (comissaoPct / 100));
    const frete = freteMagalu(preco, { pesoKg, modalidade, descontoNivelServico });
    const imposto = centavos(preco * (impostoPct / 100));
    const lucro = centavos(preco - comissao - tarifa - frete - imposto - custo - embalagem);
    const lucroPct = preco > 0 ? (lucro / preco) * 100 : 0;
    // O que sobra para o Lira: com o imposto dentro, DAS + lucro; senão, só o lucro.
    const margem = impostoDentroDaMargem ? centavos(lucro + imposto) : lucro;
    const margemPct = preco > 0 ? (margem / preco) * 100 : 0;
    const porcento = (valor) => (preco > 0 ? (valor / preco) * 100 : 0);

    return {
        preco: centavos(preco),
        faixa: faixaDePreco(preco),
        comissao,
        comissaoPct,
        tarifa,
        frete,
        imposto,
        impostoPct,
        custo: centavos(custo + embalagem),
        lucro,
        lucroPct,
        margem,
        margemPct,
        metaPct,
        impostoDentroDaMargem,
        // Cada parcela em % do preço, para a decomposição na tela.
        pcts: {
            custo: porcento(custo + embalagem),
            comissao: porcento(comissao),
            tarifa: porcento(tarifa),
            frete: porcento(frete),
            imposto: porcento(imposto),
            lucro: lucroPct,
        },
        abaixoDaMeta: margemPct < metaPct - 1e-9,
    };
}

/**
 * Preço sugerido: o menor preço (em centavos) que deixa `metaPct` de margem.
 * Resolve faixa por faixa — o frete muda de regra em R$ 79 e em R$ 199,
 * então a conta só vale se o preço achado cair na própria faixa.
 *
 *   faixa 1: P = (custo + embalagem + tarifa) / (1 - comissão - imposto - frete% - meta)
 *   faixas 2 e 3: P = (custo + embalagem + tarifa + frete da tabela) / (1 - comissão - imposto - meta)
 *
 * Com o imposto dentro da margem (padrão), o "imposto" sai do denominador:
 * ele é pago de dentro da meta.
 *
 * Preço "de" = sugerido x (1 + 55%), arredondado para baixo no centavo.
 */
export function precificarMagalu(opcoes = {}) {
    const {
        custo = 0,
        embalagem = 0,
        impostoPct = 0,
        comissaoPct = MAGALU_COMISSAO_PADRAO_PCT,
        tarifa = MAGALU_TARIFA_PADRAO,
        metaPct = MAGALU_MARGEM_PADRAO_PCT,
        impostoDentroDaMargem = MAGALU_IMPOSTO_DENTRO_PADRAO,
        tetoPrecoDePct = MAGALU_TETO_PRECO_DE_PCT,
    } = opcoes;

    const base = custo + embalagem + tarifa;
    const impostoNoDenominador = impostoDentroDaMargem ? 0 : impostoPct;

    for (const faixa of [1, 2, 3]) {
        const regra = regraDeFrete(faixa, opcoes);
        const denominador = 1 - (comissaoPct + impostoNoDenominador + regra.pct + metaPct) / 100;

        if (denominador <= 0.01) continue;

        let preco = Math.ceil(((base + regra.fixo) / denominador) * 100 - 1e-6) / 100;

        // Cada parcela é arredondada no centavo, então o menor preço que fecha
        // a meta pode estar um ou dois centavos para lá ou para cá da fórmula.
        while (vendaMagalu(preco, opcoes).abaixoDaMeta && faixaDePreco(preco) === faixa) {
            preco = centavos(preco + 0.01);
        }
        while (preco > 0.01 && faixaDePreco(centavos(preco - 0.01)) === faixa && !vendaMagalu(centavos(preco - 0.01), opcoes).abaixoDaMeta) {
            preco = centavos(preco - 0.01);
        }

        if (faixaDePreco(preco) !== faixa) continue;

        return {
            invalido: false,
            sugerido: vendaMagalu(preco, opcoes),
            precoDe: Math.floor(preco * (1 + tetoPrecoDePct / 100) * 100 + 1e-6) / 100,
            descontoMaximoPct: (1 - 1 / (1 + tetoPrecoDePct / 100)) * 100,
        };
    }

    return { invalido: true };
}
