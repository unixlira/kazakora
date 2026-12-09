// Linha da variação no carrinho e no checkout (pedido do Lira 09/12/2026, livro em 3 cores): o nome
// da variação e a cor, para o cliente ver o kit e a cor que escolheu antes de pagar. A cor só entra
// quando a variação não a diz no nome e não é "Sortido".
const SEM_COR = /^(|sortid[oa]s?|variad[oa]s?|n[aã]o informad[oa])$/i;

export const corDoItem = (produto) => {
    const cor = String(produto?.color ?? '').trim();
    const variacao = String(produto?.variation ?? '').toLowerCase();
    if (SEM_COR.test(cor) || variacao.includes(cor.toLowerCase())) return '';
    return cor;
};

export const variacaoDoItem = (produto) => {
    const variacao = String(produto?.variation ?? '').trim();
    if (!variacao) return '';
    const cor = corDoItem(produto);
    return cor ? `${variacao} · Cor: ${cor}` : variacao;
};
