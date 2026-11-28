<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Models\ManagementGroup;
use App\Models\User;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * NormalizeMoneyInput: Betragsfelder der Weboberfläche nehmen deutsche Eingaben
 * ("1.234,56 €") an – in Formularen, in Zeilen einer Aufteilung und in Filtern.
 */
class NormalizeMoneyInputTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private CostCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $this->managementGroup = $this->makeManagementGroup($this->user);
        $this->category = CostCategory::where('name', 'Zinsen')->firstOrFail();
    }

    private function invoice(float $amount, string $description = 'Rechnung'): Invoice
    {
        return Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => $amount, 'description' => $description,
            'invoice_date' => '2026-01-05', 'periodicity' => 'once',
            'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
    }

    private function cost(Invoice $invoice, float $amount): Cost
    {
        return $invoice->costs()->create([
            'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
            'billing_interval_id' => $this->managementGroup->billingIntervals()->value('id'),
            'cost_category_id' => $this->category->id, 'amount' => $amount, 'period_date' => '2026-01-05',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function costForm(Cost $cost, string $amount): array
    {
        return [
            'billing_interval_id' => $cost->billing_interval_id, 'cost_category_id' => $cost->cost_category_id,
            'period_date' => '2026-01-05', 'amount' => $amount,
        ];
    }

    // KI-generiert
    public function test_a_german_amount_with_euro_sign_is_saved_as_number(): void
    {
        $cost = $this->cost($this->invoice(2000), 45.5);

        $this->actingAs($this->user)->put(route('costs.update', $cost), $this->costForm($cost, '1.234,56 €'))
            ->assertSessionHasNoErrors();

        $this->assertSame(1234.56, round((float) $cost->fresh()->amount, 2));
    }

    // KI-generiert
    public function test_a_point_before_three_digits_is_a_thousands_separator(): void
    {
        $cost = $this->cost($this->invoice(2000), 45.5);

        $this->actingAs($this->user)->put(route('costs.update', $cost), $this->costForm($cost, '1.500'))->assertSessionHasNoErrors();
        $this->assertSame(1500.0, round((float) $cost->fresh()->amount, 2));

        $this->actingAs($this->user)->put(route('costs.update', $cost), $this->costForm($cost, '3.40'))->assertSessionHasNoErrors();
        $this->assertSame(3.4, round((float) $cost->fresh()->amount, 2));
    }

    // KI-generiert
    public function test_an_unreadable_amount_is_rejected_and_shown_as_typed(): void
    {
        $invoice = $this->invoice(2000);
        $cost = $this->cost($invoice, 45.5);

        $this->actingAs($this->user)->from(route('invoices.show', $invoice))
            ->put(route('costs.update', $cost), $this->costForm($cost, '12,3,4'))
            ->assertSessionHasErrors('amount');

        $this->assertSame(45.5, round((float) $cost->fresh()->amount, 2));
    }

    // KI-generiert
    public function test_amounts_in_allocation_rows_are_read_in_german(): void
    {
        $this->actingAs($this->user)->post(route('invoice-series.store'), [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'costable' => 'management_group:'.$this->managementGroup->id,
            'description' => 'Kartengebühr', 'periodicity' => Invoice::PERIODICITY_YEARLY,
            'recurrence_start' => '2025-02-01', 'recurrence_end' => '2026-12-31',
            'allocations' => [['cost_category_id' => $this->category->id, 'amount' => '1.500,25']],
        ])->assertSessionHasNoErrors();

        $this->assertSame(1500.25, round((float) InvoiceSeries::sole()->allocations->sole()->amount, 2));
    }

    // KI-generiert
    public function test_the_amount_filter_of_the_invoice_list_reads_german_amounts(): void
    {
        $this->invoice(999.99, 'Kleine Rechnung');
        $this->invoice(1000.5, 'Große Rechnung');

        $this->actingAs($this->user)->get(route('invoices.index', ['amount_min' => '1.000,00 €']))
            ->assertOk()
            ->assertSee('Große Rechnung')
            ->assertDontSee('Kleine Rechnung')
            ->assertSee('value="1.000,00"', false);
    }

    // KI-generiert
    public function test_only_configured_fields_are_converted(): void
    {
        config(['money.input_fields' => []]);
        $cost = $this->cost($this->invoice(2000), 45.5);

        $this->actingAs($this->user)->put(route('costs.update', $cost), $this->costForm($cost, '12,50'))
            ->assertSessionHasErrors('amount');

        $this->assertSame(45.5, round((float) $cost->fresh()->amount, 2));
    }

    // KI-generiert
    public function test_the_api_keeps_expecting_plain_numbers(): void
    {
        $user = $this->apiUser();

        $this->postJson(route('api.invoices.store'), [
            'invoice_issuer_id' => $this->makeIssuer($user)->id, 'invoice_date' => '2026-01-05', 'periodicity' => 'once',
            'amount' => '3,40', 'costable' => 'management_group:'.$this->makeManagementGroup($user)->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('amount');
    }
}
