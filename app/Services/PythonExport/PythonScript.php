<?php

namespace App\Services\PythonExport;

/**
 * Der Rumpf der Funktion importieren(hv) – Zeile für Zeile, eingerückt.
 *
 *   $script->call('rs1', 'invoice_issuer', [$gruppe], ['name' => 'Stadtwerke'])
 *   → "    rs1 = hv.invoice_issuer(gp1, name='Stadtwerke')"
 *
 * Werte mit null entfallen bei den benannten Argumenten (die Bibliothek setzt dann ihren
 * Standard), außer sie stehen in $keepNull.
 */
final class PythonScript
{
    public const LIBRARY = 'hv';

    /** Einrückung im Rumpf von importieren(hv). */
    private const BODY_DEPTH = 1;

    /** Ein längerer Aufruf steht über mehrere Zeilen: je benanntes Argument eine. */
    public const CALL_LINE_LIMIT = 120;

    /** @var list<string> */
    private array $lines = [];

    public function section(string $title): void
    {
        if ($this->lines !== []) {
            $this->lines[] = '';
        }

        $this->comment($title);
    }

    public function comment(string $text): void
    {
        // Ein Kommentar endet am Zeilenende – Zeilenumbrüche aus Daten würden Code ergeben.
        $this->lines[] = $this->indent().'# '.preg_replace('/[\x00-\x1F\x7F]+/', ' ', $text);
    }

    /**
     * @param  list<mixed>  $args
     * @param  array<string, mixed>  $kwargs
     * @param  list<string>  $keepNull  benannte Argumente, die auch als None gesendet werden
     */
    public function call(?string $variable, string $function, array $args = [], array $kwargs = [], array $keepNull = []): void
    {
        $kwargs = array_filter($kwargs, fn (mixed $value, string $name) => $value !== null || in_array($name, $keepNull, true), ARRAY_FILTER_USE_BOTH);
        $head = $this->indent().($variable === null ? '' : $variable.' = ').self::LIBRARY.'.'.$function.'(';
        $inline = $head.implode(', ', $this->arguments($args, $kwargs, self::BODY_DEPTH)).')';

        if (strlen($inline) <= self::CALL_LINE_LIMIT && ! str_contains($inline, "\n")) {
            $this->lines[] = $inline;

            return;
        }

        $inner = str_repeat(PythonLiteral::INDENT, self::BODY_DEPTH + 1);
        $lines = [$head];
        $positional = $this->arguments($args, [], self::BODY_DEPTH + 1);

        if ($positional !== []) {
            $lines[] = $inner.implode(', ', $positional).',';
        }

        foreach ($this->arguments([], $kwargs, self::BODY_DEPTH + 1) as $argument) {
            $lines[] = $inner.$argument.',';
        }

        $lines[] = $this->indent().')';
        $this->lines[] = implode("\n", $lines);
    }

    /**
     * @param  list<mixed>  $args
     * @param  array<string, mixed>  $kwargs
     * @return list<string>
     */
    private function arguments(array $args, array $kwargs, int $depth): array
    {
        $parts = array_map(fn (mixed $value) => PythonLiteral::encode($value, $depth), $args);

        foreach ($kwargs as $name => $value) {
            $parts[] = $name.'='.PythonLiteral::encode($value, $depth);
        }

        return $parts;
    }

    /**
     * Der Rumpf ohne abschließende Leerzeile.
     */
    public function body(): string
    {
        return implode("\n", $this->lines);
    }

    public function isEmpty(): bool
    {
        return $this->lines === [];
    }

    private function indent(): string
    {
        return str_repeat(PythonLiteral::INDENT, self::BODY_DEPTH);
    }
}
