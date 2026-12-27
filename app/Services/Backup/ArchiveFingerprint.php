<?php

namespace App\Services\Backup;

/**
 * Fingerabdruck eines Backup-Archivs, um ein zweites Hinzufügen desselben Backups zu
 * erkennen (Konzept.md "#### Hintergrund-Läufe"): SHA-256 über die SHA-256-Prüfsummen
 * seiner Teile (eine je Zeile). So lässt er sich beim Upload in Teilen berechnen, ohne
 * das ganze Archiv noch einmal zu lesen, und für eine Datei auf dem Server (Artisan)
 * genauso – bei gleicher Teilgröße ergibt dasselbe Archiv denselben Abdruck.
 */
class ArchiveFingerprint
{
    public const ALGORITHM = 'sha256';

    /** Länge einer SHA-256-Prüfsumme in Hexadezimalziffern. */
    public const HASH_LENGTH = 64;

    private const SEPARATOR = "\n";

    /**
     * @param  list<string>  $chunkHashes  Prüfsummen der Teile in ihrer Reihenfolge
     */
    public function ofChunkHashes(array $chunkHashes): string
    {
        return hash(self::ALGORITHM, implode(self::SEPARATOR, $chunkHashes));
    }

    /**
     * Fingerabdruck einer Datei, gelesen in Teilen von $chunkBytes – ohne sie ganz in den
     * Arbeitsspeicher zu laden.
     */
    public function ofFile(string $path, int $chunkBytes): string
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            throw new \RuntimeException(__('Die Backup-Datei ist nicht lesbar.'));
        }

        $hashes = [];

        try {
            while (! feof($handle)) {
                $context = hash_init(self::ALGORITHM);

                if (hash_update_stream($context, $handle, $chunkBytes) === 0) {
                    break;
                }

                $hashes[] = hash_final($context);
            }
        } finally {
            fclose($handle);
        }

        return $this->ofChunkHashes($hashes);
    }

    public static function isHash(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[0-9a-f]{'.self::HASH_LENGTH.'}$/', $value) === 1;
    }
}
