<?php

namespace App\Services\Backup;

use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\BackupService;
use Illuminate\Support\Facades\Cache;

/**
 * Backup-Läufe starten und führen (Konzept.md "#### Hintergrund-Läufe", "#### Upload in
 * Teilen"): Export starten, Upload anlegen, Teile annehmen, Import abschließen,
 * abbrechen. Je Benutzer läuft höchstens ein Backup, ein Gesamt-Backup nur einmal im
 * System; während ein Gesamt-Backup ersetzt, startet nichts anderes.
 *
 * Eine Logik für Weboberfläche, API und Artisan; die Ausführung selbst übernimmt
 * BackupRunner (über die Queue oder sofort).
 */
class BackupRuns
{
    /** Sperre, unter der geprüft und angelegt wird (sonst starteten zwei gleichzeitig). */
    private const LOCK = 'backup-runs';

    private const LOCK_SECONDS = 10;

    private const LOCK_WAIT_SECONDS = 5;

    /** Ein Upload braucht Platz für das Archiv und die ausgepackten Dateien. */
    private const UPLOAD_SPACE_FACTOR = 2;

    public function __construct(
        private readonly BackupStorage $storage,
        private readonly BackupService $backupService,
        private readonly ArchiveFingerprint $fingerprint,
        private readonly BackupCleanup $cleanup,
    ) {}

    /**
     * Startet einen Export: das eigene Backup bzw. mit $full das Gesamt-Backup (nur der
     * Administrator; $user null: Artisan). $password verschlüsselt es.
     */
    public function startExport(?User $user, bool $full, ?string $password, bool $dispatch = true): BackupRun
    {
        if ($full && $user !== null && ! $user->isAdministrator()) {
            throw new BackupRunException(__('Nur der Administrator darf ein Gesamt-Backup erstellen.'), BackupRunException::INVALID);
        }

        if (! $full && $user === null) {
            throw new BackupRunException(__('Ein Benutzer-Backup braucht das Konto, aus dem es erstellt wird.'));
        }

        $this->cleanup->run();
        $this->storage->assertSpaceFor(0);

        $run = $this->locked(function () use ($user, $full, $password) {
            $this->assertIdle($user, $full);

            return BackupRun::create([
                'user_id' => $user?->id,
                'type' => BackupRun::TYPE_EXPORT,
                'status' => BackupRun::STATUS_QUEUED,
                'is_full' => $full,
                'encrypted' => $password !== null,
            ]);
        });

        if ($dispatch) {
            $this->dispatch($run, $password);
        }

        return $run;
    }

    /**
     * Legt einen Upload von $size Bytes an; die Teile folgen mit storeChunk().
     */
    public function startUpload(User $user, int $size): BackupRun
    {
        if ($size <= 0) {
            throw new BackupRunException(__('Die Größe des Backups fehlt.'));
        }

        if ($size > $this->storage->maxBytes()) {
            throw new BackupRunException(__('Das Backup ist größer als :max MB.', [
                'max' => $this->storage->megabytes($this->storage->maxBytes()),
            ]), BackupRunException::TOO_LARGE);
        }

        $this->cleanup->run();
        $this->storage->assertSpaceFor($size * self::UPLOAD_SPACE_FACTOR);

        $run = $this->locked(function () use ($user, $size) {
            $this->assertIdle($user, false);

            return BackupRun::create([
                'user_id' => $user->id,
                'type' => BackupRun::TYPE_IMPORT,
                'status' => BackupRun::STATUS_UPLOADING,
                'size' => $size,
                'chunk_size' => $this->storage->chunkBytes(),
                'expires_at' => $this->uploadExpiry(),
            ]);
        });

        $run->update(['file_path' => $this->storage->uploadPath($run)]);
        touch($this->storage->prepare($this->storage->uploadPath($run)));
        file_put_contents($this->storage->path($this->storage->hashesPath($run)), '');

        return $run;
    }

