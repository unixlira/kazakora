// Kits da página de brinquedo (pedido do Lira 24/11/2026): cada variação vira um
// cartão de kit com selo, preço "de/por", preço por brinquedo e economia.
// Nada aqui é inventado: os números saem do preço cadastrado de cada variação.
// Desde 25/11/2026 o conteúdo da página (pagina_brinquedo.kits) pode dar a cada kit um nome de oferta
// (kit_nome), o que vem nele (kit_itens), quantos brinquedos (kit_unidades) e as partes com ícone
// (kit_partes); ver aplicarKits.

/** Quantos brinquedos vêm no kit: "Livro Falante + Lousa Mágica LED" = 2 (conta a composição). */
export const unidadesDoKit = (variante) => {
    if (Number(variante?.kit_unidades) > 0) return Number(variante.kit_unidades);
    const nome = composicaoDoKit(variante);
    const partes = nome.split(/\s\+\s/).map((parte) => parte.trim()).filter(Boolean);
    return Math.max(1, partes.length);
};

export const nomeDoKit = (variante) => String(variante?.variation || variante?.name || '').trim();
/**
 * Variação no formato "Kit Sem Telas (Livro + Lousa + Quebra-Cabeça)" (pedido do Lira 24/11/2026):
 * o nome do kit é a parte de fora dos parênteses e o que vem no kit, a de dentro. Sem parênteses,
 * o nome inteiro serve para os dois (e "(modelo sortido)" no fim não conta como composição).
 */
const PARENTESES = /\s*\(([^()]*)\)\s*$/;
export const nomeCurtoDoKit = (variante) => {
    if (variante?.kit_nome) return variante.kit_nome;
    const nome = nomeDoKit(variante).replace(/\s*\(modelo sortido\)\s*$/i, '');
    return nome.replace(PARENTESES, '').trim() || nome;
};
export function composicaoDoKit(variante) {
    if (variante?.kit_itens) return variante.kit_itens;
    const nome = nomeDoKit(variante).replace(/\s*\(modelo sortido\)\s*$/i, '');
    const m = nome.match(PARENTESES);
    return (m ? m[1] : nome).trim();
}

/** "1 livro falante + 1 lousa mágica LED" vira a linha de baixo do cartão. */
export const itensDoKit = (variante) => {
    const n = unidadesDoKit(variante);
    // Linha de baixo do cartão: o que vem no kit (como "200 peças + 10 bonecos" na referência).
    const composicao = composicaoDoKit(variante);
    const base = composicao !== nomeCurtoDoKit(variante) ? composicao : (n > 1 ? `${n} brinquedos no kit` : '1 brinquedo');
    // Kit com modelo sortido (cor "Sortido" ou "(modelo sortido)" no nome): avisa, sem prometer a cor da foto.
    const sortido = /sortid/i.test(nomeDoKit(variante)) || /sortid/i.test(String(variante?.color ?? ''));
    return sortido ? `${base} · modelo sortido` : base;
};

export const precoDoKit = (variante) => Number(variante?.final_price ?? 0);

/** Preço "de" (riscado): o mesmo que o card da loja usa. */
export const precoDeDoKit = (variante) => {
    if ((variante?.oferta_do_dia || variante?.oferta_relampago) && variante?.preco_sem_oferta) return Number(variante.preco_sem_oferta);
    return variante?.has_discount && variante?.preco_de ? Number(variante.preco_de) : null;
};

export const porUnidade = (variante) => Math.round((precoDoKit(variante) / unidadesDoKit(variante)) * 100) / 100;

/**
 * Preço por peça (pedido do Lira 29/11/2026, como o "R$ 2,29 por peça" da referência): só com o número
 * de peças no conteúdo da página (kits.itens[].pecas). Conta do preço do cartão, sem nada inventado.
 */
