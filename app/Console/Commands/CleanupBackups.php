<?php

namespace App\Console\Commands;

use App\Services\Backup\BackupCleanup;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

/**
 * Räumt Reste von Backup-Läufen auf (BackupCleanup): abgelaufene Uploads und Downloads,
 * abgebrochene Läufe, alte Einträge und verwaiste Dateien im Arbeitsverzeichnis.
 */
#[Signature('backup:cleanup')]
#[Description('Räumt abgelaufene Uploads, Downloads und abgebrochene Backup-Läufe auf')]
class CleanupBackups extends Command
{
    public function handle(BackupCleanup $cleanup): int
    {
        $counts = $cleanup->run();

        $this->info(__('Aufgeräumt: :uploads Upload(s), :downloads Download(s), :stale abgebrochene Läufe, :history alte Einträge, :files verwaiste Dateien.', $counts));

        return self::SUCCESS;
    }
}
