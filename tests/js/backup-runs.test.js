// KI-generiert
// Ausführen: npm test (Node-eigener Testrunner, keine zusätzliche Abhängigkeit).

import { test } from 'node:test';
import assert from 'node:assert/strict';
import { createHash, webcrypto } from 'node:crypto';
import {
    BackupRequestError, chunkRanges, completeUpload, describeRun, enableBackupRunList, enableBackupRuns,
    enableBackupUploadForm, fillUrl, isWorking, renderRuns, sha256Hex, uploadBackup, withDeleteUrls,
} from '../../resources/js/backup-runs.js';

const LABELS = {
    export: 'Backup erstellen', fullExport: 'Gesamt-Backup erstellen', import: 'Backup hinzufügen', replace: 'Backup ersetzen',
    download: 'Herunterladen', remove: 'Entfernen', empty: 'Noch keine Backups.',
    status: { running: 'läuft', done: 'fertig', failed: 'fehlgeschlagen' },
};

const URLS = { upload: '/backup/uploads', chunk: '/backup/uploads/__ID__/chunks/__INDEX__', complete: '/backup/uploads/__ID__/complete' };

const hex = (bytes) => createHash('sha256').update(bytes).digest('hex');

/** Minimaler DOM-Ersatz: Elemente mit Kindern, dataset und Ereignissen. */
function fakeElement(tag) {
    const listeners = {};

    return {
        tag,
        children: [],
        dataset: {},
        hidden: false,
        textContent: '',
        append(...nodes) {
            this.children.push(...nodes);
        },
        replaceChildren(...nodes) {
            this.children = nodes;
        },
        addEventListener(type, listener) {
            listeners[type] = listener;
        },
        dispatch(type, event) {
            return listeners[type]?.(event);
        },
    };
}

const fakeDocument = { createElement: fakeElement };

/** fetch-Attrappe: Antworten der Reihe nach, Aufrufe werden mitgeschrieben. */
function fakeFetch(responses) {
    const calls = [];
    const impl = async (url, options = {}) => {
        calls.push({ url, ...options });
        const next = responses.shift() ?? { status: 200, body: {} };

        return {
            ok: next.status >= 200 && next.status < 300,
            status: next.status,
            json: async () => {
                if (next.body === undefined) {
                    throw new SyntaxError('kein JSON');
                }

                return next.body;
            },
        };
    };

    return { impl, calls };
}

function fakeFile(text) {
    const bytes = new TextEncoder().encode(text);

    return {
        size: bytes.length,
        slice: (start, end) => ({ arrayBuffer: async () => bytes.slice(start, end).buffer }),
    };
}

const flush = () => new Promise((resolve) => setImmediate(resolve));

test('chunk ranges cover the file without overlap', () => {
    assert.deepEqual(chunkRanges(10, 4), [
        { index: 0, start: 0, end: 4 }, { index: 1, start: 4, end: 8 }, { index: 2, start: 8, end: 10 },
    ]);
    assert.deepEqual(chunkRanges(8, 4).length, 2);
    assert.deepEqual(chunkRanges(0, 4), []);
    assert.deepEqual(chunkRanges(5, 0), []);
    assert.deepEqual(chunkRanges(Number.NaN, 4), []);
});

test('sha256Hex uses crypto.subtle when present and the fallback otherwise', async () => {
    const bytes = new TextEncoder().encode('Teil');

    assert.equal(await sha256Hex(bytes.buffer, webcrypto.subtle), hex(bytes));
    assert.equal(await sha256Hex(bytes.buffer, null), hex(bytes));
    assert.equal(await sha256Hex(bytes.buffer, {}), hex(bytes));
});

test('fillUrl replaces id and index', () => {
    assert.equal(fillUrl(URLS.chunk, 'a b', 3), '/backup/uploads/a%20b/chunks/3');
    assert.equal(fillUrl(URLS.complete, 'x'), '/backup/uploads/x/complete');
});

test('runs in the queue or running are working', () => {
    assert.ok(isWorking({ status: 'queued' }));
    assert.ok(isWorking({ status: 'running' }));
    assert.ok(!isWorking({ status: 'done' }));
    assert.ok(!isWorking(null));
});

