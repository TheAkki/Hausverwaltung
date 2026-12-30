<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\Accounts\AccountInput;
use App\Services\InvoiceSeries\CostableManagementGroup;
use App\Services\InvoiceSeries\ForecastRefresher;
use App\Services\Payments\InvalidPaymentException;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\PaymentInput;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Zahlungen einer Rechnung über die REST-API (Konzept.md "#### Zahlungen"), gespiegelt
 * von der Weboberfläche: Zahlungsdatum, Betrag, optional Konto und Termin. Abbuchungen
 * mit Beträgen je Kategorie (wiederkehrende Rechnungen) laufen über /bookings.
 */
class InvoicePaymentController extends Controller
{
    public function index(Invoice $invoice): JsonResponse
    {
        $this->authorize('view', $invoice);

        return response()->json($invoice->payments()->get());
    }

    public function store(Request $request, Invoice $invoice, InvoicePayments $payments): JsonResponse
    {
        $this->authorize('update', $invoice);
        $input = $this->input($request, $invoice);

        $payment = $this->guarded(fn () => $payments->record($invoice, [$input], $this->checksAmount($request, $invoice))->first());
        $this->refreshForecast($request, $invoice);

        return response()->json($payment, 201);
    }

    public function update(Request $request, InvoicePayment $invoicePayment, InvoicePayments $payments): JsonResponse
    {
        $invoice = $invoicePayment->invoice;
        $this->authorize('update', $invoice);
        $input = $this->input($request, $invoice);

        $payment = $this->guarded(fn () => $payments->update($invoicePayment, $input, $this->checksAmount($request, $invoice)));
        $this->refreshForecast($request, $invoice);

        return response()->json($payment);
    }

    public function destroy(Request $request, InvoicePayment $invoicePayment): JsonResponse
    {
        $invoice = $invoicePayment->invoice;
        $this->authorize('update', $invoice);
        $invoicePayment->delete();
        $this->refreshForecast($request, $invoice);

        return response()->json(null, 204);
    }

    /**
     * Mit "check_amount: false" (Import eines Stands) dürfen die Zahlungen eines Termins
     * den fälligen Betrag übersteigen – wie mit "disable_amount_cap" an der Rechnung.
     */
    private function checksAmount(Request $request, Invoice $invoice): bool
    {
        return ! $invoice->disable_amount_cap && $request->boolean(CostController::CHECK_AMOUNT, true);
    }

    /**
     * Neue Evidenz für die Prognose der offenen Termine (wie /bookings). Mit
     * "refresh_forecast: false" bleiben die offenen Termine unverändert – für Importe,
     * die alle Kostenzeilen selbst anlegen (z. B. ein Export mit export:python).
     */
    private function refreshForecast(Request $request, Invoice $invoice): void
    {
        if ($request->boolean(CostController::REFRESH_FORECAST, true)) {
            app(ForecastRefresher::class)->refreshInvoice($invoice);
        }
    }

    private function input(Request $request, Invoice $invoice): PaymentInput
    {
        $validated = $request->validate([
            InvoicePayment::FIELD_PAYMENT_DATE => ['required', 'date_format:Y-m-d'],
            'amount' => ['required', 'numeric'],
            InvoicePayment::FIELD_ACCOUNT => ['nullable', 'integer'],
            'period_date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $accountId = $validated[InvoicePayment::FIELD_ACCOUNT] ?? null;

        return new PaymentInput(
            $validated[InvoicePayment::FIELD_PAYMENT_DATE],
            (float) $validated['amount'],
            $accountId === null || $invoice->costable === null ? null : AccountInput::accountOf(CostableManagementGroup::of($invoice->costable), $accountId),
            $validated['period_date'] ?? null,
        );
    }

    /**
     * @template T
     *
     * @param  callable(): T  $action
     * @return T
     */
    private function guarded(callable $action): mixed
    {
        try {
            return $action();
        } catch (InvalidPaymentException $exception) {
            throw ValidationException::withMessages(['amount' => $exception->getMessage()]);
        }
    }
}
