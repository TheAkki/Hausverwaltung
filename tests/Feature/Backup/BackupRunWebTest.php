<?php

namespace Tests\Feature\Backup;

use App\Models\BackupRun;
use App\Models\User;
use App\Services\BackupService;
use App\Support\BackupPasswordInput;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BackupRunFixtures;
use Tests\TestCase;

// KI-generiert
class BackupRunWebTest extends TestCase
{
    use BackupRunFixtures, RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.test';

    private const PASSWORD = 'ein-langes-backup-passwort';

    protected function setUp(): void
    {
        parent::setUp();
        // Unabhängig von ADMIN_EMAIL in der .env (in der CI leer)
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->setUpBackupRuns();
    }

    public function test_the_form_starts_an_export_and_the_profile_lists_it(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->from(route('profile.edit'))->post(route('backup.exports.store'))
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHas('status', fn ($status) => str_contains($status, 'Backup gestartet'));

        $run = BackupRun::sole();
        $this->assertSame(BackupRun::STATUS_DONE, $run->status);

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('data-backup-runs', false)
            ->assertSee(route('backup.exports.download', $run), false)
            ->assertSee(route('backup.uploads.chunk', [BackupRun::URL_PLACEHOLDER, BackupRun::INDEX_PLACEHOLDER]), false)
            ->assertSee('Letzte Backups');
    }

    public function test_the_profile_shows_an_empty_list_and_no_foreign_runs(): void
    {
        $other = User::factory()->create();
        $this->actingAs($other)->post(route('backup.exports.store'));

        $this->actingAs(User::factory()->create())->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Noch keine Backups.')
            ->assertDontSee(BackupRun::sole()->id);
    }

    public function test_the_form_export_can_be_encrypted(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('backup.exports.store'), [
            BackupPasswordInput::EXPORT_FIELD => self::PASSWORD,
            BackupPasswordInput::EXPORT_CONFIRMATION_FIELD => self::PASSWORD,
        ])->assertRedirect();

        $this->assertTrue(BackupRun::sole()->encrypted);
    }

    public function test_a_password_mismatch_is_a_validation_error(): void
    {
        $this->actingAs(User::factory()->create())->post(route('backup.exports.store'), [
            BackupPasswordInput::EXPORT_FIELD => self::PASSWORD,
            BackupPasswordInput::EXPORT_CONFIRMATION_FIELD => 'etwas-ganz-anderes-passwort',
        ])->assertSessionHasErrors(BackupPasswordInput::EXPORT_FIELD);

        $this->assertSame(0, BackupRun::count());
    }

    public function test_a_busy_user_gets_the_message_at_the_export_field(): void
    {
        $user = User::factory()->create();
        BackupRun::create(['user_id' => $user->id, 'type' => BackupRun::TYPE_EXPORT, 'status' => BackupRun::STATUS_RUNNING]);

        $this->actingAs($user)->post(route('backup.exports.store'))
            ->assertSessionHasErrors([BackupPasswordInput::EXPORT_FIELD => 'Es läuft schon ein Backup. Warte, bis es fertig ist, oder brich einen offenen Upload ab.']);

        $this->actingAs($user)->postJson(route('backup.exports.store'))
            ->assertConflict()
            ->assertJsonPath('reason', 'busy');
    }

    public function test_json_export_and_full_export_rights(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson(route('backup.exports.store'))
            ->assertAccepted()
            ->assertJsonPath('data.status', BackupRun::STATUS_DONE)
            ->assertJsonPath('data.full', false);

        $this->actingAs($user)->post(route('backup.exports.store'), ['full' => '1'])->assertForbidden();

        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $this->actingAs($admin)->postJson(route('backup.exports.store'), ['full' => true])
            ->assertAccepted()
            ->assertJsonPath('data.full', true);
    }

    public function test_an_encrypted_backup_is_uploaded_in_chunks_with_the_password_from_the_form(): void
    {
        $user = User::factory()->create();
        $path = app(BackupService::class)->export($user, self::PASSWORD);
        $this->actingAs($user);

        $this->uploadInChunks($path, 'backup.')->assertUnprocessable()->assertJsonPath('reason', 'password');

        $run = BackupRun::sole();
        $this->postJson(route('backup.uploads.complete', $run), [BackupPasswordInput::IMPORT_FIELD => self::PASSWORD, 'mode' => 'replace'])
            ->assertAccepted()
            ->assertJsonPath('data.status', BackupRun::STATUS_DONE)
            ->assertJsonPath('data.mode', BackupRun::MODE_REPLACE);

        $this->getJson(route('backup.runs.index'))->assertOk()->assertJsonCount(1, 'data');
        $this->getJson(route('backup.runs.show', $run))->assertOk()->assertJsonPath('data.id', $run->id);
        $this->deleteJson(route('backup.uploads.destroy', $run))->assertNoContent();
        $this->assertModelMissing($run);
    }

    public function test_the_web_download_and_delete_of_an_export(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('backup.exports.store'));
        $run = BackupRun::sole();

        $this->get(route('backup.exports.download', $run))
            ->assertOk()
            ->assertHeader('content-disposition', 'attachment; filename=hausverwaltung-backup-'.$run->finished_at->format('Y-m-d').'.zip');

        $this->deleteJson(route('backup.uploads.destroy', $run))->assertNotFound();
        $this->deleteJson(route('backup.exports.destroy', $run))->assertNoContent();
        $this->get(route('backup.exports.download', $run))->assertNotFound();
    }

    public function test_guests_cannot_reach_the_runs(): void
    {
        $this->getJson(route('backup.runs.index'))->assertUnauthorized();
        $this->post(route('backup.exports.store'))->assertRedirect(route('login'));
    }

    public function test_validation_errors_of_fetch_requests_come_as_json(): void
    {
        $this->actingAs(User::factory()->create());

        $this->postJson(route('backup.uploads.store'), [])->assertUnprocessable()->assertJsonValidationErrors('size');
        $this->post(route('backup.uploads.store'), [])->assertRedirect();
    }

    public function test_a_read_token_lists_runs_but_cannot_start_an_export(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['read']);

        $this->getJson(route('api.backup.runs.index'))->assertOk();
        $this->postJson(route('api.backup.exports.store'))
            ->assertForbidden()
            ->assertJsonPath('required_ability', 'export');
        $this->postJson(route('api.backup.uploads.store'), ['size' => 10])
            ->assertForbidden()
            ->assertJsonPath('required_ability', 'write');
    }

    public function test_an_export_token_lists_runs_but_cannot_upload(): void
    {
        Sanctum::actingAs(User::factory()->create(), ['export']);

        $this->getJson(route('api.backup.runs.index'))->assertOk();
        $this->postJson(route('api.backup.exports.store'))->assertAccepted();
        $this->postJson(route('api.backup.uploads.store'), ['size' => 10])->assertForbidden();
    }
}
