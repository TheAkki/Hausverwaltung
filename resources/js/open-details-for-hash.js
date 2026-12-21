/**
 * Zugeklappte Blöcke beim Rücksprung öffnen: Formulare kehren nach dem Absenden zu ihrem
 * Abschnitt zurück (Anker in der URL, Middleware KeepPageSection). Liegt dieser Abschnitt
 * in einem zugeklappten <details> – oder ist er selbst eines, wie die Umbuchungen der
 * Verwaltungsgruppe –, bliebe nach dem Speichern nur die Überschrift sichtbar. Dieses
 * Modul klappt das Ziel des Ankers und alle umschließenden <details> auf, beim Laden der
 * Seite und bei jedem späteren Ankerwechsel.
 */

const DETAILS_TAG = 'DETAILS';
const HASH_PREFIX = '#';

/**
 * Öffnet das Element selbst (falls <details>) und alle umschließenden <details>.
 * Gibt die Anzahl der aufgeklappten Blöcke zurück.
 */
export function openDetailsFor(element) {
    let opened = 0;

    for (let node = element; node; node = node.parentElement) {
        if (node.tagName === DETAILS_TAG && !node.open) {
            node.open = true;
            opened += 1;
        }
    }

    return opened;
}

/**
 * Liest die id aus einem Anker ("#abschnitt"). Leere oder fehlerhaft kodierte Anker
 * ergeben null.
 */
export function idFromHash(hash) {
    if (typeof hash !== 'string' || !hash.startsWith(HASH_PREFIX) || hash.length === HASH_PREFIX.length) {
        return null;
    }

    try {
        return decodeURIComponent(hash.slice(HASH_PREFIX.length));
    } catch {
        return null;
    }
}

/** Öffnet die Blöcke um das Ziel des Ankers. Gibt die Anzahl der aufgeklappten Blöcke zurück. */
export function openDetailsForHash(doc, hash) {
    const id = idFromHash(hash);
    const target = id === null ? null : doc.getElementById(id);

    return target ? openDetailsFor(target) : 0;
}

export function enableOpenDetailsForHash(win = window) {
    const run = () => openDetailsForHash(win.document, win.location.hash);

    win.addEventListener('hashchange', run);
    run();
}