export const porPeca = (variante) => {
    const pecas = Number(variante?.kit_pecas ?? 0);
    return pecas > 1 && precoDoKit(variante) > 0 ? Math.round((precoDoKit(variante) / pecas) * 100) / 100 : 0;
};
export const rotuloPeca = (variante) => variante?.kit_pecas_rotulo || 'peça';

/**
 * Economia verdadeira sem preço "de" (pedido do Lira 29/11/2026): o kit comparado a comprar N kits do
 * primeiro degrau separados (kits.itens[].economia_vs = N). Ex.: Construtor 329,90 x 2 x 229,90 = 129,90.
 */
export const economiaVsBase = (variante, opcoes) => {
    const n = Number(variante?.kit_economia_vs ?? 0);
    const base = ordenarKits(opcoes ?? [])[0];
    if (!(n > 1) || !base || base.id === variante.id) return 0;
    const valor = Math.round((n * precoDoKit(base) - precoDoKit(variante)) * 100) / 100;
    return valor > 0 ? valor : 0;
};

export const economia = (variante) => {
    const de = precoDeDoKit(variante);
    return de && de > precoDoKit(variante) ? Math.round((de - precoDoKit(variante)) * 100) / 100 : 0;
};

/** Ordem dos cartões: do mais barato ao mais caro. */
export const ordenarKits = (opcoes) => [...opcoes].sort((a, b) => precoDoKit(a) - precoDoKit(b));

/**
 * Kit que já abre marcado (como na referência): o do meio entre os que têm
 * estoque; com 2 kits, o segundo (o maior). Sem estoque em nenhum, o do meio.
 */
export const kitRecomendado = (opcoes) => {
    const lista = ordenarKits(opcoes);
    if (!lista.length) return null;
    const comEstoque = lista.filter((variante) => Number(variante.stock) > 0);
    const base = comEstoque.length ? comEstoque : lista;
    return base[Math.min(1, base.length - 1)] ?? base[0];
};

/**
 * Selo de cada kit: o mais barato "Para começar", o recomendado "Recomendado" e,
 * com 3 ou mais, o(s) mais caro(s) "Mais completo". Só com 1 kit, nenhum selo.
 */
export const selosDosKits = (opcoes) => {
    const lista = ordenarKits(opcoes);
    const selos = {};
    if (lista.length < 2) return selos;
    const recomendado = kitRecomendado(lista);
    selos[lista[0].id] = { texto: 'Para começar', tom: 'escuro' };
    // Com 3 ou mais, os de maior preço (pode ser mais de um: o mesmo kit em duas cores) são "Mais completo".
    if (lista.length >= 3) {
        const maior = precoDoKit(lista[lista.length - 1]);
        lista.filter((variante) => precoDoKit(variante) === maior && variante.id !== lista[0].id)
            .forEach((variante) => { selos[variante.id] = { texto: 'Mais completo', tom: 'verde' }; });
    }
    if (recomendado) selos[recomendado.id] = { texto: 'Recomendado', tom: 'amarelo', estrela: true };
    // Selo próprio do conteúdo da página (kits.itens[].selo, 29/11/2026), mantendo a cor do degrau.
    lista.forEach((variante) => {
        if (variante.kit_selo) selos[variante.id] = { ...(selos[variante.id] ?? { tom: 'verde' }), texto: variante.kit_selo };
    });
    return selos;
};

/** Foto do kit: a marcada como da variação, senão a principal. */
const imagemDoKit = (variante) => {
    const imagens = variante?.images ?? [];
    return imagens.find((i) => i.is_variant) ?? imagens.find((i) => i.is_primary) ?? imagens[0] ?? null;
};
export const fotoDoKit = (variante) => {
    const foto = imagemDoKit(variante);
    return foto ? (foto.media_url ?? foto.url) : null;
};
/** srcset da foto do kit (512 e 1200 px) para o navegador escolher pela largura. */
export const srcsetDoKit = (variante) => {
    const foto = imagemDoKit(variante);
    return foto?.thumb_url && foto.media_url && foto.thumb_url !== foto.media_url ? `${foto.thumb_url} 512w, ${foto.media_url} 1200w` : null;
};

