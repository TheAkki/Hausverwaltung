<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Accounts\AccountInput;
use App\Services\Accounts\PaymentAccounts;
use App\Services\InvoiceSeries\CostableManagementGroup;
use App\Services\InvoiceSeries\ForecastRefresher;
use App\Services\InvoiceSeries\InvoiceBookingRecorder;
use App\Services\InvoiceSeries\SeriesInputResolver;
use App\Services\Payments\InvalidPaymentException;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\PaymentInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Tatsächlich erfolgte Abbuchungen einer Rechnung (z. B. vom Kontoauszug) als Zahlungen
 * erfassen (Konzept.md "#### Zahlungen"): je Abbuchung Datum und Betrag, bei einer
 * wiederkehrenden Rechnung optional Beträge je Kategorie. Dieselbe Logik wie der Seeder:
 *
 * - Einmalige Rechnung: jede Abbuchung ist eine Zahlung (ohne Kategorie); ein Rest bleibt
 *   offen, mehr als der Rechnungsbetrag ist ein Fehler (außer ohne Betragsprüfung).
 * - Wiederkehrende Rechnung: jede Abbuchung gehört zum nächstgelegenen offenen Termin,
 *   setzt dessen Kostenzeilen auf die echten Beträge (InvoiceBookingRecorder) und
 *   bezahlt ihn mit der Summe. Danach passt der ForecastRefresher die offenen Termine an.
 *
 * Dieselbe Abbuchung erneut zu senden ändert nichts. Mit aktivem Kontensystem gehen die
 * Zahlungen auf "account_id", sonst auf das Defaultkonto (PaymentAccounts).
 */
class InvoiceBookingController extends Controller
{
    /**
     * Mit "refresh_forecast: false" bleiben die offenen Termine unverändert (z. B. bei
     * Betragsintervallen, deren künftige Beträge exakt bekannt sind).
     */
    public const REFRESH_FORECAST = 'refresh_forecast';

    public function store(Request $request, Invoice $invoice, InvoiceBookingRecorder $recorder, ForecastRefresher $refresher, InvoicePayments $payments): JsonResponse
    {
        $this->authorize('update', $invoice);
        $validated = $request->validate($this->rules());
        $accountId = $validated[PaymentAccounts::FIELD_ACCOUNT] ?? null;
        $account = $accountId === null ? null : AccountInput::accountOf(CostableManagementGroup::of($invoice->costable), $accountId);
        $checkAmount = ! $invoice->disable_amount_cap;

        try {
            $recorded = $invoice->periodicity === Invoice::PERIODICITY_ONCE
                ? $payments->record($invoice, $this->oncePayments($validated, $account), $checkAmount)
                : $this->recordRecurring($request, $invoice, $validated, $recorder, $payments, $account, $checkAmount);
        } catch (InvalidPaymentException $exception) {
            throw ValidationException::withMessages(['bookings' => $exception->getMessage()]);
        }

        if ($invoice->periodicity !== Invoice::PERIODICITY_ONCE && $request->boolean(self::REFRESH_FORECAST, true)) {
            $refresher->refreshInvoice($invoice);
        }

        return response()->json([
            'payments' => $recorded->map->fresh()->values(),
            'costs' => $invoice->costs()->orderBy('period_date')->orderBy('id')->get(),
        ]);
    }

    /**
     * Zahlungen einer einmaligen Rechnung haben keine Kategorie.
     *
     * @param  array<string, mixed>  $validated
     * @return list<PaymentInput>
     */
    private function oncePayments(array $validated, ?Account $account): array
    {
        $payments = [];

        foreach ($validated['bookings'] as $i => $booking) {
            if (! empty($booking['allocations']) || ! isset($booking['amount'])) {
                throw ValidationException::withMessages([
                    "bookings.{$i}.allocations" => 'Zahlungen einer einmaligen Rechnung haben keine Kategorien – bitte nur den Betrag angeben (amount); die Aufteilung steht in den Kostenzeilen.',
                ]);
            }

            $payments[] = new PaymentInput($booking['booking_date'], (float) $booking['amount'], $account);
        }

        return $payments;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return Collection<int, InvoicePayment>
     */
    private function recordRecurring(Request $request, Invoice $invoice, array $validated, InvoiceBookingRecorder $recorder, InvoicePayments $payments, ?Account $account, bool $checkAmount): Collection
    {
        $resolver = new SeriesInputResolver(CostableManagementGroup::of($invoice->costable), $request->user(), checkSums: false);
        $pin = $resolver->interval($validated['billing_interval_id'] ?? null, 'billing_interval_id');
        $anchor = InvoiceBookingRecorder::anchorOf($invoice);
        $recorded = collect();

        foreach ($validated['bookings'] as $i => $booking) {
            $allocations = $resolver->allocations($this->allocationRows($invoice, $booking, "bookings.{$i}"), 0.0, "bookings.{$i}.allocations", perInterval: true);
            [$term] = $recorder->record($invoice, $invoice->costable, $anchor, $booking['booking_date'], $allocations, $pin);
            $amount = array_sum(array_map(fn ($allocation) => $allocation->amount, $allocations));
            $recorded = $recorded->merge($payments->record($invoice, [new PaymentInput($booking['booking_date'], $amount, $account, $term)], $checkAmount));
        }

        return $recorded;
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        return [
            'bookings' => ['required', 'array', 'min:1'],
            'bookings.*.booking_date' => ['required', 'date_format:Y-m-d'],
            'bookings.*.amount' => ['required_without:bookings.*.allocations', 'nullable', 'numeric'],
            'bookings.*.allocations' => ['nullable', 'array', 'min:1'],
            'bookings.*.allocations.*.cost_category_id' => ['required', 'integer'],
            'bookings.*.allocations.*.amount' => ['required', 'numeric'],
            'bookings.*.allocations.*.billing_interval_id' => ['nullable', 'integer'],
            'billing_interval_id' => ['nullable', 'integer'],
            // Konto der Zahlungen (Kontensystem), ohne Angabe das Defaultkonto.
            PaymentAccounts::FIELD_ACCOUNT => ['nullable', 'integer'],
            self::REFRESH_FORECAST => ['boolean'],
        ];
    }

    /**
     * Ein bloßer Betrag gilt für die einzige Kategorie der Rechnung.
     *
     * @param  array<string, mixed>  $booking
     * @return list<array<string, mixed>>
     */
    private function allocationRows(Invoice $invoice, array $booking, string $field): array
    {
        if (! empty($booking['allocations'])) {
            return $booking['allocations'];
        }

        $categoryIds = $invoice->costs()->distinct()->pluck('cost_category_id');

        if ($categoryIds->count() !== 1) {
            throw ValidationException::withMessages([
                "{$field}.allocations" => 'Die Rechnung hat nicht genau eine Kategorie – bitte die Beträge je Kategorie angeben (allocations).',
            ]);
        }

        return [['cost_category_id' => $categoryIds->first(), 'amount' => $booking['amount']]];
    }
}
