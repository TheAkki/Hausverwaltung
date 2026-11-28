<?php

namespace App\Services\InvoiceSeries;

use App\Models\BillingInterval;
use App\Models\Cost;
use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Models\ManagementGroup;
use App\Services\GroupOwnership\ManagementGroupCostables;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Termine, Erfüllung und Prognose einer Serie (Konzept.md "#### Serie") – dieselbe
 * Logik für Web, REST-API, Seeder und Backup.
 *
 * - Termine: ab Beginn je Periode bis zum Ende bzw. Prognosehorizont, jeder im
 *   Abrechnungsintervall seines eigenen Datums.
 * - Erfüllung: jede zugehörige Rechnung erfüllt den frühesten noch nicht erfüllten
 *   Termin im Abrechnungsintervall ihrer ersten Kostenzeile.
 * - Prognose: je nicht erfülltem Termin und Kategorie eine offene Kostenzeile; Betrag
 *   nach dem Prognosemodus der Verwaltungsgruppe aus den wirksamen Beträgen der
 *   Rechnungen, ohne Rechnung der Startwert der Serie.
 *
 * Die Prognose wird bei jeder Neuberechnung vollständig ersetzt; ihre Zeilen werden nie
 * gebucht, es geht also nichts verloren.
 */
final class SeriesForecast
{
    /** Genauigkeit der Beträge (Cent). */
    private const PRECISION = 2;

    /**
     * Läuft gerade eine Neuberechnung? Dann lösen die dabei geschriebenen Zeilen keine
     * weitere aus (CostObserver).
     */
    private static bool $running = false;

    public function __construct(private readonly BillingIntervalLocator $intervals) {}

    public static function isRunning(): bool
    {
        return self::$running;
    }

    public function refresh(InvoiceSeries $series): void
    {
        if (self::$running) {
            return;
        }

        self::$running = true;

        try {
            DB::transaction(fn () => $this->rewrite($series));
        } finally {
            self::$running = false;
        }
    }

    public function refreshById(?int $seriesId): void
    {
        $series = $seriesId === null ? null : InvoiceSeries::find($seriesId);

        if ($series !== null) {
            $this->refresh($series);
        }
    }

    /**
     * Alle Serien einer Verwaltungsgruppe – nach einem Wechsel ihres Prognosemodus.
     */
    public function refreshManagementGroup(ManagementGroup $managementGroup): void
    {
        ManagementGroupCostables::series(ManagementGroupCostables::idsOf($managementGroup))
            ->get()
            ->each(fn (InvoiceSeries $series) => $this->refresh($series));
    }

    /**
     * Die Termine der Serie mit der erfüllenden Rechnung bzw. dem Prognosebetrag – für
     * das Detailbild und die API.
     *
     * @return list<array{date: string, billing_interval_id: int, invoice: ?Invoice, forecast: ?float}>
     */
    public function terms(InvoiceSeries $series): array
    {
        $terms = $this->scheduledTerms($series);
        $fulfilled = $this->fulfilledBy($series, $terms);
        $forecastByDate = $series->forecastCosts()->get()
            ->groupBy(fn (Cost $cost) => $cost->period_date->toDateString())
            ->map(fn (Collection $costs) => round((float) $costs->sum('amount'), self::PRECISION));

        return array_map(fn (array $term) => [
            'date' => $term['date'],
            'billing_interval_id' => $term['interval']->id,
            'invoice' => $fulfilled[$term['n']] ?? null,
            'forecast' => $forecastByDate[$term['date']] ?? null,
        ], $terms);
    }

    private function rewrite(InvoiceSeries $series): void
    {
        $series->forecastCosts()->delete();
        $series->load('allocations.costCategory', 'costable');

        if ($series->costable === null || $series->allocations->isEmpty()) {
            return;
        }

        $mode = CostableManagementGroup::of($series->costable)->variable_cost_forecast_mode;

        if ($mode === ManagementGroup::VARIABLE_FORECAST_NONE) {
            return;
        }

        $terms = $this->scheduledTerms($series);
        $fulfilled = $this->fulfilledBy($series, $terms);
        $forecast = $this->forecaster($series, $fulfilled, $mode);

        foreach ($terms as $term) {
            if (isset($fulfilled[$term['n']])) {
                continue;
            }

            $amount = $forecast($term['n']);

            if (round($amount, self::PRECISION) != 0) {
                $this->writeTerm($series, $term, $amount);
            }
        }
    }

