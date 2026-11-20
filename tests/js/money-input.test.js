// KI-generiert
// Ausführen: npm test (Node-eigener Testrunner, keine zusätzliche Abhängigkeit).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { enableMoneyInputs, formatMoney, MONEY_DECIMALS, normalizeMoneyField, SELECTOR } from '../../resources/js/money-input.js';

/** Minimales Eingabefeld: matches() prüft nur auf den Selektor der Betragsfelder. */
function field(value, isMoney = true) {
    return { value, matches: (selector) => isMoney && selector === SELECTOR };
}

test('Beträge bekommen zwei Nachkommastellen', () => {
    assert.equal(MONEY_DECIMALS, 2);
    assert.equal(formatMoney('45.5'), '45.50');
    assert.equal(formatMoney('100'), '100.00');
    assert.equal(formatMoney(' -12.345 '), '-12.35');
    assert.equal(formatMoney(7), '7.00');
});

test('Leere und ungültige Eingaben bleiben unverändert', () => {
    assert.equal(formatMoney(''), null);
    assert.equal(formatMoney('   '), null);
    assert.equal(formatMoney(null), null);
    assert.equal(formatMoney(undefined), null);
    assert.equal(formatMoney('abc'), null);
    assert.equal(formatMoney('Infinity'), null);
});

test('Nur Betragsfelder werden angepasst', () => {
    const money = field('3.1');
    const other = field('3.1', false);
    const invalid = field('x');

    normalizeMoneyField(money);
    normalizeMoneyField(other);
    normalizeMoneyField(invalid);
    normalizeMoneyField(null);
    normalizeMoneyField({ value: '1' });

    assert.equal(money.value, '3.10');
    assert.equal(other.value, '3.1');
    assert.equal(invalid.value, 'x');
});

test('Ein bereits formatierter Wert wird nicht neu gesetzt', () => {
    let writes = 0;
    const formatted = {
        matches: () => true,
        get value() { return '2.00'; },
        set value(_) { writes++; },
    };

    normalizeMoneyField(formatted);

    assert.equal(writes, 0);
});

test('Ein Listener am Dokument formatiert nach jeder Änderung', () => {
    const listeners = [];
    const root = { addEventListener: (type, handler, capture) => listeners.push({ type, handler, capture }) };
    const money = field('9.9');

    enableMoneyInputs(root);
    listeners[0].handler({ target: money });

    assert.deepEqual(listeners.map(({ type, capture }) => [type, capture]), [['change', true]]);
    assert.equal(money.value, '9.90');
});
