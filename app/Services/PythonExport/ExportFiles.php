<?php

namespace App\Services\PythonExport;

use App\Support\FileStorage;

/**
 * Die Dateien des Exports: Belege, Dokumente und Vorlagenbilder, je unter ihrem
 * Originalnamen in einem Ordner neben der Datendatei (wie "belege/" bei meine_daten).
 *
 * Der Dateiname zählt beim Import (ein Dokument mit gleichem Namen gilt als vorhanden),
 * deshalb bleibt er erhalten: Eine zweite, andere Datei mit demselben Namen kommt in
 * einen nummerierten Unterordner ("belege/2/scan.pdf"), dieselbe Datei wird nur einmal
 * abgelegt. Namen werden auf einen sicheren Dateinamen gekürzt – kein Pfad, keine
 * Steuerzeichen –, damit ein Eintrag beim Entpacken nicht außerhalb landet.
 */
final class ExportFiles
{
    public const RECEIPTS = 'belege';

    public const DOCUMENTS = 'dokumente';

    public const TEMPLATE_FILES = 'dateien';

    /** Name einer Datei, deren Originalname leer oder unbrauchbar ist. */
    private const FALLBACK_NAME = 'datei';

    /** Höchstlänge eines Dateinamens in Bytes (übliche Dateisysteme). */
    private const MAX_NAME_BYTES = 200;

    private const HASH = 'sha256';

    /** Erster Unterordner für einen weiteren gleichnamigen Eintrag. */
    private const FIRST_DUPLICATE = 2;

    /** @var array<string, string> Pfad im Archiv => absoluter Pfad */
    private array $entries = [];

    /** @var array<string, array<string, string>> Ordner/Name => [Hash => Pfad im Archiv] */
    private array $byName = [];

    /** @var list<string> Speicherpfade, deren Datei fehlt */
    private array $missing = [];

    /**
     * Legt eine gespeicherte Datei ab und liefert ihren Pfad relativ zur Datendatei –
     * null, wenn sie im Speicher fehlt.
     */
    public function add(string $folder, ?string $storagePath, ?string $originalName): ?string
    {
        if ($storagePath === null || $storagePath === '') {
            return null;
        }

        $absolute = FileStorage::disk()->path($storagePath);

        if (! is_file($absolute) || ! is_readable($absolute)) {
            $this->missing[] = $storagePath;

            return null;
        }

        $name = self::safeName($originalName ?? '', $storagePath);
        $hash = (string) hash_file(self::HASH, $absolute);
        $slot = $folder.'/'.$name;
        $known = $this->byName[$slot] ?? [];

        if (isset($known[$hash])) {
            return $known[$hash];
        }

        $entry = $known === [] ? $slot : $folder.'/'.(count($known) + self::FIRST_DUPLICATE - 1).'/'.$name;
        $this->byName[$slot][$hash] = $entry;
        $this->entries[$entry] = $absolute;

        return $entry;
    }

    /**
     * @return array<string, string> Pfad im Archiv => absoluter Pfad
     */
    public function entries(): array
    {
        return $this->entries;
    }

    /**
     * @return list<string>
     */
    public function missing(): array
    {
        return $this->missing;
    }

    /**
     * Ein sicherer Dateiname: nur der letzte Teil eines Pfads, ohne Steuerzeichen und
     * ohne "." oder ".."; fehlt er, der Name im Speicher.
     */
    public static function safeName(string $originalName, string $storagePath = ''): string
    {
        foreach ([$originalName, basename($storagePath)] as $candidate) {
            $name = self::cleaned($candidate);

            if ($name !== '') {
                return $name;
            }
        }

        return self::FALLBACK_NAME;
    }

    private static function cleaned(string $name): string
    {
        $base = str_replace('\\', '/', $name);
        $base = substr($base, (int) strrpos('/'.$base, '/'));
        $base = trim((string) preg_replace('/[\x00-\x1F\x7F]/u', '', $base));

        if ($base === '.' || $base === '..' || ! mb_check_encoding($base, 'UTF-8')) {
            return '';
        }

        return mb_strcut($base, 0, self::MAX_NAME_BYTES, 'UTF-8');
    }
}
