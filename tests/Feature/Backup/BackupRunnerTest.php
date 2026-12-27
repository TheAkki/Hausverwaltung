<?php

namespace Tests\Feature\Backup;

use App\Jobs\RunBackup;
use App\Models\BackupRun;
use App\Models\User;
use App\Services\Backup\BackupRunner;
use App\Services\Backup\BackupRuns;
use App\Services\BackupService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Mockery;
use Tests\Concerns\BackupRunFixtures;
use Tests\TestCase;

// KI-generiert
class BackupRunnerTest extends TestCase
{
    use BackupRunFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupRuns();
    }

    private function queuedExport(User $user): BackupRun
    {
        return app(BackupRuns::class)->startExport($user, false, null, dispatch: false);
    }

    /** BackupService, dessen export() $behaviour ausführt (mit dem Fortschritts-Callback). */
    private function fakeExport(callable $behaviour): void
    {
        $service = Mockery::mock(BackupService::class);
        $service->shouldReceive('export')->andReturnUsing(function ($user, $password, $target, $progress) use ($behaviour) {
            $behaviour($progress);
            file_put_contents($target, 'zip');

            return $target;
        });
        $this->app->instance(BackupService::class, $service);
    }

    public function test_a_run_is_only_executed_once(): void
    {
        $run = $this->queuedExport(User::factory()->create());

        $done = app(BackupRunner::class)->run($run, null);
        $finished = $done->finished_at;
        $again = app(BackupRunner::class)->run($run, null);

        $this->assertSame(BackupRun::STATUS_DONE, $again->status);
        $this->assertEquals($finished, $again->finished_at);
        $this->assertFileExists($this->exportFile($again));
        $this->assertNotNull($again->expires_at);
        $this->assertStringContainsString('Backup erstellt', (string) $again->message);
    }

    public function test_progress_only_grows_in_whole_percent_below_complete(): void
    {
        $seen = [];
        $this->fakeExport(function (callable $progress) use (&$seen) {
            foreach ([0.5, 0.4, 2.0, -1.0] as $ratio) {
                $progress($ratio);
                $seen[] = BackupRun::sole()->progress;
            }
        });

        $run = app(BackupRunner::class)->run($this->queuedExport(User::factory()->create()), null);

        $this->assertSame([55, 55, 55, 55], $seen);
        $this->assertSame(BackupRun::PROGRESS_COMPLETE, $run->progress);
    }

    public function test_messages_of_the_application_reach_the_user(): void
    {
        $this->fakeExport(fn () => throw new \RuntimeException('Platte voll'));

        $run = app(BackupRunner::class)->run($this->queuedExport(User::factory()->create()), null);

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertSame('Platte voll', $run->message);
        $this->assertNull($run->file_path);
    }

    public function test_internal_errors_are_logged_and_reported_generically(): void
    {
        Log::spy();
        $this->fakeExport(fn () => throw new \LogicException('/geheimer/pfad'));

        $run = app(BackupRunner::class)->run($this->queuedExport(User::factory()->create()), null);

        $this->assertSame(BackupRun::STATUS_FAILED, $run->status);
        $this->assertStringNotContainsString('/geheimer/pfad', (string) $run->message);
        $this->assertStringContainsString('internen Fehler', (string) $run->message);
        Log::shouldHaveReceived('error')->once();
    }

    public function test_an_abandoned_working_run_fails_with_a_timeout_message(): void
    {
        Log::spy();
        $run = $this->queuedExport(User::factory()->create());
        $run->update(['status' => BackupRun::STATUS_RUNNING]);

        app(BackupRunner::class)->abandon($run->id, new \RuntimeException('Zeitlimit'));

        $this->assertSame(BackupRun::STATUS_FAILED, $run->refresh()->status);
        $this->assertStringContainsString('länger als erlaubt', (string) $run->message);
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_abandon_leaves_finished_and_missing_runs_alone(): void
    {
        $run = $this->queuedExport(User::factory()->create());
        $run->update(['status' => BackupRun::STATUS_DONE, 'message' => 'fertig']);

        app(BackupRunner::class)->abandon($run->id, null);
        app(BackupRunner::class)->abandon('00000000-0000-0000-0000-000000000000', null);

        $this->assertSame('fertig', $run->refresh()->message);
    }

    public function test_with_the_queue_the_job_goes_to_the_backup_queue(): void
    {
        Queue::fake();
        config(['backup.queue' => true, 'backup.queue_connection' => 'backup']);

        $run = app(BackupRuns::class)->startExport(User::factory()->create(), false, 'ein-langes-backup-passwort');

        Queue::assertPushedOn('backup', RunBackup::class, function (RunBackup $job) use ($run) {
            return $job->runId === $run->id
                && $job->connection === 'backup'
                && $job->password === 'ein-langes-backup-passwort';
        });
        $this->assertSame(BackupRun::STATUS_QUEUED, $run->refresh()->status);
    }

    public function test_without_the_queue_the_run_happens_at_once(): void
    {
        config(['backup.queue' => false]);

        $run = app(BackupRuns::class)->startExport(User::factory()->create(), false, null);

        $this->assertSame(BackupRun::STATUS_DONE, $run->refresh()->status);
    }

    public function test_the_job_is_encrypted_runs_once_and_uses_the_runtime_limit(): void
    {
        config(['backup.max_runtime_seconds' => 1234]);
        $job = new RunBackup('id', 'geheim');

        $this->assertInstanceOf(ShouldBeEncrypted::class, $job);
        $this->assertSame(1, $job->tries);
        $this->assertSame(1234, $job->timeout);
        $this->assertTrue($job->failOnTimeout);
    }

    public function test_the_job_ignores_a_deleted_run_and_reports_a_failure(): void
    {
        $runner = Mockery::mock(BackupRunner::class);
        $runner->shouldNotReceive('run');
        $runner->shouldReceive('abandon')->once()->with('weg', Mockery::type(\RuntimeException::class));
        $this->app->instance(BackupRunner::class, $runner);

        $job = new RunBackup('weg');
        $job->handle($runner);
        $job->failed(new \RuntimeException('Zeitlimit'));
    }

    public function test_the_worker_command_runs_a_queued_backup(): void
    {
        config(['backup.queue' => true, 'backup.queue_connection' => 'backup', 'queue.connections.backup.after_commit' => false]);
        $run = app(BackupRuns::class)->startExport(User::factory()->create(), false, null);
        $this->assertSame(BackupRun::STATUS_QUEUED, $run->refresh()->status);

        $this->artisan('backup:work', ['--once' => true])->assertSuccessful();

        $this->assertSame(BackupRun::STATUS_DONE, $run->refresh()->status);
    }
}
