// KI-generiert
// Ausführen: npm test (Node-eigener Testrunner, keine zusätzliche Abhängigkeit).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { sha256 } from '../../resources/js/sha256.js';

const encode = (text) => new TextEncoder().encode(text);
const reference = (bytes) => createHash('sha256').update(bytes).digest('hex');

test('known test vectors match', () => {
    assert.equal(sha256(encode('')), 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855');
    assert.equal(sha256(encode('abc')), 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad');
});

test('lengths around the block boundaries match node:crypto', () => {
    for (const length of [1, 55, 56, 57, 63, 64, 65, 119, 120, 128, 1000]) {
        const bytes = new Uint8Array(length).map((_, index) => (index * 31 + 7) % 256);
        assert.equal(sha256(bytes), reference(bytes), `Länge ${length}`);
    }
});

test('an ArrayBuffer is accepted as well', () => {
    const bytes = encode('Teil eines Backups');
    assert.equal(sha256(bytes.buffer), reference(bytes));
});
