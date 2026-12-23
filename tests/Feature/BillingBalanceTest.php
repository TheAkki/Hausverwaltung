<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\BillingInterval;
use App\Models\BillingTemplate;
use App\Models\CostCategory;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BackupService;
use App\Services\BillingBalance;
use App\Services\InvoiceSeries\InvoiceSeriesService;
use App\Services\Reports\AnnualStatement;
use App\Services\Reports\BillingStatistics;
use App\Services\Reports\TaxOverview;
use App\Support\FileStorage;
use Database\Seeders\BillingTemplateSeeder;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

/**
 * Saldo der Betriebskostenabrechnung (BillingBalance, Konzept.md "##### Saldo"):
 * Gebuchte Sondervorauszahlungen mindern das Ergebnis wie Vorauszahlungen, schon gebuchte
 * Forderungen desselben Intervalls werden vom noch offenen Saldo abgezogen – damit eine
 * korrigierte Abrechnung nur die Differenz verlangt. Dazu Statistik, Jahresabschluss,
 * Steuerübersicht und Backup.
 */
class BillingBalanceTest extends TestCase
{
    use RefreshDatabase;

    private const YEAR = 2026;

    private const MONTHLY_ADVANCE = 100.0;

    private const COSTS = 1500.0;

    private const SPECIAL_ADVANCE = 150.0;

    /** Zeigt die Werte jedes Eintrags maschinenlesbar an. */
    private const PROBE_TEMPLATE = '@foreach ($leases as $entry)[T={{ $entry[\'allocatedCosts\'][\'total\'] }};R={{ $entry[\'result\'] }};B={{ $entry[\'balance\'] }};S={{ $entry[\'totalSpecialAdvance\'] }};C={{ $entry[\'totalSettledClaims\'] }};N={{ $entry[\'specialAdvancePayments\']->count() }}]@endforeach';

    private User $user;

    private ManagementGroup $managementGroup;

    private ManagementUnit $managementUnit;

    private Lease $lease;

    private BillingInterval $interval;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->seed(CostCategorySeeder::class);

        $this->user = User::factory()->create();
        $this->managementGroup = ManagementGroup::create([
            'description' => 'Haus', 'user_group_id' => $this->user->groups()->first()->id, 'billing_start' => self::YEAR.'-01-01',
        ]);
        $this->managementUnit = $this->managementGroup->managementUnits()->create(['street' => 'Weg 1', 'postal_code' => '1', 'city' => 'Ort']);
        $rentalUnit = $this->managementUnit->rentalUnits()->create(['type' => 'Wohnung', 'size' => 50, 'is_relevant_for_billing' => true, 'floor' => 0]);
        $this->lease = $this->leaseOn($rentalUnit->id, self::YEAR.'-01-01', null);
        $this->interval = $this->managementGroup->billingIntervals()->first();