test('describeRun names kind, status and progress', () => {
    assert.equal(describeRun({ type: 'export', full: false, status: 'running', progress: 40 }, LABELS), 'Backup erstellen – läuft (40 %)');
    assert.equal(describeRun({ type: 'export', full: true, status: 'done' }, LABELS), 'Gesamt-Backup erstellen – fertig');
    assert.equal(describeRun({ type: 'import', mode: 'replace', status: 'failed' }, LABELS), 'Backup ersetzen – fehlgeschlagen');
    assert.equal(describeRun({ type: 'import', mode: 'merge', status: 'neu' }, { ...LABELS, status: undefined }), 'Backup hinzufügen – neu');
});

test('uploadBackup sends every chunk with its checksum and completes', async () => {
    const file = fakeFile('0123456789');
    const { impl, calls } = fakeFetch([
        { status: 201, body: { data: { id: 'r1', chunk_size: 4 } } },
        { status: 200, body: {} }, { status: 200, body: {} }, { status: 200, body: {} },
        { status: 202, body: { data: { id: 'r1', status: 'queued' } } },
    ]);
    const shares = [];

    const run = await uploadBackup(file, {
        urls: URLS, csrf: 't', mode: 'replace', password: 'geheim', passwordField: 'backup_password', fetchImpl: impl,
        subtle: null, onProgress: (share) => shares.push(share),
    });

    assert.equal(run.status, 'queued');
    assert.equal(JSON.parse(calls[0].body).size, 10);
    assert.deepEqual(calls.slice(1, 4).map((call) => call.url), [0, 1, 2].map((index) => `/backup/uploads/r1/chunks/${index}`));
    assert.equal(calls[1].headers['X-Chunk-Sha256'], hex(new TextEncoder().encode('0123')));
    assert.equal(calls[1].method, 'PUT');
    assert.deepEqual(shares, [0.4, 0.8, 1]);

    const form = calls[4].body;
    assert.equal(form.get('mode'), 'replace');
    assert.equal(form.get('confirm_duplicate'), '0');
    assert.equal(form.get('backup_password'), 'geheim');
    assert.equal(calls[4].headers['X-CSRF-TOKEN'], 't');
});

test('uploadBackup stops on the first rejected chunk', async () => {
    const { impl, calls } = fakeFetch([
        { status: 201, body: { data: { id: 'r1', chunk_size: 4 } } },
        { status: 422, body: { message: 'Prüfsumme falsch' } },
    ]);

    await assert.rejects(
        uploadBackup(fakeFile('0123456789'), { urls: URLS, csrf: 't', fetchImpl: impl, subtle: null }),
        (error) => error instanceof BackupRequestError && error.status === 422 && error.message === 'Prüfsumme falsch',
    );
    assert.equal(calls.length, 2);
});

test('a response without JSON still yields an error with the status', async () => {
    const { impl } = fakeFetch([{ status: 500 }]);

    await assert.rejects(
        uploadBackup(fakeFile('x'), { urls: URLS, csrf: 't', fetchImpl: impl }),
        { message: 'HTTP 500' },
    );
});

test('a duplicate is only sent again after confirmation', async () => {
    const duplicate = { status: 409, body: { message: 'Schon importiert', reason: 'duplicate' } };
    const { impl, calls } = fakeFetch([duplicate, { status: 202, body: { data: { id: 'r1' } } }]);
    const questions = [];

    const run = await completeUpload('r1', { urls: URLS, csrf: 't', fetchImpl: impl, confirmDuplicate: async (text) => questions.push(text) > 0 });

    assert.equal(run.id, 'r1');
    assert.deepEqual(questions, ['Schon importiert']);
    assert.equal(calls[1].body.get('confirm_duplicate'), '1');
    assert.equal(calls[0].body.get('backup_password'), null);

    const declined = fakeFetch([duplicate]);
    await assert.rejects(completeUpload('r1', { urls: URLS, csrf: 't', fetchImpl: declined.impl }), { status: 409 });

    const other = fakeFetch([{ status: 409, body: { message: 'Läuft schon', reason: 'busy' } }]);
    await assert.rejects(completeUpload('r1', { urls: URLS, csrf: 't', fetchImpl: other.impl, confirmDuplicate: async () => true }), { reason: 'busy' });
});

