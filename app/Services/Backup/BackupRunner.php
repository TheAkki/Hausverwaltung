<?php

namespace App\Services\Backup;

use App\Models\BackupRun;
use App\Services\BackupService;
use Illuminate\Support\Facades\Log;

/**
 * Führt einen Backup-Lauf aus (Queue-Job RunBackup, ohne Queue sofort, oder Artisan):
 * Status, Fortschritt und Ergebnis stehen danach am Lauf. Ein Fehler beendet den Lauf mit
 * einer Meldung und wird nie weitergeworfen – so landet der Job nie mit seinem
 * (verschlüsselten) Passwort unter den fehlgeschlagenen Jobs.
 *
 * Der Fortschritt wird nur außerhalb einer Transaktion geschrieben: beim Auspacken eines
 * Imports und beim Schreiben eines Exports, und nur in ganzen Prozent.
 */
class BackupRunner
{
    /** Anteil des Auspackens am Fortschritt eines Imports; der Rest ist die Datenbank. */
    private const IMPORT_STAGING_SHARE = 90;

    /** Anteil des Datensammelns am Fortschritt eines Exports (vor dem Archiv). */
    private const EXPORT_DATA_SHARE = 10;

    public function __construct(
        private readonly BackupService $backupService,
        private readonly BackupStorage $storage,
        private readonly BackupCleanup $cleanup,
    ) {}

    /**
     * Führt den Lauf aus, wenn er noch wartet (ein zweiter Aufruf tut nichts). Liefert den
     * Lauf in seinem neuen Zustand.
     */
    public function run(BackupRun $run, ?string $password): BackupRun
    {
        $claimed = BackupRun::whereKey($run->id)
            ->where('status', BackupRun::STATUS_QUEUED)
            ->update(['status' => BackupRun::STATUS_RUNNING, 'started_at' => now(), 'progress' => 0, 'message' => null]);

        $run->refresh();

        if ($claimed === 0) {
            return $run;
        }

        try {
            $run->isExport() ? $this->export($run, $password) : $this->import($run, $password);
        } catch (\Throwable $exception) {
            $this->fail($run, $exception);
        }

        return $run->refresh();
    }

    /**
     * Ein Lauf, den der Worker abgebrochen hat (Zeitlimit), gilt als fehlgeschlagen.
     */
    public function abandon(string $runId, ?\Throwable $exception): void
    {
        $run = BackupRun::find($runId);

        if ($exception !== null) {
            Log::warning('Backup-Lauf vom Worker abgebrochen', ['run' => $runId, 'exception' => $exception]);
        }

        if ($run !== null && $run->isWorking()) {
            $this->fail($run, new \RuntimeException(__('Abgebrochen: Das Backup lief länger als erlaubt oder der Worker wurde beendet.')));
        }
    }

    private function export(BackupRun $run, ?string $password): void
    {
        $target = $this->storage->prepare($this->storage->exportPath($run));
        $progress = $this->progress($run, self::EXPORT_DATA_SHARE, BackupRun::PROGRESS_COMPLETE);
        $this->setProgress($run, self::EXPORT_DATA_SHARE);

        $run->is_full
            ? $this->backupService->exportFull($run->user, $password, $target, $progress)
            : $this->backupService->export($run->user, $password, $target, $progress);

        $run->update([
            'status' => BackupRun::STATUS_DONE,
            'progress' => BackupRun::PROGRESS_COMPLETE,
            'file_path' => $this->storage->exportPath($run),
            'size' => filesize($target) ?: null,
            'message' => __('Backup erstellt (:size MB).', ['size' => $this->storage->megabytes((int) filesize($target))]),
            'finished_at' => now(),
            'expires_at' => now()->addHours(max(1, (int) config('backup.download_ttl_hours'))),
        ]);
    }

    private function import(BackupRun $run, ?string $password): void
    {
        $path = $this->archivePath($run);
        $summary = $this->backupService->import(
            $run->user,
            $path,
            $password,
            $run->mode ?? BackupRun::MODE_MERGE,
            $this->progress($run, 0, self::IMPORT_STAGING_SHARE),
        );

        $this->cleanup->deleteFiles($run);
        $run->update([
            'status' => BackupRun::STATUS_DONE,
            'progress' => BackupRun::PROGRESS_COMPLETE,
            'message' => $summary,
            'file_path' => null,
            'finished_at' => now(),
        ]);
    }

    private function fail(BackupRun $run, \Throwable $exception): void
    {
        if (! $exception instanceof \RuntimeException) {
            Log::error('Backup-Lauf fehlgeschlagen', ['run' => $run->id, 'exception' => $exception]);
        }

        $this->cleanup->deleteFiles($run);
        $run->forceFill([
            'status' => BackupRun::STATUS_FAILED,
            'message' => $this->userMessage($exception),
            'file_path' => null,
            'finished_at' => now(),
        ])->save();
    }

    /**
     * Meldungen der Anwendung (RuntimeException) gehen an den Benutzer; alles andere ist
     * ein interner Fehler, dessen Einzelheiten nur im Protokoll stehen.
     */
    private function userMessage(\Throwable $exception): string
    {
        return $exception instanceof \RuntimeException
            ? $exception->getMessage()
            : __('Das Backup ist an einem internen Fehler gescheitert; Einzelheiten stehen im Protokoll.');
    }

    /** Pfad des Archivs: ein Upload im Arbeitsverzeichnis oder eine Datei des Servers. */
    private function archivePath(BackupRun $run): string
    {
        $path = (string) $run->file_path;

        return str_starts_with($path, DIRECTORY_SEPARATOR) ? $path : $this->storage->path($path);
    }

    /**
     * Rückmeldung von BackupService (Anteil 0 bis 1) als Prozent zwischen $from und $to.
     *
     * @return callable(float): void
     */
    private function progress(BackupRun $run, int $from, int $to): callable
    {
        $last = $from;

        return function (float $ratio) use ($run, $from, $to, &$last) {
            $percent = (int) floor($from + ($to - $from) * max(0.0, min(1.0, $ratio)));

            if ($percent > $last && $percent < BackupRun::PROGRESS_COMPLETE) {
                $last = $percent;
                $this->setProgress($run, $percent);
            }
        };
    }

    private function setProgress(BackupRun $run, int $percent): void
    {
        BackupRun::whereKey($run->id)->update(['progress' => $percent]);
    }
}
