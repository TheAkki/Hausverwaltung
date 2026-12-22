<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\AccountTransfer;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\RentPaymentGenerator;
use App\Services\Reports\TaxOverview;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Weitere Berichte über die API (Konzept.md "## API" → Berichte erstellen):
 * Steuerübersicht, Kontoübersicht (Grob- und Feinübersicht) und nicht zugeordnete
 * Buchungen – mit derselben Logik wie die Webseiten.
 */
class ReportsApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private const TODAY = '2026-06-15';

    private const YEAR = 2026;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(self::TODAY);
        $this->seed(CostCategorySeeder::class);
        $this->user = $this->apiUser();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function bookedCost(ManagementGroup $managementGroup, int $categoryId, float $amount, ?string $bookingDate): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => $amount, 'invoice_date' => '2026-01-05',
            'periodicity' => 'once', 'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
            'description' => 'Grundsteuer',
        ]);
        $invoice->costs()->create([
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
            'billing_interval_id' => $managementGroup->billingIntervals()->value('id'), 'cost_category_id' => $categoryId,
            'amount' => $amount, 'period_date' => '2026-01-05',
        ]);

        // KI-generiert: "gebucht" heißt bezahlt (Konzept.md "#### Zahlungen").
        if ($bookingDate !== null) {
            $invoice->payments()->create(['period_date' => '2026-01-05', 'payment_date' => $bookingDate, 'amount' => $amount]);
        }

        return $invoice;
    }

    private function taxScenario(): ManagementGroup
    {
        $managementGroup = $this->makeManagementGroup($this->user);
        $rentalUnit = $this->makeRentalUnit($this->user, managementUnit: $this->makeManagementUnit($this->user, $managementGroup));
        $lease = Lease::create(['rental_unit_id' => $rentalUnit->id, 'start_date' => '2026-01-01', 'rent_adjustment_type' => 'fixed', 'cold_rent' => 500]);
        $interval = $lease->leaseIntervals()->first();
        $interval->update(['rent_amount' => 500, 'utility_advance_payment' => 100]);
        app(RentPaymentGenerator::class)->generate($interval);
        $interval->rentPayments()->whereDate('period_date', '2026-01-01')->first()->update(['booking_date' => '2026-01-03']);

        $taxRelevant = CostCategory::whereNull('user_group_id')->where('is_tax_relevant', true)->value('id');
        $this->bookedCost($managementGroup, $taxRelevant, 80, '2026-02-01');
        $this->bookedCost($managementGroup, $taxRelevant, 999, null);

        return $managementGroup;
    }

    public function test_the_tax_overview_matches_the_web_calculation(): void
    {
        $managementGroup = $this->taxScenario();

        $response = $this->getJson(route('api.reports.tax-overview', [$managementGroup, 'year' => self::YEAR]))
            ->assertOk()
            ->assertJsonPath('year', self::YEAR)
            ->assertJsonPath('expenses.grandTotal', 80);

        $this->assertEquals(500, $response->json('income.totals.rent'));
        $expected = json_decode(json_encode(app(TaxOverview::class)->for($managementGroup->fresh(), self::YEAR)), true);
        $this->assertEquals($expected['income'], $response->json('income'));
        $this->assertEquals($expected['expenses'], $response->json('expenses'));
    }

    public function test_the_year_defaults_to_now_and_is_validated(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user);

        $this->getJson(route('api.reports.tax-overview', $managementGroup))->assertOk()->assertJsonPath('year', self::YEAR);
        foreach (['abc', '1800', '2300'] as $year) {
            $this->getJson(route('api.reports.tax-overview', [$managementGroup, 'year' => $year]))
                ->assertUnprocessable()->assertJsonValidationErrors('year');
        }
    }

    public function test_reports_of_foreign_management_groups_are_forbidden(): void
    {
        $foreign = $this->makeManagementGroup(User::factory()->create(), kontosystem: true);
        $account = $foreign->accounts()->create(['name' => 'Giro', 'start_date' => '2026-01-01']);

        $this->getJson(route('api.reports.tax-overview', $foreign))->assertForbidden();
        $this->getJson(route('api.reports.account-overview', $foreign))->assertForbidden();
        $this->getJson(route('api.reports.account-statement', $account))->assertForbidden();
    }

    public function test_the_account_overview_lists_each_account_with_its_balances(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2026-01-01', 'initial_balance' => 1000]);

        $response = $this->getJson(route('api.reports.account-overview', [$managementGroup, 'year' => self::YEAR]))
            ->assertOk()
            ->assertJsonPath('year', self::YEAR)
            ->assertJsonPath('rows.0.account.name', 'Giro');

        $this->assertEquals(1000, $response->json('closingTotal'));
        $this->assertEqualsCanonicalizing(
            ['id', 'name', 'type', 'description', 'is_default', 'start_date', 'initial_balance'],
            array_keys($response->json('rows.0.account')),
        );
    }

    public function test_account_reports_need_the_kontosystem(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user);
        $account = $managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2026-01-01']);
        $message = __('In der Verwaltungsgruppe „:management_group“ ist das Kontensystem nicht aktiviert.', ['management_group' => 'MG']);

        $this->getJson(route('api.reports.account-overview', $managementGroup))->assertNotFound()->assertJsonPath('message', $message);
        $this->getJson(route('api.reports.account-statement', $account))->assertNotFound()->assertJsonPath('message', $message);
    }

    public function test_the_account_statement_lists_bookings_with_running_balance_and_labels(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $giro = $managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2026-01-01', 'initial_balance' => 1000]);
        $reserve = $managementGroup->accounts()->create(['name' => 'Rücklage', 'start_date' => '2026-01-01']);
        AccountTransfer::create(['from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 100, 'transfer_date' => '2026-02-01']);

        $response = $this->getJson(route('api.reports.account-statement', [$giro, 'from' => '2026-01-01', 'to' => '2026-12-31']))
            ->assertOk()
            ->assertJsonPath('account.name', 'Giro')
            ->assertJsonPath('from', '2026-01-01')
            ->assertJsonPath('to', '2026-12-31')
            ->assertJsonPath('entries.1.type', 'transfer_out')
            ->assertJsonMissingPath('labels');

        $this->assertEquals(0, $response->json('opening'));
        $this->assertEquals(900, $response->json('closing'));
        $this->assertEquals(900, $response->json('entries.1.balance'));
        $this->assertNotEmpty($response->json('entries.1.label'));
        $this->assertArrayNotHasKey('url', $response->json('entries.1'));
    }

    public function test_the_statement_period_defaults_to_this_year_and_is_validated(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);
        $account = $managementGroup->accounts()->create(['name' => 'Giro', 'start_date' => '2026-01-01']);

        $this->getJson(route('api.reports.account-statement', $account))
            ->assertOk()->assertJsonPath('from', '2026-01-01')->assertJsonPath('to', '2026-12-31');
        $this->getJson(route('api.reports.account-statement', [$account, 'from' => 'gestern']))->assertJsonValidationErrors('from');
        $this->getJson(route('api.reports.account-statement', [$account, 'from' => '2026-05-01', 'to' => '2026-04-01']))
            ->assertUnprocessable()->assertJsonValidationErrors('to');
    }

    public function test_unassigned_bookings_list_own_invoices_whose_costs_do_not_add_up(): void
    {
        $managementGroup = $this->makeManagementGroup($this->user);
        $category = CostCategory::whereNull('user_group_id')->value('id');
        $invoice = $this->bookedCost($managementGroup, $category, 60, null);
        $invoice->update(['amount' => 100]);

        $stranger = User::factory()->create();
        Sanctum::actingAs($stranger, ['*']);
        $this->getJson(route('api.reports.unassigned-bookings'))->assertOk()->assertExactJson([]);

        Sanctum::actingAs($this->user, ['*']);
        $response = $this->getJson(route('api.reports.unassigned-bookings'))
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.invoice.id', $invoice->id)
            ->assertJsonPath('0.invoice.invoice_issuer', 'Stadtwerke')
            ->assertJsonPath('0.invoice.costable', 'management_group:'.$managementGroup->id)
            ->assertJsonPath('0.date', '2026-01-05');

        $this->assertEquals(40, $response->json('0.difference'));
        $this->assertArrayNotHasKey('costs', $response->json('0.invoice'));
    }

    public function test_the_new_reports_require_authentication(): void
    {
        $this->app['auth']->forgetGuards();
        $managementGroup = $this->makeManagementGroup($this->user, kontosystem: true);

        foreach ([
            route('api.reports.tax-overview', $managementGroup),
            route('api.reports.account-overview', $managementGroup),
            route('api.reports.unassigned-bookings'),
        ] as $url) {
            $this->getJson($url)->assertUnauthorized();
        }
    }
}
