// KI-generiert
// Ausführen: npm test (Node-eigener Testrunner, keine zusätzliche Abhängigkeit).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import {
    enableLazySelects, fillSelect, LISTS_SELECTOR, PLACEHOLDER_ATTRIBUTE, readLists, SELECTOR, TRIGGERS,
} from '../../resources/js/lazy-select.js';

/** Option-Attrappe: value, label, Attribute und remove() aus ihrer Auswahl. */
function option(label, value, attributes = {}) {
    const self = {
        label, value, owner: null,
        hasAttribute: (name) => Object.hasOwn(attributes, name),
        remove: () => self.owner?.removeOption(self),
    };

    return self;
}

/** Auswahl-Attrappe mit selectedIndex-Logik wie im Browser (erste Option, wenn nichts passt). */
function select(dataset, options = [], selectedValue = null) {
    const self = {
        dataset: { ...dataset },
        list: [],
        selected: -1,
        get options() {
            return [...self.list];
        },
        get value() {
            return self.selected >= 0 ? self.list[self.selected].value : '';
        },
        set value(value) {
            self.selected = self.list.findIndex((item) => item.value === value);
        },
        add(item) {
            item.owner = self;
            self.list.push(item);
            if (self.selected < 0) {
                self.selected = 0;
            }
        },
        removeOption(item) {
            const value = self.value;
            self.list = self.list.filter((other) => other !== item);
            self.selected = self.list.findIndex((other) => other.value === value);
        },
        closest: (selector) => (selector === SELECTOR ? self : null),
    };
    options.forEach((item) => self.add(item));
    if (selectedValue !== null) {
        self.value = selectedValue;
    }

    return self;
}

const create = (label, value) => option(label, value);

const lists = {
    kategorien: [{ value: 1, label: 'Hauswart' }, { value: 2, label: 'Wasser' }, { value: 3, label: 'Zinsen' }],
    termine: [{ value: '2026-01-01', label: '01.01.2026' }, { value: '2026-02-01', label: '02.01.2026' }],
};

const labels = (target) => target.options.map((item) => item.label);

// KI-generiert
test('Die Liste ersetzt die vorgerenderte Option, die Auswahl bleibt', () => {
    const target = select({ lazyOptions: 'kategorien' }, [
        option('Wasser', '2'),
        option('Sehr lange Bezeichnung', '', { [PLACEHOLDER_ATTRIBUTE]: '' }),
    ], '2');

    assert.equal(fillSelect(target, lists, create), true);

    assert.deepEqual(labels(target), ['Hauswart', 'Wasser', 'Zinsen']);
    assert.equal(target.value, '2');
    assert.equal(target.dataset.lazyFilled, '1');
});

// KI-generiert
test('Vorgerenderte Optionen außerhalb der Liste bleiben vorn erhalten', () => {
    const target = select({ lazyOptions: 'termine' }, [option('15.03.2026 (ohne Kostenzeile)', '2026-03-15')], '2026-03-15');

    fillSelect(target, lists, create);

    assert.deepEqual(labels(target), ['15.03.2026 (ohne Kostenzeile)', '01.01.2026', '02.01.2026']);
    assert.equal(target.value, '2026-03-15');
});

// KI-generiert
test('Ohne Auswahl bleibt die erste Option gewählt, ein ausgeschlossener Wert fehlt', () => {
    const target = select({ lazyOptions: 'kategorien', lazyExclude: '1' });

    fillSelect(target, lists, create);

    assert.deepEqual(labels(target), ['Wasser', 'Zinsen']);
    assert.equal(target.value, '2');
});

// KI-generiert
test('Gefüllt wird nur einmal und nur mit einer vorhandenen Liste', () => {
    const target = select({ lazyOptions: 'kategorien' }, [option('Wasser', '2')], '2');
    assert.equal(fillSelect(target, lists, create), true);
    assert.equal(fillSelect(target, lists, create), false);
    assert.equal(target.options.length, 3);

    const unknown = select({ lazyOptions: 'fehlt' }, [option('Wasser', '2')], '2');
    assert.equal(fillSelect(unknown, lists, create), false);
    assert.deepEqual(labels(unknown), ['Wasser']);
    assert.equal(unknown.dataset.lazyFilled, undefined);

    assert.equal(fillSelect(null, lists, create), false);
});

