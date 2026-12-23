<?php

namespace App\Services\Accounts;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\InvoicePayment;
use App\Models\RentPayment;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;

/**
 * Beschriftung und Verweis je Buchung der Feinübersicht. Lädt die beteiligten
 * Datensätze mit je einer Abfrage pro Art. "edits" kennzeichnet einen Verweis auf eine
 * Bearbeiten-Seite – ein Viewer (Konzept.md "### Benutzergruppen") bekommt ihn nicht.
 */
final class AccountLedgerLabels
{
    private const PERIOD_FORMAT = 'm.Y';

    /**
     * @param  list<array<string, mixed>>  $entries  aus AccountLedger
     * @return array<string, array{label: string, detail: ?string, url: ?string, edits: bool}> je "type:id"
     */
    public function for(array $entries, Account $account): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            $ids[$entry['type']][] = $entry['id'];
        }

        $invoicePayments = InvoicePayment::with('invoice.invoiceIssuer')
            ->findMany([...($ids[AccountLedger::TYPE_INVOICE_PAYMENT] ?? []), ...($ids[AccountLedger::TYPE_LOAN_REPAYMENT] ?? [])])->keyBy('id');
        $externalRepayments = AccountExternalRepayment::findMany($ids[AccountLedger::TYPE_EXTERNAL_REPAYMENT] ?? [])->keyBy('id');
        $payments = RentPayment::with('leaseInterval.lease.tenants')->findMany($ids[AccountLedger::TYPE_RENT] ?? [])->keyBy('id');
        $transfers = AccountTransfer::with('fromAccount', 'toAccount')
            ->findMany([...($ids[AccountLedger::TYPE_TRANSFER_IN] ?? []), ...($ids[AccountLedger::TYPE_TRANSFER_OUT] ?? [])])->keyBy('id');
        $claims = SettlementClaim::with('lease.tenants', 'rentalUnit')->findMany($ids[AccountLedger::TYPE_SETTLEMENT_CLAIM] ?? [])->keyBy('id');
        $specialAdvances = SpecialAdvancePayment::with('lease.tenants')->findMany($ids[AccountLedger::TYPE_SPECIAL_ADVANCE] ?? [])->keyBy('id');
        $balances = AccountBalanceBooking::findMany($ids[AccountLedger::TYPE_BALANCE] ?? [])->keyBy('id');

        $labels = [];
        foreach ($entries as $entry) {
            $labels[self::key($entry)] = match ($entry['type']) {
                AccountLedger::TYPE_INVOICE_PAYMENT => $this->invoicePayment($invoicePayments->get($entry['id'])),
                AccountLedger::TYPE_LOAN_REPAYMENT => $this->loanRepayment($invoicePayments->get($entry['id'])),
                AccountLedger::TYPE_EXTERNAL_REPAYMENT => $this->externalRepayment($externalRepayments->get($entry['id'])),
                AccountLedger::TYPE_RENT => $this->rent($payments->get($entry['id'])),
                AccountLedger::TYPE_SETTLEMENT_CLAIM => $this->claim($claims->get($entry['id'])),
                AccountLedger::TYPE_SPECIAL_ADVANCE => $this->specialAdvance($specialAdvances->get($entry['id'])),
                AccountLedger::TYPE_TRANSFER_IN => $this->transfer($transfers->get($entry['id']), incoming: true),
                AccountLedger::TYPE_TRANSFER_OUT => $this->transfer($transfers->get($entry['id']), incoming: false),
                AccountLedger::TYPE_BALANCE => $this->balance($balances->get($entry['id'])),
                default => ['label' => __('Initialbuchung'), 'detail' => null, 'url' => route('accounts.edit', $account), 'edits' => true],
            };
        }

        return $labels;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    public static function key(array $entry): string
    {
        return $entry['type'].':'.$entry['id'];
    }

    /**
     * @return array{label: string, detail: ?string, url: ?string, edits: bool}
     */
    private function invoicePayment(?InvoicePayment $payment): array
    {
        $invoice = $payment?->invoice;

        return [
            'label' => $invoice?->invoiceIssuer?->fullName() ?? __('Ausgabe'),
            'detail' => $invoice?->description ?: null,
            'url' => $invoice === null ? null : route('invoices.show', $invoice),
            'edits' => false,
        ];
    }

    /**
     * Tilgungsanteil einer Zahlung auf dem Darlehenskonto: verweist auf die Rechnung.
     *
     * @return array{label: string, detail: ?string, url: ?string, edits: bool}
     */
    private function loanRepayment(?InvoicePayment $payment): array
    {
        $invoice = $payment?->invoice;
        $issuer = $invoice?->invoiceIssuer?->fullName();

        return [
            'label' => $issuer === null ? __('Tilgung') : __('Tilgung: :issuer', ['issuer' => $issuer]),
            'detail' => $invoice?->description ?: null,
            'url' => $invoice === null ? null : route('invoices.show', $invoice),
            'edits' => false,
        ];
    }

    /**
     * @return array{label: string, detail: ?string, url: ?string, edits: bool}
     */
    private function externalRepayment(?AccountExternalRepayment $repayment): array
    {
        return [
            'label' => __('Sondertilgung (extern)'),
            'detail' => $repayment?->comment ?: null,
            'url' => $repayment === null ? null : route('external-repayments.edit', $repayment),
            'edits' => true,
        ];
    }

    /**
     * @return array{label: string, detail: ?string, url: ?string, edits: bool}
     */
    private function rent(?RentPayment $payment): array
    {
        $lease = $payment?->leaseInterval?->lease;

        return [
            'label' => $lease?->tenantNames() ?: __('Mietzahlung'),
            'detail' => $payment === null ? null : __('Miete :period', ['period' => $payment->period_date->format(self::PERIOD_FORMAT)]),
            'url' => $lease === null ? null : route('leases.show', $lease),
            'edits' => false,
        ];
    }

    /**
     * Forderung: Mieter (bzw. die leerstehende Mieteinheit) und ihre Notiz.
     *
     * @return array{label: string, detail: ?string, url: ?string, edits: bool}
     */
    private function claim(?SettlementClaim $claim): array
    {
        $label = $claim?->lease?->tenantNames() ?: $claim?->rentalUnit?->label();
        $kind = $claim !== null && (float) $claim->amount < 0 ? __('Rückzahlung') : __('Nachzahlung');

        return [
            'label' => $label ? $kind.' '.$label : __('Forderung'),
            'detail' => $claim?->notes ?: null,
            'url' => $claim === null ? null : route('settlement-claims.edit', $claim),
            'edits' => true,
        ];
    }

    /**
     * Sondervorauszahlung: Mieter und Notiz.
     *
     * @return array{label: string, detail: ?string, url: ?string, edits: bool}
     */
    private function specialAdvance(?SpecialAdvancePayment $payment): array
    {
        $label = $payment?->lease?->tenantNames();

        return [
            'label' => $label ? __('Sondervorauszahlung').' '.$label : __('Sondervorauszahlung'),
            'detail' => $payment?->notes ?: null,
            'url' => $payment === null ? null : route('special-advance-payments.edit', $payment),
            'edits' => true,
        ];
    }

    /**
     * @return array{label: string, detail: ?string, url: ?string, edits: bool}
     */
    private function transfer(?AccountTransfer $transfer, bool $incoming): array
    {
        $other = $incoming ? $transfer?->fromAccount : $transfer?->toAccount;

        return [
            'label' => $incoming
                ? __('Umbuchung von :account', ['account' => $other?->name])
                : __('Umbuchung nach :account', ['account' => $other?->name]),
            'detail' => $transfer?->comment,
            'url' => $transfer === null ? null : route('account-transfers.edit', $transfer),
            'edits' => true,
        ];
    }

    /**
     * @return array{label: string, detail: ?string, url: ?string, edits: bool}
     */
    private function balance(?AccountBalanceBooking $booking): array
    {
        return [
            'label' => __('Saldenbuchung (:position)', [
                'position' => AccountBalanceBooking::positionLabel($booking?->position ?? AccountBalanceBooking::POSITION_END),
            ]),
            'detail' => $booking?->comment,
            'url' => $booking === null ? null : route('balance-bookings.edit', $booking),
            'edits' => true,
        ];
    }
}