    /**
     * @return list<array{n: int, date: string, interval: BillingInterval}>
     */
    private function scheduledTerms(InvoiceSeries $series): array
    {
        if ($series->costable === null) {
            return [];
        }

        $managementGroup = CostableManagementGroup::of($series->costable);
        $dates = (new OccurrenceSchedule((string) $series->periodicity))
            ->dates($series->recurrence_start->toDateString(), $series->recurrence_end?->toDateString());

        return array_map(fn (string $date, int $n) => [
            'n' => $n,
            'date' => $date,
            'interval' => $this->intervals->covering($managementGroup, $date),
        ], $dates, array_keys($dates));
    }

    /**
     * Welche Rechnung welchen Termin erfüllt: je Abrechnungsintervall die Rechnungen
     * (nach ihrer ersten Kostenzeile sortiert) der Reihe nach auf die Termine.
     *
     * @param  list<array{n: int, date: string, interval: BillingInterval}>  $terms
     * @return array<int, Invoice> Termin-Index => Rechnung
     */
    private function fulfilledBy(InvoiceSeries $series, array $terms): array
    {
        $invoicesByInterval = $series->invoices()->with('costs')->get()
            ->map(fn (Invoice $invoice) => [$invoice, $this->firstCost($invoice)])
            ->filter(fn (array $pair) => $pair[1] !== null)
            ->sortBy(fn (array $pair) => sprintf('%s|%010d', $pair[1]->period_date?->toDateString(), $pair[0]->id))
            ->groupBy(fn (array $pair) => $pair[1]->billing_interval_id);

        $fulfilled = [];

        foreach (collect($terms)->groupBy(fn (array $term) => $term['interval']->id) as $intervalId => $intervalTerms) {
            $invoices = $invoicesByInterval->get($intervalId, collect())->values();

            foreach ($intervalTerms->values() as $i => $term) {
                if (! isset($invoices[$i])) {
                    break;
                }

                $fulfilled[$term['n']] = $invoices[$i][0];
            }
        }

        ksort($fulfilled);

        return $fulfilled;
    }

    private function firstCost(Invoice $invoice): ?Cost
    {
        return $invoice->costs
            ->sortBy(fn (Cost $cost) => sprintf('%s|%010d', $cost->period_date?->toDateString(), $cost->id))
            ->first();
    }

    /**
     * @param  array<int, Invoice>  $fulfilled  Termin-Index => Rechnung, aufsteigend
     * @return callable(int $n): float
     */
    private function forecaster(InvoiceSeries $series, array $fulfilled, string $mode): callable
    {
        if ($fulfilled === []) {
            $start = $series->startAmount();

            return fn (): float => $start;
        }

        $points = array_map(
            fn (int $n, Invoice $invoice) => [$n, round($invoice->effectiveAmount(), self::PRECISION)],
            array_keys($fulfilled), $fulfilled,
        );

        if ($mode === ManagementGroup::VARIABLE_FORECAST_REGRESSION && count($points) >= 2) {
            $predict = CurveFit::bestFit($points);

            if ($predict !== null) {
                return fn (int $n): float => max(0.0, round($predict($n), self::PRECISION));
            }
        }

        $last = $points[array_key_last($points)][1];

        return fn (): float => $last;
    }

    /**
     * Prognosezeilen eines Termins: der Betrag im Verhältnis der Aufteilung, der
     * Rundungsrest auf der letzten Kategorie.
     *
     * @param  array{n: int, date: string, interval: BillingInterval}  $term
     */
    private function writeTerm(InvoiceSeries $series, array $term, float $amount): void
    {
        $allocations = $series->allocations->values();
        $total = (float) $allocations->sum('amount');
        $count = $allocations->count();
        $remaining = round($amount, self::PRECISION);

        foreach ($allocations as $i => $allocation) {
            $share = $total != 0 ? (float) $allocation->amount / $total : 1 / $count;
            $part = $i === $count - 1 ? $remaining : round($amount * $share, self::PRECISION);
            $remaining = round($remaining - $part, self::PRECISION);

            Cost::create([
                'invoice_id' => null,
                'invoice_series_id' => $series->id,
                'costable_type' => $series->costable_type,
                'costable_id' => $series->costable_id,
                'billing_interval_id' => $term['interval']->id,
                'cost_category_id' => $allocation->cost_category_id,
                'amount' => $part,
                'period_date' => $term['date'],
                'booking_date' => null,
            ]);
        }
    }
}
