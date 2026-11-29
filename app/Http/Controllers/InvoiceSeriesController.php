<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ProvidesInvoiceFormData;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceSeries;
use App\Services\InvoiceSeries\SeriesForecast;
use App\Services\InvoiceSeries\SeriesInput;
use App\Services\InvoiceSeries\SeriesRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Serien in der Weboberfläche (Konzept.md "#### Serie"): anlegen, ansehen (Termine mit
 * erfüllender Rechnung bzw. Prognose), ändern und löschen. Die Logik liegt in
 * SeriesRecorder und SeriesForecast – dieselbe wie für REST-API und Seeder.
 */
class InvoiceSeriesController extends Controller
{
    use ProvidesInvoiceFormData;

    /** Freie Zeilen der Aufteilung im Formular (mindestens). */
    private const ALLOCATION_ROWS = 3;

    public function __construct()
    {
        $this->authorizeResource(InvoiceSeries::class, 'invoiceSeries');
    }

    public function index(Request $request): View
    {
        $series = InvoiceSeries::visibleTo($request->user())
            ->with('invoiceIssuer', 'invoiceIssuerAccount', 'costable', 'allocations.costCategory')
            ->withCount('invoices')
            ->get()
            ->sortBy(fn (InvoiceSeries $item) => mb_strtolower($item->label()))
            ->values();

        return view('invoice-series.index', ['seriesList' => $series]);
    }

    public function create(Request $request): View
    {
        return view('invoice-series.create', [
            ...$this->invoiceFormData($request),
            'invoiceSeries' => null,
            'allocationRows' => $this->allocationRows(null),
        ]);
    }

    public function store(Request $request, SeriesRecorder $recorder): RedirectResponse
    {
        $validated = $request->validate(SeriesInput::rules());
        $costable = $this->authorizedCostable($request, $validated['costable']);
        $this->assertIssuerVisible($request, $validated['invoice_issuer_id']);

        $series = $recorder->create($costable, SeriesInput::attributes($validated), SeriesInput::allocations($validated) ?? []);

        return redirect()->route('invoice-series.show', $series);
    }

    public function show(InvoiceSeries $invoiceSeries, SeriesForecast $forecast): View
    {
        $invoiceSeries->load('invoiceIssuer', 'invoiceIssuerAccount', 'costable', 'allocations.costCategory');

        return view('invoice-series.show', [
            'invoiceSeries' => $invoiceSeries,
            'terms' => $forecast->terms($invoiceSeries),
            'invoices' => $invoiceSeries->invoices()->with('invoiceIssuerAccount')->orderBy('invoice_date')->get(),
        ]);
    }

    public function edit(Request $request, InvoiceSeries $invoiceSeries): View
    {
        $invoiceSeries->load('allocations', 'costable');

        return view('invoice-series.edit', [
            ...$this->invoiceFormData($request),
            'invoiceSeries' => $invoiceSeries,
            'allocationRows' => $this->allocationRows($invoiceSeries),
        ]);
    }

    public function update(Request $request, InvoiceSeries $invoiceSeries, SeriesRecorder $recorder): RedirectResponse
    {
        $validated = $request->validate(SeriesInput::rules());
        $costable = $this->authorizedCostable($request, $validated['costable']);
        $this->assertIssuerVisible($request, $validated['invoice_issuer_id']);

        $recorder->update($invoiceSeries, SeriesInput::attributes($validated), SeriesInput::allocations($validated) ?? [], $costable);

        return redirect()->route('invoice-series.show', $invoiceSeries);
    }

    public function destroy(InvoiceSeries $invoiceSeries): RedirectResponse
    {
        $invoiceSeries->delete();

        return redirect()->route('invoice-series.index');
    }

    private function authorizedCostable(Request $request, string $value): Model
    {
        $costable = $this->costableFromFormValue($value);
        $this->authorize('update', $costable);

        return $costable;
    }

    private function assertIssuerVisible(Request $request, int|string $issuerId): void
    {
        abort_unless(InvoiceIssuer::visibleTo($request->user())->whereKey($issuerId)->exists(), 403);
    }

    /**
     * Zeilen der Aufteilung im Formular: die vorhandenen und freie bis zur Mindestzahl,
     * immer mindestens eine freie.
     *
     * @return list<array{cost_category_id: ?int, amount: ?string}>
     */
    private function allocationRows(?InvoiceSeries $series): array
    {
        $rows = $series?->allocations->map(fn ($allocation) => [
            'cost_category_id' => $allocation->cost_category_id,
            'amount' => (string) $allocation->amount,
        ])->all() ?? [];

        $free = max(self::ALLOCATION_ROWS - count($rows), 1);

        return [...$rows, ...array_fill(0, $free, ['cost_category_id' => null, 'amount' => null])];
    }
}
