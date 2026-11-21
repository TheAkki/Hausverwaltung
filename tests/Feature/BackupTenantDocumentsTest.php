<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Tenant;
use App\Models\User;
use App\Services\BackupService;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Backup (Konzept.md "## API": "Alle angehängten Dateien"): Dokumente eines Mieters
 * gehen mit ins Archiv und kommen beim Import wieder an den Mieter.
 */
class BackupTenantDocumentsTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_NAME = 'Muster';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
    }

    private function tenantOf(User $user): Tenant
    {
        return Tenant::create([
            'user_group_id' => $user->personalGroup()->id, 'first_name' => 'Erika', 'last_name' => self::TENANT_NAME,
            'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);
    }

    /**
     * @param  array<int, mixed>  $documents  Dateieinträge des Mieters in backup.json
     * @param  array<string, string>  $files  Archivpfad unter files/ => Inhalt
     */
    private function backupFile(array $documents, array $files = []): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hv-backup-test-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('backup.json', json_encode([
            'format' => BackupService::FORMAT, 'version' => BackupService::VERSION, 'type' => 'user', 'profile' => [],
            'groups' => [[
                'name' => 'Importiert', 'members' => [],
                'tenants' => [[
                    'ref' => 1, 'last_name' => self::TENANT_NAME, 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
                    'documents' => $documents,
                ]],
            ]],
        ]));
        foreach ($files as $name => $contents) {
            $zip->addFromString("files/{$name}", $contents);
        }
        $zip->close();

        return $path;
    }

    private function import(User $user, string $path): void
    {
        try {
            app(BackupService::class)->import($user, $path);
        } finally {
            unlink($path);
        }
    }

    private function importedTenant(): Tenant
    {
        return Tenant::whereHas('userGroup', fn ($query) => $query->where('name', 'Importiert'))->sole();
    }

    // KI-generiert
    public function test_tenant_documents_survive_export_and_import(): void
    {
        $user = User::factory()->create();
        $tenant = $this->tenantOf($user);
        FileStorage::disk()->put('tenant-documents/a.pdf', '%PDF-ausweis');
        $tenant->documents()->create(['file_path' => 'tenant-documents/a.pdf', 'original_name' => 'Ausweis.pdf']);
        $tenant->documents()->create(['file_path' => 'tenant-documents/weg.pdf', 'original_name' => 'Fehlt.pdf']);

        $path = app(BackupService::class)->export($user);
        $this->import($user, $path);

        $copy = Tenant::where('last_name', self::TENANT_NAME)->where('id', '!=', $tenant->id)->sole();
        $documents = $copy->documents()->get();
        $this->assertSame(['Ausweis.pdf'], $documents->pluck('original_name')->all(), 'ein Dokument ohne Datei entfällt');
        $this->assertNotSame('tenant-documents/a.pdf', $documents->first()->file_path);
        $this->assertStringStartsWith(FileStorage::directory(FileStorage::TENANT_DOCUMENTS).'/', $documents->first()->file_path);
        $this->assertSame('%PDF-ausweis', FileStorage::disk()->get($documents->first()->file_path));
    }

    // KI-generiert
    public function test_malformed_document_entries_are_skipped(): void
    {
        $user = User::factory()->create();

        $this->import($user, $this->backupFile([
            'kein Eintrag',
            ['original_name' => 'ohne-pfad.pdf'],
            ['path' => ['kein', 'Text'], 'original_name' => 'pfad-als-liste.pdf'],
            ['path' => 'tenant-documents/nicht-im-archiv.pdf', 'original_name' => 'x.pdf'],
            ['path' => 'tenant-documents/ok.pdf', 'original_name' => ['kein', 'Text']],
        ], ['tenant-documents/ok.pdf' => '%PDF-ok']));

        $documents = $this->importedTenant()->documents()->get();
        $this->assertCount(1, $documents);
        $this->assertSame(basename($documents->first()->file_path), $documents->first()->original_name);
    }

    // KI-generiert
    public function test_documents_that_are_not_a_list_are_ignored(): void
    {
        $user = User::factory()->create();
        $path = $this->backupFile([]);
        $zip = new ZipArchive;
        $zip->open($path);
        $data = json_decode((string) $zip->getFromName('backup.json'), true);
        $data['groups'][0]['tenants'][0]['documents'] = 'kaputt';
        $zip->addFromString('backup.json', json_encode($data));
        $zip->close();

        $this->import($user, $path);

        $this->assertSame(0, $this->importedTenant()->documents()->count());
    }
}
