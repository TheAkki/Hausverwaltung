<?php

namespace App\Services\PythonExport;

use DateTimeInterface;
use InvalidArgumentException;

/**
 * Schreibt PHP-Werte als Python-Literale (Konzept.md "## API" → Export als Datendatei).
 *
 * - null/bool/int/float wie in Python (None, True, 1, 2.5),
 * - Texte in einfachen Anführungszeichen; Steuerzeichen, Backslash und Anführungszeichen
 *   werden maskiert, damit kein Wert aus der Datenbank Python-Code einschleusen kann,
 * - Listen als [...], assoziative Arrays als {...}, PythonTuple als (...), PythonCode
 *   unverändert (Variablen wie "rs1"),
 * - lange Listen über mehrere Zeilen, je Eintrag eine.
 */
final class PythonLiteral
{
    /** Ab dieser Länge steht eine Liste über mehrere Zeilen. */
    public const LINE_LIMIT = 100;

    public const INDENT = '    ';

    private const DATE_LENGTH = 10;

    /** Zeichen, die in einem Python-Text maskiert werden (außer Steuerzeichen). */
    private const ESCAPES = ['\\' => '\\\\', "'" => "\\'", "\n" => '\\n', "\r" => '\\r', "\t" => '\\t'];

    public static function encode(mixed $value, int $depth = 0): string
    {
        return match (true) {
            $value === null => 'None',
            is_bool($value) => $value ? 'True' : 'False',
            is_int($value) => (string) $value,
            is_float($value) => self::float($value),
            is_string($value) => self::string($value),
            $value instanceof PythonCode => $value->code,
            $value instanceof PythonTuple => self::tuple($value->items, $depth),
            $value instanceof DateTimeInterface => self::string($value->format('Y-m-d')),
            is_array($value) => array_is_list($value) ? self::list($value, $depth) : self::dict($value, $depth),
            default => throw new InvalidArgumentException('Nicht als Python-Literal darstellbar: '.get_debug_type($value)),
        };
    }

    /**
     * Ein Datum als 'JJJJ-MM-TT' (Datenbankwerte tragen teils eine Uhrzeit).
     */
    public static function date(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, self::DATE_LENGTH);
    }

    /**
     * Ein Betrag aus der Datenbank ("478.40") als Zahl mit höchstens zwei Nachkommastellen.
     */
    public static function money(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : round((float) $value, 2);
    }

    public static function string(string $value): string
    {
        $escaped = strtr($value, self::ESCAPES);

        return "'".preg_replace_callback('/[\x00-\x1F\x7F]/', fn (array $match) => sprintf('\\x%02x', ord($match[0])), $escaped)."'";
    }

    private static function float(float $value): string
    {
        if (! is_finite($value)) {
            throw new InvalidArgumentException('Keine endliche Zahl.');
        }

        $text = var_export($value, true);

        return str_contains($text, '.') || str_contains($text, 'E') ? $text : $text.'.0';
    }

    /**
     * @param  list<mixed>  $items
     */
    private static function list(array $items, int $depth): string
    {
        return self::sequence('[', ']', $items, $depth);
    }

    /**
     * @param  list<mixed>  $items
     */
    private static function tuple(array $items, int $depth): string
    {
        // Ein Tupel mit einem Eintrag braucht in Python ein Komma: ('a',)
        if (count($items) === 1) {
            return '('.self::encode($items[0], $depth + 1).',)';
        }

        return self::sequence('(', ')', $items, $depth);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private static function dict(array $values, int $depth): string
    {
        $pairs = [];
        foreach ($values as $key => $value) {
            $pairs[] = self::string((string) $key).': '.self::encode($value, $depth + 1);
        }

        return '{'.implode(', ', $pairs).'}';
    }

    /**
     * @param  list<mixed>  $items
     */
    private static function sequence(string $open, string $close, array $items, int $depth): string
    {
        $encoded = array_map(fn (mixed $item) => self::encode($item, $depth + 1), $items);
        $inline = $open.implode(', ', $encoded).$close;

        if (strlen($inline) <= self::LINE_LIMIT || count($items) < 2) {
            return $inline;
        }

        $inner = str_repeat(self::INDENT, $depth + 1);
        $outer = str_repeat(self::INDENT, $depth);

        return $open."\n".implode('', array_map(fn (string $item) => $inner.$item.",\n", $encoded)).$outer.$close;
    }
}