    /**
     * Nimmt Teil $index eines Uploads an (aus $stream, höchstens die erwartete Größe) und
     * prüft seine SHA-256-Prüfsumme. Erlaubt ist der nächste Teil oder noch einmal der
     * letzte (falls die Antwort verloren ging). Geprüft wird vor dem Schreiben (der Teil
     * liegt dafür im Arbeitsspeicher, höchstens chunk_megabytes_max): Ein falscher Teil
     * ändert weder das Archiv noch den Lauf.
     *
     * @param  resource  $stream
     */
    public function storeChunk(BackupRun $run, int $index, $stream, string $sha256): BackupRun
    {
        $this->assertUploading($run);

        if ($index < 0 || $index >= $run->chunkCount() || $index > $run->chunks_received || $index < $run->chunks_received - 1) {
            throw new BackupRunException(__('Teil :index wird nicht erwartet, als Nächstes kommt Teil :next.', [
                'index' => $index, 'next' => $run->chunks_received,
            ]), BackupRunException::CONFLICT);
        }

        if (! ArchiveFingerprint::isHash($sha256)) {
            throw new BackupRunException(__('Die Prüfsumme des Teils fehlt oder ist keine SHA-256-Prüfsumme.'));
        }

        $offset = $index * $run->chunk_size;
        $expected = min($run->chunk_size, $run->size - $offset);
        $data = stream_get_contents($stream, $expected + 1);
        $data = $data === false ? '' : $data;

        if (strlen($data) !== $expected) {
            throw new BackupRunException(__('Teil :index hat :written statt :expected Bytes.', [
                'index' => $index, 'written' => strlen($data), 'expected' => $expected,
            ]));
        }

        $hash = hash(ArchiveFingerprint::ALGORITHM, $data);

        if (! hash_equals($sha256, $hash)) {
            throw new BackupRunException(__('Die Prüfsumme von Teil :index stimmt nicht – bitte noch einmal senden.', ['index' => $index]));
        }

        $this->writeChunk($this->storage->path($this->storage->uploadPath($run)), $offset, $data);
        $this->storeHashes($run, [...array_slice($this->hashes($run), 0, $index), $hash]);
        $received = $index + 1;
        $run->update([
            'chunks_received' => $received,
            'status' => $received === $run->chunkCount() ? BackupRun::STATUS_UPLOADED : BackupRun::STATUS_UPLOADING,
            'expires_at' => $this->uploadExpiry(),
        ]);

        return $run;
    }

    /**
     * Schließt einen vollständigen Upload ab und startet den Import: Archiv, Passwort und
     * Berechtigung werden sofort geprüft, damit ein Fehler gleich gemeldet wird; der
     * Upload bleibt dann für einen neuen Versuch liegen. Ein zweites Hinzufügen desselben
     * Backups verlangt $confirmDuplicate.
     */
    public function complete(?User $user, BackupRun $run, string $mode, ?string $password, bool $confirmDuplicate = false, bool $dispatch = true): BackupRun
    {
        if ($run->status !== BackupRun::STATUS_UPLOADED) {
            throw new BackupRunException(__('Der Upload ist noch nicht vollständig (:received von :total Teilen).', [
                'received' => $run->chunks_received, 'total' => $run->chunkCount(),
            ]), BackupRunException::CONFLICT);
        }

        $isFull = $this->checkArchive($user, $run, $mode, $password);
        $fingerprint = $run->fingerprint ?? $this->fingerprint->ofChunkHashes($this->hashes($run));

        return $this->queueImport($user, $run, $mode, $password, $isFull, $fingerprint, $confirmDuplicate, $dispatch);
    }

    /**
     * Ein Import einer Datei auf dem Server (Artisan): ohne Upload, sonst wie complete().
     */
    public function startServerImport(?User $user, string $path, string $mode, ?string $password, bool $confirmDuplicate): BackupRun
    {
        $this->cleanup->run();

        $run = $this->locked(function () use ($user, $path) {
            $this->assertIdle($user, false);

            return BackupRun::create([
                'user_id' => $user?->id,
                'type' => BackupRun::TYPE_IMPORT,
                'status' => BackupRun::STATUS_UPLOADED,
                'size' => filesize($path) ?: null,
                'file_path' => $path,
                'expires_at' => $this->uploadExpiry(),
            ]);
        });

        try {
            $isFull = $this->checkArchive($user, $run, $mode, $password, $path);
            $fingerprint = $this->fingerprint->ofFile($path, $this->storage->chunkBytes());

            return $this->queueImport($user, $run, $mode, $password, $isFull, $fingerprint, $confirmDuplicate, false);
        } catch (\Throwable $exception) {
            $run->delete();

            throw $exception;
        }
    }

