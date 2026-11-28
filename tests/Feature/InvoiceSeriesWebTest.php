<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\SeriesRecorder;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Serien in der Weboberfläche (Konzept.md "#### Serie") und "gehört zu Serie" im
 * Rechnungsformular.
 */
class InvoiceSeriesWebTest extends TestCase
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
        $this->user = User::factory()->create();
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
    private function form(array $overrides = []): array
    {
        return [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'invoice_issuer_account_id' => '',
            'costable' => 'management_group:'.$this->managementGroup->id,
            'description' => 'Kartengebühr',
            'periodicity' => Invoice::PERIODICITY_YEARLY,
            'recurrence_start' => '2025-02-01',
            'recurrence_end' => '2026-12-31',
            'allocations' => [
                ['cost_category_id' => $this->category->id, 'amount' => '6'],
                ['cost_category_id' => '', 'amount' => ''],
            ],
            ...$overrides,
        ];
    }

    private function series(?User $owner = null): InvoiceSeries
    {
        $owner ??= $this->user;
        $managementGroup = $owner->is($this->user) ? $this->managementGroup : $this->makeManagementGroup($owner);

        return app(SeriesRecorder::class)->create($managementGroup, [
            'invoice_issuer_id' => $this->makeIssuer($owner)->id, 'periodicity' => Invoice::PERIODICITY_YEARLY,
            'recurrence_start' => '2025-02-01', 'recurrence_end' => '2026-12-31', 'description' => 'Karte',
        ], [['cost_category_id' => $this->category->id, 'amount' => 6]]);
    }

    // KI-generiert
    public function test_a_series_is_created_from_the_form_ignoring_empty_rows(): void
    {
        $response = $this->actingAs($this->user)->post(route('invoice-series.store'), $this->form());

        $series = InvoiceSeries::sole();
        $response->assertRedirect(route('invoice-series.show', $series));
        $this->assertSame('Kartengebühr', $series->description);
        $this->assertSame([$this->category->id], $series->allocations->pluck('cost_category_id')->all());
        $this->assertSame(2, $series->forecastCosts()->count());
    }

    // KI-generiert
    public function test_invalid_input_is_rejected_with_field_errors(): void
    {
        $this->actingAs($this->user)
            ->post(route('invoice-series.store'), $this->form(['periodicity' => 'weekly', 'recurrence_start' => '']))
            ->assertSessionHasErrors(['periodicity', 'recurrence_start']);

        $this->actingAs($this->user)
            ->post(route('invoice-series.store'), $this->form(['allocations' => [['cost_category_id' => '', 'amount' => '']]]))
            ->assertSessionHasErrors('allocations');

        $this->assertSame(0, InvoiceSeries::count());
    }

    // KI-generiert
    public function test_a_foreign_assignment_or_issuer_is_forbidden(): void
    {
        $other = User::factory()->create();

        $this->actingAs($this->user)
            ->post(route('invoice-series.store'), $this->form(['costable' => 'management_group:'.$this->makeManagementGroup($other)->id]))
            ->assertForbidden();
        $this->actingAs($this->user)
            ->post(route('invoice-series.store'), $this->form(['invoice_issuer_id' => $this->makeIssuer($other)->id]))
            ->assertForbidden();
        $this->actingAs($this->user)
            ->post(route('invoice-series.store'), $this->form(['costable' => 'unbekannt:1']))
            ->assertNotFound();

        $this->assertSame(0, InvoiceSeries::count());
    }

    // KI-generiert
    public function test_index_and_show_list_only_visible_series_with_their_terms(): void
    {
        $own = $this->series();
        $foreign = $this->series(User::factory()->create());

        $this->actingAs($this->user)->get(route('invoice-series.index'))
            ->assertOk()->assertSee('Karte')->assertSee(route('invoice-series.show', $own))
            ->assertDontSee(route('invoice-series.show', $foreign));

        $this->actingAs($this->user)->get(route('invoice-series.show', $own))
            ->assertOk()->assertSee('01.02.2025')->assertSee('01.02.2026')->assertSee(__('Prognose'));

        $this->actingAs($this->user)->get(route('invoice-series.show', $foreign))->assertForbidden();
        $this->actingAs($this->user)->get(route('invoice-series.edit', $foreign))->assertForbidden();
    }

    // KI-generiert
    public function test_create_and_edit_forms_render(): void
    {
        $series = $this->series();

        $this->actingAs($this->user)->get(route('invoice-series.create'))->assertOk()->assertSee('allocations[2][cost_category_id]', false);
        $this->actingAs($this->user)->get(route('invoice-series.edit', $series))->assertOk()->assertSee('Karte');
    }

    // KI-generiert
    public function test_a_series_is_updated_and_deleted(): void
    {
        $series = $this->series();

        $this->actingAs($this->user)
            ->put(route('invoice-series.update', $series), $this->form([
                'invoice_issuer_id' => $series->invoice_issuer_id, 'recurrence_end' => '2027-12-31',
            ]))
            ->assertRedirect(route('invoice-series.show', $series));
        $this->assertSame(3, $series->forecastCosts()->count());

        $this->actingAs($this->user)->delete(route('invoice-series.destroy', $series))->assertRedirect(route('invoice-series.index'));
        $this->assertSame(0, InvoiceSeries::count());
    }

    // KI-generiert
    public function test_another_user_can_neither_update_nor_delete(): void
    {
        $series = $this->series();
        $other = User::factory()->create();

        $this->actingAs($other)->put(route('invoice-series.update', $series), $this->form())->assertForbidden();
        $this->actingAs($other)->delete(route('invoice-series.destroy', $series))->assertForbidden();
        $this->assertSame(1, InvoiceSeries::count());
    }

    // KI-generiert
    public function test_an_invoice_is_created_with_its_series_and_shows_it(): void
    {
        $series = $this->series();

        $this->actingAs($this->user)->post(route('invoices.store'), [
            'invoice_issuer_id' => $series->invoice_issuer_id, 'invoice_date' => '2026-02-06', 'booking_date' => '2026-02-06',
            'periodicity' => 'once', 'amount' => 6, 'costable' => 'management_group:'.$this->managementGroup->id,
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'cost_category_id' => $this->category->id, InvoiceSeries::FIELD_SERIES => $series->id,
        ])->assertRedirect();

        $invoice = Invoice::sole();
        $this->assertSame($series->id, $invoice->invoice_series_id);
        $this->assertSame(1, $series->forecastCosts()->count());

        $this->actingAs($this->user)->get(route('invoices.show', $invoice))
            ->assertOk()->assertSee(route('invoice-series.show', $series));
        $this->actingAs($this->user)->get(route('invoices.create'))
            ->assertOk()->assertSee('data-issuer="'.$series->invoice_issuer_id.'"', false);
    }

    // KI-generiert
    public function test_an_invisible_series_cannot_be_assigned(): void
    {
        $foreign = $this->series(User::factory()->create());

        $this->actingAs($this->user)->post(route('invoices.store'), [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'invoice_date' => '2026-02-06', 'periodicity' => 'once',
            'amount' => 6, 'costable' => 'management_group:'.$this->managementGroup->id,
            'billing_interval_id' => $this->managementGroup->billingIntervals()->first()->id,
            'cost_category_id' => $this->category->id, InvoiceSeries::FIELD_SERIES => $foreign->id,
        ])->assertSessionHasErrors(InvoiceSeries::FIELD_SERIES);

        $this->assertSame(0, Invoice::count());
    }

    // KI-generiert
    public function test_the_series_of_an_invoice_can_be_set_and_removed_when_editing(): void
    {
        $series = $this->series();
        $invoice = Invoice::create([
            'invoice_issuer_id' => $series->invoice_issuer_id, 'amount' => 6, 'invoice_date' => '2026-02-06',
            'periodicity' => 'once', 'costable_type' => 'management_group', 'costable_id' => $this->managementGroup->id,
        ]);
        $update = fn (?int $seriesId) => $this->actingAs($this->user)->put(route('invoices.update', $invoice), [
            'invoice_issuer_id' => $invoice->invoice_issuer_id, 'amount' => 6, 'invoice_date' => '2026-02-06',
            InvoiceSeries::FIELD_SERIES => $seriesId,
        ]);

        $update($series->id)->assertRedirect();
        $this->assertSame($series->id, $invoice->fresh()->invoice_series_id);

        $update(null)->assertRedirect();
        $this->assertNull($invoice->fresh()->invoice_series_id);
    }

    // KI-generiert
    public function test_the_navigation_links_to_the_series(): void
    {
        $this->actingAs($this->user)->get(route('invoices.index'))->assertOk()->assertSee(route('invoice-series.index'));
    }
}