test('renderRuns shows progress, message, download and delete as text', () => {
    const list = fakeElement('ul');
    renderRuns(list, [
        { id: 'a', type: 'export', status: 'running', progress: 30, message: null, download_url: null, delete_url: '/x/a' },
        { id: 'b', type: 'export', status: 'done', message: '<b>fertig</b>', download_url: '/d/b', delete_url: '/x/b' },
    ], LABELS, fakeDocument);

    const [running, done] = list.children;
    assert.equal(running.dataset.runId, 'a');
    assert.equal(running.children[1].tag, 'progress');
    assert.equal(running.children[1].value, 30);
    assert.equal(running.children.length, 2);
    assert.equal(done.children[1].textContent, '<b>fertig</b>');
    assert.equal(done.children[2].href, '/d/b');
    assert.equal(done.children[3].dataset.deleteUrl, '/x/b');

    renderRuns(list, [], LABELS, fakeDocument);
    assert.equal(list.children[0].textContent, 'Noch keine Backups.');
});

test('withDeleteUrls picks the export or upload address', () => {
    const runs = withDeleteUrls([{ id: 'a', type: 'export' }, { id: 'b', type: 'import' }], { export: '/e/__ID__', upload: '/u/__ID__' });

    assert.deepEqual(runs.map((run) => run.delete_url), ['/e/a', '/u/b']);
});

function listContainer(runs) {
    const container = fakeElement('ul');
    container.dataset = {
        labels: JSON.stringify(LABELS), runs: JSON.stringify(runs), runsUrl: '/backup/runs',
        deleteExportUrl: '/backup/exports/__ID__', deleteUploadUrl: '/backup/uploads/__ID__', pollSeconds: '2', csrf: 't',
    };

    return container;
}

test('the list polls while a run is working and stops afterwards', async () => {
    const container = listContainer([{ id: 'a', type: 'export', status: 'running', progress: 10 }]);
    const timers = [];
    const { impl, calls } = fakeFetch([{ status: 200, body: { data: [{ id: 'a', type: 'export', status: 'done' }] } }]);

    enableBackupRunList(container, { fetchImpl: impl, setTimer: (callback, ms) => timers.push([callback, ms]), doc: fakeDocument });

    assert.equal(timers.length, 1);
    assert.equal(timers[0][1], 2000);
    timers[0][0]();
    await flush();

    assert.equal(calls[0].url, '/backup/runs');
    assert.equal(timers.length, 1);
    assert.equal(container.children[0].children[0].textContent, 'Backup erstellen – fertig');
});

test('a failed refresh keeps the list', async () => {
    const container = listContainer([]);
    const { impl } = fakeFetch([{ status: 500, body: {} }]);
    const list = enableBackupRunList(container, { fetchImpl: impl, setTimer: () => {}, doc: fakeDocument });

    await list.refresh();

    assert.equal(container.children[0].textContent, 'Noch keine Backups.');
});

test('broken data attributes fall back to defaults', () => {
    const container = listContainer([]);
    container.dataset.runs = '{kaputt';
    container.dataset.pollSeconds = 'x';
    container.dataset.labels = '';
    const timers = [];

    enableBackupRunList(container, { fetchImpl: fakeFetch([]).impl, setTimer: (callback, ms) => timers.push(ms), doc: fakeDocument });

    assert.equal(container.children[0].textContent, '');
    assert.equal(timers.length, 0);
});

test('the delete button removes the run and refreshes', async () => {
    const container = listContainer([{ id: 'a', type: 'export', status: 'done' }]);
    const { impl, calls } = fakeFetch([{ status: 200, body: {} }, { status: 200, body: { data: [] } }]);
    enableBackupRunList(container, { fetchImpl: impl, setTimer: () => {}, doc: fakeDocument });

    await container.dispatch('click', { target: { dataset: {} } });
    assert.equal(calls.length, 0);

    await container.dispatch('click', { target: { dataset: { deleteUrl: '/backup/exports/a' } } });

    assert.equal(calls[0].method, 'DELETE');
    assert.equal(calls[0].url, '/backup/exports/a');
    assert.equal(calls[1].url, '/backup/runs');
});

