<?php

namespace Tests\Feature\Backup;

use App\Models\BackupRun;
use App\Models\Group;
use App\Models\User;
use App\Services\Backup\BackupArchive;
use App\Services\Backup\BackupRunException;
use App\Services\Backup\BackupRuns;
use App\Services\Backup\BackupStorage;
use App\Services\BackupEncryption;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BackupRunFixtures;
use Tests\TestCase;
use ZipArchive;

// KI-generiert
class BackupRunsTest extends TestCase
{
    use BackupRunFixtures, RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.test';

    protected function setUp(): void
    {
        parent::setUp();
        // Unabhängig von ADMIN_EMAIL in der .env (in der CI leer)
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->setUpBackupRuns();
    }

    private function admin(): User
    {
        return User::factory()->create(['email' => self::ADMIN_EMAIL]);
    }

    /** Führt $action aus und liefert die erwartete BackupRunException. */
    private function refused(callable $action): BackupRunException
    {
        try {
            $action();
        } catch (BackupRunException $exception) {
            return $exception;
        }

        $this->fail('Eine BackupRunException wurde erwartet.');
    }

    /** Lädt $path als Upload von $user hoch (ohne HTTP) und liefert den Lauf. */
    private function uploaded(User $user, string $path): BackupRun
    {
        $runs = app(BackupRuns::class);
        $run = $runs->startUpload($user, (int) filesize($path));

        foreach (str_split((string) file_get_contents($path), (int) $run->chunk_size) as $index => $chunk) {
            $stream = fopen('php://memory', 'w+b');
            fwrite($stream, $chunk);
            rewind($stream);
            $run = $runs->storeChunk($run->refresh(), $index, $stream, hash('sha256', $chunk));
        }

        return $run->refresh();
    }

    public function test_exports_need_the_right_account(): void
    {
        $runs = app(BackupRuns::class);

        $full = $this->refused(fn () => $runs->startExport(User::factory()->create(), true, null));
        $this->assertSame(BackupRunException::INVALID, $full->status);
        $this->assertStringContainsString('Nur der Administrator', $full->getMessage());

        $this->assertStringContainsString('braucht das Konto', $this->refused(fn () => $runs->startExport(null, false, null))->getMessage());
        $this->assertSame(0, BackupRun::count());
    }

    public function test_an_upload_needs_a_size(): void
    {
        $exception = $this->refused(fn () => app(BackupRuns::class)->startUpload(User::factory()->create(), 0));

        $this->assertSame('Die Größe des Backups fehlt.', $exception->getMessage());
    }

    public function test_a_finished_upload_takes_no_more_parts_and_working_runs_stay(): void
    {
        $runs = app(BackupRuns::class);
        $run = BackupRun::create(['user_id' => User::factory()->create()->id, 'type' => BackupRun::TYPE_IMPORT, 'status' => BackupRun::STATUS_QUEUED]);

        $late = $this->refused(fn () => $runs->storeChunk($run, 0, fopen('php://memory', 'rb'), hash('sha256', '')));
        $this->assertSame(BackupRunException::CONFLICT, $late->status);
        $this->assertStringContainsString('nimmt keine Teile mehr an', $late->getMessage());

        $this->assertSame(BackupRunException::CONFLICT, $this->refused(fn () => $runs->discard($run))->status);
        $this->assertModelExists($run);
    }

    public function test_an_expired_upload_takes_no_more_parts(): void
    {
        $run = app(BackupRuns::class)->startUpload(User::factory()->create(), 10);
        $run->update(['expires_at' => now()->subMinute()]);

        $exception = $this->refused(fn () => app(BackupRuns::class)->storeChunk($run, 0, fopen('php://memory', 'rb'), hash('sha256', '')));

        $this->assertSame(BackupRunException::CONFLICT, $exception->status);
    }

    public function test_an_unknown_mode_and_too_little_space_are_refused_at_completion(): void
    {
        $user = User::factory()->create();
        $run = $this->uploaded($user, app(BackupService::class)->export($user));
        $runs = app(BackupRuns::class);

        $this->assertStringContainsString('Unbekannte Art des Imports: alles', $this->refused(fn () => $runs->complete($user, $run, 'alles', null))->getMessage());

        config(['backup.disk_reserve_megabytes' => PHP_INT_MAX >> 21]);
        $this->assertSame(BackupRunException::INSUFFICIENT_STORAGE, $this->refused(fn () => $runs->complete($user, $run, BackupRun::MODE_MERGE, null))->status);
        $this->assertSame(BackupRun::STATUS_UPLOADED, $run->refresh()->status, 'der Upload bleibt für einen neuen Versuch');
    }

