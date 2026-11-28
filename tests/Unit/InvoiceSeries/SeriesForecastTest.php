<?php

// KI-generiert

namespace Tests\Unit\InvoiceSeries;

use App\Models\BillingInterval;
use App\Models\Cost;
use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Models\ManagementGroup;
use App\Services\InvoiceSeries\BillingIntervalLocator;
use App\Services\InvoiceSeries\CostAllocation;
use App\Services\InvoiceSeries\ForecastRefresher;
use App\Services\InvoiceSeries\InvoiceForecastWriter;
use App\Services\InvoiceSeries\OccurrenceSchedule;
use App\Services\InvoiceSeries\SeriesForecast;
use App\Services\InvoiceSeries\SeriesRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Termine, Erfüllung und Prognose einer Serie (Konzept.md "#### Serie").
 */
class SeriesForecastTest extends TestCase
{
    use BuildsInvoiceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
        $this->buildFixtures();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  list<array{cost_category_id: int, amount: float}>|null  $allocations
     */
    private function series(array $attributes = [], ?array $allocations = null): InvoiceSeries
    {
        return app(SeriesRecorder::class)->create($this->managementGroup, [
            'invoice_issuer_id' => $this->issuer->id,
            'periodicity' => Invoice::PERIODICITY_YEARLY,
            'recurrence_start' => '2023-02-01',
            'recurrence_end' => '2026-12-31',
            ...$attributes,
        ], $allocations ?? [['cost_category_id' => $this->interest->id, 'amount' => 6]]);
    }

