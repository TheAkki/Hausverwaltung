<?php

namespace Tests\Feature;

use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\BackupEncryption;
use App\Services\BackupService;
use App\Support\BackupPasswordInput;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BackupJson;
use Tests\TestCase;
use ZipArchive;

// KI-generiert
/**
 * Verschlüsseltes Backup in der Weboberfläche (Profil → Backup): Passwort im
 * POST-Formular mit Bestätigung, Import mit Passwort, nie in der Session.
 */
class BackupEncryptionWebTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.test';

    private const PASSWORD = 'ein-langes-test-passwort-123';

    protected function setUp(): void
    {
        parent::setUp();
        // Unabhängig von ADMIN_EMAIL in der .env (in der CI leer)
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        Storage::fake(FileStorage::diskName());
    }

    private function userWithData(): User
    {
        $user = User::factory()->create();
        ManagementGroup::create(['description' => 'MG', 'user_group_id' => $user->personalGroup()->id]);

        return $user;
    }

    private function exportForm(string $password = self::PASSWORD, ?string $confirmation = null): array
    {
        return [
            BackupPasswordInput::EXPORT_FIELD => $password,
            BackupPasswordInput::EXPORT_CONFIRMATION_FIELD => $confirmation ?? $password,
        ];
    }

    private function backupData(TestResponse $response, ?string $password): array
    {
        $zip = new ZipArchive;
        $zip->open($response->getFile()->getPathname());

        if ($password !== null) {
            $zip->setPassword($password);
        }

        $data = BackupJson::decode($zip);
        $zip->close();

        return $data;
    }

    private function upload(string $path): UploadedFile
    {
        return new UploadedFile($path, 'backup.zip', 'application/zip', null, true);
    }

    public function test_the_form_export_with_password_is_encrypted(): void
    {
        $user = $this->userWithData();

        $response = $this->actingAs($user)->post(route('backup.export.submit'), $this->exportForm())->assertOk()->assertDownload();

        $zip = new ZipArchive;
        $zip->open($response->getFile()->getPathname());
        $this->assertSame(ZipArchive::EM_AES_256, $zip->statName(BackupService::DATA_ENTRY)['encryption_method']);
        $zip->close();
        $this->assertSame('MG', $this->backupData($response, self::PASSWORD)['groups'][0]['management_groups'][0]['description']);
    }

    public function test_the_form_export_without_password_stays_unencrypted(): void
    {
        $user = $this->userWithData();

        $response = $this->actingAs($user)->post(route('backup.export.submit'), $this->exportForm(''))->assertOk();

        $this->assertSame('user', $this->backupData($response, null)['type']);
    }

    public function test_the_administrator_can_encrypt_the_full_backup_and_others_cannot_get_it(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user)->post(route('backup.export-full.submit'), $this->exportForm())->assertForbidden();

        $admin = User::factory()->create(['email' => self::ADMIN_EMAIL]);
        $response = $this->actingAs($admin)->post(route('backup.export-full.submit'), $this->exportForm())->assertOk();

        $this->assertSame('full', $this->backupData($response, self::PASSWORD)['type']);
    }

    public function test_a_mismatching_confirmation_is_rejected_and_nothing_is_flashed(): void
    {
        $user = $this->userWithData();

        $this->actingAs($user)->from(route('profile.edit'))
            ->post(route('backup.export.submit'), $this->exportForm(self::PASSWORD, self::PASSWORD.'x'))
            ->assertRedirect()
            ->assertSessionHasErrors(BackupPasswordInput::EXPORT_FIELD);

        $this->assertSecretsNotInSession();
    }

    public function test_a_confirmation_without_password_is_rejected(): void
    {
        $user = $this->userWithData();

        $this->actingAs($user)->from(route('profile.edit'))
            ->post(route('backup.export.submit'), $this->exportForm('', self::PASSWORD))
            ->assertSessionHasErrors(BackupPasswordInput::EXPORT_FIELD);
    }

    public function test_a_too_short_password_is_rejected_without_flashing_it(): void
    {
        $user = $this->userWithData();

        $this->actingAs($user)->from(route('profile.edit'))
            ->post(route('backup.export.submit'), $this->exportForm('kurz'))
            ->assertSessionHasErrors(BackupPasswordInput::EXPORT_FIELD);

        $this->assertSecretsNotInSession();
    }

    public function test_a_password_in_the_address_of_the_get_link_is_rejected(): void
    {
        $user = $this->userWithData();

        $this->actingAs($user)->from(route('profile.edit'))
            ->get(route('backup.export', [BackupPasswordInput::EXPORT_FIELD => self::PASSWORD]))
            ->assertSessionHasErrors(BackupPasswordInput::EXPORT_FIELD);
    }

    public function test_an_encrypted_backup_is_imported_with_the_form_password(): void
    {
        $user = $this->userWithData();
        $path = app(BackupService::class)->export($user, self::PASSWORD);

        $this->actingAs($user)->from(route('profile.edit'))->post(route('backup.import'), [
            'backup' => $this->upload($path),
            BackupPasswordInput::IMPORT_FIELD => self::PASSWORD,
        ])->assertSessionHasNoErrors()->assertSessionHas('status');

        $this->assertSame(2, ManagementGroup::where('description', 'MG')->count());
    }

    public function test_a_wrong_import_password_shows_an_error_and_is_not_flashed(): void
    {
        $user = $this->userWithData();
        $path = app(BackupService::class)->export($user, self::PASSWORD);

        $this->actingAs($user)->from(route('profile.edit'))->post(route('backup.import'), [
            'backup' => $this->upload($path),
            BackupPasswordInput::IMPORT_FIELD => 'ein-anderes-langes-passwort',
        ])->assertSessionHasErrors(['backup' => __('Das Passwort für das Backup ist falsch.')]);

        $this->assertSecretsNotInSession();
        $this->assertSame(1, ManagementGroup::where('description', 'MG')->count());
    }

    public function test_a_failed_upload_validation_does_not_flash_the_import_password(): void
    {
        $user = $this->userWithData();

        $this->actingAs($user)->from(route('profile.edit'))->post(route('backup.import'), [
            BackupPasswordInput::IMPORT_FIELD => self::PASSWORD,
        ])->assertSessionHasErrors('backup');

        $this->assertSecretsNotInSession();
    }

    public function test_the_profile_page_offers_the_password_fields(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('name="'.BackupPasswordInput::EXPORT_FIELD.'"', false)
            ->assertSee('name="'.BackupPasswordInput::EXPORT_CONFIRMATION_FIELD.'"', false)
            ->assertSee('name="'.BackupPasswordInput::IMPORT_FIELD.'"', false)
            ->assertSee('minlength="'.app(BackupEncryption::class)->minimumPasswordLength().'"', false);
    }

    public function test_a_failing_encryption_leaves_no_archive_behind(): void
    {
        $user = $this->userWithData();
        $failing = new class extends BackupEncryption
        {
            protected function librarySupports(int $code): bool
            {
                return false;
            }
        };
        $before = glob(sys_get_temp_dir().'/hv-backup-*') ?: [];

        try {
            (new BackupService($failing))->export($user, self::PASSWORD);
            $this->fail('Der Export hätte scheitern müssen.');
        } catch (\RuntimeException $e) {
            $this->assertSame(__('Diese Installation kann keine verschlüsselten Backups schreiben (libzip ohne AES).'), $e->getMessage());
        }

        $this->assertSame([], array_values(array_diff(glob(sys_get_temp_dir().'/hv-backup-*') ?: [], $before)));
    }

    private function assertSecretsNotInSession(): void
    {
        $old = session()->get('_old_input', []);

        foreach (BackupPasswordInput::SECRET_FIELDS as $field) {
            $this->assertArrayNotHasKey($field, $old);
        }

        $this->assertStringNotContainsString(self::PASSWORD, serialize(session()->all()));
    }
}