/** Título com a(s) última(s) palavra(s) num marcador colorido, sem o emoji do fim. */
export const tituloComMarcador = (titulo) => {
    const limpo = String(titulo ?? '').replace(/[\p{Extended_Pictographic}\u{FE0F}\u{200D}]/gu, '').replace(/\s+/g, ' ').trim();
    // "Livro comum × Livro Falante": marca o lado do produto, depois do "×".
    const vs = limpo.split(/\s[×x]\s/);
    if (vs.length === 2) return { antes: `${vs[0]} ×`, marcado: vs[1] };
    const palavras = limpo.split(' ');
    if (palavras.length < 3) return { antes: '', marcado: limpo };
    const n = palavras.length > 6 ? 2 : 1;
    return { antes: palavras.slice(0, -n).join(' '), marcado: palavras.slice(-n).join(' ') };
};

export const semEmoji = (texto) => String(texto ?? '').replace(/[\p{Extended_Pictographic}\u{FE0F}\u{200D}]/gu, '').replace(/\s+/g, ' ').trim();

/** Argumento do kit com 3 ou mais brinquedos (pedido do Lira: "os 3 deixam a criança sem tela"). */
export const argumentoDoKit = (variante) => (variante?.kit_acrescenta ? variante.kit_acrescenta : unidadesDoKit(variante) >= 3 ? `${unidadesDoKit(variante)} brincadeiras para trocar a tela por diversão` : '');

/**
 * Junta às opções (variações ou o produto sozinho) o nome de oferta, os itens e as partes de cada kit do
 * conteúdo da página (pagina_brinquedo.kits.itens, na ordem do mais barato ao mais caro). Se o número de
 * kits do conteúdo não bate com o de opções (variação nova ou desligada), fica o nome cadastrado.
 */
export const aplicarKits = (opcoes, conteudo) => {
    const itens = Array.isArray(conteudo?.itens) ? conteudo.itens : [];
    const ordem = ordenarKits(opcoes);
    if (!itens.length) return opcoes;
    // Cada kit pode dizer o id do produto/variação ("id"). Com id, só o kit do mesmo id muda o cartão:
    // em 07/12/2026 o conteúdo dizia 621 (Livro + Quebra-Cabeça) e a variação no ar era a 626 (Livro +
    // Lousa); pela ordem de preço o cartão da Lousa saía escrito "Quebra-Cabeça". Opção sem kit do mesmo
    // id fica com o nome cadastrado. Sem id em nenhum kit, vale a ordem de preço (com o mesmo número).
    const comId = itens.some((kit) => Number(kit?.id) > 0);
    if (!comId && itens.length !== ordem.length) return opcoes;
    const porId = new Map(comId ? itens.filter((kit) => Number(kit?.id) > 0).map((kit) => [Number(kit.id), kit]) : ordem.map((opcao, i) => [opcao.id, itens[i]]));
    // Mesmo kit em outra cor (pedido do Lira 09/12/2026, livro rosa e azul): a variação da cor nova
    // não tem kit próprio no conteúdo e usa o da irmã com o mesmo nome de variação.
    const porNome = new Map();
    opcoes.forEach((opcao) => { if (porId.has(opcao.id)) porNome.set(chaveDoKit(opcao), porId.get(opcao.id)); });
    return opcoes.map((opcao) => {
        const kit = porId.get(opcao.id) ?? porNome.get(chaveDoKit(opcao)) ?? {};
        return {
            ...opcao,
            kit_nome: semEmoji(kit.nome ?? '') || null,
            kit_itens: semEmoji(kit.itens ?? '') || null,
            kit_unidades: Number(kit.unidades) > 0 ? Number(kit.unidades) : null,
            // Escada de oferta (pedido do Lira 25/11/2026): o que este kit acrescenta ao anterior, numa frase.
            kit_acrescenta: semEmoji(kit.acrescenta ?? '') || null,
            kit_partes: Array.isArray(kit.partes) ? kit.partes.filter((p) => p?.texto).slice(0, 4) : null,
            // Peças do kit (preço por peça) e selo próprio (29/11/2026).
            kit_pecas: Number(kit.pecas) > 1 ? Number(kit.pecas) : null,
            kit_pecas_rotulo: semEmoji(kit.pecas_rotulo ?? '') || null,
            kit_selo: semEmoji(kit.selo ?? '') || null,
            kit_economia_vs: Number(kit.economia_vs) > 1 ? Number(kit.economia_vs) : null,
            // Foto do kit que já traz o "o que vem" escrito: sem a faixa branca por cima (kits.itens[].faixa = false).
            kit_sem_faixa: kit.faixa === false,
        };
    });
};

