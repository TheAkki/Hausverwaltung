<?php

// KI-generiert

namespace Tests\Concerns;

use App\Services\Backup\BackupArchive;
use ZipArchive;

/**
 * Liest die Daten eines Backup-Archivs für Tests wie bis Version 8: backup.json mit den
 * Verwaltungsgruppen eingebettet ("management_groups") statt in eigenen Einträgen. Wer
 * die Daten verändert und als backup.json zurückschreibt, erhält ein Archiv im älteren,
 * weiterhin importierbaren Aufbau (die Einträge unter data/ werden dann nicht gelesen).
 */
final class BackupJson
{
    /**
     * @return array<string, mixed>
     */
    public static function decode(ZipArchive $zip): array
    {
        $data = json_decode((string) $zip->getFromName(BackupArchive::DATA_ENTRY), true);

        if (! is_array($data)) {
            return [];
        }

        foreach ($data['groups'] ?? [] as $index => $group) {
            if (! array_key_exists('management_group_entries', $group)) {
                continue;
            }

            $data['groups'][$index]['management_groups'] = array_map(
                fn (string $entry) => json_decode((string) $zip->getFromName($entry), true),
                $group['management_group_entries'],
            );
            unset($data['groups'][$index]['management_group_entries']);
        }

        return $data;
    }

    /**
     * Die eingebetteten Daten als JSON-Text, formatiert wie im Archiv.
     */
    public static function text(ZipArchive $zip): string
    {
        return (string) json_encode(self::decode($zip), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
