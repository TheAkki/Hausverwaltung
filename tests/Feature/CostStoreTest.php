<?php

namespace Tests\Feature;

use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;
use App\Models\ManagementGroup;
use App\Models\User;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CostStoreTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_manually_added_cost_line_is_booked_on_the_buchungsdatum_not_the_rechnungsdatum(): void
    {
        $this->seed(CostCategorySeeder::class);

        $user = User::factory()->create();
        $group = $user->groups()->first();

        $managementGroup = ManagementGroup::create([
            'description' => 'Test Group',
            'user_group_id' => $group->id,
        ]);
        $managementUnit = $managementGroup->managementUnits()->create([
            'street' => 'Teststraße 1', 'postal_code' => '12345', 'city' => 'Teststadt',
        ]);
        $billingInterval = $managementGroup->billingIntervals()->first();
        $issuer = InvoiceIssuer::create(['name' => 'Versicherung', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $category = CostCategory::where('name', 'Sach- und Haftpflichtversicherung')->first();

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'invoice_date' => '2025-11-01',
            'booking_date' => '2026-01-02',
            'amount' => 3462.47,
            'periodicity' => 'once',
        ]);

        $response = $this->actingAs($user)->post('/costs', [
            'invoice_id' => $invoice->id,
            'costable_type' => 'management_unit',
            'costable_id' => $managementUnit->id,
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $category->id,
            'amount' => 3462.47,
        ]);

        $response->assertRedirect(route('invoices.show', $invoice));

        $cost = Cost::where('invoice_id', $invoice->id)->first();
        $this->assertNotNull($cost);
        $this->assertSame('2026-01-02', $cost->period_date->toDateString());
    }

    // KI-generiert: Eine Kostenzeile ist reine Zuordnung – ein mitgeschicktes Buchungsdatum bucht nichts.
    public function test_a_manually_added_cost_line_can_set_its_own_period_date_and_creates_no_payment(): void
    {
        $this->seed(CostCategorySeeder::class);

        $user = User::factory()->create();
        $group = $user->groups()->first();

        $managementGroup = ManagementGroup::create(['description' => 'Loan Group', 'user_group_id' => $group->id]);
        $managementUnit = $managementGroup->managementUnits()->create([
            'street' => 'Teststraße 1', 'postal_code' => '12345', 'city' => 'Teststadt',
        ]);
        $billingInterval = $managementGroup->billingIntervals()->first();
        $issuer = InvoiceIssuer::create(['name' => 'Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $zinsen = CostCategory::where('name', 'Zinsen')->first();

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'invoice_date' => '2026-03-01',
            'amount' => 1000,
            'periodicity' => 'monthly',
        ]);

        $response = $this->actingAs($user)->post('/costs', [
            'invoice_id' => $invoice->id,
            'costable_type' => 'management_unit',
            'costable_id' => $managementUnit->id,
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $zinsen->id,
            'amount' => 300,
            'period_date' => '2026-05-01',
            'booking_date' => '2026-05-03',
        ]);

        $response->assertRedirect(route('invoices.show', $invoice));

        $cost = Cost::where('invoice_id', $invoice->id)->first();
        $this->assertSame('2026-05-01', $cost->period_date->toDateString());
        $this->assertSame(0, $invoice->payments()->count());
    }

    public function test_editing_one_months_cost_of_a_recurring_invoice_is_not_capped_by_other_months(): void
    {
        // Regression test: a recurring invoice legitimately has the same amount
        // booked once per period. The CostSumWithinInvoiceAmount cap must only
        // compare costs within the same period_date, not across the whole series -
        // otherwise editing any single month's row fails once enough months exist
        // to exceed the invoice's one-off amount.
        $this->seed(CostCategorySeeder::class);

        $user = User::factory()->create();
        $group = $user->groups()->first();

        $managementGroup = ManagementGroup::create(['description' => 'F&M Group', 'user_group_id' => $group->id]);
        $managementUnit = $managementGroup->managementUnits()->create([
            'street' => 'Teststraße 1', 'postal_code' => '12345', 'city' => 'Teststadt',
        ]);
        $billingInterval = $managementGroup->billingIntervals()->first();
        $issuer = InvoiceIssuer::create(['name' => 'F&M', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $category = CostCategory::where('name', 'Gebäudereinigung & Ungezieferbekämpfung')->first();

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'invoice_date' => '2026-01-12',
            'booking_date' => '2026-01-05',
            'amount' => 368.84,
            'periodicity' => 'monthly',
        ]);

        foreach (['2026-01-05', '2026-02-05', '2026-03-05', '2026-04-05'] as $periodDate) {
            $invoice->costs()->create([
                'costable_type' => $managementUnit->getMorphClass(),
                'costable_id' => $managementUnit->id,
                'billing_interval_id' => $billingInterval->id,
                'cost_category_id' => $category->id,
                'amount' => 368.84,
                'period_date' => $periodDate,
            ]);
        }

        $march = $invoice->costs()->whereDate('period_date', '2026-03-05')->first();

        $response = $this->actingAs($user)->put(route('costs.update', $march), [
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $category->id,
            'amount' => 368.84,
            'period_date' => '2026-03-05',
        ]);

        $response->assertRedirect(route('invoices.show', $invoice));
        $response->assertSessionDoesntHaveErrors('amount');
    }

    public function test_splitting_a_single_period_still_respects_the_per_period_cap(): void
    {
        $this->seed(CostCategorySeeder::class);

        $user = User::factory()->create();
        $group = $user->groups()->first();

        $managementGroup = ManagementGroup::create(['description' => 'Loan Group 2', 'user_group_id' => $group->id]);
        $managementUnit = $managementGroup->managementUnits()->create([
            'street' => 'Teststraße 1', 'postal_code' => '12345', 'city' => 'Teststadt',
        ]);
        $billingInterval = $managementGroup->billingIntervals()->first();
        $issuer = InvoiceIssuer::create(['name' => 'Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $zinsen = CostCategory::where('name', 'Zinsen')->first();
        $tilgung = CostCategory::where('name', 'Tilgung')->first();

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'invoice_date' => '2026-03-01',
            'amount' => 1000,
            'periodicity' => 'monthly',
        ]);

        $invoice->costs()->create([
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $zinsen->id,
            'amount' => 700,
            'period_date' => '2026-05-01',
        ]);

        // Adding Tilgung for the SAME period, exceeding the 1000 cap, must still fail.
        $response = $this->actingAs($user)->post('/costs', [
            'invoice_id' => $invoice->id,
            'costable_type' => 'management_unit',
            'costable_id' => $managementUnit->id,
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $tilgung->id,
            'amount' => 400,
            'period_date' => '2026-05-01',
        ]);

        $response->assertSessionHasErrors('amount');
    }

    /**
     * Regression: splitting an invoice into cost lines whose amounts sum exactly to
     * the invoice amount on paper (2358.38 + 836.22 = 3194.60) used to be rejected –
     * floating-point addition lands a hair above the cap (3194.6000000000004), and
     * the cap check compared with a strict ">" with no rounding tolerance.
     */
    public function test_splitting_into_amounts_that_sum_exactly_to_the_cap_is_not_rejected_by_float_imprecision(): void
    {
        $this->seed(CostCategorySeeder::class);

        $user = User::factory()->create();
        $group = $user->groups()->first();

        $managementGroup = ManagementGroup::create(['description' => 'Float Precision Group', 'user_group_id' => $group->id]);
        $managementUnit = $managementGroup->managementUnits()->create([
            'street' => 'Teststraße 1', 'postal_code' => '12345', 'city' => 'Teststadt',
        ]);
        $billingInterval = $managementGroup->billingIntervals()->first();
        $issuer = InvoiceIssuer::create(['name' => 'Stadtwerke', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $heating = CostCategory::where('name', 'Heizkosten')->first();
        $water = CostCategory::where('name', 'Wasserversorgung')->first();

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'invoice_date' => '2025-10-09',
            'amount' => 3194.60,
            'periodicity' => 'once',
        ]);

        $invoice->costs()->create([
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $heating->id,
            'amount' => 2358.38,
            'period_date' => '2025-10-09',
        ]);

        $response = $this->actingAs($user)->post('/costs', [
            'invoice_id' => $invoice->id,
            'costable_type' => 'management_unit',
            'costable_id' => $managementUnit->id,
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $water->id,
            'amount' => 836.22,
            'period_date' => '2025-10-09',
        ]);

        $response->assertSessionDoesntHaveErrors('amount');
        $this->assertSame(2, $invoice->costs()->count());
    }

    public function test_disabling_the_amount_cap_allows_exceeding_the_invoice_amount_for_a_period(): void
    {
        $this->seed(CostCategorySeeder::class);

        $user = User::factory()->create();
        $group = $user->groups()->first();

        $managementGroup = ManagementGroup::create(['description' => 'Loan Group 3', 'user_group_id' => $group->id]);
        $managementUnit = $managementGroup->managementUnits()->create([
            'street' => 'Teststraße 1', 'postal_code' => '12345', 'city' => 'Teststadt',
        ]);
        $billingInterval = $managementGroup->billingIntervals()->first();
        $issuer = InvoiceIssuer::create(['name' => 'Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);
        $zinsen = CostCategory::where('name', 'Zinsen')->first();
        $tilgung = CostCategory::where('name', 'Tilgung')->first();

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'invoice_date' => '2026-03-01',
            'amount' => 1000,
            'periodicity' => 'monthly',
            'disable_amount_cap' => true,
        ]);

        $invoice->costs()->create([
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $zinsen->id,
            'amount' => 700,
            'period_date' => '2026-05-01',
        ]);

        // Same period, would exceed the 1000 cap, but the cap is disabled for this invoice.
        $response = $this->actingAs($user)->post('/costs', [
            'invoice_id' => $invoice->id,
            'costable_type' => 'management_unit',
            'costable_id' => $managementUnit->id,
            'billing_interval_id' => $billingInterval->id,
            'cost_category_id' => $tilgung->id,
            'amount' => 400,
            'period_date' => '2026-05-01',
        ]);

        $response->assertRedirect(route('invoices.show', $invoice));
        $response->assertSessionDoesntHaveErrors('amount');
        $this->assertSame(1100.0, (float) $invoice->costs()->whereDate('period_date', '2026-05-01')->sum('amount'));
    }

    public function test_the_amount_cap_checkbox_can_be_toggled_via_the_edit_form(): void
    {
        $this->seed(CostCategorySeeder::class);

        $user = User::factory()->create();
        $group = $user->groups()->first();
        $managementGroup = ManagementGroup::create(['description' => 'Toggle Group', 'user_group_id' => $group->id]);
        $issuer = InvoiceIssuer::create(['user_group_id' => $group->id, 'name' => 'Bank', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementGroup->getMorphClass(),
            'costable_id' => $managementGroup->id,
            'invoice_date' => '2026-03-01',
            'amount' => 1000,
            'periodicity' => 'once',
        ]);
        $this->assertFalse($invoice->fresh()->disable_amount_cap);

        $response = $this->actingAs($user)->put(route('invoices.update', $invoice), [
            'invoice_issuer_id' => $issuer->id,
            'invoice_date' => '2026-03-01',
            'amount' => 1000,
            'disable_amount_cap' => '1',
        ]);

        $response->assertRedirect(route('invoices.show', $invoice));
        $this->assertTrue($invoice->fresh()->disable_amount_cap);
    }

    // KI-generiert: Das Formular "Kostenzeile hinzufügen" hat kein Buchungsdatum und kein
    // Konto mehr; bezahlt wird im Abschnitt "Zahlungen".
    public function test_the_add_cost_line_form_has_no_booking_date_or_konto(): void
    {
        $this->seed(CostCategorySeeder::class);

        $user = User::factory()->create();
        $group = $user->groups()->first();

        $managementGroup = ManagementGroup::create(['description' => 'Concordia Group', 'user_group_id' => $group->id]);
        $managementUnit = $managementGroup->managementUnits()->create([
            'street' => 'Teststraße 1', 'postal_code' => '12345', 'city' => 'Teststadt',
        ]);
        $issuer = InvoiceIssuer::create(['name' => 'Concordia', 'street' => 'A', 'postal_code' => '1', 'city' => 'B']);

        $invoice = Invoice::create([
            'invoice_issuer_id' => $issuer->id,
            'costable_type' => $managementUnit->getMorphClass(),
            'costable_id' => $managementUnit->id,
            'invoice_date' => '2025-11-01',
            'booking_date' => '2026-01-02',
            'amount' => 3462.47,
            'periodicity' => 'once',
        ]);

        $response = $this->actingAs($user)->get(route('invoices.show', $invoice));

        $response->assertOk();
        $response->assertDontSee('id="new_booking_date"', false);
        $response->assertDontSee('id="new_account_id"', false);
        $response->assertSee('id="new_period_date"', false);
    }
}
