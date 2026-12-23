<?php

namespace App\Services\DataReset;

/**
 * Was ein Daten-Reset löscht bzw. löschen würde (DataReset::plan() und reset()):
 * Zeilen je geleerter Tabelle, gemeinsame Gruppen und Mitgliedschaften fremder
 * Benutzer in persönlichen Gruppen.
 */
final readonly class DataResetSummary
{
    /**
     * @param  array<string, int>  $rows  Zeilen je Tabelle, in Löschreihenfolge
     */
    public function __construct(
        public array $rows,
        public int $groups,
        public int $memberships,
    ) {}

    /** Gelöschte Zeilen der Fachtabellen zusammen. */
    public function totalRows(): int
    {
        return array_sum($this->rows);
    }

    /** Ob überhaupt etwas gelöscht wird. */
    public function isEmpty(): bool
    {
        return $this->totalRows() === 0 && $this->groups === 0 && $this->memberships === 0;
    }

    /**
     * Nur die Tabellen, in denen etwas steht.
     *
     * @return array<string, int>
     */
    public function nonEmptyRows(): array
    {
        return array_filter($this->rows, fn (int $count) => $count > 0);
    }
}
