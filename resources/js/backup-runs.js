/**
 * Backups in der Weboberfläche (Profil, Abschnitt „Backup“; Konzept.md "### Große Backups
 * und Wiederherstellen"):
 *
 * - Liste der Backup-Läufe mit Stand, Fortschritt und Download; solange einer arbeitet,
 *   fragt sie den Stand regelmäßig ab.
 * - Import mit Upload in Teilen: Jeder Teil bleibt unter der Upload-Grenze des
 *   Webservers und trägt seine SHA-256-Prüfsumme; danach startet der Import auf dem
 *   Server im Hintergrund. Ein zweites Hinzufügen desselben Backups fragt nach.
 *
 *   <div data-backup-runs data-runs-url="…" data-labels='{…}' data-poll-seconds="3"
 *        data-runs='[…]'></div>
 *   <form data-backup-upload data-upload-url="…" data-chunk-url="…/__ID__/chunks/__INDEX__"
 *         data-complete-url="…/__ID__/complete" data-delete-url="…/__ID__" …>
 *
 * Ohne JavaScript schickt das Formular das ZIP wie bisher in einem Stück (kleine Backups).
 */

import { sha256 } from './sha256.js';

export const LIST_SELECTOR = '[data-backup-runs]';
export const FORM_SELECTOR = 'form[data-backup-upload]';

export const ID_PLACEHOLDER = '__ID__';
export const INDEX_PLACEHOLDER = '__INDEX__';

/** Läufe, die noch arbeiten – dann wird der Stand weiter abgefragt. */
export const WORKING_STATUSES = ['queued', 'running'];

export const MODE_MERGE = 'merge';
export const MODE_REPLACE = 'replace';

const REASON_DUPLICATE = 'duplicate';
const STATUS_CONFLICT = 409;
const MILLISECONDS_PER_SECOND = 1000;
const DEFAULT_POLL_SECONDS = 3;
const PERCENT = 100;

const JSON_HEADERS = { Accept: 'application/json' };

/**
 * Die Teile eines Uploads: Index, Anfang und Ende (exklusiv) je Teil.
 */
export function chunkRanges(size, chunkSize) {
    if (!(size > 0) || !(chunkSize > 0)) {
        return [];
    }

    const ranges = [];

    for (let start = 0, index = 0; start < size; start += chunkSize, index++) {
        ranges.push({ index, start, end: Math.min(start + chunkSize, size) });
    }

    return ranges;
}

/**
 * SHA-256 eines Teils als Hexadezimalziffern: mit crypto.subtle, wenn vorhanden (nur
 * HTTPS/localhost), sonst mit der eigenen Umsetzung.
 */
export async function sha256Hex(buffer, subtle = globalThis.crypto?.subtle) {
    if (subtle?.digest) {
        const digest = await subtle.digest('SHA-256', buffer);

        return [...new Uint8Array(digest)].map((byte) => byte.toString(16).padStart(2, '0')).join('');
    }

    return sha256(buffer);
}

export function fillUrl(template, id, index = '') {
    return String(template).replace(ID_PLACEHOLDER, encodeURIComponent(id)).replace(INDEX_PLACEHOLDER, String(index));
}

export function isWorking(run) {
    return WORKING_STATUSES.includes(run?.status);
}

/** Fehler einer Antwort der Anwendung: Meldung, HTTP-Status und Grund (z. B. duplicate). */
export class BackupRequestError extends Error {
    constructor(message, status, reason = null) {
        super(message);
        this.status = status;
        this.reason = reason;
    }
}

async function readJson(response) {
    try {
        return await response.json();
    } catch {
        return {};
    }
}

async function expectOk(response) {
    const body = await readJson(response);

    if (!response.ok) {
        throw new BackupRequestError(body.message || `HTTP ${response.status}`, response.status, body.reason ?? null);
    }

    return body;
}

/**
 * Lädt $file in Teilen hoch und schließt den Upload ab. Liefert den Lauf (JSON).
 *
 * options: urls {upload, chunk, complete}, csrf, mode, password, confirmDuplicate
 * (async (message) => bool, fragt beim zweiten Hinzufügen), onProgress(anteil),
 * fetchImpl, subtle.
 */
