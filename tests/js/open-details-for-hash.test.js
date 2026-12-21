// KI-generiert
// Ausführen: npm test (Node-eigener Testrunner, keine zusätzliche Abhängigkeit).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    enableOpenDetailsForHash,
    idFromHash,
    openDetailsFor,
    openDetailsForHash,
} from '../../resources/js/open-details-for-hash.js';

/** Element-Attrappe mit Elternelement. */
function node(tagName, parentElement = null, open = false) {
    return { tagName, parentElement, open };
}

/** Dokument-Attrappe, die ids auf Elemente abbildet. */
function documentWith(elements) {
    return { getElementById: (id) => elements[id] ?? null };
}

test('öffnet ein zugeklapptes details, das selbst Ziel ist', () => {
    const details = node('DETAILS');

    assert.equal(openDetailsFor(details), 1);
    assert.equal(details.open, true);
});

test('öffnet alle umschließenden details eines Ziels', () => {
    const outer = node('DETAILS', node('DIV'));
    const inner = node('DETAILS', node('DIV', outer));
    const target = node('TABLE', inner);

    assert.equal(openDetailsFor(target), 2);
    assert.equal(outer.open, true);
    assert.equal(inner.open, true);
});

test('zählt bereits offene details nicht mit', () => {
    const details = node('DETAILS', null, true);

    assert.equal(openDetailsFor(node('P', details)), 0);
    assert.equal(details.open, true);
});

test('lässt Ziele ohne details unverändert', () => {
    const target = node('H4', node('DIV'));

    assert.equal(openDetailsFor(target), 0);
    assert.equal(target.open, false);
});

test('liest die id aus dem Anker', () => {
    assert.equal(idFromHash('#umbuchungen'), 'umbuchungen');
    assert.equal(idFromHash('#%C3%BCbersicht'), 'übersicht');
});

test('ignoriert leere, fehlende und fehlerhaft kodierte Anker', () => {
    assert.equal(idFromHash(''), null);
    assert.equal(idFromHash('#'), null);
    assert.equal(idFromHash('umbuchungen'), null);
    assert.equal(idFromHash(undefined), null);
    assert.equal(idFromHash('#%E0%A4%A'), null);
});

test('öffnet das Ziel des Ankers im Dokument', () => {
    const details = node('DETAILS');
    const doc = documentWith({ umbuchungen: details });

    assert.equal(openDetailsForHash(doc, '#umbuchungen'), 1);
    assert.equal(details.open, true);
});

test('tut nichts bei unbekanntem oder leerem Anker', () => {
    const details = node('DETAILS');
    const doc = documentWith({ umbuchungen: details });

    assert.equal(openDetailsForHash(doc, '#unbekannt'), 0);
    assert.equal(openDetailsForHash(doc, ''), 0);
    assert.equal(details.open, false);
});

test('öffnet beim Aktivieren und bei jedem Ankerwechsel', () => {
    const first = node('DETAILS');
    const second = node('DETAILS');
    const listeners = {};
    const win = {
        document: documentWith({ eins: first, zwei: second }),
        location: { hash: '#eins' },
        addEventListener: (type, listener) => { listeners[type] = listener; },
    };

    enableOpenDetailsForHash(win);
    assert.equal(first.open, true);
    assert.equal(second.open, false);

    win.location.hash = '#zwei';
    listeners.hashchange();
    assert.equal(second.open, true);
});
