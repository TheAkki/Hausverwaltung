<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\CostCategory;
use App\Models\Invoice;
use App\Models\InvoiceIssuer;

/**
 * Testdaten für Kredite: ein Kreditkonto und eine Darlehensrate (Zinsen und Tilgung), die
 * von einem Bankkonto bezahlt wird. Setzt AccountFixtures voraus.
 */
trait LoanFixtures
{
    protected const INTEREST = 'Zinsen';

    protected const REPAYMENT = 'Tilgung';

    protected function makeLoan(string $name = 'Darlehen', float $initial = -10000.0, ?string $start = self::START): Account
    {
        return $this->managementGroup->accounts()->create([
            'name' => $name, 'type' => Account::TYPE_LOAN, 'initial_balance' => $initial, 'start_date' => $start,
        ]);
    }

    protected function category(string $name, bool $loanRepayment = false): CostCategory
    {
        return CostCategory::firstOrCreate(['name' => $name], [
            'is_relevant_for_billing' => false, 'is_tax_relevant' => ! $loanRepayment, 'is_loan_repayment' => $loanRepayment,
        ]);
    }

    /**
     * Darlehensrate über $interest + $repayment mit diesem Darlehenskonto; jede Zahlung
     * [Datum, Betrag] geht vom $payer ab.
     *
     * @param  list<array{0: string, 1: float}>  $payments
     */
    protected function loanInvoice(Account $payer, ?Account $loan, float $interest, float $repayment, array $payments = [], string $repaymentCategory = self::REPAYMENT): Invoice
    {
        $invoice = Invoice::create([
            'invoice_issuer_id' => InvoiceIssuer::firstOrCreate(
                ['name' => 'Bank', 'user_group_id' => $this->managementGroup->user_group_id],
                ['street' => 'A', 'postal_code' => '1', 'city' => 'B'],
            )->id,
            'costable_type' => $this->managementGroup->getMorphClass(),
            'costable_id' => $this->managementGroup->id,
            'invoice_date' => self::START,
            'amount' => $interest + $repayment,
            'periodicity' => Invoice::PERIODICITY_ONCE,
            Invoice::FIELD_LOAN_ACCOUNT => $loan?->id,
        ]);
        $intervalId = $this->managementGroup->billingIntervals()->first()->id;

        foreach ([[self::INTEREST, $interest, false], [$repaymentCategory, $repayment, true]] as [$name, $amount, $isRepayment]) {
            $invoice->costs()->create([
                'costable_type' => $this->managementGroup->getMorphClass(),
                'costable_id' => $this->managementGroup->id,
                'billing_interval_id' => $intervalId,
                'cost_category_id' => $this->category($name, $isRepayment)->id,
                'amount' => $amount,
                'period_date' => self::START,
            ]);
        }

        foreach ($payments as [$date, $amount]) {
            $invoice->payments()->create(['period_date' => self::START, 'payment_date' => $date, 'amount' => $amount, 'account_id' => $payer->id]);
        }

        return $invoice;
    }
}
