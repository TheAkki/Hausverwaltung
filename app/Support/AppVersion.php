<?php

namespace App\Support;

use Carbon\CarbonImmutable;

/**
 * Softwareversion (Konzept.md "## API": "Software Version auslesen") aus der Datei
 * VERSION im Projektverzeichnis. Im Docker-Image schreibt der Build sie (ARG
 * APP_VERSION, berechnet von .github/scripts/image-version.sh), sonst gilt die Datei
 * des Repositorys. Fehlt die Datei oder ist ihr Inhalt keine Versionsnummer, gilt die
 * Version als unbekannt (null).
 *
 * Kennungen des Builds: 1.2.3+20261223T1030Z (Tag + Bauzeitpunkt in UTC) bzw.
 * 0.0.0-ga1b2c3d+20261223T1030Z (Stand ohne Tag: Commit-ID + Bauzeitpunkt).
 */
class AppVersion
{
    public const FILE = 'VERSION';

    /** Semantic Versioning, optional mit Vorab-/Build-Kennung, z. B. 1.2.0-rc.1. */
    private const PATTERN = '/^\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?(?:\+[0-9A-Za-z.-]+)?$/';

    /** Mehr liest die Prüfung nicht – eine Versionsnummer ist kurz. */
    private const MAX_LENGTH = 64;

    /** Bauzeitpunkt als Build-Kennung, wie ihn image-version.sh (TIMESTAMP_FORMAT) schreibt. */
    private const BUILD_TIME_PATTERN = '/\+(\d{8}T\d{4}Z)$/';

    private const BUILD_TIME_FORMAT = 'Ymd\THi\Z';

    /** "!" setzt beim Einlesen alle nicht angegebenen Felder (Sekunden) auf null. */
    private const RESET_UNSPECIFIED = '!';

    /** Commit-ID eines Stands ohne Tag; "g" wie bei "git describe" (image-version.sh, COMMIT_PREFIX). */
    private const COMMIT_PATTERN = '/^\d+\.\d+\.\d+-g([0-9a-f]{7,40})(?:\+|$)/';

    private const BUILD_SEPARATOR = '+';

    public static function current(?string $path = null): ?string
    {
        $path ??= base_path(self::FILE);

        if (! is_file($path) || ! is_readable($path)) {
            return null;
        }

        return self::normalize(file_get_contents($path, length: self::MAX_LENGTH + 1));
    }

    /**
     * Gültige Versionsnummer ohne umgebende Leerzeichen, sonst null – auch für Werte von
     * außen, etwa "app_version" eines importierten Backups.
     */
    public static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $version = trim($value);

        return strlen($version) <= self::MAX_LENGTH && preg_match(self::PATTERN, $version) === 1 ? $version : null;
    }

    /** Bauzeitpunkt (UTC) aus der Build-Kennung, null ohne bzw. bei ungültiger Angabe. */
    public static function buildTime(?string $version): ?CarbonImmutable
    {
        if ($version === null || preg_match(self::BUILD_TIME_PATTERN, $version, $match) !== 1) {
            return null;
        }

        $time = CarbonImmutable::createFromFormat(self::RESET_UNSPECIFIED.self::BUILD_TIME_FORMAT, $match[1], 'UTC');

        // createFromFormat() rechnet z. B. den 13. Monat stillschweigend um.
        return $time !== null && $time->format(self::BUILD_TIME_FORMAT) === $match[1] ? $time : null;
    }

    /** Commit-ID eines Stands ohne Tag (0.0.0-ga1b2c3d…), sonst null. */
    public static function commit(?string $version): ?string
    {
        return $version !== null && preg_match(self::COMMIT_PATTERN, $version, $match) === 1 ? $match[1] : null;
    }

    /**
     * Ist $version neuer als $than? Die Build-Kennung zählt nach Semantic Versioning
     * nicht. Unbekannte Versionen und Stände ohne Tag (deren 0.0.0 sagt nichts über
     * das Alter) sind nicht vergleichbar: dann false.
     */
    public static function isNewer(?string $version, ?string $than): bool
    {
        if ($version === null || $than === null || self::commit($version) !== null || self::commit($than) !== null) {
            return false;
        }

        return version_compare(self::withoutBuild($version), self::withoutBuild($than), '>');
    }

    /** Produktname mit Version, z. B. "Hausverwaltung 1.2.3+20261223T1030Z". */
    public static function label(?string $version): string
    {
        return trim(config('about.product').' '.($version ?? ''));
    }

    /** Version ohne Build-Kennung, z. B. 1.2.3 statt 1.2.3+20261223T1030Z. */
    public static function withoutBuild(string $version): string
    {
        return explode(self::BUILD_SEPARATOR, $version, 2)[0];
    }
}
