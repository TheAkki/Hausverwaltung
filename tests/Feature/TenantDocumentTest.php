<?php

// KI-generiert

namespace Tests\Feature;

use App\Http\Controllers\FileDownloadController;
use App\Models\Tenant;
use App\Models\User;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Dokumente eines Mieters in der Oberfläche: auf der Detailseite hochladen, anzeigen,
 * herunterladen und entfernen – nur für Mitglieder der Gruppe des Mieters.
 */
class TenantDocumentTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $stranger;

    private Tenant $tenant;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());

        $this->owner = User::factory()->create();
        $this->stranger = User::factory()->create();
        $this->tenant = Tenant::create([
            'user_group_id' => $this->owner->personalGroup()->id, 'first_name' => 'Erika', 'last_name' => 'Muster',
            'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ]);
    }

    private function upload(User $user, string $name = 'ausweis.pdf'): TestResponse
    {
        return $this->actingAs($user)->post(route('tenants.documents.store', $this->tenant), [
            'file' => UploadedFile::fake()->create($name, 10, 'application/pdf'),
        ]);
    }

    // KI-generiert
    public function test_a_document_can_be_uploaded_shown_downloaded_and_removed(): void
    {
        $this->upload($this->owner)->assertRedirect(route('tenants.show', $this->tenant));
        $document = $this->tenant->documents()->firstOrFail();
        FileStorage::disk()->assertExists($document->file_path);

        $this->actingAs($this->owner)->get(route('tenants.show', $this->tenant))
            ->assertOk()->assertSee('ausweis.pdf')->assertSee(route('files.tenant-document', $document));
        $this->actingAs($this->owner)->get(route('files.tenant-document', $document))->assertOk();
        $this->actingAs($this->owner)->get(route('files.tenant-document', $document).'?'.FileDownloadController::INLINE.'=1')->assertOk();

        $this->actingAs($this->owner)->delete(route('tenant-documents.destroy', $document))
            ->assertRedirect(route('tenants.show', $this->tenant));
        $this->assertSame(0, $this->tenant->documents()->count());
        FileStorage::disk()->assertMissing($document->file_path);
    }

    // KI-generiert
    public function test_the_page_says_when_there_are_no_documents(): void
    {
        $this->actingAs($this->owner)->get(route('tenants.show', $this->tenant))
            ->assertOk()->assertSee('Keine Dokumente vorhanden.');
    }

    // KI-generiert
    public function test_a_forbidden_type_is_rejected(): void
    {
        $this->actingAs($this->owner)->post(route('tenants.documents.store', $this->tenant), [
            'file' => UploadedFile::fake()->create('makro.exe', 1, 'application/octet-stream'),
        ])->assertSessionHasErrors('file');

        $this->assertSame(0, $this->tenant->documents()->count());
    }

    // KI-generiert
    public function test_a_stranger_can_neither_upload_nor_download_nor_remove(): void
    {
        $this->upload($this->owner);
        $document = $this->tenant->documents()->firstOrFail();

        $this->upload($this->stranger)->assertForbidden();
        $this->actingAs($this->stranger)->get(route('files.tenant-document', $document))->assertForbidden();
        $this->actingAs($this->stranger)->delete(route('tenant-documents.destroy', $document))->assertForbidden();

        $this->assertSame(1, $this->tenant->documents()->count());
        FileStorage::disk()->assertExists($document->file_path);
    }

    // KI-generiert
    public function test_deleting_the_tenant_removes_its_files(): void
    {
        $this->upload($this->owner);
        $path = $this->tenant->documents()->value('file_path');

        $this->actingAs($this->owner)->delete(route('tenants.destroy', $this->tenant))->assertRedirect(route('tenants.index'));

        FileStorage::disk()->assertMissing($path);
    }

    // KI-generiert
    public function test_a_rolled_back_deletion_keeps_the_files(): void
    {
        $this->upload($this->owner);
        $path = $this->tenant->documents()->value('file_path');

        DB::beginTransaction();
        $this->tenant->delete();
        DB::rollBack();

        FileStorage::disk()->assertExists($path);
    }
}
