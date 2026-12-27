<?php

namespace Tests\Feature\Backup;

use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\ArchiveFingerprint;
use App\Services\Backup\BackupCleanup;
use App\Services\Backup\BackupRunException;
use App\Services\Backup\BackupStorage;
use App\Services\Backup\ConsistentSnapshot;
use App\Services\DataReset\DataReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BackupRunFixtures;
use Tests\TestCase;

// KI-generiert
class BackupCleanupTest extends TestCase
{
    use BackupRunFixtures, RefreshDatabase;

    private const LONG_AGO_SECONDS = 365 * 24 * 3600;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupRuns();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function backupRun(array $attributes): BackupRun
    {
        $run = BackupRun::create([
            'user_id' => User::factory()->create()->id,
            'type' => BackupRun::TYPE_IMPORT,
            'status' => BackupRun::STATUS_DONE,
            ...$attributes,
        ]);

        if (isset($attributes['updated_at'])) {
            BackupRun::whereKey($run->id)->update(['updated_at' => $attributes['updated_at']]);
        }

        return $run->refresh();
    }

    private function file(string $relative, string $content = 'x'): string
    {
        $path = app(BackupStorage::class)->prepare($relative);
        file_put_contents($path, $content);

        return $path;
    }

    private function age(string $path): void
    {
        touch($path, time() - self::LONG_AGO_SECONDS);
    }

    public function test_expired_uploads_are_discarded_with_their_files(): void
    {
        $storage = app(BackupStorage::class);
        $expired = $this->backupRun(['status' => BackupRun::STATUS_UPLOADING, 'expires_at' => now()->subMinute()]);
        $expired->update(['file_path' => $storage->uploadPath($expired)]);
        $upload = $this->file($storage->uploadPath($expired));
        $hashes = $this->file($storage->hashesPath($expired));
        $fresh = $this->backupRun(['status' => BackupRun::STATUS_UPLOADED, 'expires_at' => now()->addHour()]);

        $counts = app(BackupCleanup::class)->run();

        $this->assertSame(1, $counts['uploads']);
        $this->assertModelMissing($expired);
        $this->assertModelExists($fresh);
        $this->assertFileDoesNotExist($upload);
        $this->assertFileDoesNotExist($hashes);
    }

    public function test_expired_downloads_lose_their_file_but_stay_listed(): void
    {
        $storage = app(BackupStorage::class);
        $run = $this->backupRun(['type' => BackupRun::TYPE_EXPORT, 'expires_at' => now()->subMinute()]);
        $run->update(['file_path' => $storage->exportPath($run)]);
        $file = $this->file($storage->exportPath($run));

        $this->assertSame(1, app(BackupCleanup::class)->run()['downloads']);

        $this->assertNull($run->refresh()->file_path);
        $this->assertFalse($run->isDownloadable());
        $this->assertFileDoesNotExist($file);
    }

    public function test_stale_runs_fail_with_a_hint(): void
    {
        $running = $this->backupRun(['status' => BackupRun::STATUS_RUNNING, 'started_at' => now()->subDays(2)]);
        $queued = $this->backupRun(['status' => BackupRun::STATUS_QUEUED, 'updated_at' => now()->subDays(2)]);
        $waiting = $this->backupRun(['status' => BackupRun::STATUS_QUEUED]);

        $this->assertSame(2, app(BackupCleanup::class)->run()['stale']);

        $this->assertSame(BackupRun::STATUS_FAILED, $running->refresh()->status);
        $this->assertStringContainsString('länger als erlaubt', (string) $running->message);
        $this->assertStringContainsString('backup:work', (string) $queued->refresh()->message);
        $this->assertSame(BackupRun::STATUS_QUEUED, $waiting->refresh()->status);
    }

