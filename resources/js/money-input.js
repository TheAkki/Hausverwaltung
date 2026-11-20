/**
 * Betragsfelder einheitlich mit zwei Nachkommastellen: Nach einer Eingabe (change) wird
 * z. B. "45.5" zu "45.50" und "100" zu "100.00". Leere oder ungültige Eingaben bleiben
 * unverändert, damit die Prüfung des Formulars sie meldet.
 * Aktiv für jedes <input data-money> – auch für später eingefügte Felder.
 */

export const MONEY_DECIMALS = 2;
export const SELECTOR = 'input[data-money]';

/** Formatiert einen Feldwert; null, wenn er sich nicht formatieren lässt. */
export function formatMoney(value) {
    const trimmed = String(value ?? '').trim();
    if (trimmed === '') {
        return null;
    }

    const number = Number(trimmed);

    return Number.isFinite(number) ? number.toFixed(MONEY_DECIMALS) : null;
}

/** Formatiert das Feld, falls es ein Betragsfeld ist. */
export function normalizeMoneyField(field) {
    if (!field || typeof field.matches !== 'function' || !field.matches(SELECTOR)) {
        return;
    }

    const formatted = formatMoney(field.value);
    if (formatted !== null && formatted !== field.value) {
        field.value = formatted;
    }
}

/** Ein Listener am Dokument erfasst alle Betragsfelder, auch die per JavaScript ergänzten. */
export function enableMoneyInputs(root = document) {
    root.addEventListener('change', (event) => normalizeMoneyField(event.target), true);
}
