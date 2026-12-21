<?php

namespace Tests\Feature\Reports;

use App\Models\Account;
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
use App\Services\Accounts\PaymentAccounts;
use App\Services\InvoiceSeries\InvoiceSeriesService;
use App\Services\RentPaymentGenerator;
use App\Services\Reports\AnnualStatement;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * KI-generiert: Jahresabschluss (Konzept.md "#### Jahresabschluss") – Einnahmen und
 * Ausgaben nach Geldfluss, Kategorienbaum mit Sammelknoten "Betriebskosten", eigene und
 * kumulierte Summen, Kontostände mit Abgleich, Zusammenfassung je Benutzergruppe.
 * Alle Namen und Beträge sind ausgedacht.
 */
class AnnualStatementTest extends TestCase
{
    use RefreshDatabase;

    private const YEAR = 2026;

    private User $user;

    private ManagementGroup $managementGroup;

    private ManagementUnit $managementUnit;

    private RentalUnit $flat;

    private Lease $lease;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(CostCategorySeeder::class);
        Carbon::setTestNow(self::YEAR.'-12-31');

        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeGroup('Musterhaus', $this->user->groups()->first()->id);
        $this->managementUnit = $this->managementGroup->managementUnits()->first();
        $this->flat = $this->managementUnit->rentalUnits()->first();
        $this->lease = $this->flat->leases()->first();