    public function test_old_history_is_removed(): void
    {
        $old = $this->backupRun(['status' => BackupRun::STATUS_FAILED, 'updated_at' => now()->subDays(90)]);
        $recent = $this->backupRun([]);

        $this->assertSame(1, app(BackupCleanup::class)->run()['history']);

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    public function test_orphaned_files_are_deleted_once_they_are_old(): void
    {
        $storage = app(BackupStorage::class);
        $known = $this->backupRun([]);
        $keptForRun = $this->file($storage->uploadPath($known));
        $orphan = $this->file(BackupStorage::EXPORTS.'/unbekannt.zip');
        $youngOrphan = $this->file(BackupStorage::UPLOADS.'/neu.zip');
        $oldWork = $storage->makeWorkDirectory('alt');
        file_put_contents($oldWork.'/backup.json', '{}');
        $youngWork = $storage->makeWorkDirectory('jung');
        $oldWorkFile = $this->file($storage->workPath('stdin-alt.zip'));
        array_map($this->age(...), [$keptForRun, $orphan, $oldWork, $oldWorkFile]);

        $this->assertSame(3, app(BackupCleanup::class)->run()['files']);

        $this->assertFileExists($keptForRun);
        $this->assertFileDoesNotExist($orphan);
        $this->assertFileExists($youngOrphan);
        $this->assertDirectoryDoesNotExist($oldWork);
        $this->assertDirectoryExists($youngWork);
        $this->assertFileDoesNotExist($oldWorkFile);
    }

    public function test_files_of_the_server_stay_when_a_run_is_discarded(): void
    {
        $outside = $this->backupDirectory.'-server.zip';
        file_put_contents($outside, 'zip');
        $run = $this->backupRun(['file_path' => $outside]);

        try {
            app(BackupCleanup::class)->discard($run);

            $this->assertFileExists($outside);
            $this->assertModelMissing($run);
        } finally {
            @unlink($outside);
        }
    }

    public function test_the_cleanup_command_reports_its_counts(): void
    {
        $this->backupRun(['status' => BackupRun::STATUS_UPLOADING, 'expires_at' => now()->subMinute()]);

        $this->artisan('backup:cleanup')
            ->expectsOutputToContain('Aufgeräumt: 1 Upload(s)')
            ->assertSuccessful();
    }

    public function test_a_data_reset_keeps_the_backup_runs(): void
    {
        $run = $this->backupRun([]);

        app(DataReset::class)->reset();

        $this->assertModelExists($run);
    }

    public function test_storage_limits_are_read_from_the_configuration(): void
    {
        $storage = app(BackupStorage::class);
        config(['backup.chunk_megabytes' => 100, 'backup.chunk_megabytes_max' => 2, 'backup.max_megabytes' => 'kaputt']);

        $this->assertSame(2 * 1024 * 1024, $storage->chunkBytes());
        $this->assertSame(1, $storage->maxBytes());
        $this->assertSame(2, $storage->megabytes(1024 * 1024 + 1));
        $this->assertIsInt($storage->freeBytes());
    }

    public function test_too_little_space_is_refused(): void
    {
        config(['backup.disk_reserve_megabytes' => PHP_INT_MAX >> 21]);

        try {
            app(BackupStorage::class)->assertSpaceFor(1);
            $this->fail('Ohne Platz muss die Prüfung scheitern.');
        } catch (BackupRunException $exception) {
            $this->assertSame(BackupRunException::INSUFFICIENT_STORAGE, $exception->status);
            $this->assertStringContainsString('Nicht genug Speicherplatz', $exception->getMessage());
        }
    }

    public function test_paths_cannot_leave_the_backup_directory(): void
    {
        $storage = app(BackupStorage::class);

        $this->assertStringStartsWith($storage->root(), $storage->path('uploads/a.zip'));
        $this->expectException(\InvalidArgumentException::class);
        $storage->path('../ausserhalb');
    }

    public function test_the_fingerprint_of_a_file_matches_that_of_its_chunks(): void
    {
        $fingerprint = app(ArchiveFingerprint::class);
        $path = $this->file('work/archiv.zip', str_repeat('abc', 1000));
        $chunks = array_map(fn ($chunk) => hash('sha256', $chunk), str_split(str_repeat('abc', 1000), 1024));

        $this->assertSame($fingerprint->ofChunkHashes($chunks), $fingerprint->ofFile($path, 1024));
        $this->assertTrue(ArchiveFingerprint::isHash($chunks[0]));
        $this->assertFalse(ArchiveFingerprint::isHash('xyz'));
        $this->assertFalse(ArchiveFingerprint::isHash(null));

        $this->expectExceptionMessage('Die Backup-Datei ist nicht lesbar.');
        $fingerprint->ofFile($path.'-fehlt', 1024);
    }

    public function test_a_snapshot_outside_a_transaction_reads_in_one_and_rolls_it_back(): void
    {
        config(['database.connections.snapshot' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        $default = DB::getDefaultConnection();
        DB::setDefaultConnection('snapshot');

        try {
            DB::statement('create table notes (text varchar)');
            $level = app(ConsistentSnapshot::class)->read(function () {
                DB::table('notes')->insert(['text' => 'nur im Schnappschuss']);

                return DB::transactionLevel();
            });

            $this->assertSame(1, $level);
            $this->assertSame(0, DB::transactionLevel());
            $this->assertSame(0, DB::table('notes')->count());
        } finally {
            DB::setDefaultConnection($default);
            DB::purge('snapshot');
        }
    }

    public function test_a_snapshot_inside_a_transaction_reads_in_it(): void
    {
        $level = DB::transactionLevel();

        $this->assertSame($level, app(ConsistentSnapshot::class)->read(fn () => DB::transactionLevel()));
    }
}
