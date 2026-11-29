<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\InvoiceSeries\ForecastRefresher;
use App\Services\Payments\InvalidPaymentException;
use App\Services\Payments\InvoicePayments;
use App\Services\Payments\PaymentInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Zahlungen einer Rechnung in der Weboberfläche (Konzept.md "#### Zahlungen"): erfassen,
 * ändern, löschen. Die Regeln (Termin, Konto, fälliger Betrag) stehen in InvoicePayments.
 */
class InvoicePaymentController extends Controller
{
    /** Fehler-Bag des Zahlungsformulars (die Kostenformulare haben auch ein Feld "amount"). */
    public const ERROR_BAG = 'payment';

    public function store(Request $request, Invoice $invoice, InvoicePayments $payments): RedirectResponse
    {
        $this->authorize('update', $invoice);
        $input = $this->input($request, $invoice);

        $this->guarded(fn () => $payments->record($invoice, [$input], checkAmount: ! $invoice->disable_amount_cap));
        $this->refreshForecast($invoice);

        return $this->back($invoice);
    }

    public function update(Request $request, InvoicePayment $invoicePayment, InvoicePayments $payments): RedirectResponse
    {
        $invoice = $invoicePayment->invoice;
        $this->authorize('update', $invoice);
        $input = $this->input($request, $invoice);

        $this->guarded(fn () => $payments->update($invoicePayment, $input, checkAmount: ! $invoice->disable_amount_cap));
        $this->refreshForecast($invoice);

        return $this->back($invoice);
    }

    public function destroy(InvoicePayment $invoicePayment): RedirectResponse
    {
        $invoice = $invoicePayment->invoice;
        $this->authorize('update', $invoice);
        $invoicePayment->delete();
        $this->refreshForecast($invoice);

        return $this->back($invoice);
    }

    private function input(Request $request, Invoice $invoice): PaymentInput
    {
        $validated = $request->validateWithBag(self::ERROR_BAG, [
            InvoicePayment::FIELD_PAYMENT_DATE => ['required', 'date'],
            'amount' => ['required', 'numeric'],
            InvoicePayment::FIELD_ACCOUNT => ['nullable', 'integer'],
            'period_date' => ['nullable', 'date'],
        ]);

        $accountId = $validated[InvoicePayment::FIELD_ACCOUNT] ?? null;

        return new PaymentInput(
            $validated[InvoicePayment::FIELD_PAYMENT_DATE],
            (float) $validated['amount'],
            // Ein fremdes Konto meldet PaymentAccounts (ReferenceIntegrity) am Feld.
            $accountId === null ? null : Account::find($accountId) ?? throw ValidationException::withMessages([
                InvoicePayment::FIELD_ACCOUNT => __('Das Konto gibt es nicht.'),
            ])->errorBag(self::ERROR_BAG),
            $invoice->periodicity === Invoice::PERIODICITY_ONCE ? null : ($validated['period_date'] ?? null),
        );
    }

    /**
     * @param  callable(): mixed  $action
     */
    private function guarded(callable $action): void
    {
        try {
            $action();
        } catch (InvalidPaymentException $exception) {
            throw ValidationException::withMessages(['amount' => $exception->getMessage()])->errorBag(self::ERROR_BAG);
        }
    }

    /**
     * Eine neue, geänderte oder gelöschte Zahlung ist neue Evidenz für die Prognose der
     * offenen Termine (ForecastRefresher, nur bei wiederkehrenden Rechnungen).
     */
    private function refreshForecast(Invoice $invoice): void
    {
        app(ForecastRefresher::class)->refreshInvoice($invoice);
    }

    private function back(Invoice $invoice): RedirectResponse
    {
        return redirect()->route('invoices.show', $invoice);
    }
}
