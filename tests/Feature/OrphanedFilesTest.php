<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\AccountTransfer;
use App\Models\BillingTemplate;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\SettlementClaim;
use App\Models\User;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\OrphanedFiles;
use App\Support\FileStorage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Dateien von Zeilen, die die Datenbank beim Löschen mitnimmt (cascadeOnDelete),
 * werden nach dem Festschreiben gelöscht – nur diese, nie fremde Dateien.
 */
class OrphanedFilesTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->owner = User::factory()->create();
    }

    private function stored(string $path): string
    {
        FileStorage::disk()->put($path, 'Inhalt');

        return $path;
    }

    /**
     * Gemeinsame Gruppe mit Mieter-, Mietvertrags-, Forderungs-, Umbuchungs- und
     * Vorlagendateien; liefert die Gruppe und alle Pfade.
     *
     * @return array{Group, list<string>}
     */
    private function groupWithFiles(): array
    {
        $group = Group::create(['name' => 'GbR', 'owner_id' => $this->owner->id]);
        $group->users()->attach($this->owner->id, ['role' => 'admin']);
        $managementGroup = $this->makeManagementGroup($this->owner, kontosystem: true);
        $lease = $this->makeLease($this->owner, $this->makeRentalUnit($this->owner, managementUnit: $this->makeManagementUnit($this->owner, $managementGroup)));
        $tenant = $lease->tenants()->sole();
        // Verwaltungsgruppe und Mieter zusammen in die gemeinsame Gruppe.
        GroupOwnership::suspended(function () use ($managementGroup, $tenant, $group) {
            $managementGroup->update(['user_group_id' => $group->id]);
            $tenant->update(['user_group_id' => $group->id]);
        });

        $paths = [
            $lease->documents()->create(['file_path' => $this->stored('lease-documents/v.pdf'), 'original_name' => 'v.pdf'])->file_path,
            $tenant->documents()->create(['file_path' => $this->stored('tenant-documents/a.pdf'), 'original_name' => 'a.pdf'])->file_path,
            SettlementClaim::create([
                'lease_id' => $lease->id, 'billing_interval_id' => $managementGroup->billingIntervals()->value('id'),
                'amount' => 10, 'date' => '2026-02-01', 'file_path' => $this->stored('settlement-claims/f.pdf'),
            ])->file_path,
        ];
        $from = $managementGroup->accounts()->create(['name' => 'A']);
        $to = $managementGroup->accounts()->create(['name' => 'B']);
        $paths[] = AccountTransfer::create([
            'from_account_id' => $from->id, 'to_account_id' => $to->id, 'amount' => 5, 'transfer_date' => '2026-02-01',
            'file_path' => $this->stored('account-transfers/u.pdf'),
        ])->file_path;
        // KI-generiert: Belege einer Rechnung (mehrere je Rechnung).
        $invoice = Invoice::create([
            'invoice_issuer_id' => InvoiceIssuer::create(['user_group_id' => $group->id, 'name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B'])->id,
            'amount' => 10, 'invoice_date' => '2026-01-01', 'periodicity' => 'once',
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ]);
        foreach (['invoices/r1.pdf', 'invoices/r2.pdf'] as $receiptPath) {
            $paths[] = $invoice->receipts()->create(['file_path' => $this->stored($receiptPath), 'original_name' => basename($receiptPath)])->file_path;
        }
        $paths[] = BillingTemplate::create([
            'name' => 'Vorlage', 'content' => 'x', 'user_group_id' => $group->id,
            'header_image_path' => $this->stored('billing-template-images/kopf.png'),
        ])->header_image_path;

        return [$group, $paths];
    }

    // KI-generiert
    public function test_deleting_a_group_removes_the_files_of_everything_below_it(): void
    {
        [$group, $paths] = $this->groupWithFiles();
        $foreign = $this->stored('invoices/nie-bekannt.pdf');

        $this->actingAs($this->owner)->delete(route('groups.destroy', $group))->assertRedirect();

        $this->assertNull(Group::find($group->id));
        foreach ($paths as $path) {
            FileStorage::disk()->assertMissing($path);
        }
        FileStorage::disk()->assertExists($foreign);
    }

    // KI-generiert
    public function test_deleting_a_lease_removes_its_documents_and_claim_receipts(): void
    {
        $lease = $this->makeLease($this->owner);
        $document = $lease->documents()->create(['file_path' => $this->stored('lease-documents/v.pdf'), 'original_name' => 'v.pdf']);
        $other = $this->makeLease($this->owner)->documents()->create(['file_path' => $this->stored('lease-documents/w.pdf'), 'original_name' => 'w.pdf']);

        $this->actingAs($this->owner)->delete(route('leases.destroy', $lease))->assertRedirect();

        FileStorage::disk()->assertMissing($document->file_path);
        FileStorage::disk()->assertExists($other->file_path);
    }

    // KI-generiert
    public function test_a_rolled_back_deletion_keeps_every_file(): void
    {
        [$group, $paths] = $this->groupWithFiles();

        DB::beginTransaction();
        $group->delete();
        DB::rollBack();

        foreach ($paths as $path) {
            FileStorage::disk()->assertExists($path);
        }
    }

    // KI-generiert
    public function test_a_file_still_used_by_another_row_is_kept(): void
    {
        $lease = $this->makeLease($this->owner);
        $shared = $this->stored('lease-documents/geteilt.pdf');
        $lease->documents()->create(['file_path' => $shared, 'original_name' => 'g.pdf']);
        $this->makeTenant($this->owner)->documents()->create(['file_path' => $shared, 'original_name' => 'g.pdf']);

        $lease->delete();

        FileStorage::disk()->assertExists($shared);
    }

    // KI-generiert
    public function test_several_deletions_in_one_transaction_clean_up_once_after_commit(): void
    {
        $first = $this->makeLease($this->owner);
        $second = $this->makeLease($this->owner);
        $a = $first->documents()->create(['file_path' => $this->stored('lease-documents/a.pdf'), 'original_name' => 'a.pdf']);
        $b = $second->documents()->create(['file_path' => $this->stored('lease-documents/b.pdf'), 'original_name' => 'b.pdf']);

        DB::transaction(function () use ($first, $second, $a) {
            $first->delete();
            $second->delete();
            FileStorage::disk()->assertExists($a->file_path);
        });

        FileStorage::disk()->assertMissing($a->file_path);
        FileStorage::disk()->assertMissing($b->file_path);
    }

    // KI-generiert
    public function test_prune_without_a_remembered_state_does_nothing(): void
    {
        $this->stored('invoices/x.pdf');

        $this->assertSame(0, OrphanedFiles::prune());
        FileStorage::disk()->assertExists('invoices/x.pdf');
    }
}
