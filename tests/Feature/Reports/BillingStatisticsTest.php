<?php

namespace Tests\Feature\Reports;

use App\Models\BillingInterval;
use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\SettlementClaim;
use App\Models\Tenant;
use App\Models\User;
use App\Services\BillingCostAllocationService;
use App\Services\BillingStatementLeaseResolver;
use App\Services\RentPaymentGenerator;
use App\Services\Reports\BillingStatistics;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * KI-generiert: Statistik der Betriebskostenabrechnung (Konzept.md "### Statistik") –
 * Ausgaben je Kategorie (Anteil der VE an den VG-Kosten nach Abrechnungsschlüssel),
 * gebuchte und offene Forderungen je Mieter, Leerstand, Differenz und €/m²/Monat.
 * Alle Namen und Beträge sind ausgedacht.
 */
class BillingStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private const YEAR = 2026;

    private ManagementGroup $managementGroup;

    private BillingInterval $billingInterval;

    private ManagementUnit $unitOne;

    private ManagementUnit $unitTwo;

    private RentalUnit $flatA;

    private RentalUnit $flatB;

    private RentalUnit $flatC;

    private Lease $leaseA;

    private Lease $leaseB;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CostCategorySeeder::class);
        Carbon::setTestNow(self::YEAR.'-12-31');

        $this->user = User::factory()->create();
        $this->managementGroup = ManagementGroup::create(['description' => 'Musterhaus', 'user_group_id' => $this->user->groups()->first()->id]);
        $this->billingInterval = $this->managementGroup->billingIntervals()->first();

        $this->unitOne = $this->managementGroup->managementUnits()->create(['street' => 'Musterweg 1', 'postal_code' => '12345', 'city' => 'Musterstadt']);
        $this->unitTwo = $this->managementGroup->managementUnits()->create(['street' => 'Musterweg 2', 'postal_code' => '12345', 'city' => 'Musterstadt', 'description' => 'Hinterhaus']);

        $this->flatA = $this->unitOne->rentalUnits()->create(['type' => 'Wohnung', 'size' => 60, 'description' => 'EG', 'is_relevant_for_billing' => true]);
        $this->flatB = $this->unitOne->rentalUnits()->create(['type' => 'Wohnung', 'size' => 40, 'description' => 'OG', 'is_relevant_for_billing' => true]);
        $garage = $this->unitOne->rentalUnits()->create(['type' => 'Garage', 'size' => 20, 'description' => 'G1', 'is_relevant_for_billing' => false]);
        $this->flatC = $this->unitTwo->rentalUnits()->create(['type' => 'Wohnung', 'size' => 100, 'description' => 'DG', 'is_relevant_for_billing' => true]);

        $this->leaseA = $this->lease($this->flatA, 'Anna', 2, 100);
        $this->leaseB = $this->lease($this->flatB, 'Bernd', 1, 50);

        // Gekoppelte Garage: ihre Vorauszahlung steckt in der Mietzahlung von A, gehört
        // aber nicht in die Abrechnung.
        $garageLease = Lease::create([
            'rental_unit_id' => $garage->id, 'coupled_to_lease_id' => $this->leaseA->id,
            'start_date' => self::YEAR.'-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 30,
        ]);
        $garageLease->leaseIntervals()->first()->update(['rent_amount' => 30, 'utility_advance_payment' => 10, 'occupant_count' => 0]);

        $this->bookMonths($this->leaseA, 6);
    }

    private function lease(RentalUnit $rentalUnit, string $firstName, int $occupants, float $advance): Lease
    {
        $tenant = Tenant::create(['first_name' => $firstName, 'last_name' => 'Muster', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $lease = Lease::create([
            'rental_unit_id' => $rentalUnit->id, 'start_date' => self::YEAR.'-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 500,
        ]);
        $lease->tenants()->attach($tenant->id);
        $lease->leaseIntervals()->first()->update(['rent_amount' => 500, 'utility_advance_payment' => $advance, 'occupant_count' => $occupants]);

        return $lease->refresh();
    }

    /** Bucht die ersten $months Mietzahlungen eines Mietvertrags. */
    private function bookMonths(Lease $lease, int $months): void
    {
        $interval = $lease->leaseIntervals()->first();
        app(RentPaymentGenerator::class)->generate($interval);
        $interval->rentPayments()->orderBy('period_date')->limit($months)->get()
            ->each(fn ($payment) => $payment->update(['booking_date' => $payment->period_date->copy()->addDays(2)]));
    }

    private function cost(object $costable, string $category, float $amount, ?BillingInterval $billingInterval = null, string $periodDate = self::YEAR.'-03-01'): void
    {
        Cost::create([
            'costable_type' => $costable->getMorphClass(), 'costable_id' => $costable->id,
            'billing_interval_id' => ($billingInterval ?? $this->billingInterval)->id,
            'cost_category_id' => CostCategory::where('name', $category)->value('id'),
            'amount' => $amount, 'period_date' => $periodDate,
        ]);
    }

    private function key(string $category, string $key): void
    {
        $this->managementGroup->costCategories()->syncWithoutDetaching([
            CostCategory::where('name', $category)->value('id') => ['allocation_key' => $key],
        ]);
    }

    private function claim(array $attributes): void
    {
        SettlementClaim::create(['billing_interval_id' => $this->billingInterval->id, 'date' => (self::YEAR + 1).'-02-01', ...$attributes]);
    }

    private function statistics(): BillingStatistics
    {
        return app(BillingStatistics::class);
    }

    private function seedCosts(): void
    {
        CostCategory::firstOrCreate(['name' => 'Tilgung', 'user_group_id' => null], ['is_relevant_for_billing' => false, 'is_tax_relevant' => false]);
        $this->key('Hauswart', 'person_count');
        $this->key('Gartenpflege', 'rental_unit');
        $this->key('Sonstige Betriebskosten', 'individual');

        $this->cost($this->unitOne, 'Heizkosten', 1000);
        $this->cost($this->flatA, 'Beleuchtung', 12);
        $this->cost($this->leaseA, 'Sonstige Betriebskosten', 80);
        $this->cost($this->managementGroup, 'Wasserversorgung', 440);   // Fläche: VE1 120 von 220 m²
        $this->cost($this->managementGroup, 'Hauswart', 300);           // Personen: nur VE1 bewohnt
        $this->cost($this->managementGroup, 'Gartenpflege', 90);        // Mieteinheiten: 2 von 3
        $this->cost($this->managementGroup, 'Sonstige Betriebskosten', 70); // individuell: nicht umlegbar
        $this->cost($this->unitTwo, 'Heizkosten', 500);

        // Zählt nicht: nicht abrechnungsrelevant bzw. anderes Abrechnungsintervall.
        $this->cost($this->unitOne, 'Tilgung', 999);
        $other = BillingInterval::create(['management_group_id' => $this->managementGroup->id, 'start_date' => (self::YEAR + 1).'-01-01', 'end_date' => (self::YEAR + 1).'-12-31']);
        $this->cost($this->unitOne, 'Heizkosten', 777, $other);
    }

    public function test_expenses_of_a_management_unit_include_its_share_of_the_group_costs(): void
    {
        $this->seedCosts();

        $result = $this->statistics()->forManagementUnit($this->unitOne, $this->billingInterval);
        $categories = collect($result['expenses']['categories'])->pluck('amount', 'name');

        $this->assertSame(1000.0, $categories['Heizkosten']);
        $this->assertSame(12.0, $categories['Beleuchtung']);
        $this->assertSame(80.0, $categories['Sonstige Betriebskosten']);
        $this->assertSame(240.0, $categories['Wasserversorgung']);
        $this->assertSame(300.0, $categories['Hauswart']);
        $this->assertSame(60.0, $categories['Gartenpflege']);
        $this->assertArrayNotHasKey('Tilgung', $categories->all());
        $this->assertSame(1692.0, $result['expenses']['total']);
        $this->assertSame(array_values($categories->keys()->sort()->all()), $categories->keys()->all());

        $this->assertSame(100.0, $result['livingArea']);
        $this->assertSame(12.0, $result['months']);
        $this->assertSame(round(1692 / 100 / 12, 2), $result['costPerSquareMeterMonth']);
    }

    /** Rechnung mit einer Kostenzeile im Abrechnungsintervall. */
    private function invoiceCost(object $costable, string $category, float $amount, bool $settledViaBilling): void
    {
        $issuer = InvoiceIssuer::firstOrCreate(['name' => 'Wärmeversorger'], ['street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id, 'amount' => $amount, 'invoice_date' => self::YEAR.'-03-01',
            'periodicity' => 'once', 'costable_type' => $costable->getMorphClass(), 'costable_id' => $costable->id,
            Invoice::FIELD_SETTLED_VIA_BILLING => $settledViaBilling,
        ]);
        $invoice->costs()->create([
            'costable_type' => $costable->getMorphClass(), 'costable_id' => $costable->id,
            'billing_interval_id' => $this->billingInterval->id,
            'cost_category_id' => CostCategory::where('name', $category)->value('id'),
            'amount' => $amount, 'period_date' => self::YEAR.'-03-01',
        ]);
    }

    public function test_invoices_settled_via_billing_are_not_counted_as_expenses(): void
    {
        // Der Vermieter bezahlt die Heizkosten an der Verwaltungseinheit (Schlüssel
        // "individuell"); die Mieter bekommen sie über "virtuelle" Rechnungen, die über die
        // Betriebskostenabrechnung verrechnet werden.
        $this->key('Heizkosten', 'individual');
        $this->invoiceCost($this->unitOne, 'Heizkosten', 500, settledViaBilling: false);
        $this->invoiceCost($this->leaseA, 'Heizkosten', 300, settledViaBilling: true);
        $this->invoiceCost($this->leaseB, 'Heizkosten', 200, settledViaBilling: true);
        // Eine Rechnung am Mietvertrag, die der Vermieter selbst bezahlt, ist eine Ausgabe.
        $this->invoiceCost($this->leaseA, 'Heizkosten', 40, settledViaBilling: false);

        foreach ([
            $this->statistics()->forManagementUnit($this->unitOne, $this->billingInterval),
            $this->statistics()->forManagementGroup($this->managementGroup, $this->billingInterval),
        ] as $result) {
            $categories = collect($result['expenses']['categories'])->pluck('amount', 'name');
            $this->assertSame(540.0, $categories['Heizkosten']);
            $this->assertSame(540.0, $result['expenses']['total']);
        }

        // Was die Mieter schulden, steckt weiter im berechneten Saldo: Für A zählen die
        // virtuelle und die selbst bezahlte Rechnung (beide am Mietvertrag).
        $entry = app(BillingStatementLeaseResolver::class)->forInterval($this->unitOne, $this->billingInterval)
            ->first(fn (array $entry) => $entry['lease']->is($this->leaseA));
        $open = collect($this->statistics()->forManagementUnit($this->unitOne, $this->billingInterval)['income']['open'])
            ->first(fn (array $row) => str_contains($row['label'], 'Anna'));
        $this->assertTrue($open['calculated']);
        $this->assertSame(round(340 - $entry['totalUtilityAdvance'], 2), $open['amount']);
    }

    public function test_cost_lines_count_only_once_they_are_due(): void
    {
        // Geplante Termine (z. B. einer vierteljährlichen Wiederholung ohne Ende) zählen
        // erst ab ihrer Fälligkeit – auf Ebene der VE wie als Anteil an der VG.
        Carbon::setTestNow(self::YEAR.'-06-30');
        $this->cost($this->unitOne, 'Öffentliche Lasten', 100, periodDate: self::YEAR.'-05-15');
        $this->cost($this->unitOne, 'Öffentliche Lasten', 100, periodDate: self::YEAR.'-06-30');
        $this->cost($this->unitOne, 'Öffentliche Lasten', 100, periodDate: self::YEAR.'-08-15');
        $this->cost($this->managementGroup, 'Wasserversorgung', 220, periodDate: self::YEAR.'-11-15');

        $unit = $this->statistics()->forManagementUnit($this->unitOne, $this->billingInterval);
        $group = $this->statistics()->forManagementGroup($this->managementGroup, $this->billingInterval);

        $this->assertSame(200.0, $unit['expenses']['total']);
        $this->assertSame(['Öffentliche Lasten'], array_column($unit['expenses']['categories'], 'name'));
        $this->assertSame(200.0, $group['expenses']['total']);

        // Ist der Termin erreicht, zählt die Zeile.
        Carbon::setTestNow(self::YEAR.'-12-31');
        $group = $this->statistics()->forManagementGroup($this->managementGroup, $this->billingInterval);
        $this->assertSame(520.0, $group['expenses']['total']);
    }

    public function test_no_balance_is_calculated_before_the_billing_interval_has_ended(): void
    {
        // Mitten im Jahr gibt es noch keine Abrechnung: ohne Forderung kein berechneter
        // Saldo, nur die gebuchten Vorauszahlungen.
        $this->seedCosts();
        Carbon::setTestNow(self::YEAR.'-06-30');

        $income = $this->statistics()->forManagementUnit($this->unitOne, $this->billingInterval)['income'];

        $this->assertSame([], $income['open']);
        $this->assertSame(0.0, $income['openTotal']);
        $this->assertSame($income['bookedTotal'], $income['total']);

        // Am letzten Tag des Zeitraums wird gerechnet.
        Carbon::setTestNow(self::YEAR.'-12-31');
        $open = $this->statistics()->forManagementUnit($this->unitOne, $this->billingInterval)['income']['open'];
        $this->assertNotEmpty($open);
        $this->assertTrue(collect($open)->every(fn (array $row) => $row['calculated']));
    }

    public function test_income_lists_booked_advances_without_coupled_share_booked_and_open_claims(): void
    {
        $this->seedCosts();
        $this->claim(['lease_id' => $this->leaseA->id, 'amount' => 200, 'booking_date' => (self::YEAR + 1).'-02-10']);
        $this->claim(['lease_id' => $this->leaseA->id, 'amount' => 50]);

        $result = $this->statistics()->forManagementUnit($this->unitOne, $this->billingInterval);
        $income = $result['income'];

        $rowA = collect($income['booked'])->firstWhere('label', 'Anna Muster – Wohnung (EG)');
        $this->assertSame(600.0, $rowA['advances']);
        $this->assertSame(200.0, $rowA['claims']);
        $this->assertSame(800.0, $rowA['amount']);
        $this->assertFalse($rowA['vacancy']);

        // B hat nichts gebucht und noch keine Forderung: offen ist der berechnete Saldo.
        $rowB = collect($income['booked'])->firstWhere('label', 'Bernd Muster – Wohnung (OG)');
        $this->assertSame(0.0, $rowB['amount']);

        $open = collect($income['open'])->keyBy('label');
        $this->assertSame(50.0, $open['Anna Muster – Wohnung (EG)']['amount']);
        $this->assertFalse($open['Anna Muster – Wohnung (EG)']['calculated']);
        $this->assertTrue($open['Bernd Muster – Wohnung (OG)']['calculated']);
        $this->assertSame($this->calculatedBalanceOfB(), $open['Bernd Muster – Wohnung (OG)']['amount']);

        $this->assertSame(800.0, $income['bookedTotal']);
        $this->assertSame(round(50 + $this->calculatedBalanceOfB(), 2), $income['openTotal']);
        $this->assertSame(round($income['bookedTotal'] + $income['openTotal'], 2), $income['total']);
        $this->assertSame(round($result['expenses']['total'] - $income['total'], 2), $result['difference']);
    }

    private function calculatedBalanceOfB(): float
    {
        $entry = app(BillingStatementLeaseResolver::class)->forInterval($this->unitOne->fresh(), $this->billingInterval)
            ->first(fn (array $e) => $e['lease']->is($this->leaseB));
        $managementGroup = $this->managementGroup->fresh()->load('managementUnits.rentalUnits.leases.leaseIntervals');
        $allocated = app(BillingCostAllocationService::class)->allocateForLease(
            $managementGroup, $this->unitOne->fresh(), $this->flatB, $this->leaseB, $this->billingInterval,
            $entry['periodStart'], $entry['periodEnd'],
        );

        return round($allocated['total'] - $entry['totalUtilityAdvance'], 2);
    }

    public function test_a_balanced_calculation_without_claim_is_not_listed_as_open(): void
    {
        // Ohne Kosten und ohne Vorauszahlung ist der berechnete Saldo 0.
        $this->leaseB->leaseIntervals()->first()->update(['utility_advance_payment' => 0]);
        $this->claim(['lease_id' => $this->leaseA->id, 'amount' => -20, 'booking_date' => (self::YEAR + 1).'-02-10']);

        $result = $this->statistics()->forManagementUnit($this->unitOne, $this->billingInterval);

        $this->assertSame([], $result['income']['open']);
        $this->assertSame(0.0, $result['income']['openTotal']);
    }

    public function test_the_management_group_counts_all_costs_fully_and_lists_vacancy_claims(): void
    {
        $this->seedCosts();
        $this->claim(['rental_unit_id' => $this->flatC->id, 'amount' => -30, 'booking_date' => (self::YEAR + 1).'-03-01']);
        $this->claim(['rental_unit_id' => $this->flatC->id, 'amount' => 15]);

        $result = $this->statistics()->forManagementGroup($this->managementGroup, $this->billingInterval);
        $categories = collect($result['expenses']['categories'])->pluck('amount', 'name');

        $this->assertSame(1500.0, $categories['Heizkosten']);
        $this->assertSame(440.0, $categories['Wasserversorgung']);
        $this->assertSame(90.0, $categories['Gartenpflege']);
        $this->assertSame(150.0, $categories['Sonstige Betriebskosten']);
        $this->assertSame(2492.0, $result['expenses']['total']);
        $this->assertSame(200.0, $result['livingArea']);

        $vacancyBooked = collect($result['income']['booked'])->firstWhere('vacancy', true);
        $this->assertSame('Leerstand – Wohnung (DG)', $vacancyBooked['label']);
        $this->assertSame('Hinterhaus', $vacancyBooked['managementUnit']);
        $this->assertSame(-30.0, $vacancyBooked['amount']);

        $vacancyOpen = collect($result['income']['open'])->firstWhere('vacancy', true);
        $this->assertSame(15.0, $vacancyOpen['amount']);
        $this->assertFalse($vacancyOpen['calculated']);

        $unitLabels = collect($result['income']['booked'])->pluck('managementUnit')->unique()->values()->all();
        $this->assertSame(['Musterweg 1, 12345 Musterstadt', 'Hinterhaus'], $unitLabels);
    }

    public function test_a_vacancy_without_booked_claim_has_no_booked_row(): void
    {
        $this->claim(['rental_unit_id' => $this->flatC->id, 'amount' => 15]);

        $result = $this->statistics()->forManagementGroup($this->managementGroup, $this->billingInterval);

        $this->assertNull(collect($result['income']['booked'])->firstWhere('vacancy', true));
        $this->assertNotNull(collect($result['income']['open'])->firstWhere('vacancy', true));
    }

    public function test_group_shares_are_zero_when_the_group_has_no_area_persons_or_units(): void
    {
        $this->flatA->update(['size' => 0]);
        $this->flatB->update(['size' => 0]);
        $this->flatC->update(['size' => 0]);
        RentalUnit::where('type', 'Garage')->update(['size' => 0]);
        $this->cost($this->managementGroup, 'Wasserversorgung', 440);

        $result = $this->statistics()->forManagementUnit($this->unitOne, $this->billingInterval);

        $this->assertSame(0.0, collect($result['expenses']['categories'])->firstWhere('name', 'Wasserversorgung')['amount']);
        $this->assertSame(0.0, $result['livingArea']);
        $this->assertNull($result['costPerSquareMeterMonth']);
    }

    public function test_an_interval_of_another_management_group_is_rejected(): void
    {
        $foreign = ManagementGroup::create(['description' => 'Fremd', 'user_group_id' => User::factory()->create()->groups()->first()->id]);
        $foreignInterval = $foreign->billingIntervals()->first();

        $this->expectException(InvalidArgumentException::class);

        $this->statistics()->forManagementUnit($this->unitOne, $foreignInterval);
    }

    public function test_the_group_statistics_reject_a_foreign_interval_too(): void
    {
        $foreign = ManagementGroup::create(['description' => 'Fremd', 'user_group_id' => User::factory()->create()->groups()->first()->id]);

        $this->expectException(InvalidArgumentException::class);

        $this->statistics()->forManagementGroup($this->managementGroup, $foreign->billingIntervals()->first());
    }

    public function test_the_web_blocks_render_for_unit_and_group(): void
    {
        $this->seedCosts();
        $this->claim(['lease_id' => $this->leaseA->id, 'amount' => 200, 'booking_date' => (self::YEAR + 1).'-02-10']);

        $this->actingAs($this->user)
            ->get(route('billing-statistics.management-unit', [$this->unitOne, $this->billingInterval]))
            ->assertOk()
            ->assertSee('data-billing-statistics', false)
            ->assertSee('Heizkosten')
            ->assertSee('Anna Muster')
            ->assertSee(euro(1692))
            ->assertSee(__('berechnet, noch keine Forderung erfasst'))
            ->assertSee(__('Summe Ausgaben'))
            ->assertSee(__('Summe Einnahmen'))
            // Die Buchstaben (a, b, c, e, f) aus dem Konzept dienten nur zur Erläuterung.
            ->assertDontSee('(a)')
            ->assertDontSee('(b)')
            ->assertDontSee('(c)')
            ->assertDontSee('e − f')
            ->assertDontSee('b + c')
            ->assertDontSee('<html', false);

        $this->actingAs($this->user)
            ->get(route('billing-statistics.management-group', [$this->managementGroup, $this->billingInterval]))
            ->assertOk()
            ->assertSee('Musterweg 1, 12345 Musterstadt: Anna Muster', false)
            ->assertSee(euro(2492));
    }

    public function test_the_web_block_shows_empty_states(): void
    {
        $this->leaseB->leaseIntervals()->first()->update(['utility_advance_payment' => 0]);
        $this->leaseA->delete();
        $this->leaseB->delete();

        $this->actingAs($this->user)
            ->get(route('billing-statistics.management-unit', [$this->unitOne, $this->billingInterval]))
            ->assertOk()
            ->assertSee(__('Keine abrechnungsrelevanten Ausgaben.'))
            ->assertSee(__('Keine gebuchten Forderungen.'))
            ->assertSee(__('Keine offenen Forderungen.'));
    }

    public function test_the_detail_pages_offer_the_lazy_statistics_block(): void
    {
        $unitUrl = route('billing-statistics.management-unit', [$this->unitOne, $this->billingInterval]);
        $groupUrl = route('billing-statistics.management-group', [$this->managementGroup, $this->billingInterval]);

        $this->actingAs($this->user)->get(route('management-units.show', $this->unitOne))
            ->assertOk()->assertSee('data-lazy-url="'.$unitUrl.'"', false);
        $this->actingAs($this->user)->get(route('management-groups.show', $this->managementGroup))
            ->assertOk()->assertSee('data-lazy-url="'.$groupUrl.'"', false);
    }

    public function test_outsiders_and_foreign_intervals_are_refused(): void
    {
        $outsider = User::factory()->create();
        $foreign = ManagementGroup::create(['description' => 'Fremd', 'user_group_id' => $outsider->groups()->first()->id]);
        $foreignInterval = $foreign->billingIntervals()->first();

        $this->actingAs($outsider)->get(route('billing-statistics.management-unit', [$this->unitOne, $this->billingInterval]))->assertForbidden();
        $this->actingAs($outsider)->get(route('billing-statistics.management-group', [$this->managementGroup, $this->billingInterval]))->assertForbidden();

        $this->actingAs($this->user)->get(route('billing-statistics.management-unit', [$this->unitOne, $foreignInterval]))->assertNotFound();
        $this->actingAs($this->user)->get(route('billing-statistics.management-group', [$this->managementGroup, $foreignInterval]))->assertNotFound();
    }
}
