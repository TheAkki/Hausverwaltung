<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\User;
use App\Services\Payments\InvoiceTerms;
use Illuminate\Support\Collection;

/**
 * "Zahlungen ohne Kategorie" (Konzept.md "### Detailbild nicht zugeordnete Buchungen"):
 * jede Zahlung einer sichtbaren Rechnung, deren Termin nichts zum Umlegen hat
 * (InvoiceTerms::unassignedPayments()) – etwa nachdem seine letzte Kostenzeile gelöscht
 * wurde. Sie steht im Kontenbuch, fehlt aber in den Auswertungen nach Kategorie, bis der
 * Termin wieder Kostenzeilen hat. Gemeinsam für Weboberfläche und REST-API.
 */
final class UnassignedPaymentFinder
{
    /**
     * @return Collection<int, array{invoice: Invoice, payment: InvoicePayment}> nach Zahlungsdatum sortiert
     */
    public function find(User $user): Collection
    {
        return InvoiceTerms::whereHasUnassignedPayment(Invoice::visibleTo($user))
            ->with('invoiceIssuer', 'costable', 'costs', 'payments.account')
            ->get()
            ->flatMap(fn (Invoice $invoice) => InvoiceTerms::unassignedPayments($invoice)
                ->map(fn (InvoicePayment $payment) => ['invoice' => $invoice, 'payment' => $payment]))
            ->sortBy(fn (array $row) => sprintf('%s|%010d', $row['payment']->payment_date->toDateString(), $row['payment']->id))
            ->values();
    }
}
