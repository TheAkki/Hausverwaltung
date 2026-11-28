<?php

// KI-generiert

namespace Tests\Feature\Api;

use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Models\ManagementGroup;
use App\Models\User;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * REST-API der Serien (Konzept.md "#### Serie") und "invoice_series_id" der Rechnungen.
 */
class SeriesApiTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private CostCategory $category;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
        $this->seed(CostCategorySeeder::class);
        $this->user = $this->apiUser();
        $this->managementGroup = $this->makeManagementGroup($this->user);
        $this->category = CostCategory::where('name', 'Zinsen')->firstOrFail();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function body(array $overrides = []): array
    {
        return [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'costable' => 'management_group:'.$this->managementGroup->id,
            'periodicity' => Invoice::PERIODICITY_YEARLY,
            'recurrence_start' => '2025-02-01',
            'recurrence_end' => '2026-12-31',
            'description' => 'Karte',
            'allocations' => [['cost_category_id' => $this->category->id, 'amount' => 6]],
            ...$overrides,
        ];
    }

    private function createSeries(): int
    {
        return $this->postJson('/api/invoice-series', $this->body())->assertCreated()->json('id');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function invoiceBody(int $seriesId, array $overrides = []): array
    {
        return [
            'invoice_issuer_id' => InvoiceSeries::findOrFail($seriesId)->invoice_issuer_id,
            'invoice_date' => '2026-02-06', 'booking_date' => '2026-02-06', 'periodicity' => 'once', 'amount' => 7,
            'costable' => 'management_group:'.$this->managementGroup->id,
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'cost_category_id' => $this->category->id, InvoiceSeries::FIELD_SERIES => $seriesId,
            ...$overrides,
        ];
    }

    // KI-generiert
    public function test_a_series_is_created_listed_and_shown_with_its_terms(): void
    {
        $id = $this->createSeries();

        $this->getJson('/api/invoice-series')->assertOk()
            ->assertJsonPath('data.0.id', $id)->assertJsonPath('data.0.invoices_count', 0);
        $this->getJson("/api/invoice-series/{$id}")->assertOk()
            ->assertJsonPath('periodicity', 'yearly')
            ->assertJsonCount(2, 'terms')
            ->assertJsonPath('terms.0.date', '2025-02-01')
            ->assertJsonPath('terms.0.invoice_id', null)
            ->assertJsonPath('terms.0.forecast', 6);
    }

    // KI-generiert
    public function test_the_list_filters_by_issuer_and_assignment(): void
    {
        $id = $this->createSeries();
        $issuer = InvoiceSeries::findOrFail($id)->invoice_issuer_id;

        $this->getJson('/api/invoice-series?invoice_issuer_id='.$issuer)->assertJsonCount(1, 'data');
        $this->getJson('/api/invoice-series?invoice_issuer_id=999999')->assertJsonCount(0, 'data');
        $this->getJson('/api/invoice-series?costable=management_group:'.$this->managementGroup->id)->assertJsonCount(1, 'data');
        $this->getJson('/api/invoice-series?costable=kaputt')->assertUnprocessable();
    }

    // KI-generiert
    public function test_invalid_input_is_rejected(): void
    {
        $this->postJson('/api/invoice-series', $this->body(['periodicity' => 'once']))->assertJsonValidationErrors('periodicity');
        $this->postJson('/api/invoice-series', $this->body(['recurrence_end' => '2020-01-01']))->assertJsonValidationErrors('recurrence_end');
        $this->postJson('/api/invoice-series', $this->body(['allocations' => []]))->assertJsonValidationErrors('allocations');
        $this->postJson('/api/invoice-series', $this->body(['costable' => 'falsch']))->assertJsonValidationErrors('costable');
        $this->postJson('/api/invoice-series', $this->body(['description' => str_repeat('x', InvoiceSeries::DESCRIPTION_MAX_LENGTH + 1)]))
            ->assertJsonValidationErrors('description');

        $this->assertSame(0, InvoiceSeries::count());
    }

    // KI-generiert
    public function test_foreign_records_are_out_of_reach(): void
    {
        $other = User::factory()->create();

        $this->postJson('/api/invoice-series', $this->body(['invoice_issuer_id' => $this->makeIssuer($other)->id]))->assertForbidden();
        $this->postJson('/api/invoice-series', $this->body(['costable' => 'management_group:'.$this->makeManagementGroup($other)->id]))->assertForbidden();
        $id = $this->createSeries();

        Sanctum::actingAs($other, ['*']);
        $this->getJson("/api/invoice-series/{$id}")->assertForbidden();
        $this->putJson("/api/invoice-series/{$id}", ['description' => 'X'])->assertForbidden();
        $this->deleteJson("/api/invoice-series/{$id}")->assertForbidden();
        $this->getJson('/api/invoice-series')->assertJsonCount(0, 'data');
    }

    // KI-generiert
    public function test_a_partial_update_keeps_the_other_fields(): void
    {
        $id = $this->createSeries();

        $this->putJson("/api/invoice-series/{$id}", ['recurrence_end' => '2027-12-31'])->assertOk()
            ->assertJsonPath('description', 'Karte')
            ->assertJsonPath('allocations.0.cost_category_id', $this->category->id);

        $this->assertSame(3, InvoiceSeries::findOrFail($id)->forecastCosts()->count());
    }

    // KI-generiert
    public function test_an_update_can_move_the_series_and_replace_the_allocation(): void
    {
        $id = $this->createSeries();
        $unit = $this->makeManagementUnit($this->user, $this->managementGroup);
        $repayment = CostCategory::where('name', 'Tilgung')->firstOrFail();

        $this->putJson("/api/invoice-series/{$id}", [
            'costable' => 'management_unit:'.$unit->id,
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'allocations' => [['cost_category_id' => $repayment->id, 'amount' => 3]],
        ])->assertOk()->assertJsonPath('costable_type', 'management_unit');

        $this->assertSame([$repayment->id], InvoiceSeries::findOrFail($id)->forecastCosts()->distinct()->pluck('cost_category_id')->all());
    }

    // KI-generiert
    public function test_a_series_is_deleted_and_its_invoices_stay(): void
    {
        $id = $this->createSeries();
        $invoiceId = $this->postJson('/api/invoices', $this->invoiceBody($id))->assertCreated()->json('id');

        $this->deleteJson("/api/invoice-series/{$id}")->assertNoContent();

        $this->assertNull(Invoice::findOrFail($invoiceId)->invoice_series_id);
    }

    // KI-generiert
    public function test_an_invoice_with_its_series_fulfills_a_term(): void
    {
        $id = $this->createSeries();

        $invoiceId = $this->postJson('/api/invoices', $this->invoiceBody($id))->assertCreated()
            ->assertJsonPath(InvoiceSeries::FIELD_SERIES, $id)->json('id');

        $this->getJson("/api/invoice-series/{$id}")
            ->assertJsonPath('terms.1.invoice_id', $invoiceId)
            ->assertJsonPath('terms.1.amount', 7)
            ->assertJsonPath('terms.0.forecast', 7);
    }

    // KI-generiert
    public function test_an_unfitting_or_invisible_series_is_rejected_for_an_invoice(): void
    {
        $id = $this->createSeries();
        $foreignSeries = (function () {
            $other = User::factory()->create();
            Sanctum::actingAs($other, ['*']);
            $foreignId = $this->postJson('/api/invoice-series', [
                ...$this->body(), 'invoice_issuer_id' => $this->makeIssuer($other)->id,
                'costable' => 'management_group:'.$this->makeManagementGroup($other)->id,
            ])->json('id');
            Sanctum::actingAs($this->user, ['*']);

            return $foreignId;
        })();

        $this->postJson('/api/invoices', $this->invoiceBody($id, ['invoice_issuer_id' => $this->makeIssuer($this->user)->id]))
            ->assertJsonValidationErrors(InvoiceSeries::FIELD_SERIES);
        $this->postJson('/api/invoices', $this->invoiceBody($id, ['periodicity' => 'monthly', 'recurrence_start' => '2026-01-01', 'recurrence_end' => '2026-03-01']))
            ->assertJsonValidationErrors(InvoiceSeries::FIELD_SERIES);
        $this->postJson('/api/invoices', $this->invoiceBody($foreignSeries, ['invoice_issuer_id' => $this->makeIssuer($this->user)->id]))
            ->assertJsonValidationErrors(InvoiceSeries::FIELD_SERIES);
        $this->assertSame(0, Invoice::count());
    }

    // KI-generiert
    public function test_the_series_of_an_invoice_is_changed_by_update(): void
    {
        $id = $this->createSeries();
        $invoiceId = $this->postJson('/api/invoices', $this->invoiceBody($id, [InvoiceSeries::FIELD_SERIES => null]))->json('id');
        $update = ['invoice_issuer_id' => InvoiceSeries::findOrFail($id)->invoice_issuer_id, 'amount' => 7, 'invoice_date' => '2026-02-06'];

        $this->putJson("/api/invoices/{$invoiceId}", [...$update, InvoiceSeries::FIELD_SERIES => $id])->assertOk();
        $this->assertSame($id, Invoice::findOrFail($invoiceId)->invoice_series_id);

        $this->putJson("/api/invoices/{$invoiceId}", $update)->assertOk();
        $this->assertSame($id, Invoice::findOrFail($invoiceId)->invoice_series_id, 'Ohne Angabe bleibt die Serie.');
    }
}
