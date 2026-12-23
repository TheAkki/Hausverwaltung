<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Sortierung einer Tabelle über die Spaltenköpfe ("?sort=amount&direction=desc"). Nur
 * Spalten aus der Liste der Seite sind erlaubt; eine unbekannte Spalte oder Richtung
 * – auch ein Array statt eines Textes – fällt still auf die Vorgabe zurück, statt einen
 * Fehler zu werfen oder ungeprüft in eine Abfrage zu gelangen.
 */
final class TableSort
{
    public const SORT_PARAM = 'sort';

    public const DIRECTION_PARAM = 'direction';

    /** Seitenparameter der Paginierung: ein Sortierwechsel beginnt wieder auf Seite 1. */
    public const PAGE_PARAM = 'page';

    public const ASC = 'asc';

    public const DESC = 'desc';

    public const DIRECTIONS = [self::ASC, self::DESC];

    /**
     * @param  list<string>  $columns
     */
    private function __construct(
        public readonly string $column,
        public readonly string $direction,
        private readonly array $columns,
    ) {}

    /**
     * @param  list<string>  $columns  erlaubte Spalten
     * @param  string  $defaultColumn  Spalte ohne (gültige) Angabe, muss in $columns stehen
     */
    public static function fromRequest(Request $request, array $columns, string $defaultColumn, string $defaultDirection = self::ASC): self
    {
        if (! in_array($defaultColumn, $columns, true) || ! in_array($defaultDirection, self::DIRECTIONS, true)) {
            throw new \InvalidArgumentException('Ungültige Vorgabe für die Tabellensortierung.');
        }

        $column = $request->query(self::SORT_PARAM);

        if (! is_string($column) || ! in_array($column, $columns, true)) {
            return new self($defaultColumn, $defaultDirection, $columns);
        }

        $direction = $request->query(self::DIRECTION_PARAM);

        return new self($column, is_string($direction) && in_array($direction, self::DIRECTIONS, true) ? $direction : self::ASC, $columns);
    }

    public function isAscending(): bool
    {
        return $this->direction === self::ASC;
    }

    public function isActive(string $column): bool
    {
        return $this->column === $column;
    }

    /** Richtung nach einem Klick auf die Spalte: die aktive wechselt, eine andere beginnt aufsteigend. */
    public function nextDirection(string $column): string
    {
        return $this->isActive($column) && $this->isAscending() ? self::DESC : self::ASC;
    }

    /**
     * Parameter für den Link im Spaltenkopf; die Seite fällt weg (null entfernt sie aus
     * der Adresse).
     *
     * @return array<string, string|null>
     */
    public function queryFor(string $column): array
    {
        if (! in_array($column, $this->columns, true)) {
            throw new \InvalidArgumentException("Spalte \"{$column}\" ist nicht sortierbar.");
        }

        return [self::SORT_PARAM => $column, self::DIRECTION_PARAM => $this->nextDirection($column), self::PAGE_PARAM => null];
    }

    /** Wert für aria-sort am Spaltenkopf. */
    public function ariaSort(string $column): string
    {
        if (! $this->isActive($column)) {
            return 'none';
        }

        return $this->isAscending() ? 'ascending' : 'descending';
    }

    /**
     * Sortiert Zeilen nach dem Schlüssel der aktiven Spalte; gleiche Schlüssel behalten
     * ihre bisherige Reihenfolge (usort ist seit PHP 8 stabil).
     *
     * @template T
     *
     * @param  list<T>  $rows
     * @param  array<string, callable(T): mixed>  $keys  Schlüssel je Spalte
     * @return list<T>
     */
    public function sortRows(array $rows, array $keys): array
    {
        $key = $keys[$this->column] ?? throw new \InvalidArgumentException("Kein Sortierschlüssel für \"{$this->column}\".");
        $factor = $this->isAscending() ? 1 : -1;

        usort($rows, fn ($a, $b) => $factor * ($key($a) <=> $key($b)));

        return $rows;
    }
}