// KI-generiert
test('Bezeichnungen und Werte werden als Text übernommen', () => {
    const target = select({ lazyOptions: 'html' });

    fillSelect(target, { html: [{ value: 7, label: '<b>fett</b>' }] }, create);

    assert.deepEqual(target.options.map((item) => [item.label, item.value]), [['<b>fett</b>', '7']]);
});

// KI-generiert
test('Alle Listen der Seite werden zusammengeführt, kaputte übersprungen', () => {
    const scripts = ['{"a": [{"value": 1, "label": "A"}]}', 'kein JSON', '[1, 2]', 'null', '{"b": []}'].map((textContent) => ({ textContent }));
    const root = { querySelectorAll: (selector) => (selector === LISTS_SELECTOR ? scripts : []) };

    assert.deepEqual(readLists(root), { a: [{ value: 1, label: 'A' }], b: [] });
});

/** Dokument-Attrappe: sammelt Listener und liefert die Listen-Skripte. */
function documentWith(textContent) {
    const listeners = [];
    let reads = 0;

    return {
        listeners,
        reads: () => reads,
        addEventListener: (type, handler, capture) => listeners.push({ type, handler, capture }),
        querySelectorAll: (selector) => {
            if (selector === LISTS_SELECTOR) {
                reads++;
                return [{ textContent }];
            }
            return [];
        },
        fire(type, event) {
            listeners.filter((listener) => listener.type === type).forEach((listener) => listener.handler(event));
        },
    };
}

// KI-generiert
test('Zeiger, Touch und Fokus füllen die Auswahl; die Listen werden einmal gelesen', () => {
    const root = documentWith(JSON.stringify(lists));
    enableLazySelects(root, create);

    assert.deepEqual(root.listeners.map(({ type, capture }) => [type, capture]), [...TRIGGERS, 'toggle'].map((type) => [type, true]));

    const first = select({ lazyOptions: 'kategorien' }, [option('Zinsen', '3')], '3');
    const second = select({ lazyOptions: 'termine' }, [option('01.01.2026', '2026-01-01')], '2026-01-01');
    root.fire('pointerdown', { target: first });
    root.fire('focusin', { target: second });
    // Ereignisse außerhalb einer Auswahl (oder ohne Ziel) ändern nichts.
    root.fire('mousedown', { target: { closest: () => null } });
    root.fire('touchstart', { target: null });

    assert.deepEqual(labels(first), ['Hauswart', 'Wasser', 'Zinsen']);
    assert.equal(first.value, '3');
    assert.deepEqual(labels(second), ['01.01.2026', '02.01.2026']);
    assert.equal(root.reads(), 1);
});

// KI-generiert
test('Beim Aufklappen eines details werden die Auswahllisten darin gefüllt', () => {
    const root = documentWith(JSON.stringify(lists));
    enableLazySelects(root, create);
    const inside = select({ lazyOptions: 'kategorien', lazyExclude: '3' });
    const details = { open: false, querySelectorAll: (selector) => (selector === SELECTOR ? [inside] : []) };

    root.fire('toggle', { target: details });
    assert.equal(inside.options.length, 0);

    details.open = true;
    root.fire('toggle', { target: details });
    root.fire('toggle', { target: { open: true } });
    root.fire('toggle', { target: null });

    assert.deepEqual(labels(inside), ['Hauswart', 'Wasser']);
    assert.equal(inside.value, '1');
});

// KI-generiert
test('Ohne eigene Fabrik entstehen Optionen über new Option()', () => {
    const created = [];
    globalThis.Option = class {
        constructor(label, value) {
            this.label = label;
            this.value = value;
            created.push(this);
        }
    };

    try {
        const root = documentWith(JSON.stringify(lists));
        enableLazySelects(root);
        const target = select({ lazyOptions: 'termine' });
        root.fire('pointerdown', { target });

        assert.deepEqual(created.map((item) => item.value), ['2026-01-01', '2026-02-01']);
    } finally {
        delete globalThis.Option;
    }
});