        $invoice = Invoice::create([
            'invoice_issuer_id' => InvoiceIssuer::create(['name' => 'Versorger', 'street' => 'A', 'postal_code' => '1', 'city' => 'B'])->id,
            'amount' => self::COSTS, 'invoice_date' => self::YEAR.'-01-15', 'periodicity' => 'once',
        ]);
        app(InvoiceSeriesService::class)->write($invoice, $this->managementUnit, CostCategory::where('is_relevant_for_billing', true)->first());
    }

    private function leaseOn(int $rentalUnitId, string $start, ?string $end, bool $preContract = false): Lease
    {
        $lease = Lease::create([
            'rental_unit_id' => $rentalUnitId, 'start_date' => $start, 'end_date' => $end,
            'rent_adjustment_type' => 'fixed', 'cold_rent' => 500, 'is_pre_contract' => $preContract,
        ]);
        $lease->leaseIntervals()->first()->update(['utility_advance_payment' => self::MONTHLY_ADVANCE]);
        $lease->tenants()->attach(Tenant::create([
            'user_group_id' => $this->managementGroup->user_group_id, 'first_name' => 'Erika', 'last_name' => 'Muster',
            'street' => 'A', 'postal_code' => '1', 'city' => 'B',
        ])->id);

        return $lease;
    }

    private function special(float $amount, ?string $bookingDate, ?Lease $lease = null, ?BillingInterval $interval = null): SpecialAdvancePayment
    {
        return SpecialAdvancePayment::create([
            'lease_id' => ($lease ?? $this->lease)->id, 'billing_interval_id' => ($interval ?? $this->interval)->id,
            'date' => self::YEAR.'-06-15', 'amount' => $amount, 'booking_date' => $bookingDate,
        ]);
    }

    private function claim(float $amount, ?string $bookingDate, ?BillingInterval $interval = null): SettlementClaim
    {
        return SettlementClaim::create([
            'lease_id' => $this->lease->id, 'billing_interval_id' => ($interval ?? $this->interval)->id,
            'date' => (self::YEAR + 1).'-01-15', 'amount' => $amount, 'booking_date' => $bookingDate,
        ]);
    }

    /**
     * Werte der Abrechnung je Mietvertrag, gelesen über eine Probe-Vorlage.
     *
     * @return list<array<string, float>>
     */
    private function statement(): array
    {
        BillingTemplate::create(['name' => 'Probe', 'is_default' => true, 'content' => self::PROBE_TEMPLATE]);

        $html = $this->actingAs($this->user)->get(route('billing-statements.show', [$this->managementUnit, $this->interval]))
            ->assertOk()->getContent();
        preg_match_all('/\[T=([-\d.]+);R=([-\d.]+);B=([-\d.]+);S=([-\d.]+);C=([-\d.]+);N=(\d+)\]/', $html, $matches, PREG_SET_ORDER);

        return array_map(fn (array $m) => [
            'costs' => (float) $m[1], 'result' => (float) $m[2], 'balance' => (float) $m[3],
            'special' => (float) $m[4], 'settled' => (float) $m[5], 'count' => (float) $m[6],
        ], $matches);
    }

    private function advances(): float
    {
        return 12 * self::MONTHLY_ADVANCE;
    }

    // KI-generiert: Ohne Sondervorauszahlung und Forderung ist alles wie bisher.
    public function test_without_credits_result_and_balance_are_costs_minus_advances(): void
    {
        [$entry] = $this->statement();

        $this->assertGreaterThan(0.0, $entry['costs']);
        $this->assertSame(round($entry['costs'] - $this->advances(), 2), $entry['result']);
        $this->assertSame($entry['result'], $entry['balance']);
        $this->assertSame(0.0, $entry['special']);
    }

    // KI-generiert: Nur gebuchte Sondervorauszahlungen zählen, offene werden nur gelistet.
    public function test_booked_special_advances_reduce_the_result(): void
    {
        $this->special(self::SPECIAL_ADVANCE, self::YEAR.'-06-16');
        $this->special(999.0, null);

        [$entry] = $this->statement();

        $this->assertSame(self::SPECIAL_ADVANCE, $entry['special']);
        $this->assertSame(2.0, $entry['count']);
        $this->assertSame(round($entry['costs'] - $this->advances() - self::SPECIAL_ADVANCE, 2), $entry['result']);
    }

    // KI-generiert: Nutzerfall – die erste Abrechnung ist bezahlt, die korrigierte verlangt nur die Differenz.
    public function test_booked_claims_of_the_interval_are_deducted_from_the_balance(): void
    {
        $this->claim(100.0, (self::YEAR + 1).'-01-20');
        $this->claim(500.0, null);
        $otherInterval = $this->managementGroup->billingIntervals()->create([
            'start_date' => (self::YEAR + 1).'-01-01', 'end_date' => (self::YEAR + 1).'-12-31',
        ]);
        $this->claim(700.0, (self::YEAR + 1).'-01-20', $otherInterval);

        [$entry] = $this->statement();

        $this->assertSame(100.0, $entry['settled']);
        $this->assertSame(round($entry['result'] - 100.0, 2), $entry['balance']);
    }

    // KI-generiert: Eine bereits erhaltene Rückerstattung (negativ) erhöht den offenen Betrag.
    public function test_a_received_refund_is_added_back(): void
    {
        $this->claim(-50.0, (self::YEAR + 1).'-01-20');

        [$entry] = $this->statement();

        $this->assertSame(round($entry['result'] + 50.0, 2), $entry['balance']);
    }

    // KI-generiert: Sondervorauszahlungen und Forderungen eines aufgenommenen Vorvertrags zählen mit.
    public function test_credits_of_an_absorbed_pre_contract_count(): void
    {
        $this->lease->update(['start_date' => self::YEAR.'-07-01']);
        $this->lease->leaseIntervals()->first()->update(['start_date' => self::YEAR.'-07-01']);
        $preContract = $this->leaseOn($this->lease->rental_unit_id, self::YEAR.'-01-01', self::YEAR.'-06-30', preContract: true);
        $this->special(self::SPECIAL_ADVANCE, self::YEAR.'-03-01', $preContract);

        $entries = $this->statement();

        $this->assertCount(1, $entries);
        $this->assertSame(self::SPECIAL_ADVANCE, $entries[0]['special']);
    }

    // KI-generiert
    public function test_the_default_template_shows_special_advances_and_the_settled_part(): void
    {
        $this->seed(BillingTemplateSeeder::class);
        $this->special(self::SPECIAL_ADVANCE, self::YEAR.'-06-16');
        $this->claim(10.0, (self::YEAR + 1).'-01-20');

        $this->actingAs($this->user)->get(route('billing-statements.show', [$this->managementUnit, $this->interval]))
            ->assertOk()
            ->assertSee('- Sondervorauszahlungen')
            ->assertSee('Ergebnis der Abrechnung')
            ->assertSee('Bereits verrechnet');
    }

    // KI-generiert
    public function test_balance_helper_works_with_missing_keys(): void
    {
        $this->assertSame(30.0, BillingBalance::result(100.0, ['totalUtilityAdvance' => 70.0]));
        $this->assertSame(30.0, BillingBalance::outstanding(30.0, []));
        $this->assertSame(10.0, BillingBalance::outstanding(30.0, ['totalSettledClaims' => 20.0]));
        $this->assertSame(0.33, BillingBalance::result(1.0, ['totalUtilityAdvance' => 0.333, 'totalSpecialAdvance' => 0.333]));
    }

    // --- Statistik, Jahresabschluss, Steuerübersicht ---------------------

    // KI-generiert: Gebuchte Sondervorauszahlungen sind gebuchte Vorauszahlungen; ohne Forderung ist das Ergebnis offen.
    public function test_statistics_count_booked_special_advances_as_advances(): void
    {
        $this->special(self::SPECIAL_ADVANCE, self::YEAR.'-06-16');
        $this->special(999.0, null);
        $this->travelTo(self::YEAR.'-12-31');

        $income = app(BillingStatistics::class)->forManagementUnit($this->managementUnit, $this->interval)['income'];
        [$entry] = $this->statement();

        $this->assertSame(self::SPECIAL_ADVANCE, $income['booked'][0]['advances']);
        $this->assertSame($entry['result'], $income['open'][0]['amount']);
        $this->assertTrue($income['open'][0]['calculated']);
    }

    // KI-generiert
    public function test_annual_statement_and_tax_overview_count_special_advances_in_their_booking_year(): void
    {
        $this->special(self::SPECIAL_ADVANCE, self::YEAR.'-06-16');
        $this->special(40.0, (self::YEAR + 1).'-01-05');
        $this->special(999.0, null);

        $income = collect(app(AnnualStatement::class)->for($this->managementGroup, self::YEAR)['income']['rows'])->keyBy('key');
        $this->assertSame(self::SPECIAL_ADVANCE, $income['utility_advances']['amount']);

        $tax = app(TaxOverview::class)->for($this->managementGroup, self::YEAR + 1)['income'];
        $this->assertSame(40.0, $tax['totals']['utility']);
    }

    // --- Backup -------------------------------------------------------------

    // KI-generiert
    public function test_special_advances_survive_a_backup_round_trip(): void
    {
        $this->special(self::SPECIAL_ADVANCE, self::YEAR.'-06-16');
        FileStorage::disk()->put('special-advance-payments/beleg.pdf', '%PDF-sonder');
        SpecialAdvancePayment::sole()->update(['notes' => 'Heizöl', 'file_path' => 'special-advance-payments/beleg.pdf', 'file_original_name' => 'beleg.pdf']);

        $zipPath = app(BackupService::class)->export($this->user->fresh());
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $data = json_decode((string) $zip->getFromName(BackupService::DATA_ENTRY), true);
        $zip->close();

        $exported = $data['groups'][0]['management_groups'][0]['management_units'][0]['rental_units'][0]['leases'][0]['special_advance_payments'];
        $this->assertSame(BackupService::VERSION, $data['version']);
        $this->assertCount(1, $exported);
        $this->assertSame('Heizöl', $exported[0]['notes']);

        $before = Group::pluck('id');
        $data['groups'][0]['personal'] = false;
        $importPath = tempnam(sys_get_temp_dir(), 'hv-test-');
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $zip->addFromString(BackupService::DATA_ENTRY, json_encode($data));
        $zip->close();
        copy($zipPath, $importPath);
        app(BackupService::class)->import($this->user->fresh(), $importPath);

        $newGroup = Group::whereNotIn('id', $before)->sole();
        $imported = SpecialAdvancePayment::whereHas('lease.rentalUnit.managementUnit.managementGroup', fn ($q) => $q->where('user_group_id', $newGroup->id))->sole();
        $this->assertSame(self::SPECIAL_ADVANCE, (float) $imported->amount);
        $this->assertSame(self::YEAR.'-06-16', $imported->booking_date->toDateString());
        $this->assertSame('beleg.pdf', $imported->file_original_name);
        $this->assertSame('%PDF-sonder', FileStorage::disk()->get($imported->file_path));
    }

    // KI-generiert: Ein älteres Backup ohne Sondervorauszahlungen bleibt importierbar.
    public function test_a_backup_without_special_advances_imports(): void
    {
        $zipPath = app(BackupService::class)->export($this->user->fresh());
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $data = json_decode((string) $zip->getFromName(BackupService::DATA_ENTRY), true);
        unset($data['groups'][0]['management_groups'][0]['management_units'][0]['rental_units'][0]['leases'][0]['special_advance_payments']);
        $data['groups'][0]['personal'] = false;
        $zip->addFromString(BackupService::DATA_ENTRY, json_encode($data));
        $zip->close();

        app(BackupService::class)->import($this->user->fresh(), $zipPath);

        $this->assertSame(0, SpecialAdvancePayment::count());
        $this->assertSame(2, Lease::count());
    }
}
