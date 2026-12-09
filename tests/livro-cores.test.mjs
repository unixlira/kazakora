// Livro Falante em 3 cores (pedido do Lira 09/12/2026): o mesmo kit em cores diferentes vira um
// cartão só, com a cor escolhida dentro dele, e a cor aparece no carrinho e no checkout.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { agruparCores, aplicarKits, kitRecomendado, selosDosKits } from '../resources/js/Modules/Catalog/brinquedo/kits.js';
import { variacaoDoItem } from '../resources/js/Shared/variacaoDoItem.js';

const v = (id, variation, color, preco, stock = 10) => ({ id, variation, color, final_price: preco, stock });
const LIVRO = 'Kit Primeiras Palavras (Livro Falante)';
const SEM_TELAS = 'Kit Sem Telas (Livro + Lousa + Quebra-Cabeça)';
const LOUSA = 'Kit Desenha e Aprende (Livro + Lousa Mágica LED)';
const opcoes = [
    v(620, LIVRO, 'Amarelo', 97.99), v(622, SEM_TELAS, 'Amarelo', 239.99), v(626, LOUSA, 'Amarelo', 187.99),
    v(700, LIVRO, 'Rosa', 97.99), v(701, LIVRO, 'Azul', 97.99, 0),
    v(702, SEM_TELAS, 'Rosa', 239.99), v(703, SEM_TELAS, 'Azul', 239.99),
    v(704, LOUSA, 'Rosa', 187.99), v(705, LOUSA, 'Azul', 187.99),
];
const conteudo = { itens: [
    { id: 620, nome: 'Livro Falante', itens: 'Livro Falante Bilíngue', unidades: 1 },
    { id: 622, nome: 'Kit Sem Telas', itens: 'Livro + Lousa + Quebra-Cabeça', unidades: 3 },
] };

test('mesmo kit em 3 cores vira um cartão com as 3 cores, a principal primeiro', () => {
    const cartoes = agruparCores(aplicarKits(opcoes, conteudo));
    assert.equal(cartoes.length, 3);
    const livro = cartoes.find((c) => c.id === 620);
    assert.deepEqual(livro.kit_cores.map((c) => c.cor), ['Amarelo', 'Rosa', 'Azul']);
    assert.equal(livro.kit_cor, 'Amarelo');
    assert.equal(livro.kit_cores[2].stock, 0);
    assert.equal(livro.kit_cores[1].variante.id, 700);
});

test('a cor escolhida assume o cartão com o nome de oferta do conteúdo e o mesmo preço', () => {
    const cartoes = agruparCores(aplicarKits(opcoes, conteudo), 702);
    const kit = cartoes.find((c) => c.kit_cores?.some((cor) => cor.id === 702));
    assert.equal(kit.id, 702);
    assert.equal(kit.kit_cor, 'Rosa');
    assert.equal(kit.kit_nome, 'Kit Sem Telas');
    assert.equal(kit.final_price, 239.99);
});

test('recomendado e selos contam um cartão por kit, não por cor', () => {
    const cartoes = agruparCores(aplicarKits(opcoes, conteudo));
    assert.equal(kitRecomendado(cartoes).id, 626);
    const selos = selosDosKits(cartoes);
    assert.equal(selos[620].texto, 'Para começar');
    assert.equal(selos[622].texto, 'Mais completo');
});

test('cor sem estoque não abre o cartão: vale a primeira com estoque', () => {
    const semAmarelo = opcoes.map((o) => (o.id === 620 ? { ...o, stock: 0 } : o));
    const livro = agruparCores(semAmarelo).find((c) => c.variation === LIVRO);
    assert.equal(livro.id, 700);
});

test('variações sem cor própria (Sortido) ou de nomes diferentes não se juntam', () => {
    const sortidos = [v(1, 'Kit A', 'Sortido', 10), v(2, 'Kit A', 'Azul', 10), v(3, 'Kit B', 'Azul', 20)];
    const cartoes = agruparCores(sortidos);
    assert.equal(cartoes.length, 3);
    assert.ok(cartoes.every((c) => !c.kit_cores));
});

test('carrinho e checkout mostram a cor da variação', () => {
    assert.equal(variacaoDoItem({ variation: SEM_TELAS, color: 'Rosa' }), `${SEM_TELAS} · Cor: Rosa`);
    assert.equal(variacaoDoItem({ variation: 'Rosa', color: 'Rosa' }), 'Rosa');
    assert.equal(variacaoDoItem({ variation: SEM_TELAS, color: 'Sortido' }), SEM_TELAS);
    assert.equal(variacaoDoItem({ variation: null, color: 'Azul' }), '');
    const carrinho = readFileSync(new URL('../resources/js/Modules/Cart/Index.vue', import.meta.url), 'utf8');
    assert.match(carrinho, /variacaoDoItem\(item\.product\)/);
    const checkout = readFileSync(new URL('../resources/js/Modules/Checkout/CheckoutV2.vue', import.meta.url), 'utf8');
    assert.match(checkout, /variacaoDoItem\(item\.product\)/);
});

test('cartões da página trazem as bolinhas de cor e a escolha manda a variação da cor', () => {
    const kits = readFileSync(new URL('../resources/js/Modules/Catalog/brinquedo/KitsBrinquedo.vue', import.meta.url), 'utf8');
    assert.match(kits, /kit\.kit_cores/);
    assert.match(kits, /emit\('cor', opcao\.variante\)/);
    const pagina = readFileSync(new URL('../resources/js/Modules/Catalog/ProductDetailV2.vue', import.meta.url), 'utf8');
    assert.match(pagina, /agruparCores\(aplicarKits\(/);
    assert.match(pagina, /@cor=/);
});
