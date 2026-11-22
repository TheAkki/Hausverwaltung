<?php

namespace App\Services\Accounts;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountTransfer;
use App\Models\Cost;
use App\Models\RentPayment;

/**
 * Beschriftung und Verweis je Buchung der Feinübersicht. Lädt die beteiligten
 * Datensätze mit je einer Abfrage pro Art.
 */
final class AccountLedgerLabels
{
    private const PERIOD_FORMAT = 'm.Y';

    /**
     * @param  list<array<string, mixed>>  $entries  aus AccountLedger
     * @return array<string, array{label: string, detail: ?string, url: ?string}> je "type:id"
     */
    public function for(array $entries, Account $account): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            $ids[$entry['type']][] = $entry['id'];
        }

        $costs = Cost::with('invoice.invoiceIssuer', 'costCategory')->findMany($ids[AccountLedger::TYPE_COST] ?? [])->keyBy('id');
        $payments = RentPayment::with('leaseInterval.lease.tenants')->findMany($ids[AccountLedger::TYPE_RENT] ?? [])->keyBy('id');
        $transfers = AccountTransfer::with('fromAccount', 'toAccount')
            ->findMany([...($ids[AccountLedger::TYPE_TRANSFER_IN] ?? []), ...($ids[AccountLedger::TYPE_TRANSFER_OUT] ?? [])])->keyBy('id');
        $balances = AccountBalanceBooking::findMany($ids[AccountLedger::TYPE_BALANCE] ?? [])->keyBy('id');

        $labels = [];
        foreach ($entries as $entry) {
            $labels[self::key($entry)] = match ($entry['type']) {
                AccountLedger::TYPE_COST => $this->cost($costs->get($entry['id'])),
                AccountLedger::TYPE_RENT => $this->rent($payments->get($entry['id'])),
                AccountLedger::TYPE_TRANSFER_IN => $this->transfer($transfers->get($entry['id']), incoming: true),
                AccountLedger::TYPE_TRANSFER_OUT => $this->transfer($transfers->get($entry['id']), incoming: false),
                AccountLedger::TYPE_BALANCE => $this->balance($balances->get($entry['id'])),
                default => ['label' => __('Initialbuchung'), 'detail' => null, 'url' => route('accounts.edit', $account)],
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
     * @return array{label: string, detail: ?string, url: ?string}
     */
    private function cost(?Cost $cost): array
    {
        $invoice = $cost?->invoice;

        return [
            'label' => $invoice?->invoiceIssuer?->fullName() ?? __('Ausgabe'),
            'detail' => collect([$invoice?->description, $cost?->costCategory?->name])->filter()->implode(' · ') ?: null,
            'url' => $invoice === null ? null : route('invoices.show', $invoice),
        ];
    }

    /**
     * @return array{label: string, detail: ?string, url: ?string}
     */
    private function rent(?RentPayment $payment): array
    {
        $lease = $payment?->leaseInterval?->lease;

        return [
            'label' => $lease?->tenantNames() ?: __('Mietzahlung'),
            'detail' => $payment === null ? null : __('Miete :period', ['period' => $payment->period_date->format(self::PERIOD_FORMAT)]),
            'url' => $lease === null ? null : route('leases.show', $lease),
        ];
    }

    /**
     * @return array{label: string, detail: ?string, url: ?string}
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
        ];
    }

    /**
     * @return array{label: string, detail: ?string, url: ?string}
     */
    private function balance(?AccountBalanceBooking $booking): array
    {
        return [
            'label' => __('Saldenbuchung (:position)', [
                'position' => AccountBalanceBooking::positionLabel($booking?->position ?? AccountBalanceBooking::POSITION_END),
            ]),
            'detail' => $booking?->comment,
            'url' => $booking === null ? null : route('balance-bookings.edit', $booking),
        ];
    }
}
