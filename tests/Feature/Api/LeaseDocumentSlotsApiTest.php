<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Enums\LeaseDocumentSlot;
use App\Models\Group;
use App\Models\GroupDocumentWarning;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Models\User;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\DocumentFixtures;
use Tests\TestCase;

/**
 * Dokumentenplatzhalter über die REST-API: Upload in Platzhalter, Zustand, Checkboxen,
 * Dokumenten-Warnung der Gruppe und die Liste "Fehlende Dokumente".
 */
class LeaseDocumentSlotsApiTest extends TestCase
{
    use DocumentFixtures;
    use RefreshDatabase;

    private User $user;

    private Group $group;

    private Lease $lease;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->travelTo('2026-06-15');
        $this->user = User::factory()->create();
        $this->group = $this->user->groups()->first();
        $this->lease = $this->leaseWith($this->managementGroupOf($this->user));
        Sanctum::actingAs($this->user, ['*']);
    }

    public function test_a_slot_upload_replaces_and_the_status_reports_every_slot(): void
    {
        $this->post(route('api.leases.documents.store', $this->lease), [
            'file' => UploadedFile::fake()->create('alt.pdf', 10, 'application/pdf'), 'slot' => 'contract',
        ])->assertCreated()->assertJsonPath('slot', 'contract');
        $this->post(route('api.leases.documents.store', $this->lease), [
            'file' => UploadedFile::fake()->create('neu.pdf', 10, 'application/pdf'), 'slot' => 'contract',
        ])->assertCreated();
        $this->post(route('api.leases.documents.store', $this->lease), [
            'file' => UploadedFile::fake()->create('foto.jpg', 10, 'image/jpeg'), 'description' => 'Zähler',
        ])->assertCreated()->assertJsonPath('slot', null)->assertJsonPath('description', 'Zähler');

        $this->getJson(route('api.leases.document-status', $this->lease))->assertOk()
            ->assertJsonCount(6)
            ->assertJsonPath('1.slot', 'contract')
            ->assertJsonPath('1.state', 'present')
            ->assertJsonPath('1.document.original_name', 'neu.pdf')
            ->assertJsonPath('2.state', 'missing')
            ->assertJsonPath('2.due_from', '2026-01-01')
            ->assertJsonPath('4.state', 'missing');
        $this->assertSame(2, LeaseDocument::count());
        $documents = $this->getJson(route('api.leases.show', $this->lease))->assertOk()->json('documents');
        $this->assertEqualsCanonicalizing([['neu.pdf', 'contract', null], ['foto.jpg', null, 'Zähler']],
            array_map(fn (array $document) => [$document['original_name'], $document['slot'], $document['description']], $documents));
    }

    public function test_checks_are_set_and_validated(): void
    {
        $this->putJson(route('api.leases.document-checks.update', $this->lease), ['checks' => ['contract' => false]])
            ->assertOk()->assertJsonPath('1.checked_by_lease', false)->assertJsonPath('1.state', 'unchecked');
        $this->putJson(route('api.leases.document-checks.update', $this->lease), ['checks' => ['ausweis' => true]])
            ->assertUnprocessable()->assertJsonValidationErrors('checks');
        $this->putJson(route('api.leases.document-checks.update', $this->lease), ['checks' => ['contract' => 'ja']])
            ->assertUnprocessable()->assertJsonValidationErrors('checks.contract');
    }

    public function test_members_read_the_warning_settings_and_admins_change_them(): void
    {
        $this->getJson(route('api.groups.document-warnings.index', $this->group))->assertOk()
            ->assertJsonCount(6)->assertJsonPath('0.slot', 'privacy')->assertJsonPath('0.active', false)
            ->assertJsonPath('4.warning_start', 'contract_stored');

        $this->putJson(route('api.groups.document-warnings.update', $this->group), [
            'warnings' => ['privacy' => ['active' => true, 'warning_start' => 'lease_start']],
        ])->assertOk()->assertJsonPath('0.active', true)->assertJsonPath('0.warning_start', 'lease_start');
        $this->putJson(route('api.groups.document-warnings.update', $this->group), ['warnings' => ['privacy' => ['warning_start' => 'bald']]])
            ->assertUnprocessable()->assertJsonValidationErrors('warnings.privacy.warning_start');

        $member = $this->memberOf($this->group, 'user');
        Sanctum::actingAs($member, ['*']);
        $this->getJson(route('api.groups.document-warnings.index', $this->group))->assertOk()->assertJsonPath('0.active', true);
        $this->putJson(route('api.groups.document-warnings.update', $this->group), ['warnings' => ['privacy' => ['active' => false]]])
            ->assertForbidden();
        $this->assertTrue(GroupDocumentWarning::sole()->active);

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->getJson(route('api.groups.document-warnings.index', $this->group))->assertForbidden();
    }

    public function test_the_missing_documents_list_and_foreign_leases(): void
    {
        $this->slotDocument($this->lease, LeaseDocumentSlot::HandoverMoveIn);

        $this->getJson(route('api.missing-documents.index'))->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.lease_id', $this->lease->id)
            ->assertJsonPath('0.slot', 'contract')
            ->assertJsonPath('0.rental_unit', 'Dokumentweg 1 – '.$this->lease->rentalUnit->label())
            ->assertJsonPath('0.due_from', '2026-01-01');

        Sanctum::actingAs(User::factory()->create(), ['*']);
        $this->getJson(route('api.missing-documents.index'))->assertOk()->assertExactJson([]);
        $this->getJson(route('api.leases.document-status', $this->lease))->assertForbidden();
        $this->putJson(route('api.leases.document-checks.update', $this->lease), ['checks' => ['contract' => false]])->assertForbidden();
    }

    public function test_a_read_only_token_cannot_change_checks(): void
    {
        Sanctum::actingAs($this->user, ['read']);

        $this->getJson(route('api.leases.document-status', $this->lease))->assertOk();
        $this->putJson(route('api.leases.document-checks.update', $this->lease), ['checks' => ['contract' => false]])->assertForbidden();
    }
}
