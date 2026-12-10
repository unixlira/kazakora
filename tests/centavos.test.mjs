// Pix do Kit 24 da caneta puff (10/12/2026): o checkout mostrava R$ 161,41 e a página/servidor R$ 161,40.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { centavos } from '../resources/js/Shared/centavos.js';

test('meio centavo vira para cima como o round() do PHP', () => {
    assert.equal(centavos((169.9 * 5) / 100), 8.5);
    assert.equal(centavos((99.9 * 5) / 100), 5);
    assert.equal(centavos((59.9 * 5) / 100), 3);
    assert.equal(centavos(1.005), 1.01);
});

test('Pix dos três kits igual ao DescontoPix::precoPix', () => {
    const pix = (preco) => centavos(preco - centavos((preco * 5) / 100));
    assert.equal(pix(169.9), 161.4);
    assert.equal(pix(99.9), 94.9);
    assert.equal(pix(59.9), 56.9);
});

test('valores negativos e redondos', () => {
    assert.equal(centavos(-8.495), -8.5);
    assert.equal(centavos(10), 10);
    assert.equal(centavos(0.1 + 0.2), 0.3);
});
