<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupCleanup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Der Queue-Worker für Backups (Konzept.md "#### Hintergrund-Läufe"): räumt zuerst Reste
 * abgebrochener Läufe auf und arbeitet dann die Backup-Queue ab – ein Lauf nach dem
 * anderen, jeder höchstens backup.max_runtime_seconds lang. Im Docker-Image startet ihn
 * supervisord (abschaltbar mit BACKUP_QUEUE=false).
 */
#[Signature('backup:work {--once : Nur den nächsten Lauf ausführen}')]
#[Description('Führt Backup-Läufe im Hintergrund aus (Queue-Worker)')]
class RunBackupWorker extends Command
{
    /** Pause in Sekunden, wenn kein Lauf wartet. */
    private const SLEEP_SECONDS = 3;

    public function handle(BackupCleanup $cleanup): int
    {
        $cleanup->run();

        return $this->call('queue:work', [
            'connection' => (string) config('backup.queue_connection'),
            '--queue' => (string) config('backup.queue_name'),
            '--tries' => 1,
            '--timeout' => max(1, (int) config('backup.max_runtime_seconds')),
            '--sleep' => self::SLEEP_SECONDS,
            '--once' => (bool) $this->option('once'),
        ]);
    }
}
