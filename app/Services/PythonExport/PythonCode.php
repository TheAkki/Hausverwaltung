<?php

namespace App\Services\PythonExport;

/**
 * Ein Stück Python-Code, das unverändert in die Datendatei kommt – z. B. der Name einer
 * Variablen ("rs1"). Nur der Exporter selbst erzeugt solche Werte, nie Daten aus der
 * Datenbank.
 */
final class PythonCode
{
    public function __construct(public readonly string $code) {}
}
