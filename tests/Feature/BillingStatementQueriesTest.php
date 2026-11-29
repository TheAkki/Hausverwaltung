<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\BillingTemplate;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Buchungsübersicht der Betriebskostenabrechnung ("$bookingsByLevel"): Die Zuordnungsebene
 * jeder Buchung steht fest, ohne ihre Kostenstelle einzeln nachzuladen – mehr Buchungen
 * bedeuten keine zusätzlichen Abfragen auf Verwaltungseinheiten oder Mieteinheiten.
 */
class BillingStatementQueriesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private ManagementUnit $managementUnit;

    private RentalUnit $rentalUnit;

    private CostCategory $category;

    private InvoiceIssuer $issuer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->managementGroup = ManagementGroup::create(['description' => 'MG', 'user_group_id' => $this->user->groups()->first()->id]);
        $this->managementUnit = $this->managementGroup->managementUnits()->create(['street' => 'Teststraße 1', 'postal_code' => '12345', 'city' => 'Teststadt']);
        $this->rentalUnit = $this->managementUnit->rentalUnits()->create(['type' => 'Wohnung', 'size' => 60, 'is_relevant_for_billing' => true]);
        $this->category = CostCategory::create(['name' => 'Heizkosten', 'is_relevant_for_billing' => true]);
        $this->managementGroup->costCategories()->attach($this->category->id, ['allocation_key' => 'area']);
        $this->issuer = InvoiceIssuer::create(['name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);

        BillingTemplate::create([
            'name' => 'Ebenen', 'is_default' => true,
            'content' => '<html><body>@foreach ($bookingsByLevel as $level => $categories)Ebene: {{ $level }}|{{ $categories->flatten(1)->count() }} @endforeach</body></html>',
        ]);
    }

    /**
     * Bezahlte Buchungen auf der Verwaltungseinheit und der Mieteinheit.
     */
    private function paidCosts(int $perLevel): void
    {
        $billingInterval = $this->managementGroup->billingIntervals()->first();

        foreach ([$this->managementUnit, $this->rentalUnit] as $costable) {
            foreach (range(1, $perLevel) as $day) {
                $date = sprintf('2026-01-%02d', $day);
                $invoice = Invoice::create(['invoice_issuer_id' => $this->issuer->id, 'amount' => 10, 'invoice_date' => $date, 'periodicity' => 'once']);
                $costable->costs()->create([
                    'invoice_id' => $invoice->id, 'billing_interval_id' => $billingInterval->id, 'cost_category_id' => $this->category->id,
                    'amount' => 10, 'period_date' => $date,
                ]);
                $invoice->payments()->create(['period_date' => $date, 'payment_date' => $date, 'amount' => 10]);
            }
        }
    }

    /**
     * Abfragen einzelner Verwaltungs- oder Mieteinheiten über ihre Id beim Aufruf der Vorschau.
     */
    private function singleUnitLookups(): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->user)
            ->get(route('billing-statements.show', [$this->managementUnit, $this->managementGroup->billingIntervals()->first()]))
            ->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        return collect($queries)
            ->filter(fn (array $query) => preg_match('/from "(management_units|rental_units)" where "\1"\."id" = \?/', $query['query']) === 1)
            ->count();
    }

    // KI-generiert
    public function test_more_bookings_do_not_load_their_costables_one_by_one(): void
    {
        $this->paidCosts(1);
        $few = $this->singleUnitLookups();

        $this->paidCosts(5);
        $many = $this->singleUnitLookups();

        $this->assertSame($few, $many);
    }

    // KI-generiert
    public function test_each_booking_is_listed_under_its_assignment_level(): void
    {
        $this->paidCosts(3);

        $this->actingAs($this->user)
            ->get(route('billing-statements.show', [$this->managementUnit, $this->managementGroup->billingIntervals()->first()]))
            ->assertOk()
            ->assertSee('Ebene: Verwaltungseinheit|3', false)
            ->assertSee('Ebene: Mieteinheit|3', false)
            ->assertDontSee('Ebene: Verwaltungsgruppe', false);
    }
}
