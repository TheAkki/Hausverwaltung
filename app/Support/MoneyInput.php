<?php

namespace App\Support;

/**
 * Beträge in Eingabefeldern der Weboberfläche im deutschen Format ("1.234,56").
 *
 * - format(): Wert für ein Betragsfeld, immer mit MONEY_DECIMALS Nachkommastellen.
 * - parse(): liest eine Eingabe wie "1.234,56", "1234,5", "3.40", "-12" oder "12,00 €"
 *   und gibt sie als Zahl im Format "1234.56" zurück, das die Validierung ("numeric")
 *   und die Modelle verstehen. Was sich nicht eindeutig lesen lässt (z. B. "1,2,3" oder
 *   "abc"), bleibt unverändert, damit die Validierung es als Fehler meldet.
 *
 * Ohne Komma gilt ein Punkt vor genau drei Ziffern als Tausendertrennzeichen
 * ("1.500" = 1500, wie es auf einer deutschen Oberfläche gemeint ist); sonst ist der
 * Punkt das Dezimalzeichen ("3.40", "1234.5").
 *
 * Gegenstück im Browser: resources/js/money-input.js (gleiche Regeln).
 */
final class MoneyInput
{
    public const DECIMAL_SEPARATOR = ',';

    public const THOUSANDS_SEPARATOR = '.';

    public const CURRENCY_SYMBOL = '€';

    /** Zeichen, die beim Einlesen ignoriert werden: Währungszeichen und Leerzeichen. */
    private const IGNORED = '/[€\s\x{00A0}\x{202F}]+/u';

    /** Typografisches Minus ("−") wird wie "-" behandelt. */
    private const TYPOGRAPHIC_MINUS = "\u{2212}";

    /** Mit Dezimalkomma, Tausenderpunkte nur in korrekter Gruppierung: "1.234,5", "12,30", ",5". */
    private const WITH_COMMA = '/^(?:\d{1,3}(?:\.\d{3})+|\d*),\d+$/';

    /** Nur Tausenderpunkte: "1.500", "1.234.567". */
    private const GROUPED = '/^\d{1,3}(?:\.\d{3})+$/';

    /** Ganze Zahl oder Punkt als Dezimalzeichen: "12", "3.40", ".5". */
    private const PLAIN = '/^(?:\d+(?:\.\d+)?|\.\d+)$/';

    /** Obergrenze der Eingabelänge, damit kein Regex auf riesigen Eingaben läuft. */
    private const MAX_LENGTH = 64;

    public static function format(float|int|string|null $amount): string
    {
        if ($amount === null || trim((string) $amount) === '') {
            return '';
        }

        if (! is_numeric($amount)) {
            // Ungültige Eingabe nach einem Validierungsfehler: so zeigen, wie getippt.
            return (string) $amount;
        }

        return number_format((float) $amount, MONEY_DECIMALS, self::DECIMAL_SEPARATOR, self::THOUSANDS_SEPARATOR);
    }

    /**
     * Normalisiert eine Eingabe; andere Typen als Strings bleiben unverändert.
     */
    public static function parse(mixed $value): mixed
    {
        if (! is_string($value) || mb_strlen($value) > self::MAX_LENGTH) {
            return $value;
        }

        $compact = preg_replace(self::IGNORED, '', str_replace(self::TYPOGRAPHIC_MINUS, '-', $value));
        if ($compact === null || $compact === '') {
            return $value;
        }

        $sign = '';
        if ($compact[0] === '-' || $compact[0] === '+') {
            $sign = $compact[0] === '-' ? '-' : '';
            $compact = substr($compact, 1);
        }

        $number = self::normalizeUnsigned($compact);

        return $number === null ? $value : $sign.$number;
    }

    private static function normalizeUnsigned(string $digits): ?string
    {
        if (preg_match(self::WITH_COMMA, $digits)) {
            $number = str_replace([self::THOUSANDS_SEPARATOR, self::DECIMAL_SEPARATOR], ['', '.'], $digits);
        } elseif (preg_match(self::GROUPED, $digits)) {
            $number = str_replace(self::THOUSANDS_SEPARATOR, '', $digits);
        } elseif (preg_match(self::PLAIN, $digits)) {
            $number = $digits;
        } else {
            return null;
        }

        return str_starts_with($number, '.') ? '0'.$number : $number;
    }
}
