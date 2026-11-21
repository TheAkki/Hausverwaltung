<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\TenantDocument;
use App\Models\User;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * REST-API für Dokumente eines Mieters: hochladen, in GET /tenants/{tenant} sehen,
 * herunterladen und löschen – nur mit Zugriff auf den Mieter.
 */
class TenantDocumentControllerTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
    }

    // KI-generiert
    public function test_a_tenant_document_can_be_uploaded_listed_downloaded_and_deleted(): void
    {
        $tenant = $this->makeTenant($this->apiUser());

        $document = $this->post(route('api.tenants.documents.store', $tenant), [
            'file' => UploadedFile::fake()->createWithContent('ausweis.pdf', '%PDF-ausweis'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('original_name', 'ausweis.pdf')->json();

        $this->assertStringStartsWith(FileStorage::directory(FileStorage::TENANT_DOCUMENTS).'/', $document['file_path']);
        $this->getJson(route('api.tenants.show', $tenant))->assertJsonPath('documents.0.original_name', 'ausweis.pdf');

        $download = $this->get(route('api.tenant-documents.show', $document['id']))->assertOk();
        $this->assertSame('%PDF-ausweis', $download->streamedContent());
        $this->assertStringContainsString('attachment', (string) $download->headers->get('Content-Disposition'));

        $this->deleteJson(route('api.tenant-documents.destroy', $document['id']))->assertNoContent();
        FileStorage::disk()->assertMissing($document['file_path']);
        $this->assertNull(TenantDocument::find($document['id']));
    }

    // KI-generiert
    public function test_an_upload_needs_an_allowed_file(): void
    {
        $tenant = $this->makeTenant($this->apiUser());

        $this->postJson(route('api.tenants.documents.store', $tenant), [])
            ->assertUnprocessable()->assertJsonValidationErrors('file');
        $this->post(route('api.tenants.documents.store', $tenant), [
            'file' => UploadedFile::fake()->create('skript.php', 1, 'text/x-php'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('file');

        $this->assertSame(0, $tenant->documents()->count());
        $this->assertSame([], FileStorage::disk()->allFiles());
    }

    // KI-generiert
    public function test_documents_of_a_foreign_tenant_are_out_of_reach(): void
    {
        $foreign = $this->makeTenant(User::factory()->create());
        $document = $foreign->documents()->create(['file_path' => 'tenant-documents/x.pdf', 'original_name' => 'x.pdf']);
        FileStorage::disk()->put('tenant-documents/x.pdf', 'geheim');
        $this->apiUser();

        $this->post(route('api.tenants.documents.store', $foreign), [
            'file' => UploadedFile::fake()->create('v.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertForbidden();
        $this->getJson(route('api.tenant-documents.show', $document))->assertForbidden();
        $this->deleteJson(route('api.tenant-documents.destroy', $document))->assertForbidden();

        FileStorage::disk()->assertExists('tenant-documents/x.pdf');
        $this->assertSame(1, $foreign->documents()->count());
    }

    // KI-generiert
    public function test_a_document_without_its_file_is_not_found(): void
    {
        $tenant = $this->makeTenant($this->apiUser());
        $gone = $tenant->documents()->create(['file_path' => 'tenant-documents/weg.pdf', 'original_name' => 'weg.pdf']);

        $this->getJson(route('api.tenant-documents.show', $gone))->assertNotFound();
    }

    // KI-generiert
    public function test_deleting_the_tenant_removes_the_files_of_its_documents(): void
    {
        $tenant = $this->makeTenant($this->apiUser());
        $path = $this->post(route('api.tenants.documents.store', $tenant), [
            'file' => UploadedFile::fake()->create('schufa.pdf', 10, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertCreated()->json('file_path');

        $this->deleteJson(route('api.tenants.destroy', $tenant))->assertNoContent();

        FileStorage::disk()->assertMissing($path);
        $this->assertSame(0, TenantDocument::count());
    }
}
