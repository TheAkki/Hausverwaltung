<?php

namespace App\Services\PythonExport;

/**
 * Ergebnis eines Exports: wie viele Gruppen und Dateien, und Hinweise auf Datensätze,
 * die nicht oder nur teilweise exportiert werden konnten.
 */
final class ExportResult
{
    /**
     * @param  list<string>  $warnings
     */
    public function __construct(
        public readonly int $groups,
        public readonly int $files,
        public readonly array $warnings,
    ) {}
}
