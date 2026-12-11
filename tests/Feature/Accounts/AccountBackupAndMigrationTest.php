<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountTransfer;
use App\Models\SettlementClaim;
use App\Services\BackupService;
use App\Services\FinancialOverviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

/**
 * Startdatum und Saldenbuchungen im Backup, das Startdatum vorhandener Konten aus der
 * Migration und Initial-/Saldenbuchungen in der Grobübersicht.
 */
class AccountBackupAndMigrationTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    private const MIGRATION = 'database/migrations/2026_11_22_000002_add_start_date_to_accounts_and_create_account_balance_bookings.php';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeKontosystem();
    }

    /**
     * @return array<string, mixed> die exportierte Verwaltungsgruppe aus backup.json
     */
    private function exportedManagementGroup(string $zipPath): array
    {
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $backup = json_decode($zip->getFromName('backup.json'), true);
        $zip->close();

        return collect($backup['groups'])->flatMap(fn (array $group) => $group['management_groups'] ?? [])
            ->firstWhere('description', $this->managementGroup->description);
    }

    public function test_start_date_and_balance_bookings_survive_export_and_import(): void
    {
        $account = $this->makeAccount('Giro', 500.0, '2025-03-01');
        $account->balanceBookings()->create(['booking_date' => '2025-12-31', 'position' => 'end', 'balance' => 640.5, 'comment' => 'Auszug']);

        $zipPath = app(BackupService::class)->export($this->owner);
        $exported = $this->exportedManagementGroup($zipPath);
        $this->assertSame('2025-03-01', $exported['accounts'][0]['start_date']);
        $this->assertSame([['account_ref' => $account->id, 'booking_date' => '2025-12-31', 'position' => 'end', 'balance' => '640.50', 'comment' => 'Auszug']],
            $exported['account_balance_bookings']);

        app(BackupService::class)->import($this->owner, $zipPath);
        unlink($zipPath);

        $restored = Account::whereKeyNot($account->id)->sole();
        $this->assertSame(['2025-03-01', '500.00'], [$restored->start_date->toDateString(), $restored->initial_balance]);
        $this->assertSame(['2025-12-31', 'end', '640.50', 'Auszug'], [
            $restored->balanceBookings->sole()->booking_date->toDateString(), $restored->balanceBookings->sole()->position,
            $restored->balanceBookings->sole()->balance, $restored->balanceBookings->sole()->comment,
        ]);
    }

    // KI-generiert: Das Konto einer Forderung bleibt erhalten; ein Backup ohne Konto (vor Version 5) bekommt das Defaultkonto.
    public function test_the_account_of_a_settlement_claim_survives_export_and_import(): void
    {
        $giro = $this->makeAccount('Giro');
        $giro->update(['is_default' => true]);
        $reserve = $this->makeAccount('Rücklage');
        SettlementClaim::create([
            'lease_id' => $this->makeLease()->id, 'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'date' => '2026-03-01', 'amount' => -30, 'booking_date' => '2026-03-10', 'account_id' => $reserve->id,
        ]);
        $zipPath = app(BackupService::class)->export($this->owner);
        $this->assertSame($reserve->id, $this->exportedClaims($zipPath)[0]['account_ref']);

        app(BackupService::class)->import($this->owner, $zipPath);
        $this->withoutClaimAccounts($zipPath);
        app(BackupService::class)->import($this->owner, $zipPath);
        unlink($zipPath);

        $restored = SettlementClaim::orderBy('id')->with('account')->get()->slice(1)->map(fn ($claim) => $claim->account?->name);
        $this->assertSame(['Rücklage', 'Giro'], $restored->values()->all());
        $this->assertNotContains($reserve->id, SettlementClaim::orderBy('id')->get()->slice(1)->pluck('account_id')->all());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function exportedClaims(string $zipPath): array
    {
        return collect($this->exportedManagementGroup($zipPath)['management_units'])
            ->flatMap(fn (array $unit) => $unit['rental_units'])->flatMap(fn (array $unit) => $unit['leases'])
            ->flatMap(fn (array $lease) => $lease['settlement_claims'])->values()->all();
    }

    /** Macht aus dem Backup eines vor Version 5: Forderungen ohne "account_ref". */
    private function withoutClaimAccounts(string $zipPath): void
    {
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $backup = json_decode($zip->getFromName('backup.json'), true);
        $zip->addFromString('backup.json', json_encode($this->stripClaimAccounts($backup)));
        $zip->close();
    }

    /**
     * @param  array<mixed>  $node
     * @return array<mixed>
     */
    private function stripClaimAccounts(array $node): array
    {
        foreach ($node as $key => $value) {
            if ($key === 'settlement_claims' && is_array($value)) {
                $node[$key] = array_map(fn (array $claim) => array_diff_key($claim, ['account_ref' => true]), $value);
            } elseif (is_array($value)) {
                $node[$key] = $this->stripClaimAccounts($value);
            }
        }

        return $node;
    }

    public function test_an_older_backup_without_start_date_starts_the_account_at_its_first_booking(): void
    {
        $giro = $this->makeAccount('Giro', 0.0, null);
        $reserve = $this->makeAccount('Rücklage', 0.0, null);
        AccountTransfer::create(['from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 5, 'transfer_date' => '2024-05-06']);

        $zipPath = app(BackupService::class)->export($this->owner);
        app(BackupService::class)->import($this->owner, $zipPath);
        unlink($zipPath);

        $restored = Account::whereNotIn('id', [$giro->id, $reserve->id])->orderBy('name')->get();
        $this->assertSame(['2024-05-06', '2024-05-06'], $restored->map(fn (Account $a) => $a->start_date->toDateString())->all());
    }

    public function test_an_older_backup_without_bookings_starts_the_account_today(): void
    {
        $this->makeAccount('Giro', 0.0, null);

        $zipPath = app(BackupService::class)->export($this->owner);
        app(BackupService::class)->import($this->owner, $zipPath);
        unlink($zipPath);

        $this->assertSame(now()->toDateString(), Account::orderByDesc('id')->first()->start_date->toDateString());
    }

    public function test_the_migration_starts_existing_accounts_at_their_earliest_booking(): void
    {
        $booked = $this->makeAccount('Giro', 0.0, null);
        $this->bookedCost($booked, 1.0, '2024-07-01');
        $this->bookedRent($booked, 1.0, '2024-03-05');
        $idle = $this->makeAccount('Leer', 0.0, null);
        DB::table('accounts')->where('id', $idle->id)->update(['created_at' => '2023-02-03 10:00:00']);

        $migration = require base_path(self::MIGRATION);
        $migration->down();
        $migration->up();

        $this->assertSame('2024-03-05', substr(DB::table('accounts')->where('id', $booked->id)->value('start_date'), 0, 10));
        $this->assertSame('2023-02-03', substr(DB::table('accounts')->where('id', $idle->id)->value('start_date'), 0, 10));
    }

    public function test_the_rough_overview_shows_initial_and_balance_bookings_in_their_month(): void
    {
        $account = $this->makeAccount('Giro', 1000.0, '2026-02-15');
        $this->bookedCost($account, 100.0, '2026-03-01');
        $account->balanceBookings()->create(['booking_date' => '2026-03-31', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 950]);

        $result = (new FinancialOverviewService)->accountBalances($this->managementGroup->fresh('accounts'), 2026);

        $row = $result['rows'][0];
        $this->assertSame(0.0, $row['opening']);
        $this->assertSame([1 => 0.0, 2 => 1000.0, 3 => -50.0, 4 => 0.0], array_slice($row['months'], 0, 4, true));
        $this->assertSame(950.0, $row['closing']);
        $this->assertSame(950.0, $result['closingTotal']);
        $this->assertSame(950.0, (new FinancialOverviewService)->accountBalances($this->managementGroup->fresh('accounts'), 2027)['rows'][0]['opening']);
    }
}
