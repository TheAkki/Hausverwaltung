// KI-generiert
// Ausführen: npm test (Node-eigener Testrunner, keine zusätzliche Abhängigkeit).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    DECIMAL_SEPARATOR, enableMoneyInputs, formatMoney, MONEY_DECIMALS, normalizeMoneyField, parseMoney, SELECTOR, THOUSANDS_SEPARATOR,
} from '../../resources/js/money-input.js';

/** Minimales Eingabefeld: matches() prüft nur auf den Selektor der Betragsfelder. */
function field(value, isMoney = true) {
    return { value, matches: (selector) => isMoney && selector === SELECTOR };
}

// KI-generiert
test('Beträge erscheinen deutsch mit zwei Nachkommastellen', () => {
    assert.equal(MONEY_DECIMALS, 2);
    assert.equal(DECIMAL_SEPARATOR, ',');
    assert.equal(THOUSANDS_SEPARATOR, '.');
    assert.equal(formatMoney('45,5'), '45,50');
    assert.equal(formatMoney('100'), '100,00');
    assert.equal(formatMoney('1234'), '1.234,00');
    assert.equal(formatMoney('1234567,891'), '1.234.567,89');
    assert.equal(formatMoney(' -12,345 '), '-12,35');
    assert.equal(formatMoney(7), '7,00');
    assert.equal(formatMoney(',5'), '0,50');
});

// KI-generiert
test('Deutsche Eingaben mit Tausenderpunkt, Euro und Leerzeichen werden gelesen', () => {
    assert.equal(parseMoney('1.234,56'), 1234.56);
    assert.equal(parseMoney('1.234,56 €'), 1234.56);
    assert.equal(parseMoney('€ 1 234,56'), 1234.56);
    assert.equal(parseMoney('1 234,5'), 1234.5);
    assert.equal(parseMoney('+3,4'), 3.4);
    assert.equal(parseMoney('−12,30'), -12.3);
});

// KI-generiert
test('Ohne Komma trennt ein Punkt vor drei Ziffern Tausender, sonst Dezimalstellen', () => {
    assert.equal(parseMoney('1.500'), 1500);
    assert.equal(parseMoney('1.234.567'), 1234567);
    assert.equal(parseMoney('3.40'), 3.4);
    assert.equal(parseMoney('1234.5'), 1234.5);
    assert.equal(parseMoney('.5'), 0.5);
    assert.equal(formatMoney('3.40'), '3,40');
});

// KI-generiert
test('Leere und nicht eindeutige Eingaben bleiben unverändert', () => {
    for (const value of ['', '   ', null, undefined, 'abc', 'Infinity', '1,2,3', '12.34,5', '1.23,45', '1.2.3', '-', '1e5', '1'.repeat(65)]) {
        assert.equal(parseMoney(value), null, String(value));
        assert.equal(formatMoney(value), null, String(value));
    }
});

// KI-generiert
test('Eine negative Null erscheint ohne Vorzeichen', () => {
    assert.equal(formatMoney('-0,001'), '0,00');
    assert.equal(formatMoney('-0,01'), '-0,01');
});

// KI-generiert
test('Nur Betragsfelder werden angepasst', () => {
    const money = field('3,1');
    const other = field('3,1', false);
    const invalid = field('x');

    normalizeMoneyField(money);
    normalizeMoneyField(other);
    normalizeMoneyField(invalid);
    normalizeMoneyField(null);
    normalizeMoneyField({ value: '1' });

    assert.equal(money.value, '3,10');
    assert.equal(other.value, '3,1');
    assert.equal(invalid.value, 'x');
});

// KI-generiert
test('Ein bereits formatierter Wert wird nicht neu gesetzt', () => {
    let writes = 0;
    const formatted = {
        matches: () => true,
        get value() { return '2,00'; },
        set value(_) { writes++; },
    };

    normalizeMoneyField(formatted);

    assert.equal(writes, 0);
});

// KI-generiert
test('Ein Listener am Dokument formatiert nach jeder Änderung', () => {
    const listeners = [];
    const root = { addEventListener: (type, handler, capture) => listeners.push({ type, handler, capture }) };
    const money = field('9,9');

    enableMoneyInputs(root);
    listeners[0].handler({ target: money });

    assert.deepEqual(listeners.map(({ type, capture }) => [type, capture]), [['change', true]]);
    assert.equal(money.value, '9,90');
});
