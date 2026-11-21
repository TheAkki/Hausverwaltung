<?php

namespace Database\Seeders\Concerns;

use App\Models\Lease;
use App\Models\Tenant;
use App\Services\AttachedDocuments;

/**
 * "Dateien" eines Mietvertrags oder Mieters (Konzept.md "## Testdaten"): Dokumente als
 * Liste lokaler Pfade, relativ zur Seed-Datei; ein einzelner Pfad ohne Liste gilt als
 * Liste mit einem Eintrag. Ein Dokument mit demselben Dateinamen bleibt bei einem
 * erneuten Lauf unverändert. Eine leere oder fehlerhafte Angabe bricht den Seed ab,
 * statt still übergangen zu werden.
 */
trait SeedsDocuments
{
    /** Schlüssel der Dokumentliste in den Seed-Daten. */
    private const DOCUMENTS_KEY = 'Dateien';

    /**
     * @param  string  $context  Bezeichnung des Eintrags in Fehlermeldungen, z. B. 'Mieter "Erika Muster"'
     */
    private function seedDocuments(Lease|Tenant $owner, mixed $files, string $context): void
    {
        if ($files === null) {
            return;
        }

        foreach ($this->documentPaths($files, $context) as $path) {
            try {
                app(AttachedDocuments::class)->attachPath($owner, $this->resolveLocalAssetPath($path));
            } catch (\RuntimeException|\InvalidArgumentException $exception) {
                throw new \RuntimeException("{$context}, ".self::DOCUMENTS_KEY.": {$exception->getMessage()}", previous: $exception);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function documentPaths(mixed $files, string $context): array
    {
        if (is_string($files)) {
            $files = [$files];
        }

        if (! is_array($files) || ! array_is_list($files)) {
            throw new \RuntimeException("{$context}: \"".self::DOCUMENTS_KEY.'" muss eine Liste von Pfaden sein.');
        }

        $paths = array_map(fn (mixed $path): string => is_string($path) ? trim($path) : '', $files);

        if ($paths === [] || in_array('', $paths, true)) {
            throw new \RuntimeException("{$context}: \"".self::DOCUMENTS_KEY.'" enthält einen leeren oder ungültigen Pfad.');
        }

        return $paths;
    }
}
