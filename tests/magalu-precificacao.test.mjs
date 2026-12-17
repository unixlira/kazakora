// Precificação da Magalu (17/12/2026): margem por estágio (Lançamento 18% com o DAS dentro da
// margem é o padrão; a conta antiga de 25% líquidos depois do DAS continua disponível) e preço "de" até +55%.
// Roda pelo PHPUnit em tests/Unit/Support/MagaluPrecificacaoFrenteTest.php.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { MARGIN_STAGES, MARKETPLACES, computePricing } from '../resources/js/Shared/marketplaceFees.js';
import {
    MAGALU_IMPOSTO_DENTRO_PADRAO,
    MAGALU_MARGEM_PADRAO_PCT,
    faixaDePreco,
    freteMagalu,
    linhaDePeso,
    precificarMagalu,
    tarifaPorCategoria,
    vendaMagalu,
} from '../resources/js/Shared/magaluPricing.js';

// Conta antiga: 25% de lucro líquido, com o DAS descontado à parte.
const antigo = { metaPct: 25, impostoDentroDaMargem: false };
const webcam = { custo: 21, impostoPct: 4, pesoKg: 0.3, ...antigo };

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
    const produto = { custo: 60, impostoPct: 4, pesoKg: 1.5, ...antigo };
    const r = precificarMagalu(produto);
    assert.equal(r.sugerido.faixa, 3);
    assert.equal(r.sugerido.preco, 211.15);
    assert.ok(r.sugerido.lucroPct >= 25);
    // Nos limites de baixo as taxas comem a meta.
    assert.equal(vendaMagalu(78.99, produto).abaixoDaMeta, true);
    assert.equal(vendaMagalu(199, produto).abaixoDaMeta, true);
});

test('Full sai mais barato que coleta acima de R$ 79', () => {
    const produto = { custo: 80, impostoPct: 4, pesoKg: 1, ...antigo };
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

// ---- Margem por estágio com o imposto dentro (pedido do Lira em 17/12/2026) ----

test('padrão da Magalu é Lançamento 18% com o imposto dentro da margem', () => {
    assert.equal(MAGALU_MARGEM_PADRAO_PCT, 18);
    assert.equal(MAGALU_IMPOSTO_DENTRO_PADRAO, true);
    assert.deepEqual(MARGIN_STAGES.map((e) => [e.key, e.pct]), [['lancamento', 18], ['crescimento', 22], ['maduro', 25]]);
});

test('custo 40 + tarifa 5 abaixo de R$ 79: o DAS sai de dentro dos 18%', () => {
    const r = precificarMagalu({ custo: 40, tarifa: 5, impostoPct: 4, pesoKg: 0.3 });
    // Coleta cobra 4% do preço abaixo de R$ 79: P = 45 / (1 - 0,18 - 0,04 - 0,18) = 75,00.
    assert.equal(r.sugerido.preco, 75);
    assert.equal(r.sugerido.faixa, 1);
    assert.equal(r.sugerido.frete, 3);
    assert.equal(r.sugerido.imposto, 3);
    assert.equal(r.sugerido.margem, 13.5);
    assert.equal(r.sugerido.lucro, 10.5);
    assert.ok(Math.abs(r.sugerido.margemPct - 18) < 1e-9);
    assert.ok(Math.abs(r.sugerido.lucroPct - 14) < 1e-9);
    // A decomposição fecha 100% do preço.
    const soma = Object.values(r.sugerido.pcts).reduce((a, b) => a + b, 0);
    assert.ok(Math.abs(soma - 100) < 1e-9);
    assert.equal(vendaMagalu(74.99, { custo: 40, tarifa: 5, impostoPct: 4, pesoKg: 0.3 }).abaixoDaMeta, true);
});

test('mesmo caso sem frete (fórmula do Lira): 45 / 0,64 = 70,31 e lucro ≈ 9,84 depois do DAS', () => {
    const semFrete = { key: 'teste', defaultCommissionPct: 18, defaultFixedFee: 5, resolveFee: () => ({ pct: 18, fixed: 5 }) };
    const r = computePricing(semFrete, { cost: 40, marginPct: 18, taxPct: 4, taxInsideMargin: true });
    assert.equal(Math.round(r.price * 100) / 100, 70.31);
    assert.equal(Math.round(r.profit * 100) / 100, 9.84);
    assert.ok(Math.abs(r.realMarginPct - 14) < 1e-9);
});

test('bicicleta: custo 380, tarifa 5,50 e frete de 13 a 17 kg acima de R$ 199 (R$ 120,90) dá R$ 791,25', () => {
    const bike = { custo: 380, tarifa: 5.5, impostoPct: 4, pesoKg: 15 };
    const r = precificarMagalu(bike);
    assert.equal(r.sugerido.faixa, 3);
    assert.equal(r.sugerido.frete, 120.9);
    assert.equal(r.sugerido.preco, 791.25);
    assert.equal(r.sugerido.lucro, 110.78);
    assert.equal(r.precoDe, 1226.43);
    // A conta antiga (25% líquidos + DAS à parte) deixava a bike muito mais cara.
    assert.ok(precificarMagalu({ ...bike, ...antigo }).sugerido.preco > 950);
});

test('estágios sobem o preço: Lançamento < Crescimento < Maduro', () => {
    const produto = { custo: 40, tarifa: 5, impostoPct: 4, pesoKg: 0.3 };
    const [l, c, m] = MARGIN_STAGES.map((e) => precificarMagalu({ ...produto, metaPct: e.pct }).sugerido);
    assert.ok(l.preco < c.preco && c.preco < m.preco);
    assert.ok(c.margemPct >= 22 && m.margemPct >= 25);
});

test('preço que cruza a faixa de R$ 79 recalcula o frete pela tabela de peso', () => {
    // Pela fórmula da faixa 1 daria 65 / 0,60 = 108,33 (fora da faixa), então vai para a tabela.
    const r = precificarMagalu({ custo: 60, tarifa: 5, impostoPct: 4, pesoKg: 0.3 });
    assert.equal(r.sugerido.faixa, 2);
    assert.equal(r.sugerido.frete, 35.9);
    assert.equal(r.sugerido.preco, Math.ceil((100.9 / 0.64) * 100) / 100);
    assert.ok(r.sugerido.margemPct >= 18);
});

test('imposto fora da margem mantém a conta antiga nos outros canais (padrão)', () => {
    const ml = MARKETPLACES.find((m) => m.key === 'mercado_livre');
    const fora = computePricing(ml, { cost: 50, marginPct: 30, taxPct: 4 });
    const dentro = computePricing(ml, { cost: 50, marginPct: 30, taxPct: 4, taxInsideMargin: true });
    assert.ok(Math.abs(fora.realMarginPct - 30) < 1e-6);
    assert.ok(Math.abs(dentro.realMarginPct - 26) < 1e-6);
    assert.ok(dentro.price < fora.price);
});
