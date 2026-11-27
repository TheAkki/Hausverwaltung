<?php

// KI-generiert

namespace Tests\Feature;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use App\Models\Group;
use App\Models\GroupDocumentWarning;
use App\Models\Lease;
use App\Models\User;
use App\Services\BackupService;
use App\Services\LeaseDocuments\DocumentWarningSettings;
use App\Services\LeaseDocuments\LeaseDocumentSlots;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\DocumentFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Dokumentenplatzhalter im Backup: Platzhalter und Beschreibung der Dokumente, die
 * Checkboxen je Mietvertrag und die Dokumenten-Warnung der Gruppe kommen mit; ungültige
 * Einträge einer manipulierten Datei fallen weg.
 */
class BackupDocumentSlotsTest extends TestCase
{
    use DocumentFixtures;
    use RefreshDatabase;

    /** Merker der persönlichen Gruppe im Backup (BackupService::PERSONAL_FLAG ist privat). */
    private const PERSONAL_FLAG = 'personal';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->user = User::factory()->create();
        $lease = $this->leaseWith($this->managementGroupOf($this->user));
        $this->slotDocument($lease, LeaseDocumentSlot::Contract, 'vertrag.pdf');
        app(LeaseDocumentSlots::class)->store($lease, UploadedFile::fake()->create('foto.jpg', 5, 'image/jpeg'), 'foto.jpg', null, 'Zähler');
        app(LeaseDocumentSlots::class)->updateChecks($lease, ['privacy' => false]);
        app(DocumentWarningSettings::class)->update($this->user->groups()->first(), ['privacy' => ['active' => true, 'warning_start' => 'lease_end']]);
    }

    /**
     * @return array<string, mixed>
     */
    private function exportedData(): array
    {
        $zip = new ZipArchive;
        $zip->open(app(BackupService::class)->export($this->user->fresh()));
        $data = json_decode((string) $zip->getFromName('backup.json'), true);
        $zip->close();
        $data['groups'][0][self::PERSONAL_FLAG] = false;

        return $data;
    }

    /**
     * Neues Archiv mit den Daten und den Dateien des ursprünglichen Exports.
     *
     * @param  array<string, mixed>  $data
     */
    private function importData(array $data): Group
    {
        $source = new ZipArchive;
        $source->open(app(BackupService::class)->export($this->user->fresh()));
        $path = tempnam(sys_get_temp_dir(), 'hv-test-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        for ($index = 0; $index < $source->numFiles; $index++) {
            $name = $source->getNameIndex($index);
            if ($name !== 'backup.json') {
                $zip->addFromString($name, (string) $source->getFromIndex($index));
            }
        }
        $source->close();
        $zip->addFromString('backup.json', json_encode($data));
        $zip->close();
        $before = Group::pluck('id');

        app(BackupService::class)->import($this->user->fresh(), $path);

        return Group::whereNotIn('id', $before)->sole();
    }

    private function leaseOf(Group $group): Lease
    {
        return Lease::whereHas('rentalUnit.managementUnit.managementGroup', fn ($q) => $q->where('user_group_id', $group->id))->sole();
    }

    /**
     * @return array<string, mixed>
     */
    private function exportedLease(array $data): array
    {
        return $data['groups'][0]['management_groups'][0]['management_units'][0]['rental_units'][0]['leases'][0];
    }

    public function test_the_export_contains_slots_checks_and_warnings(): void
    {
        $data = $this->exportedData();
        $lease = $this->exportedLease($data);

        $this->assertSame(['contract', null], array_column($lease['documents'], 'slot'));
        $this->assertSame([null, 'Zähler'], array_column($lease['documents'], 'description'));
        $this->assertSame(['privacy' => false], $lease['document_checks']);
        $this->assertSame(['privacy' => ['active' => true, 'warning_start' => 'lease_end']], $data['groups'][0]['document_warnings']);
    }

    public function test_importing_restores_them_in_the_new_group(): void
    {
        $group = $this->importData($this->exportedData());

        $lease = $this->leaseOf($group);
        $this->assertSame(LeaseDocumentSlot::Contract, $lease->documents()->where('original_name', 'vertrag.pdf')->sole()->slot);
        $this->assertSame('Zähler', $lease->documents()->where('original_name', 'foto.jpg')->sole()->description);
        $this->assertFalse(app(LeaseDocumentSlots::class)->checks($lease)['privacy']);
        $warning = GroupDocumentWarning::where('group_id', $group->id)->sole();
        $this->assertTrue($warning->active);
        $this->assertSame(DocumentWarningStart::LeaseEnd, $warning->warning_start);
    }

    public function test_invalid_entries_of_a_manipulated_file_are_dropped(): void
    {
        $data = $this->exportedData();
        $leasePath = &$data['groups'][0]['management_groups'][0]['management_units'][0]['rental_units'][0]['leases'][0];
        $leasePath['documents'][1]['slot'] = 'contract';
        $leasePath['documents'][1]['description'] = str_repeat('x', 300);
        $leasePath['documents'][0]['slot'] = 'ausweis';
        $leasePath['document_checks'] = ['privacy' => 'nein', 'ausweis' => false, 'contract' => false];
        $data['groups'][0]['document_warnings'] = ['ausweis' => ['active' => true], 'privacy' => 'an', 'contract' => ['active' => 'ja', 'warning_start' => 'bald'], 'deposit_payout' => ['active' => true]];
        unset($leasePath);

        $group = $this->importData($data);

        $lease = $this->leaseOf($group);
        $this->assertNull($lease->documents()->where('original_name', 'vertrag.pdf')->sole()->slot, 'Unbekannter Platzhalter.');
        $photo = $lease->documents()->where('original_name', 'foto.jpg')->sole();
        $this->assertSame(LeaseDocumentSlot::Contract, $photo->slot);
        $this->assertNull($photo->description, 'Platzhalter-Dokumente haben keine Beschreibung.');
        $this->assertSame(['contract' => false], $lease->documentChecks()->get()->mapWithKeys(fn ($check) => [$check->slot->value => $check->active])->all());
        $this->assertSame(['contract' => true, 'deposit_payout' => true], GroupDocumentWarning::where('group_id', $group->id)->orderBy('slot')->get()
            ->mapWithKeys(fn ($warning) => [$warning->slot->value => $warning->active])->all(), 'Ungültige Felder behalten den Standard.');
    }

    public function test_a_second_document_in_the_same_slot_becomes_an_other_document(): void
    {
        $data = $this->exportedData();
        $data['groups'][0]['management_groups'][0]['management_units'][0]['rental_units'][0]['leases'][0]['documents'][1]['slot'] = 'contract';
        $data['groups'][0]['management_groups'][0]['management_units'][0]['rental_units'][0]['leases'][0]['documents'][1]['description'] = '  Doppelt  ';

        $lease = $this->leaseOf($this->importData($data));

        $this->assertSame(LeaseDocumentSlot::Contract, $lease->documents()->where('original_name', 'vertrag.pdf')->sole()->slot);
        $photo = $lease->documents()->where('original_name', 'foto.jpg')->sole();
        $this->assertNull($photo->slot);
        $this->assertSame('Doppelt', $photo->description);
    }
}
