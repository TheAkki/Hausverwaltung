<?php

namespace Tests\Feature\Api;

use App\Models\ManagementGroup;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BackupEncryption;
use App\Services\BackupService;
use App\Support\BackupPasswordInput;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;
use ZipArchive;

// KI-generiert
/**
 * Verschlüsseltes Backup über die API (Konzept.md "### Verschlüsseltes Backup"):
 * encryption=aes-256 plus Header X-Backup-Password, nie ein Passwort in der Adresse,
 * nur über HTTPS oder vom eigenen Rechner aus.
 */
class BackupEncryptionApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.test';

    private const PASSWORD = 'ein-langes-test-passwort-123';

    /** Dokumentationsadresse (RFC 5737), also kein Loopback. */
    private const REMOTE_ADDRESS = '198.51.100.7';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        config(['app.admin_email' => self::ADMIN_EMAIL, 'backup.require_https' => true]);
    }

    private function exportUrl(string $route = 'api.backup.export', array $query = ['encryption' => BackupEncryption::METHOD_AES_256]): string
    {
        return route($route, $query);
    }

    private function withPassword(string $password = self::PASSWORD): array
    {
        return [BackupPasswordInput::HEADER => $password, 'Accept' => 'application/json'];
    }

    private function zipOf(TestResponse $response): ZipArchive
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($response->getFile()->getPathname()));

        return $zip;
    }

    private function upload(string $path): UploadedFile
    {
        return new UploadedFile($path, 'backup.zip', 'application/zip', null, true);
    }

    public function test_the_own_backup_is_aes_256_encrypted_with_the_header_password(): void
    {
        $user = $this->apiUser();
        $this->makeManagementGroup($user);

        $response = $this->get($this->exportUrl(), $this->withPassword())->assertOk()->assertDownload();

        $zip = $this->zipOf($response);
        $this->assertSame(ZipArchive::EM_AES_256, $zip->statName(BackupService::DATA_ENTRY)['encryption_method']);
        $this->assertFalse($zip->getFromName(BackupService::DATA_ENTRY));
        $zip->setPassword(self::PASSWORD);
        $data = json_decode((string) $zip->getFromName(BackupService::DATA_ENTRY), true);
        $zip->close();
        $this->assertSame('MG', $data['groups'][0]['management_groups'][0]['description']);
    }

    public function test_attached_files_are_encrypted_and_restored(): void
    {
        $user = $this->apiUser();
        $tenant = Tenant::create([
            'user_group_id' => $this->groupOf($user)->id, 'first_name' => 'Erika', 'last_name' => 'Beispiel',
            'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);
        FileStorage::disk()->put('tenant-documents/a.pdf', '%PDF-test');
        $tenant->documents()->create(['file_path' => 'tenant-documents/a.pdf', 'original_name' => 'Dokument.pdf']);

        $path = app(BackupService::class)->export($user->fresh(), self::PASSWORD);

        $zip = new ZipArchive;
        $zip->open($path);
        $this->assertSame(2, $zip->numFiles);
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $this->assertSame(ZipArchive::EM_AES_256, $zip->statIndex($index)['encryption_method']);
        }
        $zip->close();

        app(BackupService::class)->import($user->fresh(), $path, self::PASSWORD);
        @unlink($path);

        $copy = Tenant::where('last_name', 'Beispiel')->where('id', '!=', $tenant->id)->sole();
        $this->assertSame('%PDF-test', FileStorage::disk()->get($copy->documents()->sole()->file_path));
    }

    public function test_the_full_backup_can_be_encrypted_by_the_administrator(): void
    {
        Sanctum::actingAs(User::factory()->create(['email' => self::ADMIN_EMAIL]), ['*']);

        $response = $this->get($this->exportUrl('api.backup.export-full'), $this->withPassword())->assertOk();

        $zip = $this->zipOf($response);
        $zip->setPassword(self::PASSWORD);
        $this->assertSame('full', json_decode((string) $zip->getFromName(BackupService::DATA_ENTRY), true)['type']);
        $zip->close();
    }

    public function test_a_normal_user_gets_403_for_the_full_backup_before_any_password_check(): void
    {
        $this->apiUser();

        $this->get($this->exportUrl('api.backup.export-full'), $this->withPassword('kurz'))->assertForbidden();
    }

    public function test_the_encryption_parameter_needs_the_password_header(): void
    {
        $this->apiUser();

        $this->getJson($this->exportUrl())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(BackupPasswordInput::API_FIELD);
    }

    public function test_a_password_header_without_the_encryption_parameter_is_rejected(): void
    {
        $this->apiUser();

        $this->get(route('api.backup.export'), $this->withPassword())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('encryption');
    }

    public function test_an_unknown_encryption_method_is_rejected(): void
    {
        $this->apiUser();

        $this->get($this->exportUrl(query: ['encryption' => 'zipcrypto']), $this->withPassword())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('encryption');
    }

    public function test_a_too_short_password_is_rejected(): void
    {
        $this->apiUser();
        config(['backup.password_min_length' => 20]);

        $this->get($this->exportUrl(), $this->withPassword(str_repeat('x', 19)))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(BackupPasswordInput::API_FIELD);
    }

    public function test_a_too_long_password_is_rejected(): void
    {
        $this->apiUser();

        $this->get($this->exportUrl(), $this->withPassword(str_repeat('x', (int) config('backup.password_max_length') + 1)))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(BackupPasswordInput::API_FIELD);
    }

    public function test_a_password_in_the_url_is_rejected(): void
    {
        $this->apiUser();

        $this->getJson($this->exportUrl(query: ['encryption' => BackupEncryption::METHOD_AES_256, 'password' => self::PASSWORD]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(BackupPasswordInput::API_FIELD)
            ->assertDontSee(self::PASSWORD);
    }

    public function test_the_password_never_appears_in_the_error_response(): void
    {
        $this->apiUser();
        $short = 'geheim-aber-kurz';

        $this->get($this->exportUrl(), $this->withPassword($short))
            ->assertUnprocessable()
            ->assertDontSee($short);
    }

    public function test_plain_http_from_another_machine_is_refused(): void
    {
        $this->apiUser();

        $this->withServerVariables(['REMOTE_ADDR' => self::REMOTE_ADDRESS])
            ->get($this->exportUrl(), $this->withPassword())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(BackupPasswordInput::API_FIELD);
    }

    public function test_https_from_another_machine_is_accepted(): void
    {
        $this->apiUser();
        // Die Anwendung erzeugt relative Links; HTTPS kommt mit einer absoluten Adresse.
        $url = 'https://localhost'.$this->exportUrl();

        $this->withServerVariables(['REMOTE_ADDR' => self::REMOTE_ADDRESS])
            ->get($url, $this->withPassword())
            ->assertOk()
            ->assertDownload();
    }

    public function test_plain_http_is_accepted_when_https_is_switched_off(): void
    {
        $this->apiUser();
        config(['backup.require_https' => false]);

        $this->withServerVariables(['REMOTE_ADDR' => self::REMOTE_ADDRESS])
            ->get($this->exportUrl(), $this->withPassword())
            ->assertOk();
    }

    public function test_an_encrypted_backup_is_restored_with_the_header_password(): void
    {
        $user = $this->apiUser();
        $this->makeManagementGroup($user);
        $path = app(BackupService::class)->export($user->fresh(), self::PASSWORD);

        $this->post(route('api.backup.import'), ['backup' => $this->upload($path)], $this->withPassword())
            ->assertOk()
            ->assertJsonStructure(['message']);

        $this->assertSame(2, ManagementGroup::where('description', 'MG')->count());
    }

    public function test_an_encrypted_backup_without_password_is_rejected(): void
    {
        $user = $this->apiUser();
        $path = app(BackupService::class)->export($user->fresh(), self::PASSWORD);

        $this->post(route('api.backup.import'), ['backup' => $this->upload($path)], ['Accept' => 'application/json'])
            ->assertUnprocessable()
            ->assertJsonPath('errors.backup.0', __('Das Backup ist verschlüsselt. Bitte gib das Passwort an.'));
    }

    public function test_an_encrypted_backup_with_a_wrong_password_is_rejected(): void
    {
        $user = $this->apiUser();
        $this->makeManagementGroup($user);
        $path = app(BackupService::class)->export($user->fresh(), self::PASSWORD);

        $this->post(route('api.backup.import'), ['backup' => $this->upload($path)], $this->withPassword('ein-anderes-langes-passwort'))
            ->assertUnprocessable()
            ->assertJsonPath('errors.backup.0', __('Das Passwort für das Backup ist falsch.'));

        $this->assertSame(1, ManagementGroup::where('description', 'MG')->count());
    }

    public function test_an_unencrypted_backup_is_restored_even_if_a_password_is_sent(): void
    {
        $user = $this->apiUser();
        $this->makeManagementGroup($user);
        $path = app(BackupService::class)->export($user->fresh());

        $this->post(route('api.backup.import'), ['backup' => $this->upload($path)], $this->withPassword())->assertOk();
    }

    public function test_an_encrypted_archive_without_backup_json_reports_the_missing_file(): void
    {
        $this->apiUser();
        $path = tempnam(sys_get_temp_dir(), 'hv-test-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('anderes.txt', 'x');
        $zip->setEncryptionName('anderes.txt', ZipArchive::EM_AES_256, self::PASSWORD);
        $zip->close();

        $this->post(route('api.backup.import'), ['backup' => $this->upload($path)], $this->withPassword())
            ->assertUnprocessable()
            ->assertJsonPath('errors.backup.0', __('Im Archiv fehlt eine gültige backup.json.'));
    }

    public function test_imports_are_rate_limited_per_user(): void
    {
        $this->apiUser();
        config(['backup.import_attempts_per_minute' => 2]);

        $this->postJson(route('api.backup.import'), [])->assertUnprocessable();
        $this->postJson(route('api.backup.import'), [])->assertUnprocessable();
        $this->postJson(route('api.backup.import'), [])->assertTooManyRequests();
    }

    public function test_the_header_is_removed_from_the_request_after_reading(): void
    {
        $request = Request::create('/api/backup', 'GET', server: ['HTTP_X_BACKUP_PASSWORD' => self::PASSWORD]);

        $this->assertSame(self::PASSWORD, app(BackupPasswordInput::class)->fromHeader($request));
        $this->assertFalse($request->headers->has(BackupPasswordInput::HEADER));
        $this->assertFalse($request->server->has('HTTP_X_BACKUP_PASSWORD'));
    }
}
