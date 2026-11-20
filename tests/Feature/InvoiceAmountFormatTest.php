<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\User;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Beträge in den Rechnungen erscheinen einheitlich mit zwei Nachkommastellen – in der
 * Anzeige und in den vorbelegten Eingabefeldern.
 */
class InvoiceAmountFormatTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private Invoice $invoice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
        $this->user = User::factory()->create();
        $managementGroup = $this->makeManagementGroup($this->user);
        $this->invoice = Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 100, 'effective_amount' => 97.5,
            'invoice_date' => '2026-01-05', 'periodicity' => 'once',
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
        ]);
        $this->invoice->costs()->create([
            'costable_type' => $managementGroup->getMorphClass(), 'costable_id' => $managementGroup->id,
            'billing_interval_id' => $managementGroup->billingIntervals()->value('id'),
            'cost_category_id' => CostCategory::whereNull('user_group_id')->value('id'),
            'amount' => 45.5, 'period_date' => '2026-01-05',
        ]);
    }

    public function test_the_invoice_page_shows_amounts_and_cost_lines_with_two_decimals(): void
    {
        // Ein zweites Abrechnungsintervall, damit die Zeile auch "Teilen" anbietet.
        $this->invoice->costable->billingIntervals()->create(['start_date' => '2027-01-01', 'end_date' => '2027-12-31', 'description' => '2027']);

        $response = $this->actingAs($this->user)->get(route('invoices.show', $this->invoice))->assertOk();

        $response->assertSee('100,00 €', false);
        $response->assertSee('97,50 €', false);
        $response->assertSee('name="amount" value="45.50"', false);
        $response->assertSee('max="45.50"', false);
        $response->assertDontSee('value="45.5"', false);
    }

    public function test_the_edit_form_prefills_amounts_with_two_decimals(): void
    {
        $response = $this->actingAs($this->user)->get(route('invoices.edit', $this->invoice))->assertOk();

        $response->assertSee('value="100.00"', false);
        $response->assertSee('value="97.50"', false);
    }

    public function test_every_amount_field_of_the_invoice_pages_is_normalized_while_typing(): void
    {
        $pages = [
            route('invoices.show', $this->invoice), route('invoices.edit', $this->invoice),
            route('invoices.create'), route('invoices.index'),
        ];

        foreach ($pages as $page) {
            $html = $this->actingAs($this->user)->get($page)->assertOk()->getContent();
            preg_match_all('/<input[^>]*step="0\.01"[^>]*>/', $html, $fields);

            $this->assertNotEmpty($fields[0], $page);
            foreach ($fields[0] as $field) {
                $this->assertStringContainsString('data-money', $field, $page);
            }
        }
    }
}
