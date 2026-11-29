<?php

// KI-generiert

namespace Tests\Concerns;

use App\Models\Account;
use App\Models\Cost;
use App\Models\InvoicePayment;
use App\Services\Payments\InvoiceTerms;
use Illuminate\Database\Eloquent\Model;

/**
 * Testhilfe für Zahlungen (Konzept.md "#### Zahlungen"): Was früher eine "gebuchte
 * Kostenzeile" war, ist eine Zahlung ihres Termins über den Betrag der Zeile.
 */
trait PaysInvoices
{
    /**
     * Bezahlt den Betrag der Kostenzeile am $date (optional von $account).
     */
    protected function payCost(Cost $cost, string $date, ?Account $account = null, ?float $amount = null): InvoicePayment
    {
        return InvoicePayment::create([
            'invoice_id' => $cost->invoice_id,
            'period_date' => $cost->period_date->toDateString(),
            'payment_date' => $date,
            'amount' => $amount ?? (float) $cost->amount,
            'account_id' => $account?->id,
        ]);
    }

    /**
     * Zahlungsdatum der Kostenzeile – früher ihr Buchungsdatum: das späteste Datum der
     * Zahlungen ihres Termins, wenn er vollständig bezahlt ist, sonst null.
     */
    protected function bookingDateOf(Model $cost): ?string
    {
        // Mietzahlungen und Forderungen haben weiterhin ihr eigenes Buchungsdatum.
        if (! $cost instanceof Cost) {
            return $cost->booking_date?->toDateString();
        }

        $invoice = $cost->invoice()->with('costs', 'payments')->firstOrFail();

        if (! InvoiceTerms::isCostPaid($invoice, $cost)) {
            return null;
        }

        $key = InvoiceTerms::key($invoice, $cost->period_date);

        return $invoice->payments
            ->filter(fn (InvoicePayment $payment) => InvoiceTerms::key($invoice, $payment->period_date) === $key)
            ->max(fn (InvoicePayment $payment) => $payment->payment_date->toDateString());
    }

    /**
     * Ob der Termin der Kostenzeile noch offen ist (früher Cost::isOpen()).
     */
    protected function isOpenCost(Model $cost): bool
    {
        return $cost instanceof Cost ? ! $this->isCostPaid($cost) : $cost->isOpen();
    }

    /**
     * Ob der Termin der Kostenzeile vollständig bezahlt ist.
     */
    protected function isCostPaid(Cost $cost): bool
    {
        $invoice = $cost->invoice()->with('costs', 'payments')->firstOrFail();

        return InvoiceTerms::isCostPaid($invoice, $cost);
    }
}
