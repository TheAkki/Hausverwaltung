<?php

// KI-generiert

namespace Tests\Feature;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use App\Models\Group;
use App\Models\GroupDocumentWarning;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\DocumentFixtures;
use Tests\TestCase;

/**
 * Dokumentenplatzhalter in der Weboberfläche (Konzept.md "#### Dokumente" und
 * "##### Überprüfung auf fehlende Dokumente"): Upload in Platzhalter und als weiteres
 * Dokument, Checkboxen im Mietvertrag, Einstellungen der Gruppe, Liste "Fehlende
 * Dokumente" und Hinweis auf dem Dashboard.
 */
class LeaseDocumentSlotsWebTest extends TestCase
{
    use DocumentFixtures;
    use RefreshDatabase;

    private const ADMIN_EMAIL = 'admin@example.org';

    private User $user;

    private Group $group;

    private ManagementGroup $managementGroup;

    private Lease $lease;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        config(['app.admin_email' => self::ADMIN_EMAIL]);
        $this->travelTo('2026-06-15');
        $this->user = User::factory()->create();
        $this->group = $this->user->groups()->first();
        $this->managementGroup = $this->managementGroupOf($this->user);
        $this->lease = $this->leaseWith($this->managementGroup);
    }

    private function upload(array $fields): TestResponse
    {
        return $this->actingAs($this->user)->post(route('leases.documents.store', $this->lease), [
            'file' => UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf'), ...$fields,
        ]);
    }

    public function test_the_lease_page_shows_every_slot_with_its_state(): void
    {
        $this->slotDocument($this->lease, LeaseDocumentSlot::Contract, 'vertrag.pdf');

        $this->actingAs($this->user)->get(route('leases.show', $this->lease))->assertOk()
            ->assertSee('data-document-slots', false)
            ->assertSeeInOrder(['DSGVO-Erklärung', 'von der Gruppe nicht geprüft', 'Mietvertrag', 'vertrag.pdf', 'vorhanden', 'Ersetzen'])
            ->assertSeeInOrder(['Übergabeprotokoll Einzug', 'fehlt seit 01.01.2026'])
            ->assertSeeInOrder(['Übergabeprotokoll Auszug', 'Warnung ab: Ende Mietvertrag'])
            ->assertSee('Keine weiteren Dokumente vorhanden.');
    }

    public function test_uploading_into_a_slot_replaces_its_file(): void
    {
        $old = $this->slotDocument($this->lease, LeaseDocumentSlot::Contract, 'alt.pdf');

        $this->upload(['slot' => 'contract'])->assertRedirect(route('leases.show', $this->lease).'#documents');

        $this->assertModelMissing($old);
        $this->assertSame(['scan.pdf'], $this->lease->documents()->pluck('original_name')->all());
        $this->assertSame(LeaseDocumentSlot::Contract, LeaseDocument::sole()->slot);
    }

    public function test_an_other_document_gets_a_description_and_shows_it(): void
    {
        $this->upload(['description' => 'Zählerstand Einzug'])->assertRedirect();

        $document = LeaseDocument::sole();
        $this->assertNull($document->slot);
        $this->assertSame('Zählerstand Einzug', $document->description);
        $this->get(route('leases.show', $this->lease))->assertSeeInOrder(['data-other-documents', 'scan.pdf', 'Zählerstand Einzug'], false);
    }

    public function test_invalid_uploads_are_rejected(): void
    {
        $this->upload(['slot' => 'ausweis'])->assertSessionHasErrors('slot');
        $this->upload(['description' => str_repeat('x', LeaseDocument::DESCRIPTION_MAX_LENGTH + 1)])->assertSessionHasErrors('description');
        $this->actingAs($this->user)->post(route('leases.documents.store', $this->lease), ['slot' => 'contract'])->assertSessionHasErrors('file');

        $this->assertSame(0, LeaseDocument::count());
    }

    public function test_the_checkboxes_are_saved_for_the_lease(): void
    {
        $this->actingAs($this->user)->put(route('leases.document-checks.update', $this->lease), [
            'checks' => ['contract' => '0', 'handover_move_in' => '1'],
        ])->assertRedirect(route('leases.show', $this->lease).'#documents')->assertSessionHas('lease-documents-status');

        $this->assertSame(['contract' => false, 'handover_move_in' => true], $this->lease->documentChecks()->orderBy('id')->get()
            ->mapWithKeys(fn ($check) => [$check->slot->value => $check->active])->all());
        $this->get(route('leases.show', $this->lease))->assertSeeInOrder(['data-document-slot="contract"', 'nicht geprüft'], false);
    }

    public function test_invalid_checkboxes_are_rejected(): void
    {
        $this->actingAs($this->user)->put(route('leases.document-checks.update', $this->lease), ['checks' => ['ausweis' => '1']])
            ->assertSessionHasErrors('checks');
        $this->put(route('leases.document-checks.update', $this->lease), ['checks' => ['contract' => 'vielleicht']])
            ->assertSessionHasErrors('checks.contract');
        $this->put(route('leases.document-checks.update', $this->lease), [])->assertSessionHasErrors('checks');

        $this->assertSame(0, $this->lease->documentChecks()->count());
    }

    public function test_other_users_can_neither_upload_nor_change_checks(): void
    {
        $stranger = User::factory()->create();

        $this->actingAs($stranger)->post(route('leases.documents.store', $this->lease), [
            'file' => UploadedFile::fake()->create('scan.pdf', 10, 'application/pdf'), 'slot' => 'contract',
        ])->assertForbidden();
        $this->put(route('leases.document-checks.update', $this->lease), ['checks' => ['contract' => '0']])->assertForbidden();
        $this->get(route('missing-documents.index'))->assertOk()->assertSee('Es fehlen keine Dokumente.');

        $this->assertSame(0, LeaseDocument::count());
        $this->assertSame(0, $this->lease->documentChecks()->count());
    }

    public function test_the_list_links_to_the_lease_and_the_dashboard_shows_the_count(): void
    {
        $this->actingAs($this->user)->get(route('missing-documents.index'))->assertOk()
            ->assertSeeInOrder(['data-missing-documents', '01.01.2026', 'Mietvertrag', 'Übergabeprotokoll Einzug'], false)
            ->assertSee(route('leases.show', $this->lease).'#documents', false);

        $this->get(route('dashboard'))->assertOk()->assertSee('data-missing-documents-hint', false)
            ->assertSee('Bei Mietverträgen fehlen 2 Dokumente.')->assertSee(route('missing-documents.index'));

        // Mit hinterlegtem Mietvertrag ist ab sofort die Kautionsbestätigung fällig.
        $this->slotDocument($this->lease, LeaseDocumentSlot::Contract);
        $this->get(route('dashboard'))->assertSee('Bei Mietverträgen fehlen 2 Dokumente.');

        $this->slotDocument($this->lease, LeaseDocumentSlot::HandoverMoveIn);
        $this->get(route('dashboard'))->assertSee('Bei einem Mietvertrag fehlt ein Dokument.');

        $this->slotDocument($this->lease, LeaseDocumentSlot::DepositReceipt);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('data-missing-documents-hint', false);
        $this->get(route('missing-documents.index'))->assertSee('Es fehlen keine Dokumente.');
    }

    public function test_group_admins_set_the_document_warning_of_their_group(): void
    {
        $this->actingAs($this->user)->get(route('groups.administration', $this->group))->assertOk()
            ->assertSee('data-document-warnings', false)
            ->assertSeeInOrder(['data-document-warning="privacy"', 'Erstellen'], false);

        $warnings = collect(LeaseDocumentSlot::cases())->mapWithKeys(fn (LeaseDocumentSlot $slot) => [
            $slot->value => ['active' => '0', 'warning_start' => $slot->defaultWarningStart()->value],
        ])->all();
        $warnings['privacy'] = ['active' => '1', 'warning_start' => DocumentWarningStart::LeaseStart->value];

        $this->put(route('groups.document-warnings.update', $this->group), ['warnings' => $warnings])
            ->assertRedirect(route('groups.administration', $this->group).'#document-warnings')
            ->assertSessionHas('group-administration-status');

        $privacy = GroupDocumentWarning::where('slot', 'privacy')->sole();
        $this->assertTrue($privacy->active);
        $this->assertSame(DocumentWarningStart::LeaseStart, $privacy->warning_start);
        $this->assertSame(1, GroupDocumentWarning::where('active', true)->count());
        $this->get(route('missing-documents.index'))->assertSeeInOrder(['DSGVO-Erklärung'])->assertDontSee('Übergabeprotokoll Einzug');
    }

    public function test_invalid_settings_and_members_are_rejected_while_the_administrator_may(): void
    {
        $this->actingAs($this->user)->put(route('groups.document-warnings.update', $this->group), [
            'warnings' => ['privacy' => ['warning_start' => 'morgen']],
        ])->assertSessionHasErrors('warnings.privacy.warning_start');
        $this->put(route('groups.document-warnings.update', $this->group), ['warnings' => ['ausweis' => ['active' => '1']]])
            ->assertSessionHasErrors('warnings');
        $this->put(route('groups.document-warnings.update', $this->group), ['warnings' => ['privacy' => ['farbe' => 'rot']]])
            ->assertSessionHasErrors('warnings.privacy');

        $this->actingAs($this->memberOf($this->group, 'user'))
            ->put(route('groups.document-warnings.update', $this->group), ['warnings' => ['privacy' => ['active' => '1']]])
            ->assertForbidden();
        $this->assertSame(0, GroupDocumentWarning::count());

        $this->actingAs(User::factory()->create(['email' => self::ADMIN_EMAIL]))
            ->put(route('groups.document-warnings.update', $this->group), ['warnings' => ['privacy' => ['active' => '1']]])
            ->assertRedirect();
        $this->assertSame(DocumentWarningStart::Created, GroupDocumentWarning::sole()->warning_start, 'Nicht genannte Felder behalten ihren Wert.');
    }

    public function test_a_coupled_lease_says_that_its_documents_are_not_checked(): void
    {
        $parking = $this->leaseWith($this->managementGroup, ['coupled_to_lease_id' => $this->lease->id], 'Stellplatzweg 1');

        $this->actingAs($this->user)->get(route('leases.show', $parking))->assertOk()
            ->assertSee('data-coupled-lease-documents', false)
            ->assertSeeInOrder(['data-document-slot="contract"', 'gekoppelt, nicht geprüft'], false)
            ->assertDontSee('data-document-missing', false);
        $this->get(route('leases.show', $this->lease))->assertDontSee('data-coupled-lease-documents', false);
        $this->get(route('missing-documents.index'))->assertDontSee('Stellplatzweg 1');
    }
}
