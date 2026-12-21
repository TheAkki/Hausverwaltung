<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\SettlementClaim;
use App\Models\User;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Statistik der Betriebskostenabrechnung und Jahresabschluss über die API (Konzept.md
 * "### Statistik") – dieselbe Berechnung wie die Webseiten, mit Berechtigungsprüfung.
 */
class StatisticsApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const YEAR = 2026;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::YEAR.'-06-15');
        $this->seed(CostCategorySeeder::class);
        $this->user = $this->apiUser();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_billing_statistics_of_unit_and_group(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user);
        $managementUnit = $this->makeManagementUnit($this->user, $managementGroup);
        $rentalUnit = $this->makeRentalUnit($this->user, true, $managementUnit);
        $billingInterval = $managementGroup->billingIntervals()->first();
        Cost::create([
            'costable_type' => $managementUnit->getMorphClass(), 'costable_id' => $managementUnit->id,
            'billing_interval_id' => $billingInterval->id, 'cost_category_id' => CostCategory::where('name', 'Heizkosten')->value('id'),
            'amount' => 120, 'period_date' => self::YEAR.'-02-01',
        ]);
        SettlementClaim::create(['rental_unit_id' => $rentalUnit->id, 'billing_interval_id' => $billingInterval->id, 'amount' => 20, 'date' => self::YEAR.'-03-01']);

        $this->getJson(route('api.reports.billing-statistics.management-unit', [$managementUnit, $billingInterval]))
            ->assertOk()
            ->assertJsonPath('billing_interval.id', $billingInterval->id)
            ->assertJsonPath('billing_interval.start_date', $billingInterval->start_date->toDateString())
            ->assertJsonPath('expenses.categories.0.name', 'Heizkosten')
            ->assertJsonPath('expenses.total', 120)
            ->assertJsonPath('income.open.0.vacancy', true)
            ->assertJsonPath('income.openTotal', 20)
            ->assertJsonPath('difference', 100);

        $this->getJson(route('api.reports.billing-statistics.management-group', [$managementGroup, $billingInterval]))
            ->assertOk()
            ->assertJsonPath('expenses.total', 120);
    }

    public function test_billing_statistics_refuse_foreign_records(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user);
        $managementUnit = $this->makeManagementUnit($this->user, $managementGroup);
        $stranger = $this->apiUser();
        $foreign = $this->makeManagementGroup($stranger);
        Sanctum::actingAs($this->user, ['read']);

        $this->getJson(route('api.reports.billing-statistics.management-unit', [$managementUnit, $foreign->billingIntervals()->first()]))->assertNotFound();
        $this->getJson(route('api.reports.billing-statistics.management-group', [$managementGroup, $foreign->billingIntervals()->first()]))->assertNotFound();
        $this->getJson(route('api.reports.billing-statistics.management-group', [$foreign, $foreign->billingIntervals()->first()]))->assertForbidden();
        $this->getJson(route('api.reports.billing-statistics.management-unit', [$this->makeManagementUnit($stranger, $foreign), $foreign->billingIntervals()->first()]))->assertForbidden();
    }

    public function test_annual_statement_of_management_group_and_group(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);

        $this->getJson(route('api.reports.annual-statement', [$managementGroup, 'year' => self::YEAR]))
            ->assertOk()
            ->assertJsonPath('year', self::YEAR)
            ->assertJsonPath('income.rows.0.key', 'rent')
            ->assertJsonPath('expenses.categories', [])
            ->assertJsonPath('accounts.rows', [])
            ->assertJsonPath('difference', 0);

        $this->getJson(route('api.reports.group-annual-statement', [$this->groupOf($this->user), 'year' => self::YEAR]))
            ->assertOk()
            ->assertJsonPath('year', self::YEAR)
            ->assertJsonPath('accounts.openingTotal', 0);

        $this->getJson(route('api.reports.annual-statement', [$managementGroup, 'year' => 1800]))->assertUnprocessable();
    }

    public function test_annual_statement_refuses_strangers(): void
    {
        $stranger = $this->apiUser();
        $managementGroup = $this->makeManagementGroup($stranger);
        Sanctum::actingAs($this->user, ['read']);

        $this->getJson(route('api.reports.annual-statement', $managementGroup))->assertForbidden();
        $this->getJson(route('api.reports.group-annual-statement', $this->groupOf($stranger)))->assertForbidden();
    }

    public function test_the_statistics_require_authentication(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user);
        $billingInterval = $managementGroup->billingIntervals()->first();
        $managementUnit = $this->makeManagementUnit($this->user, $managementGroup);
        $this->app['auth']->forgetGuards();

        foreach ([
            route('api.reports.annual-statement', $managementGroup),
            route('api.reports.group-annual-statement', $this->groupOf($this->user)),
            route('api.reports.billing-statistics.management-group', [$managementGroup, $billingInterval]),
            route('api.reports.billing-statistics.management-unit', [$managementUnit, $billingInterval]),
        ] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }
}
