// Entrada + cor no seletor padrão (Power Bank, pedido do Lira 11/12/2026): o mesmo produto com duas
// "entradas" (iPhone e Tipo-C) e as mesmas cores em cada uma. A caixa de compra mostra primeiro os
// botões da entrada e, embaixo, as bolinhas das cores daquela entrada, como o cartão do Livro Falante.
// Cada combinação continua sendo uma variação de verdade (SKU, estoque, foto e id do carrinho).
import { hexDaCor } from './brinquedo/kits.js';

const semAcento = (texto) => String(texto ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').trim().toLowerCase();
const COR_SEM_ESCOLHA = /^(|sortid[oa]s?|variad[oa]s?|colorid[oa]s?|n[aã]o informad[oa])$/;
// Kits por quantidade ("1 unidade", "Kit 2 unidades") ficam no seletor de sempre, com a economia.
const KIT = /\b(kit|unidades?|pe[cç]as?)\b/i;
const ordemDosBotoes = (a, b) => String(a).localeCompare(String(b), 'pt-BR', { numeric: true });

/**
 * [{ nome, cores: [{ id, cor, hex, stock, variante }] }] quando as opções (o produto da página e as
 * variações) formam 2 ou mais entradas com cores; null nos outros casos (só cor, só kit, sem cor),
 * e a página segue com os botões de sempre.
 */
export const entradasComCores = (opcoes) => {
    if (!Array.isArray(opcoes) || opcoes.length < 3) return null;
    const valida = opcoes.every((o) => {
        const variacao = semAcento(o?.variation);
        const cor = semAcento(o?.color);
        return variacao && cor && !COR_SEM_ESCOLHA.test(cor) && variacao !== cor && !variacao.includes(cor) && !KIT.test(String(o.variation));
    });
    if (!valida) return null;

    const grupos = new Map();
    opcoes.forEach((o) => {
        const chave = semAcento(o.variation);
        if (!grupos.has(chave)) grupos.set(chave, { nome: String(o.variation).trim(), membros: [] });
        grupos.get(chave).membros.push(o);
    });
    if (grupos.size < 2) return null;
    const grupoLista = [...grupos.values()];
    if (grupoLista.some((g) => new Set(g.membros.map((m) => semAcento(m.color))).size !== g.membros.length)) return null;
    if (!grupoLista.some((g) => g.membros.length > 1)) return null;

    // Mesma ordem de cores em todas as entradas: a cor do produto da página primeiro, depois pela
    // variação mais antiga de cada cor (ids menores primeiro).
    const ordemCor = new Map();
    ordemCor.set(semAcento(opcoes[0].color), -1);
    [...opcoes].sort((a, b) => a.id - b.id).forEach((o) => {
        const cor = semAcento(o.color);
        if (!ordemCor.has(cor)) ordemCor.set(cor, ordemCor.size);
    });

    return grupoLista
        .sort((a, b) => ordemDosBotoes(a.nome, b.nome))
        .map((g) => ({
            nome: g.nome,
            cores: [...g.membros]
                .sort((a, b) => ordemCor.get(semAcento(a.color)) - ordemCor.get(semAcento(b.color)))
                .map((m) => ({ id: m.id, cor: String(m.color).trim(), hex: hexDaCor(m.color), stock: Number(m.stock) || 0, variante: m })),
        }));
};

/** Entrada em que a variação está. */
export const entradaDa = (entradas, id) => (entradas ?? []).find((e) => e.cores.some((c) => c.id === id)) ?? null;

/**
 * Trocar de entrada mantém a cor escolhida quando ela tem estoque na outra entrada; senão a primeira
 * cor com estoque; tudo esgotado, a primeira.
 */
export const varianteAoTrocarEntrada = (entrada, corAtual) => {
    const mesma = entrada.cores.find((c) => semAcento(c.cor) === semAcento(corAtual) && c.stock > 0);
    return (mesma ?? entrada.cores.find((c) => c.stock > 0) ?? entrada.cores[0])?.variante ?? null;
};

/** Variação com a mesma cor em outra entrada (para usar a foto dela). */
export const mesmaCorEmOutraEntrada = (entradas, id) => {
    const cor = (entradas ?? []).flatMap((e) => e.cores).find((c) => c.id === id)?.cor;
    if (!cor) return [];
    return entradas.flatMap((e) => e.cores).filter((c) => c.id !== id && semAcento(c.cor) === semAcento(cor)).map((c) => c.id);
};

/**
 * Nome do seletor de cima: "Entrada" no Power Bank; "Teclas" no Interruptor Wi-Fi (1 Tecla, 2 Teclas...,
 * pedido do Lira 22/12/2026).
 */
export const rotuloDasEntradas = (entradas) => ((entradas ?? []).length && entradas.every((e) => /\btecla/i.test(e.nome)) ? 'Teclas' : 'Entrada');
