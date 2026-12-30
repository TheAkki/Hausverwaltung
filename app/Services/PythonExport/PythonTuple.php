<?php

namespace App\Services\PythonExport;

/**
 * Ein Python-Tupel, z. B. eine Kostenzeile ('2026-01-01', 'Heizkosten', 45.0, bi1).
 */
final class PythonTuple
{
    /**
     * @param  list<mixed>  $items
     */
    public function __construct(public readonly array $items) {}
}
