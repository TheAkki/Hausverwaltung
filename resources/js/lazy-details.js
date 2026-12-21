/**
 * Aufklappbare Blöcke mit nachgeladenem Inhalt: Die Statistik der
 * Betriebskostenabrechnung rechnet je Abrechnungszeitraum die ganze Abrechnung. Vorab für
 * jeden Zeitraum gerechnet, würde die Seite auf schwachen Geräten lange laden; der Server
 * liefert den Block deshalb erst beim ersten Aufklappen:
 *
 *   <details data-lazy-url="/…/statistics" data-lazy-error="Fehler">
 *       <summary>Statistik</summary>
 *       <div data-lazy-target>Wird geladen …</div>
 *   </details>
 *
 * Der Inhalt kommt vom eigenen Server (gleiche Herkunft, Blade-escaped) und wird nur
 * einmal geladen. Schlägt das Laden fehl, steht der Fehlertext im Block (als Text, nie
 * als HTML), und beim nächsten Aufklappen wird es erneut versucht.
 */

export const SELECTOR = 'details[data-lazy-url]';
export const TARGET_SELECTOR = '[data-lazy-target]';

const STATE = 'lazyState';
const LOADING = 'loading';
const LOADED = 'loaded';
const FALLBACK_ERROR = 'Error';

/**
 * Lädt den Inhalt eines Blocks (einmal). Gibt zurück, ob Inhalt eingesetzt wurde.
 *
 * @param {(url: string, init: object) => Promise<{ok: boolean, text: () => Promise<string>}>} fetchImpl
 */
export async function loadDetails(details, fetchImpl) {
    const state = details?.dataset?.[STATE];
    const target = details?.querySelector(TARGET_SELECTOR);

    if (!details || !target || state === LOADING || state === LOADED || !details.dataset.lazyUrl) {
        return false;
    }

    details.dataset[STATE] = LOADING;

    try {
        const response = await fetchImpl(details.dataset.lazyUrl, {
            credentials: 'same-origin',
            headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
        });

        if (!response.ok) {
            throw new Error(String(response.status));
        }

        target.innerHTML = await response.text();
        details.dataset[STATE] = LOADED;

        return true;
    } catch {
        target.textContent = details.dataset.lazyError || FALLBACK_ERROR;
        delete details.dataset[STATE];

        return false;
    }
}

/**
 * Lädt beim Aufklappen nach. "toggle" steigt nicht auf; ein Listener in der Capture-Phase
 * fängt es trotzdem für alle Blöcke der Seite, auch später eingefügte.
 */
export function enableLazyDetails(root = document, fetchImpl = (url, init) => window.fetch(url, init)) {
    root.addEventListener('toggle', (event) => {
        const details = event.target;

        if (details?.open && typeof details.matches === 'function' && details.matches(SELECTOR)) {
            loadDetails(details, fetchImpl);
        }
    }, true);
}
