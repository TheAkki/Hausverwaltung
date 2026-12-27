<?php

namespace App\Services\Backup;

use App\Models\BackupRun;
use Illuminate\Support\Facades\File;

/**
 * Das Arbeitsverzeichnis der Backups (config/backup.php "directory") – auf dem
 * Datenträger, nie im Arbeitsspeicher: Uploads, fertige Exporte und das Auspacken
 * eines Imports. Pfade eines Laufs stehen relativ zu diesem Verzeichnis in der Datenbank.
 */
class BackupStorage
{
    public const UPLOADS = 'uploads';

    public const EXPORTS = 'exports';

    public const WORK = 'work';

    private const ARCHIVE_EXTENSION = '.zip';

    /** Datei mit den Prüfsummen der Teile eines Uploads (eine Zeile je Teil). */
    private const HASHES_EXTENSION = '.sha256';

    private const BYTES_PER_MEGABYTE = 1024 * 1024;

    /** Rechte der Verzeichnisse: nur der Benutzer der Anwendung. */
    private const DIRECTORY_MODE = 0700;

    public function root(): string
    {
        return rtrim((string) config('backup.directory'), DIRECTORY_SEPARATOR);
    }

    /**
     * Absoluter Pfad zu einem relativen Pfad im Arbeitsverzeichnis; ".." darf ihn nicht
     * verlassen.
     *
     * @throws \InvalidArgumentException bei einem Pfad mit ".."
     */
    public function path(string $relative): string
    {
        if (in_array('..', preg_split('#[/\\\\]#', $relative) ?: [], true)) {
            throw new \InvalidArgumentException('Backup path must stay inside the backup directory.');
        }

        return $this->root().DIRECTORY_SEPARATOR.ltrim($relative, DIRECTORY_SEPARATOR);
    }

    public function uploadPath(BackupRun $run): string
    {
        return self::UPLOADS.DIRECTORY_SEPARATOR.$run->id.self::ARCHIVE_EXTENSION;
    }

    public function hashesPath(BackupRun $run): string
    {
        return self::UPLOADS.DIRECTORY_SEPARATOR.$run->id.self::HASHES_EXTENSION;
    }

    public function exportPath(BackupRun $run): string
    {
        return self::EXPORTS.DIRECTORY_SEPARATOR.$run->id.self::ARCHIVE_EXTENSION;
    }

    /** Verzeichnis zum Auspacken bzw. für Zwischendateien eines Laufs. */
    public function workPath(string $name): string
    {
        return self::WORK.DIRECTORY_SEPARATOR.$name;
    }

    /**
     * Legt das Verzeichnis eines relativen Pfads an (nur für den Benutzer der Anwendung)
     * und liefert den absoluten Pfad.
     */
    public function prepare(string $relative): string
    {
        $absolute = $this->path($relative);
        $this->ensureDirectory(dirname($absolute));

        return $absolute;
    }

    public function ensureDirectory(string $absolute): void
    {
        if (! is_dir($absolute) && ! @mkdir($absolute, self::DIRECTORY_MODE, true) && ! is_dir($absolute)) {
            throw new \RuntimeException(__('Das Arbeitsverzeichnis für Backups ist nicht beschreibbar.'));
        }
    }

    /**
     * Ein neues, leeres Arbeitsverzeichnis (absoluter Pfad).
     */
    public function makeWorkDirectory(string $name): string
    {
        $absolute = $this->path($this->workPath($name));
        $this->deleteDirectory($absolute);
        $this->ensureDirectory($absolute);

        return $absolute;
    }

    public function deleteDirectory(string $absolute): void
    {
        if (is_dir($absolute)) {
            File::deleteDirectory($absolute);
        }
    }

    public function delete(?string $relative): void
    {
        if ($relative !== null && $relative !== '' && is_file($this->path($relative))) {
            @unlink($this->path($relative));
        }
    }

    public function maxBytes(): int
    {
        return $this->bytes(config('backup.max_megabytes'));
    }

    public function maxDataBytes(): int
    {
        return $this->bytes(config('backup.max_data_megabytes'));
    }

    /** Megabytes aus der Konfiguration (auch Bruchteile) als Bytes, mindestens 1. */
    private function bytes(mixed $megabytes): int
    {
        return max(1, (int) round((float) $megabytes * self::BYTES_PER_MEGABYTE));
    }

    /** Größe eines Upload-Teils in Bytes, begrenzt auf die erlaubte Spanne (MB, auch Bruchteile). */
    public function chunkBytes(): int
    {
        $megabytes = min(
            max((float) config('backup.chunk_megabytes'), (float) config('backup.chunk_megabytes_min')),
            (float) config('backup.chunk_megabytes_max'),
        );

        return $this->bytes($megabytes);
    }

    /**
     * Freier Speicherplatz im Arbeitsverzeichnis (Bytes); null, wenn ihn das System
     * nicht nennt.
     */
    public function freeBytes(): ?int
    {
        $this->ensureDirectory($this->root());
        $free = @disk_free_space($this->root());

        return $free === false ? null : (int) $free;
    }

    /**
     * Wirft eine Ausnahme, wenn nach $bytes weniger als die Reserve frei bliebe.
     */
    public function assertSpaceFor(int $bytes): void
    {
        $free = $this->freeBytes();
        $reserve = max(0, (int) config('backup.disk_reserve_megabytes')) * self::BYTES_PER_MEGABYTE;

        if ($free !== null && $free - $bytes < $reserve) {
            throw new BackupRunException(__('Nicht genug Speicherplatz für das Backup: :needed MB nötig, :free MB frei.', [
                'needed' => $this->megabytes($bytes + $reserve),
                'free' => $this->megabytes($free),
            ]), BackupRunException::INSUFFICIENT_STORAGE);
        }
    }

    public function megabytes(int $bytes): int
    {
        return (int) ceil($bytes / self::BYTES_PER_MEGABYTE);
    }
}