export async function uploadBackup(file, options) {
    const { urls, csrf, fetchImpl = globalThis.fetch, onProgress = () => {}, subtle } = options;
    const headers = { ...JSON_HEADERS, 'X-CSRF-TOKEN': csrf };

    const started = await expectOk(await fetchImpl(urls.upload, {
        method: 'POST',
        headers: { ...headers, 'Content-Type': 'application/json' },
        body: JSON.stringify({ size: file.size }),
    }));
    const run = started.data;

    for (const range of chunkRanges(file.size, run.chunk_size)) {
        const buffer = await file.slice(range.start, range.end).arrayBuffer();
        const hash = await sha256Hex(buffer, subtle);

        await expectOk(await fetchImpl(fillUrl(urls.chunk, run.id, range.index), {
            method: 'PUT',
            headers: { ...headers, 'Content-Type': 'application/octet-stream', 'X-Chunk-Sha256': hash },
            body: buffer,
        }));
        onProgress(range.end / file.size);
    }

    return completeUpload(run.id, options);
}

/**
 * Schließt einen vollständigen Upload ab; fragt beim zweiten Hinzufügen desselben
 * Backups nach und versucht es mit Bestätigung noch einmal.
 */
export async function completeUpload(id, options) {
    const { urls, csrf, mode = MODE_MERGE, password = '', passwordField, fetchImpl = globalThis.fetch, confirmDuplicate = async () => false } = options;

    const send = async (confirmed) => {
        const form = new FormData();
        form.append('mode', mode);
        form.append('confirm_duplicate', confirmed ? '1' : '0');

        if (password !== '' && passwordField) {
            form.append(passwordField, password);
        }

        return fetchImpl(fillUrl(urls.complete, id), { method: 'POST', headers: { ...JSON_HEADERS, 'X-CSRF-TOKEN': csrf }, body: form });
    };

    try {
        return (await expectOk(await send(false))).data;
    } catch (error) {
        if (error.status === STATUS_CONFLICT && error.reason === REASON_DUPLICATE && await confirmDuplicate(error.message)) {
            return (await expectOk(await send(true))).data;
        }

        throw error;
    }
}

function element(doc, tag, className, text) {
    const node = doc.createElement(tag);

    if (className) {
        node.className = className;
    }

    if (text !== undefined && text !== null) {
        node.textContent = text;
    }

    return node;
}

/** Kurze Beschreibung eines Laufs, z. B. „Gesamt-Backup erstellen – läuft (40 %)“. */
export function describeRun(run, labels) {
    const kind = run.type === 'export'
        ? (run.full ? labels.fullExport : labels.export)
        : (run.mode === MODE_REPLACE ? labels.replace : labels.import);
    const status = labels.status?.[run.status] ?? run.status;
    const progress = isWorking(run) ? ` (${run.progress} %)` : '';

    return `${kind} – ${status}${progress}`;
}

/**
 * Zeichnet die Liste der Läufe neu (ohne innerHTML: Meldungen sind Text).
 */
export function renderRuns(container, runs, labels, doc = globalThis.document) {
    const items = runs.map((run) => {
        const item = element(doc, 'li', 'py-2');
        item.dataset.runId = run.id;
        item.append(element(doc, 'p', 'text-sm text-gray-900', describeRun(run, labels)));

        if (isWorking(run)) {
            const bar = element(doc, 'progress', 'w-full');
            bar.max = PERCENT;
            bar.value = run.progress;
            item.append(bar);
        }

        if (run.message) {
            item.append(element(doc, 'p', 'text-xs text-gray-600', run.message));
        }

        if (run.download_url) {
            const link = element(doc, 'a', 'text-sm underline', labels.download);
            link.href = run.download_url;
            item.append(link);
        }

        if (!isWorking(run) && run.delete_url) {
            const button = element(doc, 'button', 'ml-3 text-sm underline', labels.remove);
            button.type = 'button';
            button.dataset.deleteUrl = run.delete_url;
            item.append(button);
        }

        return item;
    });

    if (items.length === 0) {
        items.push(element(doc, 'li', 'text-sm text-gray-600', labels.empty));
    }

    container.replaceChildren(...items);
}

function parse(value, fallback) {
    try {
        return value ? JSON.parse(value) : fallback;
    } catch {
        return fallback;
    }
}

