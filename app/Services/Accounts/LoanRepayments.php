<?php

namespace App\Services\Accounts;

use App\Models\Cost;
use App\Models\Invoice;
use App\Services\Payments\PaymentShares;

/**
 * Tilgungsanteile der Zahlungen von Rechnungen mit Darlehenskonto (Konzept.md
 * "### Kontosystem"): Jede Zahlung wird wie in den Auswertungen im Verhältnis der
 * Kostenzeilen ihres Termins auf die Kategorien umgelegt (PaymentShares); der Anteil der
 * Tilgungskategorien (CostCategory::FIELD_LOAN_REPAYMENT) wird dem Darlehenskonto am
 * Zahlungsdatum gutgeschrieben. Das zahlende Konto trägt weiter den vollen Betrag.
 *
 * Je Aufruf vier Abfragen für beliebig viele Konten.
 */
final class LoanRepayments
{
    private const INVOICE = 'invoice';

    public function __construct(private readonly PaymentShares $paymentShares = new PaymentShares) {}

    /**
     * Tilgungsanteil je Zahlung, deren Rechnung eines der Konten als Darlehenskonto hat;
     * Zahlungen ohne Tilgungsanteil fehlen.
     *
     * @param  list<int>  $accountIds
     * @return list<array{account_id: int, payment_id: int, payment_date: string, amount: float}>
     */
    public function forAccounts(array $accountIds): array
    {
        if ($accountIds === []) {
            return [];
        }

        $invoices = Invoice::whereIn(Invoice::FIELD_LOAN_ACCOUNT, $accountIds)
            ->with('costs.costCategory', 'payments')
            ->get();

        $repayments = [];

        foreach ($invoices as $invoice) {
            $payments = $invoice->payments->keyBy('id');

            foreach ($this->sharesOf($invoice) as $paymentId => $amount) {
                $payment = $payments[$paymentId];
                $repayments[] = [
                    'account_id' => (int) $invoice->loan_account_id,
                    'payment_id' => $paymentId,
                    'payment_date' => $payment->payment_date->toDateString(),
                    'amount' => $amount,
                ];
            }
        }

        return $repayments;
    }

    /**
     * @return array<int, float> Zahlungs-Id => Tilgungsanteil
     */
    private function sharesOf(Invoice $invoice): array
    {
        $repaymentCosts = $invoice->costs
            ->filter(fn (Cost $cost) => (bool) $cost->costCategory?->is_loan_repayment)
            ->each(fn (Cost $cost) => $cost->setRelation(self::INVOICE, $invoice))
            ->values();

        $shares = [];

        foreach ($this->paymentShares->paidRows($repaymentCosts) as $row) {
            $paymentId = (int) $row->getAttribute(PaymentShares::PAYMENT);
            $shares[$paymentId] = round(($shares[$paymentId] ?? 0.0) + (float) $row->amount, MONEY_DECIMALS);
        }

        return array_filter($shares, fn (float $amount) => $amount != 0.0);
    }
}
