<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Services\BackupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BackupJson;
use Tests\Feature\Accounts\AccountFixtures;
use Tests\TestCase;
use ZipArchive;

/**
 * Anlagegüter im Backup (Version 8, Konzept.md "#### Abschreibungen (AfA)"): Export und
 * Import mit Verweisen auf Verwaltungseinheit und Rechnung, ältere Backups ohne
 * Anlagegüter und ungültige Einträge.
 */
class BackupFixedAssetsTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeKontosystem(false);
    }

    /**
     * @param  (\Closure(array<mixed>): array<mixed>)|null  $change
     */
    private function roundTrip(?\Closure $change = null): void
    {
        $service = app(BackupService::class);
        $zipPath = $service->export($this->owner);

        if ($change !== null) {
            $zip = new ZipArchive;
            $zip->open($zipPath);
            $zip->addFromString(BackupService::DATA_ENTRY, json_encode($change(BackupJson::decode($zip))));
            $zip->close();
        }

        try {
            $service->import($this->owner, $zipPath);
        } finally {
            unlink($zipPath);
        }
    }

    private function restoredGroup(): ManagementGroup
    {
        return ManagementGroup::where('id', '!=', $this->managementGroup->id)->sole();
    }

    /**
     * @return array{0: FixedAsset, 1: FixedAsset}
     */
    private function makeAssets(): array
    {
        $unit = $this->managementGroup->managementUnits()->create(['street' => 'Weg 1', 'postal_code' => '1', 'city' => 'Ort']);
        $invoice = Invoice::create([
            'invoice_issuer_id' => InvoiceIssuer::create([
                'user_group_id' => $this->managementGroup->user_group_id, 'name' => 'Möbelhaus', 'street' => 'A', 'postal_code' => '1', 'city' => 'B',
            ])->id,
            'costable_type' => $unit->getMorphClass(), 'costable_id' => $unit->id,
            'invoice_date' => '2026-03-01', 'amount' => 6000, 'periodicity' => Invoice::PERIODICITY_ONCE,
        ]);
        $kitchen = FixedAsset::create([
            'management_group_id' => $this->managementGroup->id, 'management_unit_id' => $unit->id, 'invoice_id' => $invoice->id,
            'type' => FixedAsset::TYPE_MOVABLE, 'description' => 'Einbauküche', 'acquisition_date' => '2026-03-01',
            'acquisition_cost' => 6000, 'useful_life_years' => 10, 'disposal_date' => '2030-05-01',
            'disposal_type' => FixedAsset::DISPOSAL_SCRAPPING, 'notes' => 'Notiz',
        ]);
        $building = FixedAsset::create([
            'management_group_id' => $this->managementGroup->id, 'type' => FixedAsset::TYPE_BUILDING, 'description' => 'Gebäude',
            'acquisition_date' => '2020-01-01', 'acquisition_cost' => 200000, 'depreciation_rate' => 2,
        ]);

        return [$kitchen, $building];
    }

    // KI-generiert
    public function test_assets_survive_export_and_import_with_their_references(): void
    {
        $this->makeAssets();

        $this->roundTrip();

        $group = $this->restoredGroup();
        $kitchen = $group->fixedAssets()->where('description', 'Einbauküche')->sole();
        $building = $group->fixedAssets()->where('description', 'Gebäude')->sole();

        $this->assertSame($group->managementUnits()->sole()->id, $kitchen->management_unit_id);
        $this->assertSame($group->id, Invoice::findOrFail($kitchen->invoice_id)->managementGroup()->id);
        $this->assertSame(['2026-03-01', '6000.00', 10, '2030-05-01', FixedAsset::DISPOSAL_SCRAPPING, 'Notiz'], [
            $kitchen->acquisition_date->toDateString(), $kitchen->acquisition_cost, $kitchen->useful_life_years,
            $kitchen->disposal_date->toDateString(), $kitchen->disposal_type, $kitchen->notes,
        ]);
        $this->assertSame(['2.00', null, null, null], [$building->depreciation_rate, $building->useful_life_years, $building->invoice_id, $building->disposal_date]);
    }

    // KI-generiert
    public function test_the_backup_version_is_at_least_eight(): void
    {
        // Anlagegüter kamen mit Version 8; Version 9 lagert die Verwaltungsgruppen aus.
        $this->assertGreaterThanOrEqual(8, BackupService::VERSION);
    }

    // KI-generiert
    public function test_an_older_backup_without_assets_imports(): void
    {
        $this->makeAssets();

        $this->roundTrip(function (array $data) {
            foreach ($data['groups'][0]['management_groups'] as &$group) {
                unset($group['fixed_assets']);
            }
            $data['version'] = 7;

            return $data;
        });

        $this->assertSame(0, $this->restoredGroup()->fixedAssets()->count());
    }

    // KI-generiert
    public function test_unknown_references_are_dropped_and_non_arrays_are_skipped(): void
    {
        $this->makeAssets();

        $this->roundTrip(function (array $data) {
            foreach ($data['groups'][0]['management_groups'] as &$group) {
                $group['fixed_assets'][0]['invoice_ref'] = 999999;
                $group['fixed_assets'][0]['management_unit_ref'] = 999999;
                $group['fixed_assets'][] = 'kein Anlagegut';
            }

            return $data;
        });

        $kitchen = $this->restoredGroup()->fixedAssets()->where('description', 'Einbauküche')->sole();
        $this->assertNull($kitchen->invoice_id);
        $this->assertNull($kitchen->management_unit_id);
    }

    // KI-generiert
    public function test_an_invalid_asset_aborts_the_import_and_changes_nothing(): void
    {
        $this->makeAssets();
        $groupsBefore = ManagementGroup::count();

        try {
            $this->roundTrip(function (array $data) {
                foreach ($data['groups'][0]['management_groups'] as &$group) {
                    $group['fixed_assets'][1]['useful_life_years'] = 10; // zusätzlich zum Satz
                }

                return $data;
            });
            $this->fail('Der Import hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Ungültiges Anlagegut im Backup', $exception->getMessage());
        }

        $this->assertSame($groupsBefore, ManagementGroup::count());
    }
}