/** Lösch-Adresse je Lauf (Export bzw. Upload) aus den Vorlagen des Containers. */
export function withDeleteUrls(runs, templates) {
    return runs.map((run) => ({
        ...run,
        delete_url: fillUrl(run.type === 'export' ? templates.export : templates.upload, run.id),
    }));
}

/**
 * Verbindet eine Liste: zeichnet sie, fragt den Stand ab, solange ein Lauf arbeitet, und
 * entfernt Läufe auf Knopfdruck. Liefert refresh() für das Upload-Formular.
 */
export function enableBackupRunList(container, deps = {}) {
    const { fetchImpl = globalThis.fetch, setTimer = globalThis.setTimeout, doc = globalThis.document } = deps;
    const labels = parse(container.dataset.labels, {});
    const templates = { export: container.dataset.deleteExportUrl, upload: container.dataset.deleteUploadUrl };
    const pollMs = (Number(container.dataset.pollSeconds) || DEFAULT_POLL_SECONDS) * MILLISECONDS_PER_SECOND;
    const csrf = container.dataset.csrf;
    let timer = null;

    const show = (runs) => {
        renderRuns(container, withDeleteUrls(runs, templates), labels, doc);

        if (runs.some(isWorking) && timer === null) {
            timer = setTimer(() => {
                timer = null;
                refresh();
            }, pollMs);
        }
    };

    const refresh = async () => {
        const response = await fetchImpl(container.dataset.runsUrl, { headers: JSON_HEADERS });

        if (response.ok) {
            show((await readJson(response)).data ?? []);
        }
    };

    container.addEventListener('click', async (event) => {
        const url = event.target?.dataset?.deleteUrl;

        if (!url) {
            return;
        }

        await fetchImpl(url, { method: 'DELETE', headers: { ...JSON_HEADERS, 'X-CSRF-TOKEN': csrf } });
        await refresh();
    });

    show(parse(container.dataset.runs, []));

    return { refresh };
}

/**
 * Verbindet das Upload-Formular: statt eines einzigen POST lädt es in Teilen hoch.
 */
export function enableBackupUploadForm(form, list, deps = {}) {
    const { confirmImpl = globalThis.confirm, fetchImpl = globalThis.fetch, subtle } = deps;
    const fileInput = form.querySelector('input[type="file"]');
    const passwordInput = form.querySelector('input[type="password"]');
    const progress = form.querySelector('[data-backup-progress]');
    const status = form.querySelector('[data-backup-status]');
    const urls = { upload: form.dataset.uploadUrl, chunk: form.dataset.chunkUrl, complete: form.dataset.completeUrl };

    // Ersetzen und Fortschritt gibt es nur mit JavaScript; ohne fügt das Formular hinzu.
    form.querySelectorAll('[data-backup-js-only]').forEach((node) => {
        node.hidden = false;
    });

    form.addEventListener('submit', async (event) => {
        event.preventDefault();
        const file = fileInput?.files?.[0];
        const mode = form.querySelector('input[name="mode"]:checked')?.value ?? MODE_MERGE;

        if (!file || (mode === MODE_REPLACE && !confirmImpl(form.dataset.replaceQuestion))) {
            return;
        }

        const showStatus = (text) => {
            if (status) {
                status.textContent = text;
            }
        };

        try {
            showStatus(form.dataset.uploadingText);

            if (progress) {
                progress.hidden = false;
                progress.value = 0;
            }

            const run = await uploadBackup(file, {
                urls,
                csrf: form.dataset.csrf,
                mode,
                password: passwordInput?.value ?? '',
                passwordField: passwordInput?.name,
                fetchImpl,
                subtle,
                onProgress: (share) => {
                    if (progress) {
                        progress.value = Math.round(share * PERCENT);
                    }
                },
                confirmDuplicate: async (message) => confirmImpl(message),
            });
            showStatus(run.message || form.dataset.startedText);
            form.reset();
        } catch (error) {
            showStatus(error.message);
        }

        await list?.refresh();
    });
}

/**
 * Alle Backup-Listen und -Formulare der Seite verbinden.
 */
export function enableBackupRuns(root = globalThis.document, deps = {}) {
    const container = root?.querySelector?.(LIST_SELECTOR);
    const list = container ? enableBackupRunList(container, deps) : null;

    root?.querySelectorAll?.(FORM_SELECTOR).forEach((form) => enableBackupUploadForm(form, list, deps));

    return list;
}
