<?php

use App\Support\MoneyInput;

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
     * Wert für ein Betragsfeld im deutschen Format, immer MONEY_DECIMALS Nachkommastellen
     * ("1234.5" → "1.234,50"). Leer bleibt leer, damit optionale Felder nicht mit 0,00
     * vorbelegt werden; eine ungültige Eingabe (nach einem Validierungsfehler) bleibt, wie
     * sie getippt wurde. Eingelesen wird es von NormalizeMoneyInput (App\Support\MoneyInput).
     */
    function money_input(float|int|string|null $amount): string
    {
        return MoneyInput::format($amount);
    }
}

/** Nachkommastellen von Flächen (m²) in der Anzeige. */
if (! defined('AREA_DECIMALS')) {
    define('AREA_DECIMALS', 2);
}

if (! function_exists('area')) {
    /** Fläche für die Anzeige, deutsch formatiert ("1.234,50"). */
    function area(float|int|string|null $size): string
    {
        return number_format((float) $size, AREA_DECIMALS, ',', '.');
    }
}
