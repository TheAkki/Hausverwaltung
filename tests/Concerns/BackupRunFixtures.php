<?php

// KI-generiert

namespace Tests\Concerns;

use App\Models\BackupRun;
use App\Support\FileStorage;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use ZipArchive;

/**
 * Für Tests der Backup-Läufe: ein eigenes Arbeitsverzeichnis je Test (wird danach
 * gelöscht), eine gefälschte Dateidisk, winzige Upload-Teile (mehrere Teile schon bei
 * kleinen Archiven) und der Upload eines Archivs in Teilen über Web oder API.
 */
trait BackupRunFixtures
{
    /** Teilgröße in den Tests: 1 KB (in MB). */
    protected const TEST_CHUNK_MEGABYTES = 1 / 1024;

    protected string $backupDirectory;

    protected function setUpBackupRuns(): void
    {
        Storage::fake(FileStorage::diskName());
        $this->backupDirectory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hv-backup-test-'.bin2hex(random_bytes(6));
        config([
            'backup.directory' => $this->backupDirectory,
            'backup.chunk_megabytes' => self::TEST_CHUNK_MEGABYTES,
            'backup.chunk_megabytes_min' => self::TEST_CHUNK_MEGABYTES,
            'backup.disk_reserve_megabytes' => 0,
        ]);
        $this->beforeApplicationDestroyed(fn () => File::deleteDirectory($this->backupDirectory));
    }

    /**
     * Lädt $path in Teilen hoch (Routen mit $prefix, z. B. "api.backup.") und liefert die
     * Antwort von "complete".
     *
     * @param  array<string, string>  $headers  z. B. das Passwort im Header (API)
     * @param  array<string, mixed>  $completion  Felder für complete (mode, confirm_duplicate, Passwort im Formular)
     */
    protected function uploadInChunks(string $path, string $prefix, array $headers = [], array $completion = []): TestResponse
    {
        $headers = ['Accept' => 'application/json', ...$headers];
        $content = (string) file_get_contents($path);
        $start = $this->postJson(route($prefix.'uploads.store'), ['size' => strlen($content)], $headers)->assertCreated();
        $id = $start->json('data.id');
        $chunkSize = (int) $start->json('data.chunk_size');

        foreach (str_split($content, $chunkSize) as $index => $chunk) {
            $this->putChunk($prefix, $id, $index, $chunk, $headers)->assertOk();
        }

        return $this->postJson(route($prefix.'uploads.complete', $id), $completion, $headers);
    }

    /**
     * @param  array<string, string>  $headers
     */
    protected function putChunk(string $prefix, string $id, int $index, string $chunk, array $headers = [], ?string $hash = null): TestResponse
    {
        $server = $this->transformHeadersToServerVars([
            'Accept' => 'application/json',
            'Content-Type' => 'application/octet-stream',
            'X-Chunk-Sha256' => $hash ?? hash('sha256', $chunk),
            ...$headers,
        ]);

        return $this->call('PUT', route($prefix.'uploads.chunk', ['backupRun' => $id, 'index' => $index]), [], [], [], $server, $chunk);
    }

    /** Pfad des fertigen Exports eines Laufs im Arbeitsverzeichnis. */
    protected function exportFile(BackupRun $run): string
    {
        return $this->backupDirectory.DIRECTORY_SEPARATOR.$run->file_path;
    }

    protected function openZip(string $path): ZipArchive
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path));

        return $zip;
    }
}
