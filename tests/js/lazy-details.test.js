// KI-generiert
// Ausführen: npm test (Node-eigener Testrunner, keine zusätzliche Abhängigkeit).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { enableLazyDetails, loadDetails, SELECTOR, TARGET_SELECTOR } from '../../resources/js/lazy-details.js';

/** <details>-Attrappe mit Ziel-Element. */
function details(dataset = { lazyUrl: '/stats', lazyError: 'Fehler beim Laden' }, withTarget = true) {
    const target = { innerHTML: 'Wird geladen …', textContent: '' };

    return {
        open: true,
        dataset: { ...dataset },
        target,
        querySelector: (selector) => (selector === TARGET_SELECTOR && withTarget ? target : null),
        matches: (selector) => selector === SELECTOR,
    };
}

const ok = (html) => async () => ({ ok: true, text: async () => html });

test('setzt den geladenen Inhalt ein und schickt die Sitzung mit', async () => {
    const block = details();
    const calls = [];
    const fetchImpl = async (url, init) => {
        calls.push([url, init]);

        return { ok: true, text: async () => '<table></table>' };
    };

    assert.equal(await loadDetails(block, fetchImpl), true);
    assert.equal(block.target.innerHTML, '<table></table>');
    assert.equal(calls[0][0], '/stats');
    assert.equal(calls[0][1].credentials, 'same-origin');
    assert.equal(calls[0][1].headers.Accept, 'text/html');
});

test('lädt nur einmal', async () => {
    const block = details();
    let count = 0;
    const fetchImpl = async () => {
        count += 1;

        return { ok: true, text: async () => 'x' };
    };

    await loadDetails(block, fetchImpl);
    assert.equal(await loadDetails(block, fetchImpl), false);
    assert.equal(count, 1);
});

test('lädt nicht doppelt, solange ein Laden läuft', async () => {
    const block = details();
    let release;
    let count = 0;
    const fetchImpl = () => {
        count += 1;

        return new Promise((resolve) => {
            release = () => resolve({ ok: true, text: async () => 'x' });
        });
    };

    const first = loadDetails(block, fetchImpl);
    assert.equal(await loadDetails(block, fetchImpl), false);
    release();
    assert.equal(await first, true);
    assert.equal(count, 1);
});

test('zeigt bei einem HTTP-Fehler den Fehlertext als Text und erlaubt einen neuen Versuch', async () => {
    const block = details();

    assert.equal(await loadDetails(block, async () => ({ ok: false, status: 500, text: async () => '<b>boom</b>' })), false);
    assert.equal(block.target.textContent, 'Fehler beim Laden');
    assert.equal(block.target.innerHTML, 'Wird geladen …');

    assert.equal(await loadDetails(block, ok('neu')), true);
    assert.equal(block.target.innerHTML, 'neu');
});

test('zeigt bei einem Netzwerkfehler einen Ersatztext, wenn kein Fehlertext angegeben ist', async () => {
    const block = details({ lazyUrl: '/stats' });

    assert.equal(await loadDetails(block, async () => { throw new TypeError('offline'); }), false);
    assert.equal(block.target.textContent, 'Error');
});

test('ignoriert Blöcke ohne Ziel, ohne Adresse oder ohne Block', async () => {
    const fail = async () => { throw new Error('darf nicht laden'); };

    assert.equal(await loadDetails(null, fail), false);
    assert.equal(await loadDetails(details(undefined, false), fail), false);
    assert.equal(await loadDetails(details({}), fail), false);
});

test('enableLazyDetails lädt beim Aufklappen, nicht beim Zuklappen oder bei fremden Elementen', async () => {
    let handler;
    let capture;
    const root = {
        addEventListener: (type, listener, useCapture) => {
            assert.equal(type, 'toggle');
            handler = listener;
            capture = useCapture;
        },
    };
    let count = 0;
    enableLazyDetails(root, async () => {
        count += 1;

        return { ok: true, text: async () => 'x' };
    });
    assert.equal(capture, true);

    const closed = { ...details(), open: false };
    handler({ target: closed });
    handler({ target: { open: true } });
    handler({ target: { open: true, matches: () => false } });
    assert.equal(count, 0);

    const block = details();
    handler({ target: block });
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(count, 1);
    assert.equal(block.target.innerHTML, 'x');
});

test('enableLazyDetails nutzt ohne Angabe window.fetch', async () => {
    let handler;
    const root = { addEventListener: (type, listener) => { handler = listener; } };
    const previous = globalThis.window;
    const urls = [];
    globalThis.window = {
        fetch: async (url) => {
            urls.push(url);

            return { ok: true, text: async () => 'y' };
        },
    };

    try {
        enableLazyDetails(root);
        const block = details();
        handler({ target: block });
        await new Promise((resolve) => setImmediate(resolve));
        assert.deepEqual(urls, ['/stats']);
        assert.equal(block.target.innerHTML, 'y');
    } finally {
        globalThis.window = previous;
    }
});