/** Quanto o kit custa a mais que o primeiro degrau (o mais barato); 0 no primeiro. */
export const acrescimoDoKit = (variante, opcoes) => {
    const base = ordenarKits(opcoes)[0];
    return base && base.id !== variante.id ? Math.round((precoDoKit(variante) - precoDoKit(base)) * 100) / 100 : 0;
};

/**
 * Cor do livro dentro do cartão do kit (pedido do Lira 09/12/2026: "comprei rosa e azul, dentro do card
 * pode escolher"). Cada cor é uma variação de verdade (SKU, estoque e composição próprios, para a
 * separação e a nota saberem a cor); variações com o MESMO nome de variação e cores diferentes viram
 * um cartão só, com as bolinhas de cor. O cartão mostra a cor escolhida (ou a primeira com estoque).
 */
export const chaveDoKit = (variante) => nomeDoKit(variante).toLowerCase().replace(/\s+/g, ' ');
const COR_SEM_ESCOLHA = /^(|sortido|sortida|variad[oa]s?)$/i;
const HEX_DAS_CORES = { amarelo: '#FACC15', rosa: '#F48FB1', azul: '#2997DE', verde: '#22A050', vermelho: '#E53935', roxo: '#8E44AD', lilas: '#B39DDB', preto: '#1F2937', branco: '#F8FAFC', laranja: '#F58220', cinza: '#9CA3AF' };
const semAcento = (texto) => String(texto ?? '').normalize('NFD').replace(/[\u0300-\u036f]/g, '').trim().toLowerCase();
export const hexDaCor = (cor) => HEX_DAS_CORES[semAcento(cor).split(/\s+/)[0]] ?? '#D1D5DB';

export const agruparCores = (opcoes, escolhidaId = null) => {
    const grupos = new Map();
    opcoes.forEach((opcao) => {
        const chave = chaveDoKit(opcao);
        if (!grupos.has(chave)) grupos.set(chave, []);
        grupos.get(chave).push(opcao);
    });
    const saida = [];
    grupos.forEach((membros) => {
        const cores = new Set(membros.map((m) => semAcento(m.color)));
        // Só vira cartão com cores quando cada variação do grupo tem uma cor própria e escolhível.
        if (membros.length < 2 || cores.size !== membros.length || membros.some((m) => COR_SEM_ESCOLHA.test(semAcento(m.color)))) {
            saida.push(...membros);
            return;
        }
        const ordem = [...membros].sort((a, b) => a.id - b.id);
        const atual = ordem.find((m) => m.id === escolhidaId) ?? ordem.find((m) => Number(m.stock) > 0) ?? ordem[0];
        saida.push({
            ...atual,
            kit_cor: String(atual.color).trim(),
            kit_cores: ordem.map((m) => ({ id: m.id, cor: String(m.color).trim(), hex: hexDaCor(m.color), stock: Number(m.stock) || 0, variante: m })),
        });
    });
    return saida;
};
