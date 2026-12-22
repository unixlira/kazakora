// Power Bank com entrada (iPhone / Tipo-C) e as cores dentro de cada entrada (pedido do Lira 11/12/2026).
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { entradaDa, entradasComCores, mesmaCorEmOutraEntrada, varianteAoTrocarEntrada } from '../resources/js/Modules/Catalog/entradasComCores.js';
import { variacaoDoItem } from '../resources/js/Shared/variacaoDoItem.js';

const v = (id, variation, color, stock = 10) => ({ id, variation, color, stock, final_price: 69.9 });
// Ordem da página: o produto principal primeiro, depois as variações.
const opcoes = [
    v(18, 'iPhone', 'Preto'), v(17, 'iPhone', 'Rosa'), v(19, 'iPhone', 'Branco'), v(734, 'iPhone', 'Verde'),
    v(900, 'Tipo-C', 'Preto'), v(901, 'Tipo-C', 'Rosa', 0), v(902, 'Tipo-C', 'Branco'), v(903, 'Tipo-C', 'Verde'),
];

test('duas entradas, iPhone primeiro, as 4 cores na mesma ordem nas duas (a do principal primeiro)', () => {
    const entradas = entradasComCores(opcoes);
    assert.deepEqual(entradas.map((e) => e.nome), ['iPhone', 'Tipo-C']);
    assert.deepEqual(entradas[0].cores.map((c) => c.cor), ['Preto', 'Rosa', 'Branco', 'Verde']);
    assert.deepEqual(entradas[1].cores.map((c) => c.cor), ['Preto', 'Rosa', 'Branco', 'Verde']);
    assert.equal(entradas[1].cores[0].variante.id, 900);
    assert.equal(entradas[1].cores[1].stock, 0);
    assert.ok(entradas[0].cores.every((c) => /^#/.test(c.hex)));
});

test('trocar de entrada mantém a cor; cor esgotada na outra entrada cai na primeira com estoque', () => {
    const [iphone, tipoC] = entradasComCores(opcoes);
    assert.equal(varianteAoTrocarEntrada(tipoC, 'Branco').id, 902);
    assert.equal(varianteAoTrocarEntrada(tipoC, 'Rosa').id, 900);
    assert.equal(varianteAoTrocarEntrada(iphone, 'Rosa').id, 17);
    assert.equal(entradaDa([iphone, tipoC], 903).nome, 'Tipo-C');
});

test('a Tipo-C usa a foto da mesma cor do iPhone', () => {
    const entradas = entradasComCores(opcoes);
    assert.deepEqual(mesmaCorEmOutraEntrada(entradas, 902), [19]);
});

test('só cores, kits por quantidade, Sortido e variação sem cor ficam no seletor de sempre', () => {
    assert.equal(entradasComCores([v(18, 'Preto', 'Preto'), v(17, 'Rosa', 'Rosa'), v(19, 'Branco', 'Branco')]), null);
    assert.equal(entradasComCores([v(1, '1 unidade', 'Preto'), v(2, 'Kit 2 unidades', 'Preto'), v(3, 'Kit 3 unidades', 'Preto')]), null);
    assert.equal(entradasComCores([...opcoes, v(136, 'Sortido', 'Sortido')]), null);
    assert.equal(entradasComCores([v(1, '110V', null), v(2, '220V', null), v(3, '220V', 'Preto')]), null);
    assert.equal(entradasComCores([v(1, 'P', 'Preto'), v(2, 'M', 'Preto'), v(3, 'G', 'Preto')]), null);
});

test('carrinho e checkout mostram entrada e cor', () => {
    assert.equal(variacaoDoItem({ variation: 'Tipo-C', color: 'Verde' }), 'Tipo-C · Cor: Verde');
    assert.equal(variacaoDoItem({ variation: 'iPhone', color: 'Preto' }), 'iPhone · Cor: Preto');
});

test('a página desenha entrada e cores no seletor padrão, fora da página de brinquedo', () => {
    const pagina = readFileSync(new URL('../resources/js/Modules/Catalog/ProductDetailV2.vue', import.meta.url), 'utf8');
    assert.match(pagina, /entradasComCores\(opcoesVariacao\.value\)/);
    assert.match(pagina, /v-else-if="entradas"/);
    assert.match(pagina, /\{\{ rotuloEntrada \}\}: <span class="valor-escolhido">/);
    assert.match(pagina, /@click="escolherCorDaEntrada\(opcao\)"/);
    // O seletor de sempre continua logo depois, para os outros produtos.
    assert.ok(pagina.indexOf('v-else-if="entradas"') < pagina.indexOf('v-else-if="variations.length" ref="variacoesEl" class="variacoes"'));
});

test('Interruptor Wi-Fi: teclas × cor, seletor "Teclas", 1 Tecla primeiro, abre no 4 Teclas Preto (22/12/2026)', async () => {
    const { rotuloDasEntradas } = await import('../resources/js/Modules/Catalog/entradasComCores.js');
    const interruptor = [
        v(200, '4 Teclas', 'Preto'), v(901, '1 Tecla', 'Preto'), v(902, '2 Teclas', 'Preto'), v(903, '3 Teclas', 'Preto'),
        v(904, '1 Tecla', 'Branco'), v(905, '2 Teclas', 'Branco'), v(906, '3 Teclas', 'Branco'), v(907, '4 Teclas', 'Branco'),
    ];
    const entradas = entradasComCores(interruptor);
    assert.deepEqual(entradas.map((e) => e.nome), ['1 Tecla', '2 Teclas', '3 Teclas', '4 Teclas']);
    assert.deepEqual(entradas[3].cores.map((c) => c.cor), ['Preto', 'Branco']);
    assert.equal(rotuloDasEntradas(entradas), 'Teclas');
    assert.equal(rotuloDasEntradas(entradasComCores(opcoes)), 'Entrada');
});
