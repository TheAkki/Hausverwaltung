<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Group;
use App\Models\Invoice;
use App\Models\SettlementClaim;
use App\Models\Tag;
use App\Models\User;
use App\Services\BackupService;
use App\Services\Tags\RecordTags;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\TagFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Tags im Backup: alle Tags einer Gruppe (auch ungenutzte) und die Tags je Rechnung und
 * Forderung kommen mit und werden beim Import in der neuen Gruppe wiederhergestellt;
 * ungültige Einträge einer manipulierten Datei fallen weg.
 */
class BackupTagsTest extends TestCase
{
    use RefreshDatabase;
    use TagFixtures;

    /** Merker der persönlichen Gruppe im Backup (BackupService::PERSONAL_FLAG ist privat). */
    private const PERSONAL_FLAG = 'personal';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->user = User::factory()->create();
        $managementGroup = $this->managementGroupOf($this->user);
        app(RecordTags::class)->sync($this->invoiceIn($managementGroup), ['AA', 'Wasser']);
        app(RecordTags::class)->sync($this->claimOf($this->leaseIn($managementGroup)), ['AA']);
        app(RecordTags::class)->findOrCreate($this->user->groups()->first()->id, 'Ungenutzt');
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

        return $data;
    }

    private function importData(array $data): Group
    {
        $path = tempnam(sys_get_temp_dir(), 'hv-test-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('backup.json', json_encode($data));
        $zip->close();
        $before = Group::pluck('id');

        app(BackupService::class)->import($this->user->fresh(), $path);

        return Group::whereNotIn('id', $before)->sole();
    }

    public function test_the_export_contains_group_and_record_tags(): void
    {
        $group = $this->exportedData()['groups'][0];
        $managementGroup = $group['management_groups'][0];

        $this->assertEqualsCanonicalizing(['AA', 'Wasser', 'Ungenutzt'], $group['tags']);
        $this->assertSame(['AA', 'Wasser'], $managementGroup['invoices'][0]['tags']);
        $this->assertSame(['AA'], $managementGroup['management_units'][0]['rental_units'][0]['leases'][0]['settlement_claims'][0]['tags']);
    }

    public function test_importing_restores_the_tags_in_the_new_group(): void
    {
        $data = $this->exportedData();
        $data['groups'][0][self::PERSONAL_FLAG] = false;

        $group = $this->importData($data);

        $this->assertEqualsCanonicalizing(['AA', 'Wasser', 'Ungenutzt'], Tag::where('group_id', $group->id)->pluck('name')->all());
        $invoice = Invoice::whereHas('tags', fn ($q) => $q->where('group_id', $group->id))->sole();
        $this->assertSame(['AA', 'Wasser'], $invoice->tags()->pluck('name')->all());
        $claim = SettlementClaim::whereHas('tags', fn ($q) => $q->where('group_id', $group->id))->sole();
        $this->assertSame(['AA'], $claim->tags()->pluck('name')->all());
    }

    public function test_invalid_tags_of_a_manipulated_file_are_skipped(): void
    {
        $data = $this->exportedData();
        $data['groups'][0][self::PERSONAL_FLAG] = false;
        $data['groups'][0]['tags'] = ['Gut', 'a,b', ['x'], str_repeat('x', Tag::NAME_MAX_LENGTH + 1)];
        $data['groups'][0]['management_groups'][0]['invoices'][0]['tags'] = 'kein Array, sondern Text';
        unset($data['groups'][0]['management_groups'][0]['management_units'][0]['rental_units'][0]['leases'][0]['settlement_claims'][0]['tags']);

        $group = $this->importData($data);

        $this->assertEqualsCanonicalizing(['Gut', 'kein Array', 'sondern Text'], Tag::where('group_id', $group->id)->pluck('name')->all());
    }
}