    public function test_a_full_backup_waits_for_another_full_run(): void
    {
        $admin = $this->admin();
        $run = $this->uploaded($admin, app(BackupService::class)->exportFull($admin));
        BackupRun::create(['type' => BackupRun::TYPE_EXPORT, 'status' => BackupRun::STATUS_RUNNING, 'is_full' => true]);

        $busy = $this->refused(fn () => app(BackupRuns::class)->complete($admin, $run, BackupRun::MODE_MERGE, null));

        $this->assertSame(BackupRunException::REASON_BUSY, $busy->reason);
        $this->assertSame(BackupRun::STATUS_UPLOADED, $run->refresh()->status);
    }

    public function test_a_full_replace_waits_for_every_other_run(): void
    {
        $admin = $this->admin();
        $run = $this->uploaded($admin, app(BackupService::class)->exportFull($admin));
        BackupRun::create(['user_id' => User::factory()->create()->id, 'type' => BackupRun::TYPE_EXPORT, 'status' => BackupRun::STATUS_QUEUED]);

        $this->assertSame(BackupRunException::REASON_BUSY, $this->refused(fn () => app(BackupRuns::class)->complete($admin, $run, BackupRun::MODE_REPLACE, null))->reason);

        $this->assertNotNull(app(BackupRuns::class)->complete($admin, $run, BackupRun::MODE_MERGE, null, dispatch: false));
    }

    public function test_a_running_run_cannot_be_deleted_over_the_api(): void
    {
        $user = User::factory()->create();
        $run = BackupRun::create(['user_id' => $user->id, 'type' => BackupRun::TYPE_EXPORT, 'status' => BackupRun::STATUS_RUNNING]);
        Sanctum::actingAs($user, ['*']);

        $this->deleteJson(route('api.backup.exports.destroy', $run))->assertConflict();
    }

    public function test_the_model_knows_active_and_replacing_runs(): void
    {
        $run = new BackupRun(['status' => BackupRun::STATUS_UPLOADING, 'mode' => BackupRun::MODE_REPLACE]);

        $this->assertTrue($run->isActive());
        $this->assertTrue($run->isReplace());
        $this->assertFalse((new BackupRun(['status' => BackupRun::STATUS_DONE]))->isActive());
    }

    public function test_a_server_full_backup_without_owner_goes_to_the_administrator(): void
    {
        $admin = $this->admin();
        $path = $this->backupDirectory.'/ohne-besitzer.zip';
        @mkdir($this->backupDirectory, 0700, true);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(BackupArchive::DATA_ENTRY, (string) json_encode([
            'format' => BackupArchive::FORMAT, 'version' => BackupService::VERSION, 'type' => BackupArchive::TYPE_FULL,
            'users' => [], 'groups' => [['name' => 'Ohne Besitzer', 'personal' => false, 'members' => []]],
        ]));
        $zip->close();

        app(BackupService::class)->import(null, $path);

        $this->assertSame($admin->id, Group::where('name', 'Ohne Besitzer')->sole()->owner_id);
    }

    public function test_an_invalid_backup_json_and_an_unwritable_target_are_reported(): void
    {
        @mkdir($this->backupDirectory, 0700, true);
        $path = $this->backupDirectory.'/kaputt.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString(BackupArchive::DATA_ENTRY, 'kein json');
        $zip->addFromString('files/a.pdf', 'x');
        $zip->close();

        $this->assertSame('Im Archiv fehlt eine gültige backup.json.', $this->refused(
            fn () => BackupArchive::open($path, null, app(BackupEncryption::class), app(BackupStorage::class)),
        )->getMessage());

        $zip->open($path);
        $zip->addFromString(BackupArchive::DATA_ENTRY, (string) json_encode(['format' => BackupArchive::FORMAT]));
        $zip->close();
        $archive = BackupArchive::open($path, null, app(BackupEncryption::class), app(BackupStorage::class));

        try {
            $this->expectExceptionMessage('nicht beschreibbar');
            $archive->extract('files/a.pdf', 1, $this->backupDirectory.'/fehlt/a.pdf');
        } finally {
            $archive->close();
        }
    }

    public function test_an_unwritable_backup_directory_is_reported(): void
    {
        $storage = app(BackupStorage::class);
        $storage->ensureDirectory($storage->root());
        chmod($storage->root(), 0500);

        try {
            $this->expectExceptionMessage('Das Arbeitsverzeichnis für Backups ist nicht beschreibbar.');
            $storage->makeWorkDirectory('neu');
        } finally {
            chmod($storage->root(), 0700);
        }
    }
}