function uploadForm({ file, mode = 'merge' } = {}) {
    const form = fakeElement('form');
    const progress = fakeElement('progress');
    progress.hidden = true;
    const status = fakeElement('p');
    const optional = fakeElement('fieldset');
    optional.hidden = true;
    let resets = 0;
    form.dataset = {
        uploadUrl: URLS.upload, chunkUrl: URLS.chunk, completeUrl: URLS.complete, csrf: 't',
        replaceQuestion: 'Wirklich ersetzen?', uploadingText: 'Lädt …', startedText: 'Gestartet.',
    };
    form.reset = () => {
        resets++;
    };
    form.querySelector = (selector) => ({
        'input[type="file"]': { files: file ? [file] : [] },
        'input[type="password"]': { name: 'backup_password', value: '' },
        '[data-backup-progress]': progress,
        '[data-backup-status]': status,
        'input[name="mode"]:checked': { value: mode },
    })[selector] ?? null;
    form.querySelectorAll = (selector) => (selector === '[data-backup-js-only]' ? [optional] : []);

    return { form, progress, status, optional, resets: () => resets };
}

test('the form uploads in chunks instead of posting the file', async () => {
    const parts = uploadForm({ file: fakeFile('abc') });
    const { impl, calls } = fakeFetch([
        { status: 201, body: { data: { id: 'r1', chunk_size: 8 } } },
        { status: 200, body: {} },
        { status: 202, body: { data: { id: 'r1', message: null } } },
    ]);
    let refreshed = 0;
    enableBackupUploadForm(parts.form, { refresh: async () => refreshed++ }, { fetchImpl: impl, confirmImpl: () => true, subtle: null });
    let prevented = false;

    assert.equal(parts.optional.hidden, false);
    await parts.form.dispatch('submit', { preventDefault: () => { prevented = true; } });

    assert.ok(prevented);
    assert.equal(calls.length, 3);
    assert.equal(parts.progress.hidden, false);
    assert.equal(parts.progress.value, 100);
    assert.equal(parts.status.textContent, 'Gestartet.');
    assert.equal(parts.resets(), 1);
    assert.equal(refreshed, 1);
});

test('the form shows the error and asks before replacing', async () => {
    const parts = uploadForm({ file: fakeFile('abc'), mode: 'replace' });
    const questions = [];
    const { impl, calls } = fakeFetch([{ status: 413, body: { message: 'Zu groß' } }]);
    let answer = false;
    enableBackupUploadForm(parts.form, null, { fetchImpl: impl, confirmImpl: (text) => questions.push(text) && answer });

    await parts.form.dispatch('submit', { preventDefault: () => {} });
    assert.equal(calls.length, 0);
    assert.deepEqual(questions, ['Wirklich ersetzen?']);

    answer = true;
    await parts.form.dispatch('submit', { preventDefault: () => {} });
    assert.equal(parts.status.textContent, 'Zu groß');
    assert.equal(parts.resets(), 0);
});

test('the form does nothing without a file', async () => {
    const parts = uploadForm();
    const { impl, calls } = fakeFetch([]);
    enableBackupUploadForm(parts.form, null, { fetchImpl: impl });

    await parts.form.dispatch('submit', { preventDefault: () => {} });

    assert.equal(calls.length, 0);
});

test('enableBackupRuns connects list and forms of a page', () => {
    const container = listContainer([]);
    const parts = uploadForm();
    const root = {
        querySelector: (selector) => (selector === '[data-backup-runs]' ? container : null),
        querySelectorAll: (selector) => (selector === 'form[data-backup-upload]' ? [parts.form] : []),
    };

    const list = enableBackupRuns(root, { fetchImpl: fakeFetch([]).impl, setTimer: () => {}, doc: fakeDocument });

    assert.equal(typeof list.refresh, 'function');
    assert.equal(parts.optional.hidden, false);
    assert.equal(enableBackupRuns({ querySelector: () => null, querySelectorAll: () => [] }), null);
    assert.equal(enableBackupRuns(undefined), null);
});
