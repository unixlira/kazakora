// Variação com que a página abre (pedido 2026-11-24): a da URL (?opcao=) quando tem estoque; numa página
// de variação, ela mesma; senão a primeira com estoque na ordem dos botões ("1 unidade" antes de "Kit 2").
// Tudo esgotado: nenhuma.
// Power Bank 10/12/2026: quando as opções são só cores, a página do produto principal abre na cor dele,
// que é a cor das fotos e do anúncio. Antes abria na primeira em ordem alfabética ("Branco"): o título
// dizia Branco com a foto e o vídeo do preto.
// Power Bank 11/12/2026: com entrada e cor (iPhone/Tipo-C × 4 cores), o produto principal abre nele
// mesmo (iPhone · Preto), a entrada e a cor das fotos e do anúncio.

import { entradasComCores } from './entradasComCores.js';

const ordemDosBotoes = (a, b) => String(a.variation || a.name).localeCompare(String(b.variation || b.name), 'pt-BR', { numeric: true });

export const soCores = (opcoes) => opcoes.length > 0 && opcoes.every((variant) => variant.color
    && String(variant.variation || variant.color).trim().toLowerCase() === String(variant.color).trim().toLowerCase());

export const variacaoInicial = (produto, variacoes, opcaoInicial = null) => {
    if (!variacoes.length) return produto;
    const daUrl = opcaoInicial ? [produto, ...variacoes].find((variant) => variant.id === opcaoInicial && variant.stock > 0) : null;
    if (daUrl) return daUrl;
    if (produto.parent_product_id && produto.stock > 0) return produto;
    if (produto.stock > 0 && soCores([produto, ...variacoes])) return produto;
    if (produto.stock > 0 && entradasComCores([produto, ...variacoes])) return produto;
    return [produto, ...variacoes].sort(ordemDosBotoes).find((variant) => variant.stock > 0) ?? null;
};
