<?php

namespace Tests\Feature\Backup;

use App\Models\BackupRun;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\Tenant;
use App\Models\User;
use App\Services\ApiTokens;
use App\Services\Backup\BackupArchive;
use App\Services\BackupEncryption;
use App\Support\BackupPasswordInput;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BackupJson;
use Tests\Concerns\BackupRunFixtures;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

// KI-generiert
class BackupRunApiTest extends TestCase
{
    use BackupRunFixtures, CreatesApiFixtures, RefreshDatabase;

    private const PREFIX = 'api.backup.';

    private const ADMIN_EMAIL = 'admin@example.test';

    private const PASSWORD = 'ein-langes-backup-passwort';

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpBackupRuns();
        config(['app.admin_email' => self::ADMIN_EMAIL, 'backup.require_https' => false]);
    }

    /** Ein Benutzer mit Verwaltungsgruppe, Mieter und einer Rechnung samt Beleg. */
    private function userWithData(): User
    {
        $user = $this->apiUser();
        $this->makeManagementGroup($user);
        $this->makeTenant($user, 'Backupmieter');
        $issuer = $this->makeIssuer($user);
        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id, 'amount' => 100, 'invoice_date' => '2026-01-10', 'description' => 'Beleg-Rechnung',
        ]);
        $invoice->receipts()->create([
            'file_path' => FileStorage::store(UploadedFile::fake()->createWithContent('rechnung.pdf', str_repeat('%PDF-1', 900)), FileStorage::INVOICES),
            'original_name' => 'rechnung.pdf',
        ]);

        return $user;
    }

    private function exportRun(array $body = [], array $headers = []): BackupRun
    {
        $response = $this->postJson(route(self::PREFIX.'exports.store'), $body, $headers)->assertAccepted();

        return BackupRun::findOrFail($response->json('data.id'));
    }

    public function test_an_export_runs_in_the_background_and_can_be_downloaded(): void
    {
        Sanctum::actingAs($this->userWithData(), ['*']);

        $run = $this->exportRun();

        $this->assertSame(BackupRun::STATUS_DONE, $run->status);
        $this->assertSame(100, $run->progress);
        $this->getJson(route(self::PREFIX.'runs.show', $run))
            ->assertOk()
            ->assertJsonPath('data.status', BackupRun::STATUS_DONE)
            ->assertJsonPath('data.download_url', route(self::PREFIX.'exports.download', $run));

        $download = $this->get(route(self::PREFIX.'exports.download', $run))->assertOk();
        $zip = $this->openZip($download->getFile()->getPathname());
        $data = BackupJson::decode($zip);
        $this->assertSame('Beleg-Rechnung', $data['groups'][0]['management_groups'][0]['invoices'][0]['description'] ?? null);
        $this->assertNotFalse($zip->locateName(BackupArchive::MANAGEMENT_GROUPS_FOLDER.'000001.json'));
        $zip->close();
    }

    public function test_the_export_file_is_removed_with_the_run(): void
    {
        Sanctum::actingAs($this->userWithData(), ['*']);
        $run = $this->exportRun();
        $file = $this->exportFile($run);
        $this->assertFileExists($file);

        $this->deleteJson(route(self::PREFIX.'exports.destroy', $run))->assertNoContent();

        $this->assertFileDoesNotExist($file);
        $this->assertModelMissing($run);
    }

    public function test_an_encrypted_export_needs_both_parameter_and_header(): void
    {
        Sanctum::actingAs($this->userWithData(), ['*']);

        $this->postJson(route(self::PREFIX.'exports.store'), ['encryption' => BackupEncryption::METHOD_AES_256])
            ->assertUnprocessable()->assertJsonValidationErrors(BackupPasswordInput::API_FIELD);

        $run = $this->exportRun(['encryption' => BackupEncryption::METHOD_AES_256], [BackupPasswordInput::HEADER => self::PASSWORD]);

        $this->assertTrue($run->encrypted);
        $zip = $this->openZip($this->exportFile($run));
        $this->assertFalse($zip->getFromName(BackupArchive::DATA_ENTRY));
        $zip->close();
    }

    public function test_only_the_administrator_starts_a_full_export(): void
    {
        Sanctum::actingAs($this->apiUser(), ['*']);
        $this->postJson(route(self::PREFIX.'exports.store'), ['full' => true])->assertForbidden();

        Sanctum::actingAs(User::factory()->create(['email' => self::ADMIN_EMAIL]), ['*']);
        $this->assertTrue($this->exportRun(['full' => true])->is_full);
    }

    public function test_a_second_backup_of_the_same_user_is_rejected_while_one_is_active(): void
    {
        Sanctum::actingAs($this->apiUser(), ['*']);
        $this->postJson(route(self::PREFIX.'uploads.store'), ['size' => 10])->assertCreated();

        $this->postJson(route(self::PREFIX.'exports.store'))
            ->assertConflict()
            ->assertJsonPath('reason', 'busy');
    }

    public function test_an_upload_in_chunks_imports_the_backup(): void
    {
        $user = $this->userWithData();
        Sanctum::actingAs($user, ['*']);
        $path = $this->exportFile($this->exportRun());
        $this->assertGreaterThan(1024, filesize($path), 'Das Archiv soll aus mehreren Teilen bestehen.');

        $response = $this->uploadInChunks($path, self::PREFIX)->assertAccepted();

        $response->assertJsonPath('data.status', BackupRun::STATUS_DONE);
        $this->assertStringContainsString('Gruppe(n) importiert', (string) $response->json('data.message'));
        $this->assertSame(2, Invoice::where('description', 'Beleg-Rechnung')->count());
        $this->assertSame(2, Tenant::where('last_name', 'Backupmieter')->count());
        $this->assertCount(0, glob($this->backupDirectory.'/uploads/*') ?: []);
    }

    public function test_adding_the_same_backup_twice_needs_a_confirmation(): void
    {
        Sanctum::actingAs($this->userWithData(), ['*']);
        $path = $this->exportFile($this->exportRun());
        $this->uploadInChunks($path, self::PREFIX)->assertAccepted();

        $second = $this->uploadInChunks($path, self::PREFIX);

        $second->assertConflict()->assertJsonPath('reason', 'duplicate');
        $run = BackupRun::where('status', BackupRun::STATUS_UPLOADED)->firstOrFail();

        $this->postJson(route(self::PREFIX.'uploads.complete', $run), ['confirm_duplicate' => true])
            ->assertAccepted()->assertJsonPath('data.status', BackupRun::STATUS_DONE);
        $this->assertSame(3, Invoice::where('description', 'Beleg-Rechnung')->count());
    }

    public function test_replacing_restores_the_own_group_instead_of_adding(): void
    {
        $user = $this->userWithData();
        Sanctum::actingAs($user, ['*']);
        $path = $this->exportFile($this->exportRun());
        $personal = $user->personalGroup();
        $this->makeTenant($user, 'Nach dem Backup');

        $this->uploadInChunks($path, self::PREFIX, [], ['mode' => BackupRun::MODE_REPLACE])
            ->assertAccepted()
            ->assertJsonPath('data.status', BackupRun::STATUS_DONE);

        $this->assertSame(1, Invoice::where('description', 'Beleg-Rechnung')->count());
        $this->assertSame(0, Tenant::where('last_name', 'Nach dem Backup')->count());
        $this->assertSame($personal->id, $user->fresh()->personalGroup()->id);
        $this->assertSame($personal->uuid, $user->fresh()->personalGroup()->uuid);
        $this->assertSame(1, ManagementGroup::count());
    }

    public function test_an_encrypted_upload_reports_a_wrong_password_at_once_and_can_be_retried(): void
    {
        Sanctum::actingAs($this->userWithData(), ['*']);
        $path = $this->exportFile($this->exportRun(['encryption' => BackupEncryption::METHOD_AES_256], [BackupPasswordInput::HEADER => self::PASSWORD]));

        $this->uploadInChunks($path, self::PREFIX, [BackupPasswordInput::HEADER => 'ein-ganz-falsches-passwort'])
            ->assertUnprocessable()
            ->assertJsonPath('reason', 'password');

        $run = BackupRun::where('status', BackupRun::STATUS_UPLOADED)->firstOrFail();
        $this->postJson(route(self::PREFIX.'uploads.complete', $run), [], [BackupPasswordInput::HEADER => self::PASSWORD])
            ->assertAccepted()
            ->assertJsonPath('data.status', BackupRun::STATUS_DONE);
    }

    public function test_a_chunk_with_a_wrong_checksum_or_size_changes_nothing(): void
    {
        Sanctum::actingAs($this->apiUser(), ['*']);
        $id = $this->postJson(route(self::PREFIX.'uploads.store'), ['size' => 1500])->json('data.id');

        $this->putChunk(self::PREFIX, $id, 0, str_repeat('a', 1024), [], hash('sha256', 'anders'))
            ->assertUnprocessable();
        $this->putChunk(self::PREFIX, $id, 0, str_repeat('a', 1000))->assertUnprocessable();
        $this->putChunk(self::PREFIX, $id, 1, str_repeat('a', 476))->assertConflict();
        $this->putChunk(self::PREFIX, $id, 0, str_repeat('a', 1024), [], 'keine-pruefsumme')->assertUnprocessable();

        $this->assertSame(0, BackupRun::findOrFail($id)->chunks_received);

        $this->putChunk(self::PREFIX, $id, 0, str_repeat('a', 1024))->assertOk()->assertJsonPath('data.chunks_received', 1);
        // Den letzten Teil noch einmal zu senden (Antwort verloren) ist erlaubt.
        $this->putChunk(self::PREFIX, $id, 0, str_repeat('a', 1024))->assertOk()->assertJsonPath('data.chunks_received', 1);
        $this->putChunk(self::PREFIX, $id, 1, str_repeat('b', 476))->assertOk()->assertJsonPath('data.status', BackupRun::STATUS_UPLOADED);
        $this->putChunk(self::PREFIX, $id, 1, str_repeat('b', 476))->assertOk()->assertJsonPath('data.status', BackupRun::STATUS_UPLOADED);
        $this->putChunk(self::PREFIX, $id, 0, str_repeat('a', 1024))->assertConflict();
        $this->assertSame(str_repeat('a', 1024).str_repeat('b', 476), file_get_contents($this->backupDirectory.'/uploads/'.$id.'.zip'));
    }

    public function test_an_incomplete_or_invalid_upload_is_not_imported(): void
    {
        Sanctum::actingAs($this->apiUser(), ['*']);
        $id = $this->postJson(route(self::PREFIX.'uploads.store'), ['size' => 1500])->json('data.id');
        $this->postJson(route(self::PREFIX.'uploads.complete', $id))->assertConflict();

        $small = $this->postJson(route(self::PREFIX.'uploads.store'), ['size' => 5]);
        $small->assertConflict();
        $this->deleteJson(route(self::PREFIX.'uploads.destroy', $id))->assertNoContent();

        $id = $this->postJson(route(self::PREFIX.'uploads.store'), ['size' => 5])->assertCreated()->json('data.id');
        $this->putChunk(self::PREFIX, $id, 0, 'kaputt')->assertUnprocessable();
        $this->putChunk(self::PREFIX, $id, 0, 'kein!')->assertOk();
        $this->postJson(route(self::PREFIX.'uploads.complete', $id))
            ->assertUnprocessable()
            ->assertJsonPath('message', 'Die Datei ist kein lesbares ZIP-Archiv.');
    }

    public function test_an_upload_larger_than_the_limit_is_rejected(): void
    {
        config(['backup.max_megabytes' => 1]);
        Sanctum::actingAs($this->apiUser(), ['*']);

        $this->postJson(route(self::PREFIX.'uploads.store'), ['size' => 2 * 1024 * 1024])->assertStatus(413);
        $this->postJson(route(self::PREFIX.'uploads.store'), ['size' => 0])->assertUnprocessable();
    }

    public function test_a_run_of_someone_else_is_not_found(): void
    {
        Sanctum::actingAs($this->userWithData(), ['*']);
        $run = $this->exportRun();

        Sanctum::actingAs(User::factory()->create(), ['*']);

        $this->getJson(route(self::PREFIX.'runs.show', $run))->assertNotFound();
        $this->get(route(self::PREFIX.'exports.download', $run))->assertNotFound();
        $this->deleteJson(route(self::PREFIX.'exports.destroy', $run))->assertNotFound();
        $this->getJson(route(self::PREFIX.'runs.index'))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_a_token_with_export_only_can_create_poll_download_and_remove_an_export(): void
    {
        $user = $this->userWithData();
        Sanctum::actingAs($user, [ApiTokens::ABILITY_EXPORT]);

        $run = $this->exportRun();

        $this->getJson(route(self::PREFIX.'runs.show', $run))->assertOk();
        $this->getJson(route(self::PREFIX.'runs.index'))->assertOk()->assertJsonCount(1, 'data');
        $this->get(route(self::PREFIX.'exports.download', $run))->assertOk();
        $this->deleteJson(route(self::PREFIX.'exports.destroy', $run))->assertNoContent();
        $this->postJson(route(self::PREFIX.'uploads.store'), ['size' => 10])->assertForbidden();
    }

    public function test_the_download_is_handed_to_nginx_when_sendfile_is_on(): void
    {
        config(['backup.sendfile' => true]);
        Sanctum::actingAs($this->userWithData(), ['*']);
        $run = $this->exportRun();

        $response = $this->get(route(self::PREFIX.'exports.download', $run))->assertOk();

        $response->assertHeader('X-Accel-Redirect', config('backup.sendfile_prefix').$run->id.'.zip');
        $this->assertSame('', $response->getContent());
    }

    public function test_an_expired_export_can_no_longer_be_downloaded(): void
    {
        Sanctum::actingAs($this->userWithData(), ['*']);
        $run = $this->exportRun();
        $run->update(['expires_at' => now()->subMinute()]);

        $this->get(route(self::PREFIX.'exports.download', $run))->assertNotFound();
        $this->getJson(route(self::PREFIX.'runs.show', $run))->assertJsonPath('data.download_url', null);
    }
}
