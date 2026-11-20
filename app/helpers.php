<?php

/** Nachkommastellen von Geldbeträgen in Anzeige und Eingabefeldern. */
if (! defined('MONEY_DECIMALS')) {
    define('MONEY_DECIMALS', 2);
}

if (! function_exists('euro')) {
    function euro(float|int|string|null $amount, int $decimals = MONEY_DECIMALS): string
    {
        return number_format((float) $amount, $decimals, ',', '.');
    }
}

if (! function_exists('money_input')) {
    /**
     * Wert für ein Betragsfeld (<input type="number">): Punkt als Dezimalzeichen, immer
     * MONEY_DECIMALS Nachkommastellen, ohne Tausendertrennzeichen ("45.5" → "45.50").
     * Leer bleibt leer, damit optionale Felder nicht mit 0.00 vorbelegt werden.
     */
    function money_input(float|int|string|null $amount): string
    {
        if ($amount === null || trim((string) $amount) === '') {
            return '';
        }

        return number_format((float) $amount, MONEY_DECIMALS, '.', '');
    }
}
