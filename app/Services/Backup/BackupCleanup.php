<?php

namespace App\Services\Backup;

use App\Models\BackupRun;

/**
 * Räumt Reste von Backup-Läufen auf (Konzept.md "#### Ressourcen"): abgelaufene Uploads,
 * Downloads nach ihrer Frist, Läufe, die länger als erlaubt laufen (der Worker wurde
 * beendet), alte Einträge der Liste und Dateien im Arbeitsverzeichnis, zu denen kein Lauf
 * mehr gehört. Läuft beim Start des Workers, vor jedem neuen Lauf und mit
 * "php artisan backup:cleanup".
 */
class BackupCleanup
{
    /** Zuschlag auf die Höchstlaufzeit, bevor ein Lauf als abgebrochen gilt. */
    private const GRACE_SECONDS = 600;

    /** Dateien ohne Lauf erst ab diesem Alter löschen (ein Lauf wird gerade angelegt). */
    private const ORPHAN_MIN_AGE_SECONDS = 3600;

    private const SECONDS_PER_HOUR = 3600;

    public function __construct(private readonly BackupStorage $storage) {}

    /**
     * @return array{uploads: int, downloads: int, stale: int, history: int, files: int}
     */
    public function run(): array
    {
        return [
            'uploads' => $this->expiredUploads(),
            'downloads' => $this->expiredDownloads(),
            'stale' => $this->staleRuns(),
            'history' => $this->oldHistory(),
            'files' => $this->orphanedFiles(),
        ];
    }

    /**
     * Entfernt einen Lauf samt seinen Dateien im Arbeitsverzeichnis.
     */
    public function discard(BackupRun $run): void
    {
        $this->deleteFiles($run);
        $run->delete();
    }

    /**
     * Die Dateien eines Laufs im Arbeitsverzeichnis (eine Datei auf dem Server, die
     * Artisan eingespielt hat, bleibt).
     */
    public function deleteFiles(BackupRun $run): void
    {
        if ($run->file_path !== null && ! str_starts_with($run->file_path, DIRECTORY_SEPARATOR)) {
            $this->storage->delete($run->file_path);
        }

        $this->storage->delete($this->storage->hashesPath($run));
        $this->storage->delete($this->storage->exportPath($run));
    }

    private function expiredUploads(): int
    {
        $runs = BackupRun::whereIn('status', BackupRun::UPLOAD_STATUSES)->where('expires_at', '<', now())->get();
        $runs->each(fn (BackupRun $run) => $this->discard($run));

        return $runs->count();
    }

    private function expiredDownloads(): int
    {
        $runs = BackupRun::where('type', BackupRun::TYPE_EXPORT)
            ->whereNotNull('file_path')
            ->where('expires_at', '<', now())
            ->get();

        foreach ($runs as $run) {
            $this->deleteFiles($run);
            $run->update(['file_path' => null]);
        }

        return $runs->count();
    }

    /**
     * Läufe, die länger als erlaubt laufen bzw. warten (kein Worker), gelten als
     * abgebrochen.
     */
    private function staleRuns(): int
    {
        $runningLimit = now()->subSeconds($this->maxRuntime() + self::GRACE_SECONDS);
        $queuedLimit = now()->subHours(max(1, (int) config('backup.upload_ttl_hours')));

        $runs = BackupRun::query()
            ->where(fn ($query) => $query
                ->where(fn ($q) => $q->where('status', BackupRun::STATUS_RUNNING)->where('started_at', '<', $runningLimit))
                ->orWhere(fn ($q) => $q->where('status', BackupRun::STATUS_QUEUED)->where('updated_at', '<', $queuedLimit)))
            ->get();

        foreach ($runs as $run) {
            $message = $run->status === BackupRun::STATUS_RUNNING
                ? __('Abgebrochen: Das Backup lief länger als erlaubt oder der Worker wurde beendet.')
                : __('Abgebrochen: Das Backup wurde nie gestartet – läuft der Queue-Worker (php artisan backup:work)?');
            $this->deleteFiles($run);
            $run->update(['status' => BackupRun::STATUS_FAILED, 'message' => $message, 'finished_at' => now(), 'file_path' => null]);
        }

        return $runs->count();
    }

    private function oldHistory(): int
    {
        $limit = now()->subDays(max(1, (int) config('backup.history_days')));
        $runs = BackupRun::whereIn('status', [BackupRun::STATUS_DONE, BackupRun::STATUS_FAILED])
            ->where('updated_at', '<', $limit)
            ->get();
        $runs->each(fn (BackupRun $run) => $this->discard($run));

        return $runs->count();
    }

    /**
     * Dateien und Arbeitsverzeichnisse, zu denen kein Lauf (mehr) gehört.
     */
    private function orphanedFiles(): int
    {
        $known = BackupRun::pluck('id')->flip();
        $limit = time() - self::ORPHAN_MIN_AGE_SECONDS;
        $workLimit = time() - $this->maxRuntime() - self::GRACE_SECONDS;
        $count = 0;

        foreach ([BackupStorage::UPLOADS, BackupStorage::EXPORTS] as $folder) {
            foreach (glob($this->storage->path($folder).DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                $id = strtok(basename($file), '.');

                if (is_file($file) && ! $known->has($id) && filemtime($file) < $limit) {
                    @unlink($file);
                    $count++;
                }
            }
        }

        foreach (glob($this->storage->path(BackupStorage::WORK).DIRECTORY_SEPARATOR.'*') ?: [] as $entry) {
            if (filemtime($entry) < $workLimit) {
                is_dir($entry) ? $this->storage->deleteDirectory($entry) : @unlink($entry);
                $count++;
            }
        }

        return $count;
    }

    private function maxRuntime(): int
    {
        return max(self::SECONDS_PER_HOUR, (int) config('backup.max_runtime_seconds'));
    }
}
