<?php

// KI-generiert

namespace Tests\Feature;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use App\Models\Group;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\LeaseDocuments\DocumentWarningSettings;
use App\Services\LeaseDocuments\LeaseDocumentSlots;
use App\Services\LeaseDocuments\MissingDocuments;
use App\Services\LeaseDocuments\SlotStatus;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\DocumentFixtures;
use Tests\TestCase;

/**
 * Auswertung der Dokumentenplatzhalter (Konzept.md "#### Dokumente"): Ein Platzhalter
 * fehlt, wenn die Gruppe ihn prüft, die Checkbox im Mietvertrag gesetzt ist, keine Datei
 * da ist und "Warnung ab" erreicht ist – nur für sichtbare Mietverträge.
 */
class MissingDocumentsTest extends TestCase
{
    use DocumentFixtures;
    use RefreshDatabase;

    private const TODAY = '2026-06-15';

    private User $user;

    private Group $group;

    private ManagementGroup $managementGroup;

    private MissingDocuments $missing;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->travelTo(self::TODAY);
        $this->user = User::factory()->create();
        $this->group = $this->user->groups()->first();
        $this->managementGroup = $this->managementGroupOf($this->user);
        $this->missing = app(MissingDocuments::class);
    }

    /**
     * @return array<string, string> Platzhalter-Wert => Zustand
     */
    private function states(Lease $lease): array
    {
        return array_map(fn (SlotStatus $status) => $status->state(), $this->missing->forLease($lease->fresh()));
    }

    public function test_the_defaults_warn_from_lease_start_contract_and_lease_end(): void
    {
        $lease = $this->leaseWith($this->managementGroup, ['start_date' => '2026-01-01']);

        $this->assertSame([
            'privacy' => SlotStatus::UNCHECKED,
            'contract' => SlotStatus::MISSING,
            'handover_move_in' => SlotStatus::MISSING,
            'handover_move_out' => SlotStatus::PENDING,
            'deposit_receipt' => SlotStatus::PENDING,
            'deposit_payout' => SlotStatus::UNCHECKED,
        ], $this->states($lease));
        $this->assertSame('2026-01-01', $this->missing->forLease($lease)['contract']->dueFrom->toDateString());
    }

    public function test_a_stored_contract_starts_the_deposit_warning_even_without_a_deposit_amount(): void
    {
        $lease = $this->leaseWith($this->managementGroup, ['deposit_amount' => null]);
        $this->travelTo('2026-02-01');
        $this->slotDocument($lease, LeaseDocumentSlot::Contract, 'vertrag.pdf');
        $this->travelTo(self::TODAY);

        $states = $this->states($lease);
        $this->assertSame(SlotStatus::PRESENT, $states['contract']);
        $this->assertSame(SlotStatus::MISSING, $states['deposit_receipt']);
        $this->assertSame('2026-02-01', $this->missing->forLease($lease)['deposit_receipt']->dueFrom->toDateString());
    }

    public function test_a_future_start_and_an_ended_lease(): void
    {
        $future = $this->leaseWith($this->managementGroup, ['start_date' => '2026-07-01']);
        $ended = $this->leaseWith($this->managementGroup, ['start_date' => '2025-01-01', 'end_date' => '2026-06-15'], 'Altweg 2');

        $this->assertSame(SlotStatus::PENDING, $this->states($future)['contract']);
        $this->assertSame(SlotStatus::MISSING, $this->states($ended)['handover_move_out'], 'Am letzten Tag ist das Ende erreicht.');
    }

    public function test_group_settings_and_the_lease_checkbox_decide_what_is_checked(): void
    {
        $lease = $this->leaseWith($this->managementGroup);
        app(DocumentWarningSettings::class)->update($this->group, [
            'privacy' => ['active' => true],
            'contract' => ['active' => false],
            'handover_move_in' => ['warning_start' => DocumentWarningStart::LeaseEnd->value],
        ]);
        app(LeaseDocumentSlots::class)->updateChecks($lease, ['privacy' => '0']);

        $states = $this->states($lease);
        $this->assertSame(SlotStatus::UNCHECKED, $states['privacy'], 'Checkbox aus.');
        $this->assertSame(SlotStatus::UNCHECKED, $states['contract'], 'Von der Gruppe abgeschaltet.');
        $this->assertSame(SlotStatus::PENDING, $states['handover_move_in'], 'Ohne Vertragsende kein Zeitpunkt.');
        $this->assertTrue($this->missing->forLease($lease)['privacy']->checkedByGroup);
        $this->assertFalse($this->missing->forLease($lease)['privacy']->checkedByLease);

        app(LeaseDocumentSlots::class)->updateChecks($lease, ['privacy' => true]);
        $this->assertSame(SlotStatus::MISSING, $this->states($lease)['privacy'], 'Erstellen: sofort fällig.');
    }

    public function test_the_list_holds_only_missing_documents_of_visible_leases_oldest_first(): void
    {
        $newer = $this->leaseWith($this->managementGroup, ['start_date' => '2026-03-01'], 'Neuweg 1');
        $older = $this->leaseWith($this->managementGroup, ['start_date' => '2025-05-01'], 'Altweg 1');
        $this->slotDocument($older, LeaseDocumentSlot::HandoverMoveIn);
        $foreign = $this->leaseWith($this->managementGroupOf(User::factory()->create()), [], 'Fremdweg 1');

        $list = $this->missing->forUser($this->user);

        $this->assertSame(
            [[$older->id, 'contract'], [$newer->id, 'contract'], [$newer->id, 'handover_move_in']],
            $list->map(fn (SlotStatus $status) => [$status->lease->id, $status->slot->value])->all(),
        );
        $this->assertFalse($list->contains(fn (SlotStatus $status) => $status->lease->is($foreign)));
        $this->assertSame([], $this->missing->forUser(User::factory()->create())->all());
    }

    public function test_settings_of_several_groups_are_kept_apart(): void
    {
        $other = Group::create(['name' => 'GbR', 'owner_id' => $this->user->id]);
        $other->users()->syncWithoutDetaching([$this->user->id => ['role' => 'admin']]);
        $this->leaseWith($this->managementGroup);
        $this->leaseWith($this->managementGroupOf($this->user, $other), [], 'GbR-Weg 1');
        app(DocumentWarningSettings::class)->update($other, ['contract' => ['active' => false], 'handover_move_in' => ['active' => false]]);

        $this->assertSame(2, $this->missing->forUser($this->user)->count(), 'Nur die persönliche Gruppe meldet Mietvertrag und Einzugsprotokoll.');
    }

    public function test_a_new_upload_replaces_the_slot_file_and_other_documents_keep_their_description(): void
    {
        $lease = $this->leaseWith($this->managementGroup);
        $slots = app(LeaseDocumentSlots::class);
        $first = $this->slotDocument($lease, LeaseDocumentSlot::Contract, 'alt.pdf');
        $second = $this->slotDocument($lease, LeaseDocumentSlot::Contract, 'neu.pdf');
        $other = $slots->store($lease, UploadedFile::fake()->create('foto.jpg', 5, 'image/jpeg'), 'foto.jpg', null, '  Zählerstand  ');
        $ignored = $slots->store($lease, UploadedFile::fake()->create('x.pdf', 5, 'application/pdf'), 'x.pdf', LeaseDocumentSlot::Privacy, 'nur für weitere');

        $this->assertModelMissing($first);
        FileStorage::disk()->assertMissing($first->file_path);
        $this->assertSame(['neu.pdf', 'foto.jpg', 'x.pdf'], $lease->documents()->orderBy('id')->pluck('original_name')->all());
        $this->assertSame(LeaseDocumentSlot::Contract, $second->fresh()->slot);
        $this->assertSame('Zählerstand', $other->description);
        $this->assertNull($ignored->description);
    }

    public function test_the_status_array_of_the_api(): void
    {
        $lease = $this->leaseWith($this->managementGroup);
        $this->slotDocument($lease, LeaseDocumentSlot::Contract, 'vertrag.pdf');

        $status = $this->missing->forLease($lease->fresh())['contract']->toArray();

        $this->assertSame('present', $status['state']);
        $this->assertSame('vertrag.pdf', $status['document']['original_name']);
        $this->assertSame('lease_start', $status['warning_start']);
        $this->assertSame('2026-01-01', $status['due_from']);
        $this->assertNull($this->missing->forLease($lease)['handover_move_out']->toArray()['due_from']);
    }

    public function test_checks_and_warnings_belong_to_their_lease_and_group(): void
    {
        $lease = $this->leaseWith($this->managementGroup);
        app(LeaseDocumentSlots::class)->updateChecks($lease, ['privacy' => false]);
        app(DocumentWarningSettings::class)->update($this->group, ['privacy' => ['active' => true]]);

        $this->assertTrue($lease->documentChecks()->sole()->lease->is($lease));
        $this->assertTrue($this->group->documentWarnings()->sole()->group->is($this->group));
    }

    /** Konzept.md "#### Dokumente": Gekoppelte Mietverträge werden nicht berücksichtigt. */
    public function test_coupled_leases_are_never_checked(): void
    {
        $flat = $this->leaseWith($this->managementGroup);
        $parking = $this->leaseWith($this->managementGroup, ['coupled_to_lease_id' => $flat->id], 'Stellplatzweg 1');
        $this->slotDocument($parking, LeaseDocumentSlot::Contract, 'stellplatz.pdf');

        $states = $this->states($parking);
        $this->assertSame(SlotStatus::PRESENT, $states['contract'], 'Hochladen bleibt möglich.');
        $this->assertSame([SlotStatus::UNCHECKED], array_values(array_unique(array_diff_key($states, ['contract' => true]))));
        $this->assertTrue($this->missing->forLease($parking)['handover_move_in']->toArray()['coupled']);
        $this->assertFalse($this->missing->forLease($flat)['handover_move_in']->toArray()['coupled']);
        $this->assertFalse($this->missing->forUser($this->user)->contains(fn (SlotStatus $status) => $status->lease->is($parking)));
        $this->assertTrue($this->missing->forUser($this->user)->contains(fn (SlotStatus $status) => $status->lease->is($flat)));
    }
}
