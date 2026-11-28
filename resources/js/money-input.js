/**
 * Betragsfelder im deutschen Format mit zwei Nachkommastellen: Nach einer Eingabe
 * (change) wird z. B. "45,5" zu "45,50", "1234" zu "1.234,00" und "3.40" zu "3,40".
 * Leere oder nicht lesbare Eingaben bleiben unverändert, damit die Prüfung des
 * Formulars sie meldet. Aktiv für jedes <input data-money> – auch für später
 * eingefügte Felder.
 *
 * Gleiche Regeln wie auf dem Server (App\Support\MoneyInput): Mit Komma ist das Komma
 * das Dezimalzeichen und Punkte trennen Tausender ("1.234,5"); ohne Komma gilt ein
 * Punkt vor genau drei Ziffern als Tausendertrennzeichen ("1.500" = 1500), sonst als
 * Dezimalzeichen ("3.40").
 */

export const MONEY_DECIMALS = 2;
export const SELECTOR = 'input[data-money]';
export const DECIMAL_SEPARATOR = ',';
export const THOUSANDS_SEPARATOR = '.';

/** Obergrenze der Eingabelänge (wie auf dem Server). */
const MAX_LENGTH = 64;
const IGNORED = /[€\s  ]+/g;
const TYPOGRAPHIC_MINUS = /−/g;
const WITH_COMMA = /^(?:\d{1,3}(?:\.\d{3})+|\d*),\d+$/;
const GROUPED = /^\d{1,3}(?:\.\d{3})+$/;
const PLAIN = /^(?:\d+(?:\.\d+)?|\.\d+)$/;
const GROUP_DIGITS = /\B(?=(\d{3})+(?!\d))/g;

/** Liest eine Eingabe als Zahl; null, wenn sie leer oder nicht eindeutig lesbar ist. */
export function parseMoney(value) {
    const text = String(value ?? '');
    if (text.length > MAX_LENGTH) {
        return null;
    }

    let compact = text.replace(TYPOGRAPHIC_MINUS, '-').replace(IGNORED, '');
    let sign = 1;
    if (compact.startsWith('-') || compact.startsWith('+')) {
        sign = compact.startsWith('-') ? -1 : 1;
        compact = compact.slice(1);
    }

    let normalized;
    if (WITH_COMMA.test(compact)) {
        normalized = compact.split(THOUSANDS_SEPARATOR).join('').replace(DECIMAL_SEPARATOR, '.');
    } else if (GROUPED.test(compact)) {
        normalized = compact.split(THOUSANDS_SEPARATOR).join('');
    } else if (PLAIN.test(compact)) {
        normalized = compact;
    } else {
        return null;
    }

    return sign * Number(normalized);
}

/** Formatiert einen Feldwert deutsch ("1.234,50"); null, wenn er sich nicht lesen lässt. */
export function formatMoney(value) {
    const number = parseMoney(value);
    if (number === null || !Number.isFinite(number)) {
        return null;
    }

    const [whole, fraction] = Math.abs(number).toFixed(MONEY_DECIMALS).split('.');
    const negative = number < 0 && Number(whole + '.' + fraction) !== 0;

    return (negative ? '-' : '') + whole.replace(GROUP_DIGITS, THOUSANDS_SEPARATOR) + DECIMAL_SEPARATOR + fraction;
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
