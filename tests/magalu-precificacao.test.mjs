// Precificação da Magalu (17/12/2026): 25% de lucro líquido depois das taxas e preço "de" até +55%.
// Roda pelo PHPUnit em tests/Unit/Support/MagaluPrecificacaoFrenteTest.php.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    faixaDePreco,
    freteMagalu,
    linhaDePeso,
    precificarMagalu,
    tarifaPorCategoria,
    vendaMagalu,
} from '../resources/js/Shared/magaluPricing.js';

const webcam = { custo: 21, impostoPct: 4, pesoKg: 0.3 };

test('bate com a comissão e a tarifa dos pedidos reais #5919 e #5920', () => {
    const venda = vendaMagalu(55.97, webcam);
    assert.equal(venda.comissao, 10.07);
    assert.equal(venda.tarifa, 5);
    assert.equal(venda.faixa, 1);
});

test('faixas de preço da coparticipação: abaixo de 79, de 79 a 199 e acima de 199', () => {
    assert.equal(faixaDePreco(78.99), 1);
    assert.equal(faixaDePreco(79), 2);
    assert.equal(faixaDePreco(199), 2);
    assert.equal(faixaDePreco(199.01), 3);
});

test('linhas de peso: limite fica na linha de baixo', () => {
    assert.equal(linhaDePeso(0), 0);
    assert.equal(linhaDePeso(0.5), 0);
    assert.equal(linhaDePeso(0.51), 1);
    assert.equal(linhaDePeso(2), 2);
    assert.equal(linhaDePeso(200), 25);
    assert.equal(linhaDePeso(250), 26);
});

test('frete abaixo de R$ 79 é percentual do preço: 4% na coleta e 3% no Full', () => {
    assert.equal(freteMagalu(78.99, { pesoKg: 0.3 }), 3.16);
    assert.equal(freteMagalu(50, { pesoKg: 30, modalidade: 'full' }), 1.5);
});

test('frete de R$ 79 a R$ 199 e acima de R$ 199 vem da tabela por peso', () => {
    assert.equal(freteMagalu(79, { pesoKg: 0.3 }), 35.9);
    assert.equal(freteMagalu(79, { pesoKg: 0.3, descontoNivelServico: true }), 17.95);
    assert.equal(freteMagalu(79, { pesoKg: 0.3, modalidade: 'full' }), 8.98);
    assert.equal(freteMagalu(199, { pesoKg: 3 }), 50.9);
    assert.equal(freteMagalu(199.01, { pesoKg: 3 }), 54.9);
    assert.equal(freteMagalu(300, { pesoKg: 3, modalidade: 'full' }), 16.47);
    assert.equal(freteMagalu(300, { pesoKg: 250 }), 405.9);
    // O desconto de nível de serviço não vale no Full.
    assert.equal(freteMagalu(300, { pesoKg: 3, modalidade: 'full', descontoNivelServico: true }), 16.47);
});

test('tarifa de R$ 5,50 só nas categorias da tabela oficial', () => {
    assert.equal(tarifaPorCategoria('Brinquedos'), 5.5);
    assert.equal(tarifaPorCategoria('Bebê e Infantil'), 5.5);
    assert.equal(tarifaPorCategoria('Informática'), 5);
    assert.equal(tarifaPorCategoria(null), 5);
});

test('preço sugerido garante 25% de lucro e o "de" fica até 55% acima', () => {
    const r = precificarMagalu(webcam);
    assert.equal(r.invalido, false);
    assert.equal(r.sugerido.preco, 53.06);
    assert.ok(r.sugerido.lucroPct >= 25);
    assert.equal(r.sugerido.abaixoDaMeta, false);
    // Um centavo a menos já fica abaixo da meta.
    assert.equal(vendaMagalu(53.05, webcam).abaixoDaMeta, true);
    assert.equal(r.precoDe, 82.24);
    assert.ok(r.precoDe <= r.sugerido.preco * 1.55);
});

test('quando a faixa de R$ 79 não fecha, pula para a próxima faixa que fecha', () => {
    const produto = { custo: 60, impostoPct: 4, pesoKg: 1.5 };
    const r = precificarMagalu(produto);
    assert.equal(r.sugerido.faixa, 3);
    assert.equal(r.sugerido.preco, 211.15);
    assert.ok(r.sugerido.lucroPct >= 25);
    // Nos limites de baixo as taxas comem a meta.
    assert.equal(vendaMagalu(78.99, produto).abaixoDaMeta, true);
    assert.equal(vendaMagalu(199, produto).abaixoDaMeta, true);
});

test('Full sai mais barato que coleta acima de R$ 79', () => {
    const produto = { custo: 80, impostoPct: 4, pesoKg: 1 };
    const coleta = precificarMagalu(produto);
    const full = precificarMagalu({ ...produto, modalidade: 'full' });
    assert.ok(full.sugerido.preco < coleta.sugerido.preco);
    assert.ok(full.sugerido.lucroPct >= 25);
});

test('tarifa de R$ 5,50 sobe o preço sugerido', () => {
    const a = precificarMagalu(webcam);
    const b = precificarMagalu({ ...webcam, tarifa: 5.5 });
    assert.ok(b.sugerido.preco > a.sugerido.preco);
});

test('comissão que não deixa espaço para a meta dá inválido', () => {
    assert.equal(precificarMagalu({ ...webcam, comissaoPct: 75 }).invalido, true);
});
