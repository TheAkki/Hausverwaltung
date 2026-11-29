<?php

// KI-generiert

namespace Tests\Feature;

use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\User;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\CostSegment;
use App\Services\InvoiceSeries\DuplicateCategoryException;
use App\Services\InvoiceSeries\InvoiceBookingRecorder;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use Database\Seeders\CostCategorySeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Api\Concerns\CreatesApiFixtures;
use Tests\TestCase;

/**
 * Dieselbe Kategorie zweimal in einer Aufteilung (Konzept.md "### Rechnungen"): Je
 * Termin gibt es eine Kostenzeile je Kategorie – ein zweiter Anteil ging früher still
 * verloren (Rechnung über 17,26 € mit 16,20 € + 1,06 € "Material" ergab nur 16,20 €).
 * REST-API, Seeder und die Schreiber lehnen das jetzt ab.
 */
class DuplicateCategoryAllocationTest extends TestCase
{
    use CreatesApiFixtures, RefreshDatabase;

    private User $user;

    private ManagementGroup $managementGroup;

    private CostCategory $material;

    private CostCategory $other;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
        $this->seed(CostCategorySeeder::class);
        $this->user = $this->apiUser();
        $this->managementGroup = $this->makeManagementGroup($this->user);
        $this->material = CostCategory::where('name', 'Zinsen')->firstOrFail();
        $this->other = CostCategory::where('name', 'Tilgung')->firstOrFail();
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
    private function payload(array $overrides = []): array
    {
        return [
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id,
            'invoice_date' => '2026-03-10', 'booking_date' => '2026-03-14', 'periodicity' => 'once', 'amount' => 17.26,
            'costable' => "management_group:{$this->managementGroup->id}",
            'allocations' => [
                ['cost_category_id' => $this->material->id, 'amount' => 16.20],
                ['cost_category_id' => $this->material->id, 'amount' => 1.06],
            ],
            ...$overrides,
        ];
    }

    private function invoice(string $periodicity = 'once'): Invoice
    {
        return Invoice::create([
            'invoice_issuer_id' => $this->makeIssuer($this->user)->id, 'amount' => 17.26, 'invoice_date' => '2026-03-10',
            'periodicity' => $periodicity, 'costable_type' => $this->managementGroup->getMorphClass(), 'costable_id' => $this->managementGroup->id,
        ]);
    }

    // KI-generiert
    public function test_distinct_categories_pass_and_the_second_occurrence_is_named(): void
    {
        CostAllocation::assertDistinctCategories([]);
        CostAllocation::assertDistinctCategories([new CostAllocation(10, $this->material), new CostAllocation(5, $this->other)]);

        try {
            CostAllocation::assertDistinctCategories([
                new CostAllocation(10, $this->material), new CostAllocation(5, $this->other), new CostAllocation(1, $this->material),
            ]);
            $this->fail('Eine doppelte Kategorie hätte abgelehnt werden müssen.');
        } catch (DuplicateCategoryException $exception) {
            $this->assertSame(2, $exception->index);
            $this->assertStringContainsString('"Zinsen" ist mehrfach zugeordnet', $exception->getMessage());
        }
    }

    // KI-generiert: auch mit unterschiedlichem Abrechnungsintervall – die Zeile je
    // Termin und Kategorie ist dieselbe.
    public function test_the_same_category_with_another_billing_interval_is_still_a_duplicate(): void
    {
        $interval = $this->managementGroup->billingIntervals()->first();

        $this->expectException(DuplicateCategoryException::class);

        CostAllocation::assertDistinctCategories([new CostAllocation(10, $this->material), new CostAllocation(5, $this->material, $interval)]);
    }

