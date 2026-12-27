<?php

namespace App\Jobs;

use App\Models\BackupRun;
use App\Services\Backup\BackupRunner;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Führt einen Backup-Lauf im Hintergrund aus (Konzept.md "#### Hintergrund-Läufe").
 *
 * Das Passwort eines verschlüsselten Backups reist nur mit diesem Job: Die Queue speichert
 * ihn verschlüsselt (ShouldBeEncrypted, mit APP_KEY), nach dem Lauf ist er gelöscht. Er
 * läuft genau einmal; Fehler beendet BackupRunner selbst, nur ein Abbruch durch den
 * Worker (Zeitlimit) erreicht failed().
 */
class RunBackup implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(
        public readonly string $runId,
        public readonly ?string $password = null,
    ) {
        $this->timeout = max(1, (int) config('backup.max_runtime_seconds'));
    }

    public function handle(BackupRunner $runner): void
    {
        $run = BackupRun::find($this->runId);

        if ($run !== null) {
            $runner->run($run, $this->password);
        }
    }

    public function failed(?\Throwable $exception): void
    {
        app(BackupRunner::class)->abandon($this->runId, $exception);
    }
}
