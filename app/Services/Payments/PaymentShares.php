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

    /**
     * Bezahlte Anteile der übergebenen Kostenzeilen (Prognosezeilen von Serien haben keine).
     *
     * @param  Collection<int, Cost>  $costs
     * @return Collection<int, Cost>
     */
    public function paidRows(Collection $costs): Collection
    {
        $wanted = $costs->keyBy('id');
        $invoiceIds = $costs->pluck('invoice_id')->filter()->unique()->values();

        if ($invoiceIds->isEmpty()) {
            return collect();
        }

        $invoices = Invoice::with('costs', 'payments')->whereIn('id', $invoiceIds)->get();
        $rows = collect();

        foreach ($invoices as $invoice) {
            foreach ($this->sharesOf($invoice) as [$costId, $share, $payment]) {
                if ($wanted->has($costId)) {
                    $rows->push($this->copy($wanted[$costId], $share, $payment));
                }
            }
        }

        return $rows->values();
    }

    /**
     * @return list<array{0: int, 1: float, 2: InvoicePayment}>
     */
    private function sharesOf(Invoice $invoice): array
    {
        $termRows = $invoice->costs->groupBy(fn (Cost $cost) => InvoiceTerms::key($invoice, $cost->period_date));
        $dueByTerm = InvoiceTerms::dueByTerm($invoice);
        $shares = [];

        foreach ($invoice->payments as $payment) {
            $key = InvoiceTerms::key($invoice, $payment->period_date);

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

    private function copy(Cost $cost, float $share, InvoicePayment $payment): Cost
    {
        $row = $cost->replicate();
        $row->id = $cost->id;
        $row->exists = false;
        $row->setRelations($cost->getRelations());
        $row->amount = $share;
        $row->setAttribute(self::PAID_ON, $payment->payment_date->copy());
        $row->setAttribute(self::ACCOUNT, $payment->account_id);

        return $row;
    }
}
