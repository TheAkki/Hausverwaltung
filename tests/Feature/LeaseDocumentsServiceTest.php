<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\AccountTransfer;
use App\Models\Lease;
use App\Models\SettlementClaim;
use App\Services\AttachedDocuments;
use App\Services\RecordReceipt;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * AttachedDocuments und RecordReceipt::attachPath(): Dateien aus dem Dateisystem
 * anhängen, wie es der Seeder tut, und FileStorage::assertAcceptablePath().
 */
class LeaseDocumentsServiceTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->directory = sys_get_temp_dir().'/hv-lease-docs-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory.'/*') ?: []);
        rmdir($this->directory);
        parent::tearDown();
    }

    private function localFile(string $name, string $contents = '%PDF-1.4'): string
    {
        $path = $this->directory.'/'.$name;
        file_put_contents($path, $contents);

        return $path;
    }

    private function lease(): Lease
    {
        return $this->makeLease($this->apiUser());
    }

    // KI-generiert
    public function test_attach_path_stores_the_file_under_its_name_once(): void
    {
        $lease = $this->lease();
        $path = $this->localFile('vertrag.pdf', '%PDF-vertrag');
        $service = app(AttachedDocuments::class);

        $first = $service->attachPath($lease, $path);
        $again = $service->attachPath($lease, $path);

        $this->assertSame($first->id, $again->id);
        $this->assertSame('vertrag.pdf', $first->original_name);
        $this->assertSame('%PDF-vertrag', FileStorage::disk()->get($first->file_path));
        $this->assertSame(1, $lease->documents()->count());
    }

    // KI-generiert
    public function test_documents_with_other_names_are_added(): void
    {
        $lease = $this->lease();
        $service = app(AttachedDocuments::class);

        $service->attachPath($lease, $this->localFile('a.pdf'));
        $service->attachPath($lease, $this->localFile('b.png', 'PNG'));

        $this->assertSame(['a.pdf', 'b.png'], $lease->documents()->orderBy('id')->pluck('original_name')->all());
    }

    // KI-generiert
    public function test_remove_deletes_file_and_record(): void
    {
        $lease = $this->lease();
        $document = app(AttachedDocuments::class)->attachPath($lease, $this->localFile('weg.pdf'));

        app(AttachedDocuments::class)->remove($document);

        FileStorage::disk()->assertMissing($document->file_path);
        $this->assertSame(0, $lease->documents()->count());
    }

    // KI-generiert
    public function test_tenant_documents_use_their_own_directory_once_per_name_and_can_be_removed(): void
    {
        $tenant = $this->makeTenant($this->apiUser());
        $service = app(AttachedDocuments::class);

        $first = $service->attachPath($tenant, $this->localFile('ausweis.pdf'));
        $again = $service->attachPath($tenant, $this->localFile('ausweis.pdf'));

        $this->assertSame($first->id, $again->id);
        $this->assertStringStartsWith(FileStorage::directory(FileStorage::TENANT_DOCUMENTS).'/', $first->file_path);
        $this->assertSame($tenant->id, $first->tenant->id);

        $service->remove($first);

        FileStorage::disk()->assertMissing($first->file_path);
        $this->assertSame(0, $tenant->documents()->count());
    }

    // KI-generiert
    public function test_a_forbidden_type_is_rejected_before_anything_is_stored(): void
    {
        $lease = $this->lease();

        try {
            app(AttachedDocuments::class)->attachPath($lease, $this->localFile('daten.exe', 'MZ'));
            $this->fail('Ein unzulässiger Dateityp muss abgelehnt werden.');
        } catch (\InvalidArgumentException $exception) {
            $this->assertStringContainsString('Das Dokument "daten.exe" hat keinen erlaubten Dateityp', $exception->getMessage());
        }

        $this->assertSame(0, $lease->documents()->count());
        $this->assertSame([], FileStorage::disk()->allFiles());
    }

    // KI-generiert
    public function test_a_missing_local_file_is_reported(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Die Datei "fehlt.pdf" wurde nicht gefunden.');

        FileStorage::assertAcceptablePath($this->directory.'/fehlt.pdf');
    }

    // KI-generiert
    public function test_the_extension_check_ignores_case(): void
    {
        FileStorage::assertAcceptablePath($this->localFile('SCAN.JPG', 'JPG'));

        $this->addToAssertionCount(1);
    }

    // KI-generiert
    public function test_record_receipt_attach_path_keeps_the_same_name_and_replaces_another(): void
    {
        $lease = $this->lease();
        $interval = $lease->rentalUnit->managementUnit->managementGroup->billingIntervals()->create([
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31',
        ]);
        $claim = SettlementClaim::create([
            'lease_id' => $lease->id, 'billing_interval_id' => $interval->id, 'date' => '2026-03-01', 'amount' => 10,
        ]);
        $receipt = app(RecordReceipt::class);

        $receipt->attachPath($claim, $this->localFile('bka.pdf'));
        $first = $claim->file_path;
        $receipt->attachPath($claim, $this->localFile('bka.pdf'));
        $this->assertSame($first, $claim->fresh()->file_path);

        $receipt->attachPath($claim, $this->localFile('bka-korrektur.pdf', '%PDF-neu'));

        $claim->refresh();
        $this->assertSame('bka-korrektur.pdf', $claim->file_original_name);
        FileStorage::disk()->assertMissing($first);
        $this->assertSame('%PDF-neu', FileStorage::disk()->get($claim->file_path));
    }

    // KI-generiert
    public function test_record_receipt_attach_path_rejects_a_forbidden_type(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Der Beleg "x.txt" hat keinen erlaubten Dateityp');

        app(RecordReceipt::class)->attachPath(new AccountTransfer, $this->localFile('x.txt', 'Text'));
    }
}