    /**
     * Einmalige Rechnung der Serie mit einer Kostenzeile (optional an ein Intervall geheftet).
     */
    private function linkedInvoice(InvoiceSeries $series, string $date, float $amount, ?BillingInterval $pin = null): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => $this->issuer->id,
            'amount' => $amount,
            'invoice_date' => $date,
            'booking_date' => $date,
            'periodicity' => Invoice::PERIODICITY_ONCE,
            'costable_type' => $this->managementGroup->getMorphClass(),
            'costable_id' => $this->managementGroup->id,
            InvoiceSeries::FIELD_SERIES => $series->id,
        ]);
        app(InvoiceForecastWriter::class)->writeAllocations($invoice, $this->managementGroup, $date, null, [
            new CostAllocation($amount, $this->interest),
        ], $pin);

        return $invoice;
    }

    /**
     * @return array<string, float> Termin => Prognosebetrag (Summe der Kategorien)
     */
    private function forecast(InvoiceSeries $series): array
    {
        return $series->forecastCosts()->orderBy('period_date')->get()
            ->groupBy(fn (Cost $cost) => $cost->period_date->toDateString())
            ->map(fn ($costs) => round((float) $costs->sum('amount'), 2))
            ->all();
    }

    private function mode(string $mode): void
    {
        $this->managementGroup->update(['variable_cost_forecast_mode' => $mode]);
    }

    // KI-generiert
    public function test_without_invoices_every_term_is_forecast_with_the_start_amount(): void
    {
        $series = $this->series();

        $this->assertSame([
            '2023-02-01' => 6.0, '2024-02-01' => 6.0, '2025-02-01' => 6.0, '2026-02-01' => 6.0,
        ], $this->forecast($series));
        $this->assertTrue($series->forecastCosts()->get()->every(fn (Cost $cost) => $cost->booking_date === null && $cost->invoice_id === null));
    }

    // KI-generiert
    public function test_each_term_lies_in_the_billing_interval_of_its_own_date(): void
    {
        $series = $this->series();

        foreach ($series->forecastCosts()->with('billingInterval')->get() as $cost) {
            $this->assertSame($cost->period_date->year, $cost->billingInterval->start_date->year);
        }
    }

    // KI-generiert
    public function test_an_invoice_fulfills_the_term_of_its_billing_interval_and_sets_the_forecast(): void
    {
        $series = $this->series();

        $this->linkedInvoice($series, '2024-01-30', 7.5);

        // Jeder nicht erfüllte Termin folgt der Prognose – auch ein früherer.
        $this->assertSame(['2023-02-01' => 7.5, '2025-02-01' => 7.5, '2026-02-01' => 7.5], $this->forecast($series->fresh()));
    }

    // KI-generiert
    public function test_a_late_invoice_pinned_to_the_previous_interval_fulfills_that_term(): void
    {
        $series = $this->series();
        $interval2024 = app(BillingIntervalLocator::class)->covering($this->managementGroup, '2024-06-01');

        $this->linkedInvoice($series, '2025-02-17', 9, $interval2024);

        $this->assertArrayNotHasKey('2024-02-01', $this->forecast($series->fresh()));
        $this->assertArrayHasKey('2025-02-01', $this->forecast($series->fresh()));
    }

    // KI-generiert
    public function test_the_forecast_follows_the_latest_fulfilled_term_not_the_latest_invoice_date(): void
    {
        $series = $this->series();
        $interval2023 = app(BillingIntervalLocator::class)->covering($this->managementGroup, '2023-06-01');

        $this->linkedInvoice($series, '2024-02-01', 8);
        $this->linkedInvoice($series, '2024-03-01', 5, $interval2023);

        $this->assertSame(['2025-02-01' => 8.0, '2026-02-01' => 8.0], $this->forecast($series->fresh()));
    }

    // KI-generiert
    public function test_surplus_invoices_in_one_interval_fulfill_no_further_term(): void
    {
        $series = $this->series();

        $this->linkedInvoice($series, '2024-02-01', 6);
        $this->linkedInvoice($series, '2024-03-01', 6);

        $this->assertSame(['2023-02-01' => 6.0, '2025-02-01' => 6.0, '2026-02-01' => 6.0], $this->forecast($series->fresh()));
    }

    // KI-generiert
    public function test_an_invoice_without_cost_rows_fulfills_nothing(): void
    {
        $series = $this->series();

        Invoice::create([
            'invoice_issuer_id' => $this->issuer->id, 'amount' => 6, 'invoice_date' => '2024-02-01',
            'periodicity' => Invoice::PERIODICITY_ONCE, 'costable_type' => $this->managementGroup->getMorphClass(),
            'costable_id' => $this->managementGroup->id, InvoiceSeries::FIELD_SERIES => $series->id,
        ]);

        $this->assertCount(4, $this->forecast($series->fresh()));
    }

    // KI-generiert
    public function test_the_effective_amount_of_an_invoice_drives_the_forecast(): void
    {
        $series = $this->series();
        $invoice = $this->linkedInvoice($series, '2025-02-01', 10);

        $invoice->update(['effective_amount' => 9.5]);

        $this->assertSame(9.5, $this->forecast($series->fresh())['2026-02-01']);
    }

    // KI-generiert
    public function test_deleting_an_invoice_brings_its_term_back_into_the_forecast(): void
    {
        $series = $this->series();
        $invoice = $this->linkedInvoice($series, '2025-02-01', 10);

        $invoice->delete();

        $this->assertSame(6.0, $this->forecast($series->fresh())['2025-02-01']);
    }

    // KI-generiert
    public function test_unlinking_an_invoice_refreshes_the_previous_series(): void
    {
        $series = $this->series();
        $invoice = $this->linkedInvoice($series, '2025-02-01', 10);

        $invoice->update([InvoiceSeries::FIELD_SERIES => null]);

        $this->assertCount(4, $this->forecast($series->fresh()));
    }

    // KI-generiert
    public function test_moving_the_cost_row_to_another_interval_moves_the_fulfilled_term(): void
    {
        $series = $this->series();
        $invoice = $this->linkedInvoice($series, '2025-02-01', 6);
        $interval2023 = app(BillingIntervalLocator::class)->covering($this->managementGroup, '2023-06-01');

        $invoice->costs()->first()->update(['billing_interval_id' => $interval2023->id]);

        $forecast = $this->forecast($series->fresh());
        $this->assertArrayNotHasKey('2023-02-01', $forecast);
        $this->assertArrayHasKey('2025-02-01', $forecast);
    }

    // KI-generiert
    public function test_mode_none_removes_the_forecast(): void
    {
        $series = $this->series();

        $this->mode(ManagementGroup::VARIABLE_FORECAST_NONE);
        app(ForecastRefresher::class)->refreshManagementGroup($this->managementGroup->fresh());

        $this->assertSame([], $this->forecast($series->fresh()));
    }

    // KI-generiert
    public function test_regression_extrapolates_a_trend_of_the_invoices(): void
    {
        $this->mode(ManagementGroup::VARIABLE_FORECAST_REGRESSION);
        $series = $this->series(['recurrence_end' => '2027-12-31']);

        $this->linkedInvoice($series, '2023-02-01', 10);
        $this->linkedInvoice($series, '2024-02-01', 20);
        $this->linkedInvoice($series, '2025-02-01', 30);

        $forecast = $this->forecast($series->fresh());
        $this->assertEqualsWithDelta(40.0, $forecast['2026-02-01'], 0.01);
        $this->assertEqualsWithDelta(50.0, $forecast['2027-02-01'], 0.01);
    }

    // KI-generiert
    public function test_regression_with_a_single_invoice_uses_its_amount(): void
    {
        $this->mode(ManagementGroup::VARIABLE_FORECAST_REGRESSION);
        $series = $this->series();

        $this->linkedInvoice($series, '2025-02-01', 12);

        $this->assertSame(12.0, $this->forecast($series->fresh())['2026-02-01']);
    }

    // KI-generiert
    public function test_a_start_amount_of_zero_gives_no_forecast(): void
    {
        $series = $this->series([], [['cost_category_id' => $this->interest->id, 'amount' => 0]]);

        $this->assertSame([], $this->forecast($series));
    }

    // KI-generiert
    public function test_the_forecast_is_split_in_the_ratio_of_the_allocation_with_the_remainder_last(): void
    {
        $series = $this->series([], [
            ['cost_category_id' => $this->interest->id, 'amount' => 1],
            ['cost_category_id' => $this->repayment->id, 'amount' => 2],
        ]);

        $this->linkedInvoice($series, '2025-02-01', 10);

        $rows = $series->forecastCosts()->whereDate('period_date', '2026-02-01')->orderBy('id')->get();
        $this->assertSame([3.33, 6.67], $rows->map(fn (Cost $cost) => (float) $cost->amount)->all());
        $this->assertSame([$this->interest->id, $this->repayment->id], $rows->pluck('cost_category_id')->all());
    }

    // KI-generiert
    public function test_allocations_summing_to_zero_split_evenly(): void
    {
        $series = $this->series([], [
            ['cost_category_id' => $this->interest->id, 'amount' => 0],
            ['cost_category_id' => $this->repayment->id, 'amount' => 0],
        ]);

        $this->linkedInvoice($series, '2025-02-01', 10);

        $rows = $series->forecastCosts()->whereDate('period_date', '2026-02-01')->orderBy('id')->get();
        $this->assertSame([5.0, 5.0], $rows->map(fn (Cost $cost) => (float) $cost->amount)->all());
    }

    // KI-generiert
    public function test_an_open_ended_series_runs_to_the_configured_horizon(): void
    {
        config(['invoices.forecast_horizon_years' => 0]);
        $series = $this->series(['recurrence_end' => null]);

        $this->assertSame('2026-02-01', array_key_last($this->forecast($series)));

        config(['invoices.forecast_horizon_years' => 2]);
        app(SeriesForecast::class)->refresh($series);

        $this->assertSame('2028-02-01', array_key_last($this->forecast($series)));
    }

    // KI-generiert
    public function test_a_monthly_series_has_a_term_per_month(): void
    {
        $series = $this->series(['periodicity' => Invoice::PERIODICITY_MONTHLY, 'recurrence_start' => '2026-01-31', 'recurrence_end' => '2026-04-30']);

        $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31', '2026-04-30'], array_keys($this->forecast($series)));
    }

    // KI-generiert
    public function test_terms_show_the_fulfilling_invoice_or_the_forecast(): void
    {
        $series = $this->series();
        $invoice = $this->linkedInvoice($series, '2024-01-30', 7);

        $terms = app(SeriesForecast::class)->terms($series->fresh());

        $this->assertCount(4, $terms);
        $this->assertSame($invoice->id, $terms[1]['invoice']->id);
        $this->assertNull($terms[1]['forecast']);
        $this->assertNull($terms[0]['invoice']);
        $this->assertSame(7.0, $terms[0]['forecast']);
    }

    // KI-generiert
    public function test_refresh_by_id_ignores_missing_series(): void
    {
        app(SeriesForecast::class)->refreshById(null);
        app(SeriesForecast::class)->refreshById(999);

        $this->assertSame(0, Cost::count());
    }

    // KI-generiert
    public function test_deleting_the_series_removes_its_forecast_and_keeps_its_invoices(): void
    {
        $series = $this->series();
        $invoice = $this->linkedInvoice($series, '2025-02-01', 6);

        $series->delete();

        $this->assertSame(0, Cost::whereNotNull('invoice_series_id')->count());
        $this->assertNull($invoice->fresh()->invoice_series_id);
        $this->assertSame(1, $invoice->costs()->count());
    }

    // KI-generiert
    public function test_the_horizon_is_clamped_to_its_configured_limits(): void
    {
        config(['invoices.forecast_horizon_years' => 99]);
        $this->assertSame(10, OccurrenceSchedule::horizonYears());

        config(['invoices.forecast_horizon_years' => -3]);
        $this->assertSame(0, OccurrenceSchedule::horizonYears());

        config(['invoices.forecast_horizon_years' => 'abc']);
        $this->assertSame(0, OccurrenceSchedule::horizonYears());

        config(['invoices.forecast_horizon_years' => '3']);
        $this->assertSame(3, OccurrenceSchedule::horizonYears());
        $this->assertSame('2029-12-31', OccurrenceSchedule::horizonEnd()->toDateString());
    }

    // KI-generiert
    public function test_without_allocations_or_assignment_the_forecast_is_removed(): void
    {
        $series = $this->series();
        $series->allocations()->delete();
        app(SeriesForecast::class)->refresh($series->fresh());
        $this->assertSame([], $this->forecast($series));

        $unit = $this->managementGroup->managementUnits()->create(['street' => 'Weg 1', 'postal_code' => '1', 'city' => 'Ort']);
        $unitSeries = $this->series(['description' => 'Haus']);
        $unitSeries->update(['costable_type' => $unit->getMorphClass(), 'costable_id' => $unit->id]);
        $unit->delete();
        app(SeriesForecast::class)->refresh($unitSeries->fresh());

        $this->assertSame([], $this->forecast($unitSeries));
        $this->assertSame([], app(SeriesForecast::class)->terms($unitSeries->fresh()));
    }

    // KI-generiert
    public function test_a_refresh_during_a_refresh_is_skipped(): void
    {
        $series = $this->series();
        $running = new \ReflectionProperty(SeriesForecast::class, 'running');
        $running->setValue(null, true);

        try {
            $series->allocations()->delete();
            app(SeriesForecast::class)->refresh($series->fresh());
        } finally {
            $running->setValue(null, false);
        }

        $this->assertCount(4, $this->forecast($series), 'Die laufende Neuberechnung wird nicht erneut gestartet.');
    }

    // KI-generiert
    public function test_an_allocation_knows_its_series(): void
    {
        $series = $this->series();

        $this->assertTrue($series->allocations->first()->series->is($series));
    }
}
