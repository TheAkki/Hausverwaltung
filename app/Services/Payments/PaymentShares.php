<?php

namespace App\Services\Payments;

use App\Models\Cost;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Illuminate\Support\Collection;

/**
 * Umlage der Zahlungen auf die Kategorien (Konzept.md "#### Zahlungen"): Auswertungen,
 * die Zahlungsdatum und Kategorie brauchen (Steuerübersicht, gebuchte Ausgaben je
 * Kategorie und Monat, Buchungsübersicht der Betriebskostenabrechnung), verteilen jede
 * Zahlung im Verhältnis der Kostenzeilen ihres Termins. Gespeichert wird nichts.
 *
 * Ergebnis sind ungespeicherte Kopien der Kostenzeilen mit dem umgelegten Betrag
 * ("amount") und dem Zahlungsdatum ("paid_on"); Rundungsreste einer Zahlung gehen auf
 * die letzte Zeile ihres Termins.
 */
final class PaymentShares
{
    /** Attribut der Kopien mit dem Zahlungsdatum. */
    public const PAID_ON = 'paid_on';

    /** Attribut der Kopien mit dem Konto der Zahlung. */
    public const ACCOUNT = 'paid_from_account_id';

    /** Attribut der Kopien mit der Id der Zahlung. */
    public const PAYMENT = 'paid_by_payment_id';

    private const INVOICE = 'invoice';

    private const COSTS = 'costs';

    private const PAYMENTS = 'payments';

    /**
     * Bezahlte Anteile der übergebenen Kostenzeilen (Prognosezeilen von Serien haben keine).
     * Mit $paymentYear nur die Anteile der Zahlungen dieses Jahres – Jahresübersichten
     * brauchen die übrigen nicht, und je Zahlung und Zeile entsteht eine Kopie.
     *
     * @param  Collection<int, Cost>  $costs
     * @return Collection<int, Cost>
     */
    public function paidRows(Collection $costs, ?int $paymentYear = null): Collection
    {
        $wanted = $costs->keyBy('id');
        $invoiceIds = $costs->pluck('invoice_id')->filter()->unique()->values();

        if ($invoiceIds->isEmpty()) {
            return collect();
        }

        $invoices = $this->invoicesWithTerms($costs, $invoiceIds);
        $rows = collect();

        foreach ($invoices as $invoice) {
            foreach ($this->sharesOf($invoice, $paymentYear) as [$costId, $share, $payment]) {
                if ($wanted->has($costId)) {
                    $rows->push($this->copy($wanted[$costId], $share, $payment));
                }
            }
        }

        return $rows->values();
    }

    /**
     * Die Rechnungen der Kostenzeilen mit allen ihren Kostenzeilen und Zahlungen. Hat der
     * Aufrufer sie schon mitgeladen ("invoice.costs", "invoice.payments"), werden sie
     * wiederverwendet; nur fehlende werden nachgeladen.
     *
     * @param  Collection<int, Cost>  $costs
     * @param  Collection<int, int>  $invoiceIds
     * @return Collection<int, Invoice>
     */
    private function invoicesWithTerms(Collection $costs, Collection $invoiceIds): Collection
    {
        $loaded = $costs
            ->filter(fn (Cost $cost) => $cost->relationLoaded(self::INVOICE) && $cost->invoice !== null
                && $cost->invoice->relationLoaded(self::COSTS) && $cost->invoice->relationLoaded(self::PAYMENTS))
            ->map(fn (Cost $cost) => $cost->invoice)
            ->keyBy('id');
        $missing = $invoiceIds->diff($loaded->keys())->values();

        if ($missing->isEmpty()) {
            return $loaded->values();
        }

        return $loaded->values()->concat(Invoice::with(self::COSTS, self::PAYMENTS)->whereIn('id', $missing)->get());
    }

    /**
     * @return list<array{0: int, 1: float, 2: InvoicePayment}>
     */
    private function sharesOf(Invoice $invoice, ?int $paymentYear): array
    {
        $payments = $paymentYear === null
            ? $invoice->payments
            : $invoice->payments->filter(fn (InvoicePayment $payment) => $payment->payment_date->year === $paymentYear);

        if ($payments->isEmpty()) {
            return [];
        }

        $termRows = $invoice->costs->groupBy(fn (Cost $cost) => InvoiceTerms::keyOf($invoice, $cost));
        $dueByTerm = InvoiceTerms::dueByTerm($invoice);
        $shares = [];

        foreach ($payments as $payment) {
            $key = InvoiceTerms::keyOf($invoice, $payment);

            // Zahlung ohne Kategorie (UnassignedPaymentFinder): nichts zum Umlegen.
            if (! InvoiceTerms::hasAllocation($dueByTerm, $key)) {
                continue;
            }

            $rows = $termRows->get($key)->sortBy('id')->values();
            $due = (float) $rows->sum('amount');

            $rest = round((float) $payment->amount, InvoiceTerms::DECIMALS);

            foreach ($rows as $index => $cost) {
                $share = $index === $rows->count() - 1
                    ? $rest
                    : round((float) $payment->amount * (float) $cost->amount / $due, InvoiceTerms::DECIMALS);
                $rest = round($rest - $share, InvoiceTerms::DECIMALS);
                $shares[] = [$cost->id, $share, $payment];
            }
        }

        return $shares;
    }

    /**
     * Ungespeicherte Kopie (clone statt replicate(): eine Kopie je Zahlung und Zeile, in
     * Jahresübersichten tausende – replicate() baut jedes Mal ein neues Model auf).
     */
    private function copy(Cost $cost, float $share, InvoicePayment $payment): Cost
    {
        $row = clone $cost;
        $row->exists = false;
        $row->amount = $share;
        $row->setAttribute(self::PAID_ON, $payment->payment_date->copy());
        $row->setAttribute(self::ACCOUNT, $payment->account_id);
        $row->setAttribute(self::PAYMENT, $payment->id);

        return $row;
    }
}
