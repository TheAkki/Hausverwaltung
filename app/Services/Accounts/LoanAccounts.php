<?php

namespace App\Services\Accounts;

use App\Exceptions\AccountBookingException;
use App\Models\Account;
use App\Models\AccountExternalRepayment;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;
use Illuminate\Support\Facades\DB;

/**
 * Regeln für Kreditkonten (Konzept.md "### Kontosystem"), geprüft in den Observern, damit
 * Weboberfläche, API, Seeder und Backup-Import dieselben Regeln haben:
 *
 * - Darlehenskonto einer Rechnung ist ein Konto der Art Kredit in der Verwaltungsgruppe
 *   der Rechnung, und diese hat das Kontensystem aktiv.
 * - Eine Zahlung der Rechnung geht nicht von ihrem Darlehenskonto ab, und sie liegt
 *   nicht vor dessen Startdatum (dort wird der Tilgungsanteil gutgeschrieben).
 * - Eine externe Sondertilgung gibt es nur auf einem Kredit, mit positivem Betrag und
 *   nicht vor dem Startdatum des Kontos.
 * - Ein Kredit, auf den Rechnungen oder externe Sondertilgungen verweisen, behält seine Art.
 *
 * Ein Verstoß ist eine AccountBookingException (in Web und API ein Validierungsfehler).
 */
final class LoanAccounts
{
    public const FIELD_ACCOUNT = 'account_id';

    /**
     * @throws AccountBookingException
     */
    public static function assertInvoiceAllowed(Invoice $invoice): void
    {
        if ($invoice->loan_account_id === null || ! $invoice->isDirty([Invoice::FIELD_LOAN_ACCOUNT, 'costable_type', 'costable_id'])) {
            return;
        }

        $account = Account::find($invoice->loan_account_id);
        self::assertIsLoan($account, Invoice::FIELD_LOAN_ACCOUNT);

        if (! GroupOwnership::isSuspended()) {
            $managementGroup = GroupOwnership::managementGroupOf($invoice->costable_type, $invoice->costable_id);
            ReferenceIntegrity::assertAccountBelongsTo($account->id, $managementGroup, Invoice::FIELD_LOAN_ACCOUNT);

            if ($managementGroup !== null && ! $managementGroup->kontosystemEnabled()) {
                throw new AccountBookingException(Invoice::FIELD_LOAN_ACCOUNT, __('Ein Darlehenskonto setzt das aktive Kontensystem der Verwaltungsgruppe voraus.'));
            }
        }

        if (! $invoice->exists) {
            return;
        }

        if ($invoice->payments()->where(InvoicePayment::FIELD_ACCOUNT, $account->id)->exists()) {
            throw new AccountBookingException(Invoice::FIELD_LOAN_ACCOUNT, __('Die Rechnung wird von diesem Konto bezahlt; es kann nicht zugleich ihr Darlehenskonto sein.'));
        }

        $earliest = $invoice->payments()->min(InvoicePayment::FIELD_PAYMENT_DATE);
        AccountBookingRules::assertNotBeforeStart($account, $earliest, Invoice::FIELD_LOAN_ACCOUNT);
    }

    /**
     * Eine Zahlung einer Rechnung mit Darlehenskonto.
     *
     * @throws AccountBookingException
     */
    public static function assertPaymentAllowed(InvoicePayment $payment): void
    {
        $loanAccountId = Invoice::whereKey($payment->invoice_id)->value(Invoice::FIELD_LOAN_ACCOUNT);

        if ($loanAccountId === null) {
            return;
        }

        if ($payment->account_id !== null && (int) $payment->account_id === (int) $loanAccountId) {
            throw new AccountBookingException(InvoicePayment::FIELD_ACCOUNT, __('Eine Zahlung kann nicht vom Darlehenskonto ihrer Rechnung abgehen.'));
        }

        AccountBookingRules::assertNotBeforeStartOf($loanAccountId, $payment->payment_date, InvoicePayment::FIELD_PAYMENT_DATE);
    }

    /**
     * @throws AccountBookingException
     */
    public static function assertExternalRepaymentAllowed(AccountExternalRepayment $repayment): void
    {
        $account = Account::find($repayment->account_id);
        self::assertIsLoan($account, self::FIELD_ACCOUNT);

        if ((float) $repayment->amount <= 0) {
            throw new AccountBookingException(AccountExternalRepayment::FIELD_AMOUNT, __('Der Betrag einer Sondertilgung muss positiv sein.'));
        }

        AccountBookingRules::assertNotBeforeStart($account, $repayment->repayment_date, AccountExternalRepayment::FIELD_REPAYMENT_DATE);
    }

    /**
     * Ein Kredit, auf den Rechnungen oder externe Sondertilgungen verweisen, behält seine Art.
     *
     * @throws AccountBookingException
     */
    public static function assertTypeChangeAllowed(Account $account): void
    {
        if (! $account->exists || ! $account->isDirty(Account::FIELD_TYPE) || $account->getOriginal(Account::FIELD_TYPE) !== Account::TYPE_LOAN) {
            return;
        }

        if (self::isReferenced($account->id)) {
            throw new AccountBookingException(Account::FIELD_TYPE, __('Das Konto „:account“ ist Darlehenskonto von Rechnungen oder hat externe Sondertilgungen; seine Art bleibt Kredit.', [
                'account' => $account->name,
            ]));
        }
    }

    public static function isReferenced(int $accountId): bool
    {
        return DB::table('invoices')->where(Invoice::FIELD_LOAN_ACCOUNT, $accountId)->exists()
            || DB::table('account_external_repayments')->where(self::FIELD_ACCOUNT, $accountId)->exists();
    }

    /**
     * @throws AccountBookingException
     */
    private static function assertIsLoan(?Account $account, string $field): void
    {
        if ($account === null) {
            throw new AccountBookingException($field, __('Das Konto gibt es nicht.'));
        }

        if (! $account->isLoan()) {
            throw new AccountBookingException($field, __('Das Konto „:account“ ist kein Kredit.', ['account' => $account->name]));
        }
    }
}