    // KI-generiert: Eine Abbuchung darf eine Kategorie auf verschiedene, ausdrücklich
    // angegebene Intervalle aufteilen – je Intervall eine Zeile.
    public function test_a_booking_may_split_a_category_across_distinct_explicit_intervals_only(): void
    {
        $intervals = $this->managementGroup->billingIntervals()->orderBy('start_date')->get();
        $first = $intervals->first();
        $second = $this->managementGroup->billingIntervals()->create(['start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
        $split = [new CostAllocation(600, $this->material, $first), new CostAllocation(400, $this->material, $second)];

        CostAllocation::assertDistinctCategories($split, perInterval: true);

        foreach ([
            'gleiches Intervall' => [new CostAllocation(600, $this->material, $first), new CostAllocation(400, $this->material, $first)],
            'zweiter ohne Intervall' => [new CostAllocation(600, $this->material, $first), new CostAllocation(400, $this->material)],
            'erster ohne Intervall' => [new CostAllocation(600, $this->material), new CostAllocation(400, $this->material, $second)],
        ] as $case => $allocations) {
            try {
                CostAllocation::assertDistinctCategories($allocations, perInterval: true);
                $this->fail("{$case}: hätte abgelehnt werden müssen.");
            } catch (DuplicateCategoryException $exception) {
                $this->assertSame(1, $exception->index, $case);
            }
        }

        $this->expectException(DuplicateCategoryException::class);
        CostAllocation::assertDistinctCategories($split);
    }

    // KI-generiert
    public function test_the_api_books_a_category_split_across_two_intervals_but_not_twice_on_one(): void
    {
        $interval2026 = $this->managementGroup->billingIntervals()->orderBy('start_date')->firstOrFail();
        $interval2027 = $this->managementGroup->billingIntervals()->create(['start_date' => '2027-01-01', 'end_date' => '2027-12-31']);
        $id = $this->postJson(route('api.invoices.store'), $this->payload([
            'periodicity' => 'monthly', 'amount' => 30, 'booking_date' => null, 'recurrence_start' => '2026-01-01', 'recurrence_end' => '2026-03-01',
            'allocations' => [['cost_category_id' => $this->material->id]],
        ]))->assertCreated()->json('id');
        $book = fn (int $secondInterval) => $this->postJson(route('api.invoices.bookings.store', $id), ['bookings' => [
            ['booking_date' => '2026-02-01', 'allocations' => [
                ['cost_category_id' => $this->material->id, 'amount' => 20, 'billing_interval_id' => $interval2026->id],
                ['cost_category_id' => $this->material->id, 'amount' => 10, 'billing_interval_id' => $secondInterval],
            ]],
        ]]);

        $book($interval2026->id)->assertUnprocessable()->assertJsonValidationErrors('bookings.0.allocations.1.cost_category_id');
        $book($interval2027->id)->assertOk();

        $this->assertSame(
            [[$interval2026->id, 20.0], [$interval2027->id, 10.0]],
            Cost::where('invoice_id', $id)->whereDate('period_date', '2026-02-01')->orderBy('amount', 'desc')->get()
                ->map(fn (Cost $cost) => [$cost->billing_interval_id, (float) $cost->amount])->all(),
        );
    }

    // KI-generiert
    public function test_the_api_rejects_a_new_invoice_with_the_same_category_twice(): void
    {
        $this->postJson(route('api.invoices.store'), $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('allocations.1.cost_category_id')
            ->assertJsonPath('errors', fn (array $errors) => str_contains($errors['allocations.1.cost_category_id'][0], 'mehrfach zugeordnet'));

        $this->assertSame(0, Invoice::count());
        $this->assertSame(0, Cost::count());
    }

    // KI-generiert: die Betragsüberprüfung abzuschalten hilft nicht.
    public function test_the_api_rejects_the_same_category_twice_even_without_amount_check(): void
    {
        $this->postJson(route('api.invoices.store'), $this->payload(['disable_amount_cap' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('allocations.1.cost_category_id');
    }

    // KI-generiert
    public function test_the_api_accepts_two_different_categories(): void
    {
        $id = $this->postJson(route('api.invoices.store'), $this->payload(['allocations' => [
            ['cost_category_id' => $this->material->id, 'amount' => 16.20],
            ['cost_category_id' => $this->other->id, 'amount' => 1.06],
        ]]))->assertCreated()->json('id');

        $this->assertSame([16.2, 1.06], Cost::where('invoice_id', $id)->orderBy('id')->pluck('amount')->map(fn ($amount) => (float) $amount)->all());
    }

    // KI-generiert
    public function test_the_api_rejects_a_booking_with_the_same_category_twice(): void
    {
        $id = $this->postJson(route('api.invoices.store'), $this->payload([
            'periodicity' => 'monthly', 'amount' => 30, 'booking_date' => null, 'recurrence_start' => '2026-01-01', 'recurrence_end' => '2026-03-01',
            'allocations' => [['cost_category_id' => $this->material->id, 'amount' => 20], ['cost_category_id' => $this->other->id, 'amount' => 10]],
        ]))->assertCreated()->json('id');
        $before = Cost::where('invoice_id', $id)->orderBy('id')->pluck('amount')->all();

        $this->postJson(route('api.invoices.bookings.store', $id), ['bookings' => [
            ['booking_date' => '2026-02-01', 'allocations' => [
                ['cost_category_id' => $this->material->id, 'amount' => 20], ['cost_category_id' => $this->material->id, 'amount' => 10],
            ]],
        ]])->assertUnprocessable()->assertJsonValidationErrors('bookings.0.allocations.1.cost_category_id');

        $this->assertSame($before, Cost::where('invoice_id', $id)->orderBy('id')->pluck('amount')->all());
        $this->assertSame(0, Invoice::findOrFail($id)->payments()->count());
    }

    // KI-generiert: Schutz für jeden weiteren Aufrufer – nichts wird geschrieben.
    public function test_the_writer_refuses_duplicate_categories_before_writing_anything(): void
    {
        $invoice = $this->invoice();

        try {
            app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, '2026-03-10', null, [
                new CostAllocation(16.20, $this->material), new CostAllocation(1.06, $this->material),
            ]);
            $this->fail('Der Schreiber hätte ablehnen müssen.');
        } catch (DuplicateCategoryException) {
            $this->assertSame(0, Cost::count());
        }
    }

    // KI-generiert
    public function test_the_writer_refuses_a_segment_with_duplicate_categories(): void
    {
        $invoice = $this->invoice('monthly');

        $this->expectException(DuplicateCategoryException::class);

        app(InvoiceForecastWriter::class)->writeSegments($invoice, $this->managementGroup, [
            new CostSegment('2026-01-01', '2026-02-28', 30, null, [new CostAllocation(30, $this->material)]),
            new CostSegment('2026-03-01', null, 30, null, [new CostAllocation(20, $this->material), new CostAllocation(10, $this->material)]),
        ]);
    }

    // KI-generiert
    public function test_the_booking_recorder_refuses_duplicate_categories(): void
    {
        $invoice = $this->invoice('monthly');

        $this->expectException(DuplicateCategoryException::class);

        app(InvoiceBookingRecorder::class)->record($invoice, $this->managementGroup, '2026-01-01', '2026-02-01', [
            new CostAllocation(20, $this->material), new CostAllocation(10, $this->material),
        ]);
    }
}
