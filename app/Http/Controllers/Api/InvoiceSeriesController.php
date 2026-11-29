<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Concerns\ProvidesInvoiceFormData;
use App\Http\Controllers\Controller;
use App\Models\InvoiceIssuer;
use App\Models\InvoiceSeries;
use App\Services\InvoiceSeries\SeriesForecast;
use App\Services\InvoiceSeries\SeriesInput;
use App\Services\InvoiceSeries\SeriesRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * REST-API für Serien (Konzept.md "#### Serie"), gespiegelt von InvoiceSeriesController.
 * Eine Rechnung gehört über "invoice_series_id" (Rechnungs-Endpunkte) zu einer Serie.
 */
class InvoiceSeriesController extends Controller
{
    use ProvidesInvoiceFormData;

    private const PER_PAGE = 50;

    public function __construct()
    {
        $this->authorizeResource(InvoiceSeries::class, 'invoiceSeries');
    }

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'invoice_issuer_id' => ['nullable', 'integer'],
            'costable' => ['nullable', 'string', 'regex:'.SeriesInput::COSTABLE_PATTERN],
        ]);

        $query = InvoiceSeries::visibleTo($request->user())->with('allocations')->withCount('invoices')->orderBy('id');

        if (! empty($filters['invoice_issuer_id'])) {
            $query->where('invoice_issuer_id', $filters['invoice_issuer_id']);
        }

        if (! empty($filters['costable'])) {
            [$type, $id] = explode(':', $filters['costable']);
            $query->where('costable_type', $type)->where('costable_id', $id);
        }

        return response()->json($query->paginate(self::PER_PAGE)->withQueryString());
    }

    public function store(Request $request, SeriesRecorder $recorder): JsonResponse
    {
        $validated = $request->validate(SeriesInput::rules());
        $costable = $this->authorizedCostable($validated['costable']);
        $this->assertIssuerVisible($request, $validated['invoice_issuer_id']);

        $series = $recorder->create($costable, SeriesInput::attributes($validated), SeriesInput::allocations($validated) ?? []);

        return response()->json($series, 201);
    }

    /**
     * Die Serie mit ihren Terminen: je Termin die erfüllende Rechnung bzw. die Prognose.
     */
    public function show(InvoiceSeries $invoiceSeries, SeriesForecast $forecast): JsonResponse
    {
        $invoiceSeries->load('allocations.costCategory', 'invoiceIssuer', 'invoiceIssuerAccount');

        return response()->json([
            ...$invoiceSeries->toArray(),
            'terms' => array_map(fn (array $term) => [
                'date' => $term['date'],
                'billing_interval_id' => $term['billing_interval_id'],
                'invoice_id' => $term['invoice']?->id,
                'amount' => $term['invoice']?->effectiveAmount(),
                'forecast' => $term['forecast'],
            ], $forecast->terms($invoiceSeries)),
        ]);
    }

    /**
     * Teiländerung: nicht angegebene Felder bleiben; "allocations" ersetzt die Aufteilung.
     */
    public function update(Request $request, InvoiceSeries $invoiceSeries, SeriesRecorder $recorder): JsonResponse
    {
        $validated = $request->validate(SeriesInput::rules(partial: true));
        $costable = isset($validated['costable']) ? $this->authorizedCostable($validated['costable']) : null;

        if (isset($validated['invoice_issuer_id'])) {
            $this->assertIssuerVisible($request, $validated['invoice_issuer_id']);
        }

        $series = $recorder->update($invoiceSeries, SeriesInput::attributes($validated), SeriesInput::allocations($validated), $costable);

        return response()->json($series);
    }

    public function destroy(InvoiceSeries $invoiceSeries): JsonResponse
    {
        $invoiceSeries->delete();

        return response()->json(status: 204);
    }

    private function authorizedCostable(string $value): Model
    {
        $costable = $this->costableFromFormValue($value);
        $this->authorize('update', $costable);

        return $costable;
    }

    private function assertIssuerVisible(Request $request, int|string $issuerId): void
    {
        abort_unless(InvoiceIssuer::visibleTo($request->user())->whereKey($issuerId)->exists(), 403);
    }
}
