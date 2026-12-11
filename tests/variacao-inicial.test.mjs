// Página do produto abre na variação certa (Power Bank 10/12/2026: abria em "Branco" com a foto do preto).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { variacaoInicial } from '../resources/js/Modules/Catalog/variacaoInicial.js';

const cor = (id, nome, stock = 10, pai = null) => ({ id, variation: nome, color: nome, stock, parent_product_id: pai });
const preto = cor(18, 'Preto');
const cores = [cor(17, 'Rosa', 10, 18), cor(19, 'Branco', 10, 18), cor(734, 'Verde', 10, 18)];

test('só cores: o produto principal abre na cor dele, não na primeira em ordem alfabética', () => {
    assert.equal(variacaoInicial(preto, cores).id, 18);
});

test('só cores com o principal esgotado: a primeira com estoque na ordem dos botões', () => {
    assert.equal(variacaoInicial({ ...preto, stock: 0 }, cores).id, 19);
});

test('a opção da URL continua valendo', () => {
    assert.equal(variacaoInicial(preto, cores, 17).id, 17);
});

test('kits continuam abrindo em "1 unidade"', () => {
    const kit2 = { id: 1, variation: 'Kit 2 unidades', color: 'Preto', stock: 10, parent_product_id: null };
    const um = { id: 2, variation: '1 unidade', color: 'Preto', stock: 10, parent_product_id: 1 };
    assert.equal(variacaoInicial(kit2, [um]).id, 2);
});

test('página de variação abre nela mesma', () => {
    assert.equal(variacaoInicial(cores[2], [preto, cores[0], cores[1]]).id, 734);
});

// Power Bank com entrada e cor (11/12/2026): iPhone e Tipo-C, as 4 cores em cada.
const pb = (id, entrada, corNome, stock = 10, pai = 18) => ({ id, variation: entrada, color: corNome, stock, parent_product_id: pai });
const paiIphone = pb(18, 'iPhone', 'Preto', 10, null);
const grupoPb = [
    pb(17, 'iPhone', 'Rosa'), pb(19, 'iPhone', 'Branco'), pb(734, 'iPhone', 'Verde'),
    pb(900, 'Tipo-C', 'Preto'), pb(901, 'Tipo-C', 'Rosa'), pb(902, 'Tipo-C', 'Branco'), pb(903, 'Tipo-C', 'Verde'),
];

test('entrada e cor: o produto principal abre em iPhone · Preto', () => {
    assert.equal(variacaoInicial(paiIphone, grupoPb).id, 18);
});

test('entrada e cor: principal esgotado abre na primeira com estoque, entrada iPhone primeiro', () => {
    const v = variacaoInicial({ ...paiIphone, stock: 0 }, grupoPb);
    assert.equal(v.variation, 'iPhone');
    assert.ok(v.stock > 0);
});

test('entrada e cor: a opção da URL (Tipo-C Rosa) continua valendo', () => {
    assert.equal(variacaoInicial(paiIphone, grupoPb, 901).id, 901);
});
