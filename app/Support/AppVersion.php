<?php

namespace App\Support;

/**
 * Softwareversion (Konzept.md "## API": "Software Version auslesen") aus der Datei
 * VERSION im Projektverzeichnis, von Hand je Release gepflegt. Fehlt die Datei oder
 * ist ihr Inhalt keine Versionsnummer, gilt die Version als unbekannt (null).
 */
class AppVersion
{
    public const FILE = 'VERSION';

    /** Semantic Versioning, optional mit Vorab-/Build-Kennung, z. B. 1.2.0-rc.1. */
    private const PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/';

    /** Mehr liest die Prüfung nicht – eine Versionsnummer ist kurz. */
    private const MAX_LENGTH = 64;

    public static function current(?string $path = null): ?string
    {
        $path ??= base_path(self::FILE);

        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        $version = trim((string) file_get_contents($path, length: self::MAX_LENGTH + 1));

        return strlen($version) <= self::MAX_LENGTH && preg_match(self::PATTERN, $version) === 1 ? $version : null;
    }
}