    /**
     * Bricht einen Upload ab bzw. entfernt einen beendeten Lauf samt Dateien; ein Lauf,
     * der gerade arbeitet, bleibt.
     */
    public function discard(BackupRun $run): void
    {
        if ($run->isWorking()) {
            throw new BackupRunException(__('Ein Backup, das gerade läuft, kann nicht entfernt werden.'), BackupRunException::CONFLICT);
        }

        $this->cleanup->discard($run);
    }

    /**
     * Gibt den Lauf an die Queue bzw. führt ihn sofort aus (config backup.queue).
     */
    public function dispatch(BackupRun $run, ?string $password): void
    {
        if (filter_var(config('backup.queue'), FILTER_VALIDATE_BOOL)) {
            RunBackup::dispatch($run->id, $password)
                ->onConnection((string) config('backup.queue_connection'))
                ->onQueue((string) config('backup.queue_name'));

            return;
        }

        RunBackup::dispatchSync($run->id, $password);
    }

    /**
     * Prüft Archiv, Passwort und Berechtigung; liefert, ob es ein Gesamt-Backup ist.
     */
    private function checkArchive(?User $user, BackupRun $run, string $mode, ?string $password, ?string $path = null): bool
    {
        if (! in_array($mode, BackupRun::MODES, true)) {
            throw new BackupRunException(__('Unbekannte Art des Imports: :mode.', ['mode' => $mode]));
        }

        $archive = $this->backupService->open($path ?? $this->storage->path((string) $run->file_path), $password);

        try {
            $this->backupService->checkImport($user, $archive, $mode);
            $this->storage->assertSpaceFor($archive->fileBytes());

            return $archive->isFull();
        } catch (BackupRunException $exception) {
            throw $exception;
        } catch (\RuntimeException $exception) {
            throw new BackupRunException($exception->getMessage());
        } finally {
            $archive->close();
        }
    }

    private function queueImport(?User $user, BackupRun $run, string $mode, ?string $password, bool $isFull, string $fingerprint, bool $confirmDuplicate, bool $dispatch): BackupRun
    {
        if ($mode === BackupRun::MODE_MERGE && ! $confirmDuplicate) {
            $this->assertNotImportedBefore($user, $run, $fingerprint);
        }

        $this->locked(function () use ($run, $mode, $password, $isFull, $fingerprint) {
            $this->assertNoConflictingFullRun($run, $isFull, $mode === BackupRun::MODE_REPLACE);

            $run->update([
                'status' => BackupRun::STATUS_QUEUED,
                'mode' => $mode,
                'is_full' => $isFull,
                'encrypted' => $password !== null,
                'fingerprint' => $fingerprint,
                'expires_at' => null,
            ]);
        });

        if ($dispatch) {
            $this->dispatch($run, $password);
        }

        return $run;
    }

    /**
     * Wurde dasselbe Backup schon einmal hinzugefügt (gleicher Fingerabdruck)?
     */
    private function assertNotImportedBefore(?User $user, BackupRun $run, string $fingerprint): void
    {
        $previous = BackupRun::query()
            ->where('type', BackupRun::TYPE_IMPORT)
            ->where('mode', BackupRun::MODE_MERGE)
            ->where('status', BackupRun::STATUS_DONE)
            ->where('fingerprint', $fingerprint)
            ->where('user_id', $user?->id)
            ->whereKeyNot($run->id)
            ->latest('finished_at')
            ->first();

        if ($previous !== null) {
            throw new BackupRunException(__('Dieses Backup wurde am :date schon einmal hinzugefügt. Ein zweites Hinzufügen legt alle Daten doppelt an – bestätige es, wenn du das willst, oder wähle „Ersetzen“.', [
                'date' => $previous->finished_at?->format('d.m.Y H:i') ?? '?',
            ]), BackupRunException::CONFLICT, BackupRunException::REASON_DUPLICATE);
        }
    }