        CostCategory::create(['name' => 'Verwaltung', 'is_relevant_for_billing' => false, 'is_tax_relevant' => true]);
        CostCategory::create(['name' => 'Verwaltung::Porto', 'is_relevant_for_billing' => false, 'is_tax_relevant' => true]);
        CostCategory::create(['name' => 'Verwaltung::Porto::Briefmarken', 'is_relevant_for_billing' => false, 'is_tax_relevant' => true]);
        CostCategory::create(['name' => 'Heizkosten::Wartung', 'is_relevant_for_billing' => true, 'is_tax_relevant' => true]);
    }

    private function makeGroup(string $name, int $userGroupId, bool $accounts = false): ManagementGroup
    {
        $managementGroup = ManagementGroup::create(['description' => $name, 'user_group_id' => $userGroupId, 'kontosystem_enabled' => $accounts]);
        $unit = $managementGroup->managementUnits()->create(['street' => 'Musterweg 1', 'postal_code' => '12345', 'city' => 'Musterstadt']);
        $flat = $unit->rentalUnits()->create(['type' => 'Wohnung', 'size' => 50, 'description' => 'EG', 'is_relevant_for_billing' => true]);
        $tenant = Tenant::create(['first_name' => 'Anna', 'last_name' => 'Muster', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $lease = Lease::create(['rental_unit_id' => $flat->id, 'start_date' => (self::YEAR - 1).'-12-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 500]);
        $lease->tenants()->attach($tenant->id);
        $lease->leaseIntervals()->first()->update(['rent_amount' => 500, 'utility_advance_payment' => 100, 'occupant_count' => 1]);

        return $managementGroup;
    }

    /** Bucht die Mietzahlungen der angegebenen Perioden (Y-m-d) am selben Tag. */
    private function bookRent(Lease $lease, array $periods): void
    {
        $interval = $lease->leaseIntervals()->first();
        app(RentPaymentGenerator::class)->generate($interval);

        foreach ($periods as $period) {
            $interval->rentPayments()->whereDate('period_date', $period)->first()->update(['booking_date' => $period]);
        }
    }

    private function paidInvoice(object $costable, string $category, float $amount, string $date): void
    {
        $issuer = InvoiceIssuer::firstOrCreate(['name' => 'Musterfirma'], ['street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id, 'amount' => $amount, 'invoice_date' => $date,
            'booking_date' => $date, 'periodicity' => 'once',
        ]);
        app(InvoiceSeriesService::class)->write($invoice, $costable, CostCategory::where('name', $category)->firstOrFail());
        // Wie die Rechnungsformulare: die Zahlung geht auf das Defaultkonto (falls Kontensystem).
        $invoice->payments()->update(['account_id' => app(PaymentAccounts::class)->defaultFor($costable)?->id]);
    }

    private function claim(array $attributes): void
    {
        SettlementClaim::create([
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'date' => self::YEAR.'-03-01',
            ...$attributes,
        ]);
    }

    private function seedFlows(): void
    {
        $this->bookRent($this->lease, [(self::YEAR - 1).'-12-01', self::YEAR.'-01-01', self::YEAR.'-02-01']);
        $this->claim(['lease_id' => $this->lease->id, 'amount' => 200, 'booking_date' => self::YEAR.'-03-10']);
        $this->claim(['rental_unit_id' => $this->flat->id, 'amount' => -30, 'booking_date' => self::YEAR.'-04-10']);
        $this->claim(['lease_id' => $this->lease->id, 'amount' => 999]);
        $this->claim(['lease_id' => $this->lease->id, 'amount' => 888, 'booking_date' => (self::YEAR - 1).'-12-20']);

        $this->paidInvoice($this->managementUnit, 'Heizkosten', 300, self::YEAR.'-02-01');
        $this->paidInvoice($this->managementGroup, 'Heizkosten::Wartung', 40, self::YEAR.'-05-01');
        $this->paidInvoice($this->flat, 'Verwaltung', 50, self::YEAR.'-06-01');
        $this->paidInvoice($this->lease, 'Verwaltung::Porto::Briefmarken', 20, self::YEAR.'-07-01');
        $this->paidInvoice($this->managementUnit, 'Verwaltung', 111, (self::YEAR - 1).'-11-01');
    }

    private function statement(): AnnualStatement
    {
        return app(AnnualStatement::class);
    }

    public function test_income_counts_booked_rent_advances_and_claims_of_the_year(): void
    {
        $this->seedFlows();

        $result = $this->statement()->for($this->managementGroup, self::YEAR);
        $income = collect($result['income']['rows'])->pluck('amount', 'key');

        $this->assertSame(self::YEAR, $result['year']);
        $this->assertSame(1000.0, $income[AnnualStatement::INCOME_RENT]);
        $this->assertSame(200.0, $income[AnnualStatement::INCOME_UTILITY_ADVANCES]);
        $this->assertSame(170.0, $income[AnnualStatement::INCOME_SETTLEMENTS]);
        $this->assertSame(1370.0, $result['income']['total']);
        $this->assertNull($result['accounts']);
    }

    public function test_expenses_form_a_category_tree_with_own_and_cumulative_sums(): void
    {
        $this->seedFlows();

        $result = $this->statement()->for($this->managementGroup, self::YEAR);
        $roots = collect($result['expenses']['categories'])->keyBy('name');

        $this->assertSame([__('Betriebskosten'), 'Verwaltung'], $roots->keys()->all());

        $operating = $roots[__('Betriebskosten')];
        $this->assertTrue($operating['synthetic']);
        $this->assertSame(AnnualStatement::OPERATING_COSTS_PATH, $operating['path']);
        $this->assertSame(0.0, $operating['own']);
        $this->assertSame(340.0, $operating['total']);
        $heating = $operating['children'][0];
        $this->assertSame(['Heizkosten', 'Heizkosten', 300.0, 340.0], [$heating['name'], $heating['path'], $heating['own'], $heating['total']]);
        $this->assertSame(['Wartung', 'Heizkosten::Wartung', 40.0, 40.0], [
            $heating['children'][0]['name'], $heating['children'][0]['path'], $heating['children'][0]['own'], $heating['children'][0]['total'],
        ]);

        $administration = $roots['Verwaltung'];
        $this->assertFalse($administration['synthetic']);
        $this->assertSame([50.0, 70.0], [$administration['own'], $administration['total']]);
        $postage = $administration['children'][0];
        $this->assertSame(['Porto', 'Verwaltung::Porto', 0.0, 20.0], [$postage['name'], $postage['path'], $postage['own'], $postage['total']]);
        $this->assertSame('Verwaltung::Porto::Briefmarken', $postage['children'][0]['path']);

        $this->assertSame(410.0, $result['expenses']['total']);
        $this->assertSame(960.0, $result['difference']);
    }

    public function test_an_empty_year_has_no_flows(): void
    {
        $result = $this->statement()->for($this->managementGroup, self::YEAR + 5);

        $this->assertSame([], $result['expenses']['categories']);
        $this->assertSame(0.0, $result['expenses']['total']);
        $this->assertSame(0.0, $result['income']['total']);
        $this->assertSame(0.0, $result['difference']);
    }

    public function test_accounts_show_opening_and_closing_balance_and_reconcile(): void
    {
        $this->managementGroup->update(['kontosystem_enabled' => true]);
        Account::create([
            'management_group_id' => $this->managementGroup->id, 'name' => 'Girokonto',
            'initial_balance' => 1000, 'start_date' => (self::YEAR - 1).'-01-01', 'is_default' => true,
        ]);
        $this->seedFlows();

        $result = $this->statement()->for($this->managementGroup->fresh(), self::YEAR);
        $accounts = $result['accounts'];

        // Vorjahr: 1000 Start + 600 Miete − 111 Rechnung + 888 Forderung.
        $this->assertSame(2377.0, $accounts['openingTotal']);
        $this->assertSame('Girokonto', $accounts['rows'][0]['name']);
        $this->assertSame('Musterhaus', $accounts['rows'][0]['managementGroup']);
        $this->assertSame(round(2377 + 960, 2), $accounts['closingTotal']);
        // Abgeglichen wird die Veränderung der Kontostände, nicht der absolute Stand.
        $this->assertSame(960.0, $accounts['rows'][0]['change']);
        $this->assertSame(960.0, $accounts['change']);
        $this->assertSame(960.0, $accounts['difference']);
        $this->assertSame(0.0, $accounts['deviation']);
    }

    public function test_the_group_statement_sums_visible_management_groups_only(): void
    {
        $this->seedFlows();
        $userGroup = $this->user->groups()->first();
        $second = $this->makeGroup('Nebenhaus', $userGroup->id, accounts: true);
        Account::create(['management_group_id' => $second->id, 'name' => 'Rücklage', 'initial_balance' => 50, 'start_date' => (self::YEAR - 1).'-01-01', 'is_default' => true]);
        $this->bookRent($second->managementUnits()->first()->rentalUnits()->first()->leases()->first(), [self::YEAR.'-01-01']);
        $foreign = $this->makeGroup('Fremdhaus', User::factory()->create()->groups()->first()->id);
        $this->bookRent($foreign->managementUnits()->first()->rentalUnits()->first()->leases()->first(), [self::YEAR.'-01-01']);

        $result = $this->statement()->forGroup($userGroup, $this->user, self::YEAR);

        $income = collect($result['income']['rows'])->pluck('amount', 'key');
        $this->assertSame(1500.0, $income[AnnualStatement::INCOME_RENT]);
        $this->assertSame(410.0, $result['expenses']['total']);

        // Nur die Verwaltungsgruppe mit Kontensystem zählt im Abgleich.
        $this->assertCount(1, $result['accounts']['rows']);
        $this->assertSame('Nebenhaus', $result['accounts']['rows'][0]['managementGroup']);
        $this->assertSame(50.0, $result['accounts']['openingTotal']);
        $this->assertSame(650.0, $result['accounts']['closingTotal']);
        $this->assertSame(600.0, $result['accounts']['change']);
        // Die Differenz im Abgleich umfasst nur diese Verwaltungsgruppe, nicht die Seite.
        $this->assertSame(600.0, $result['accounts']['difference']);
        $this->assertSame(0.0, $result['accounts']['deviation']);

        // Der Administrator sieht die Benutzergruppe, nicht aber ihre Verwaltungsgruppen.
        $admin = User::factory()->create();
        $empty = $this->statement()->forGroup($userGroup, $admin, self::YEAR);
        $this->assertSame(0.0, $empty['income']['total']);
        $this->assertNull($empty['accounts']);
    }

    public function test_the_pages_render_for_management_group_and_group(): void
    {
        $this->managementGroup->update(['kontosystem_enabled' => true]);
        Account::create(['management_group_id' => $this->managementGroup->id, 'name' => 'Girokonto', 'initial_balance' => 0, 'start_date' => (self::YEAR - 1).'-01-01', 'is_default' => true]);
        $this->seedFlows();
        // Eine Saldenbuchung o. ä. fehlt hier – eine Abweichung erzeugt eine Buchung ohne Konto.
        SettlementClaim::query()->update(['account_id' => null]);

        $this->actingAs($this->user)
            ->get(route('management-groups.annual-statement', [$this->managementGroup, 'year' => self::YEAR]))
            ->assertOk()
            ->assertSee(__('Jahresabschluss').' – Musterhaus')
            ->assertSee('data-annual-accounts', false)
            ->assertSee('Girokonto')
            ->assertSee(__('alle abrechnungsrelevanten Kategorien'))
            ->assertSee('Briefmarken')
            ->assertSee(euro(960))
            ->assertSee(__('Veränderung der Kontostände (Jahresende − Jahresbeginn)'))
            ->assertSee(__('Eine Abweichung entsteht z. B. durch Salden- oder Initialbuchungen, Zahlungen ohne Kategorie oder Buchungen ohne Konto.'));

        $this->actingAs($this->user)
            ->get(route('groups.annual-statement', [$this->user->groups()->first(), 'year' => self::YEAR]))
            ->assertOk()
            ->assertSee(__('Zusammengefasst über alle Verwaltungsgruppen dieser Benutzergruppe, die du sehen darfst.'))
            ->assertSee('(Musterhaus)', false);
    }

    public function test_the_page_hides_accounts_without_account_system_and_shows_an_empty_year(): void
    {
        $this->actingAs($this->user)
            ->get(route('management-groups.annual-statement', [$this->managementGroup, 'year' => self::YEAR + 5]))
            ->assertOk()
            ->assertDontSee('data-annual-accounts', false)
            ->assertDontSee(__('Kontostände'))
            ->assertSee(__('Keine Ausgaben in diesem Jahr.'));
    }

    public function test_detail_pages_link_to_the_annual_statement(): void
    {
        $this->actingAs($this->user)->get(route('management-groups.show', $this->managementGroup))
            ->assertSee(route('management-groups.annual-statement', $this->managementGroup), false);
        $this->actingAs($this->user)->get(route('groups.show', $this->user->groups()->first()))
            ->assertSee(route('groups.annual-statement', $this->user->groups()->first()), false);
    }

    public function test_access_and_year_are_checked(): void
    {
        $outsider = User::factory()->create();

        $this->actingAs($outsider)->get(route('management-groups.annual-statement', $this->managementGroup))->assertForbidden();
        $this->actingAs($outsider)->get(route('groups.annual-statement', $this->user->groups()->first()))->assertForbidden();
        $this->actingAs($this->user)->get(route('management-groups.annual-statement', [$this->managementGroup, 'year' => 'abc']))->assertSessionHasErrors('year');
        $this->actingAs($this->user)->get(route('management-groups.annual-statement', [$this->managementGroup, 'year' => 99999]))->assertSessionHasErrors('year');
    }
}
