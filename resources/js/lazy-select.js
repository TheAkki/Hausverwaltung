/**
 * Auswahllisten mit nachgeladenen Optionen: Eine Rechnung mit über hundert Kostenzeilen
 * brachte je Zeile dieselbe Kategorienliste mit – mehrere MB HTML, die schwache Geräte
 * lange parsen. Der Server rendert deshalb nur die gewählte Option (und einen
 * versteckten Platzhalter für die Breite); die vollständigen Listen stehen einmal als
 * JSON auf der Seite:
 *
 *   <script type="application/json" data-lazy-option-lists>{"kategorien": [{"value": 1, "label": "Wasser"}]}</script>
 *   <select data-lazy-options="kategorien" data-lazy-exclude="3">…</select>
 *
 * Beim ersten Anfassen (Zeiger, Touch, Fokus) oder beim Aufklappen des umgebenden
 * <details> werden die Optionen eingesetzt; die gewählte bleibt gewählt. Vorgerenderte
 * Optionen, die nicht in der Liste stehen (z. B. ein Termin ohne Kostenzeile), bleiben
 * vorn erhalten. Ohne Anfassen schickt das Formular den bisherigen Wert – also keine
 * Änderung. Bezeichnungen sind Benutzereingaben: Optionen entstehen per new Option(),
 * nie als HTML.
 */

export const SELECTOR = 'select[data-lazy-options]';
export const LISTS_SELECTOR = 'script[data-lazy-option-lists]';
export const PLACEHOLDER_ATTRIBUTE = 'data-lazy-placeholder';

/** Ereignisse, die eine Liste füllen – vor dem Aufklappen der Auswahl. */
export const TRIGGERS = ['pointerdown', 'mousedown', 'touchstart', 'focusin'];

const FILLED = 'lazyFilled';

/** Führt alle JSON-Listen der Seite zusammen; unlesbare werden übersprungen. */
export function readLists(root) {
    const lists = {};

    for (const element of root.querySelectorAll(LISTS_SELECTOR)) {
        try {
            const parsed = JSON.parse(element.textContent);
            if (parsed !== null && typeof parsed === 'object' && !Array.isArray(parsed)) {
                Object.assign(lists, parsed);
            }
        } catch {
            // Eine kaputte Liste lässt die Auswahl beim vorgerenderten Wert.
        }
    }

    return lists;
}

/**
 * Setzt die Optionen der Liste ein (einmal je Auswahl). Gibt zurück, ob gefüllt wurde.
 *
 * @param {(label: string, value: string) => object} createOption
 */
export function fillSelect(select, lists, createOption) {
    if (!select || select.dataset[FILLED] === '1') {
        return false;
    }

    const list = lists[select.dataset.lazyOptions];
    if (!Array.isArray(list)) {
        return false;
    }

    const current = select.value;
    const exclude = select.dataset.lazyExclude ?? null;
    const listed = new Set(list.map((item) => String(item.value)));

    for (const option of Array.from(select.options)) {
        if (listed.has(option.value) || option.hasAttribute(PLACEHOLDER_ATTRIBUTE)) {
            option.remove();
        }
    }

    for (const item of list) {
        const value = String(item.value);
        if (value !== exclude) {
            select.add(createOption(String(item.label), value));
        }
    }

    // Ohne vorgerenderte Auswahl (z. B. "Teilen") bleibt die erste Option gewählt.
    if (current !== '') {
        select.value = current;
    }
    select.dataset[FILLED] = '1';

    return true;
}

/** Ein Listener je Ereignis am Dokument – erfasst auch später eingefügte Auswahllisten. */
export function enableLazySelects(root = document, createOption = (label, value) => new Option(label, value)) {
    let lists = null;
    const listsOf = () => (lists ??= readLists(root));

    const fill = (select) => fillSelect(select, listsOf(), createOption);

    for (const type of TRIGGERS) {
        root.addEventListener(type, (event) => {
            const select = event.target?.closest?.(SELECTOR);
            if (select) {
                fill(select);
            }
        }, true);
    }

    // "toggle" steigt nicht auf, erreicht das Dokument aber in der Capture-Phase.
    root.addEventListener('toggle', (event) => {
        const details = event.target;
        if (details?.open && typeof details.querySelectorAll === 'function') {
            for (const select of details.querySelectorAll(SELECTOR)) {
                fill(select);
            }
        }
    }, true);
}