    /**
     * Je Benutzer höchstens ein laufendes Backup, ein Gesamt-Backup nur einmal, und
     * während ein Gesamt-Backup ersetzt, gar keines.
     */
    private function assertIdle(?User $user, bool $full): void
    {
        $busy = ($user !== null && BackupRun::active()->where('user_id', $user->id)->exists())
            || ($full && BackupRun::whereIn('status', BackupRun::WORKING_STATUSES)->where('is_full', true)->exists())
            || $this->fullReplaceRunning();

        if ($busy) {
            throw new BackupRunException(
                __('Es läuft schon ein Backup. Warte, bis es fertig ist, oder brich einen offenen Upload ab.'),
                BackupRunException::CONFLICT,
                BackupRunException::REASON_BUSY,
            );
        }
    }

    private function assertNoConflictingFullRun(BackupRun $run, bool $isFull, bool $replace): void
    {
        $others = BackupRun::whereIn('status', BackupRun::WORKING_STATUSES)->whereKeyNot($run->id);

        $conflict = $this->fullReplaceRunning($run)
            || ($isFull && (clone $others)->where('is_full', true)->exists())
            || ($isFull && $replace && (clone $others)->exists());

        if ($conflict) {
            throw new BackupRunException(
                __('Es läuft schon ein Backup. Warte, bis es fertig ist, oder brich einen offenen Upload ab.'),
                BackupRunException::CONFLICT,
                BackupRunException::REASON_BUSY,
            );
        }
    }

    private function fullReplaceRunning(?BackupRun $except = null): bool
    {
        return BackupRun::whereIn('status', BackupRun::WORKING_STATUSES)
            ->where('is_full', true)
            ->where('mode', BackupRun::MODE_REPLACE)
            ->when($except !== null, fn ($query) => $query->whereKeyNot($except->id))
            ->exists();
    }

    private function assertUploading(BackupRun $run): void
    {
        if (! in_array($run->status, BackupRun::UPLOAD_STATUSES, true) || ($run->expires_at !== null && $run->expires_at->isPast())) {
            throw new BackupRunException(__('Dieser Upload nimmt keine Teile mehr an.'), BackupRunException::CONFLICT);
        }
    }

    /**
     * Schreibt einen geprüften Teil an seine Stelle im Archiv.
     */
    private function writeChunk(string $path, int $offset, string $data): void
    {
        $file = @fopen($path, 'c+b');

        if ($file === false) {
            throw new \RuntimeException(__('Das Arbeitsverzeichnis für Backups ist nicht beschreibbar.'));
        }

        try {
            fseek($file, $offset);

            if (fwrite($file, $data) !== strlen($data)) {
                throw new \RuntimeException(__('Das Arbeitsverzeichnis für Backups ist nicht beschreibbar.'));
            }
        } finally {
            fclose($file);
        }
    }

    /**
     * @return list<string>
     */
    private function hashes(BackupRun $run): array
    {
        $content = @file_get_contents($this->storage->path($this->storage->hashesPath($run)));

        return $content === false || $content === '' ? [] : explode("\n", trim($content));
    }

    /**
     * @param  list<string>  $hashes
     */
    private function storeHashes(BackupRun $run, array $hashes): void
    {
        file_put_contents($this->storage->path($this->storage->hashesPath($run)), implode("\n", $hashes));
    }

    private function uploadExpiry(): \DateTimeInterface
    {
        return now()->addHours(max(1, (int) config('backup.upload_ttl_hours')));
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function locked(callable $callback): mixed
    {
        return Cache::lock(self::LOCK, self::LOCK_SECONDS)->block(self::LOCK_WAIT_SECONDS, $callback);
    }
}
