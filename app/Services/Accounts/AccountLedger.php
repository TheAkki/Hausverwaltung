<?php

namespace App\Services\Accounts;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Kontoverlauf im Kontensystem (Konzept.md "#### Buchungen", "#### Kontoübersicht"):
 * alle Buchungen eines Kontos in zeitlicher Reihenfolge mit dem Kontostand danach.
 *
 * - Vor der Initialbuchung steht das Konto auf 0,00 €; die Initialbuchung (Startsaldo
 *   am Startdatum, Tagesanfang) setzt es auf den Startsaldo.
 * - Ausgaben und Mietzahlungen zählen an ihrem Buchungsdatum, Umbuchungen an ihrem Datum.
 * - Eine Forderung (Betriebskostennachzahlung/-rückzahlung) zählt an ihrem Buchungsdatum:
 *   eine Nachzahlung (positiver Betrag) als Eingang, eine Rückzahlung als Ausgang. Ohne
 *   Buchungsdatum ist sie noch offen und zählt nicht.
 * - Eine Saldenbuchung setzt den Stand zu Tagesanfang (vor allen Buchungen des Tages)
 *   bzw. Tagesende (nach allen) auf ihren Betrag; ihre Buchungshöhe ist die Differenz.
 * - Ein Kreditkonto bekommt am Zahlungsdatum den Tilgungsanteil jeder Zahlung einer
 *   Rechnung gutgeschrieben, deren Darlehenskonto es ist (LoanRepayments), und am Datum
 *   jeder externen Sondertilgung deren Betrag.
 *
 * Je Aufruf zehn Abfragen für beliebig viele Konten, gerechnet wird in PHP.
 */
final class AccountLedger
{
    public const TYPE_INITIAL = 'initial';

    public const TYPE_BALANCE = 'balance';

    /** Zahlung einer Rechnung (Konzept.md "#### Zahlungen"). */
    public const TYPE_INVOICE_PAYMENT = 'invoice_payment';

    public const TYPE_RENT = 'rent';

    /** Gebuchte Forderung (Konzept.md "### Buchungen", "Forderung-*"). */
    public const TYPE_SETTLEMENT_CLAIM = 'settlement_claim';

    /** Gebuchte Sondervorauszahlung (SpecialAdvancePayment). */
    public const TYPE_SPECIAL_ADVANCE = 'special_advance';

    public const TYPE_TRANSFER_IN = 'transfer_in';

    public const TYPE_TRANSFER_OUT = 'transfer_out';

    /** Tilgungsanteil einer Zahlung auf dem Darlehenskonto der Rechnung (Id der Zahlung). */
    public const TYPE_LOAN_REPAYMENT = 'loan_repayment';

    /** Externe Sondertilgung (AccountExternalRepayment). */
    public const TYPE_EXTERNAL_REPAYMENT = 'external_repayment';

    /** Typen, deren Buchungshöhe sich aus dem Zielsaldo ergibt. */
    public const BALANCE_TYPES = [self::TYPE_INITIAL, self::TYPE_BALANCE];

    /** Reihenfolge innerhalb eines Tages. */
    private const ORDER_INITIAL = 0;

    private const ORDER_DAY_START = 1;

    private const ORDER_REGULAR = 2;

    private const ORDER_DAY_END = 3;

    /** Reihenfolge der regulären Buchungen eines Tages untereinander. */
    private const TYPE_RANK = [
        self::TYPE_RENT => 0,
        self::TYPE_SPECIAL_ADVANCE => 1,
        self::TYPE_SETTLEMENT_CLAIM => 2,
        self::TYPE_TRANSFER_IN => 3,
        self::TYPE_EXTERNAL_REPAYMENT => 4,
        self::TYPE_LOAN_REPAYMENT => 5,
        self::TYPE_INVOICE_PAYMENT => 6,
        self::TYPE_TRANSFER_OUT => 7,
    ];

    private const DATE_LENGTH = 10;

    public function __construct(private readonly LoanRepayments $loanRepayments = new LoanRepayments) {}

    /**
     * Kontoverlauf je Konto: 'base' ist der Stand vor der ersten Buchung, 'entries' die
     * Buchungen mit date (Y-m-d), type, id, amount (Buchungshöhe), balance (Stand danach)
     * und bei Saldenbuchungen target und position.
     *
     * @param  Collection<int, Account>  $accounts
     * @return array<int, array{base: float, entries: list<array<string, mixed>>}>
     */
    public function forAccounts(Collection $accounts): array
    {
        $ids = $accounts->pluck('id')->all();
        $raw = array_fill_keys($ids, []);

        $this->collectInvoicePayments($ids, $raw);
        $this->collectRentPayments($ids, $raw);
        $this->collectSettlementClaims($ids, $raw);
        $this->collectBookedRows('special_advance_payments', self::TYPE_SPECIAL_ADVANCE, $ids, $raw);
        $this->collectTransfers($ids, $raw);
        $this->collectBalanceBookings($ids, $raw);
        $this->collectLoanRepayments($ids, $raw);
        $this->collectExternalRepayments($ids, $raw);

        $ledgers = [];

        foreach ($accounts as $account) {
            $entries = $raw[$account->id];
            $base = 0.0;

            if ($account->start_date !== null) {
                $entries[] = [
                    'date' => $account->start_date->toDateString(),
                    'order' => self::ORDER_INITIAL,
                    'type' => self::TYPE_INITIAL,
                    'id' => $account->id,
                    'target' => (float) $account->initial_balance,
                    'position' => AccountBalanceBooking::POSITION_START,
                ];
            } else {
                // Ohne Startdatum (nur Altbestand): Startsaldo gilt seit jeher.
                $base = (float) $account->initial_balance;
            }

            $ledgers[$account->id] = ['base' => $base, 'entries' => $this->run($this->sorted($entries), $base)];
        }

        return $ledgers;
    }

    /**
     * @param  array{base: float, entries: list<array<string, mixed>>}  $ledger
     */
    public static function balanceBefore(array $ledger, string $date): float
    {
        $balance = $ledger['base'];

        foreach ($ledger['entries'] as $entry) {
            if ($entry['date'] >= $date) {
                break;
            }
            $balance = $entry['balance'];
        }

        return $balance;
    }

    /**
     * Stand am Ende des Tages $date (Y-m-d): nach allen Buchungen bis einschließlich
     * dieses Tages, spätere zählen noch nicht.
     *
     * @param  array{base: float, entries: list<array<string, mixed>>}  $ledger
     */
    public static function balanceAt(array $ledger, string $date): float
    {
        $balance = $ledger['base'];

        foreach ($ledger['entries'] as $entry) {
            if ($entry['date'] > $date) {
                break;
            }
            $balance = $entry['balance'];
        }

        return $balance;
    }

    /**
     * Buchungen vom $from bis einschließlich $to (jeweils Y-m-d).
     *
     * @param  array{base: float, entries: list<array<string, mixed>>}  $ledger
     * @return list<array<string, mixed>>
     */
    public static function between(array $ledger, string $from, string $to): array
    {
        return array_values(array_filter(
            $ledger['entries'],
            fn (array $entry) => $entry['date'] >= $from && $entry['date'] <= $to,
        ));
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, list<array<string, mixed>>>  $raw
     */
    private function collectInvoicePayments(array $ids, array &$raw): void
    {
        $rows = DB::table('invoice_payments')
            ->whereIn('account_id', $ids)
            ->get(['account_id', 'id', 'payment_date', 'amount']);

        foreach ($rows as $row) {
            $raw[$row->account_id][] = $this->regular($row->payment_date, self::TYPE_INVOICE_PAYMENT, $row->id, -(float) $row->amount);
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, list<array<string, mixed>>>  $raw
     */
    private function collectRentPayments(array $ids, array &$raw): void
    {
        $rows = DB::table('account_rent_payment')
            ->join('rent_payments', 'rent_payments.id', '=', 'account_rent_payment.rent_payment_id')
            ->whereIn('account_rent_payment.account_id', $ids)
            ->whereNotNull('rent_payments.booking_date')
            ->get(['account_rent_payment.account_id', 'rent_payments.id', 'rent_payments.booking_date', 'account_rent_payment.amount']);

        foreach ($rows as $row) {
            $raw[$row->account_id][] = $this->regular($row->booking_date, self::TYPE_RENT, $row->id, (float) $row->amount);
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, list<array<string, mixed>>>  $raw
     */
    private function collectSettlementClaims(array $ids, array &$raw): void
    {
        $this->collectBookedRows('settlement_claims', self::TYPE_SETTLEMENT_CLAIM, $ids, $raw);
    }

    /**
     * Gebuchte Zeilen einer Tabelle mit account_id, booking_date und amount (Forderungen,
     * Sondervorauszahlungen): zählen am Buchungsdatum mit ihrem Betrag.
     *
     * @param  list<int>  $ids
     * @param  array<int, list<array<string, mixed>>>  $raw
     */
    private function collectBookedRows(string $table, string $type, array $ids, array &$raw): void
    {
        $rows = DB::table($table)
            ->whereIn('account_id', $ids)
            ->whereNotNull('booking_date')
            ->get(['account_id', 'id', 'booking_date', 'amount']);

        foreach ($rows as $row) {
            $raw[$row->account_id][] = $this->regular($row->booking_date, $type, $row->id, (float) $row->amount);
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, list<array<string, mixed>>>  $raw
     */
    private function collectTransfers(array $ids, array &$raw): void
    {
        $rows = DB::table('account_transfers')
            ->where(fn ($q) => $q->whereIn('from_account_id', $ids)->orWhereIn('to_account_id', $ids))
            ->get(['id', 'from_account_id', 'to_account_id', 'transfer_date', 'amount']);

        foreach ($rows as $row) {
            if (array_key_exists($row->from_account_id, $raw)) {
                $raw[$row->from_account_id][] = $this->regular($row->transfer_date, self::TYPE_TRANSFER_OUT, $row->id, -(float) $row->amount);
            }
            if (array_key_exists($row->to_account_id, $raw)) {
                $raw[$row->to_account_id][] = $this->regular($row->transfer_date, self::TYPE_TRANSFER_IN, $row->id, (float) $row->amount);
            }
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, list<array<string, mixed>>>  $raw
     */
    private function collectBalanceBookings(array $ids, array &$raw): void
    {
        $rows = DB::table('account_balance_bookings')
            ->whereIn('account_id', $ids)
            ->get(['id', 'account_id', 'booking_date', 'position', 'balance']);

        foreach ($rows as $row) {
            $raw[$row->account_id][] = [
                'date' => substr((string) $row->booking_date, 0, self::DATE_LENGTH),
                'order' => $row->position === AccountBalanceBooking::POSITION_START ? self::ORDER_DAY_START : self::ORDER_DAY_END,
                'type' => self::TYPE_BALANCE,
                'id' => $row->id,
                'target' => (float) $row->balance,
                'position' => $row->position,
            ];
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, list<array<string, mixed>>>  $raw
     */
    private function collectLoanRepayments(array $ids, array &$raw): void
    {
        foreach ($this->loanRepayments->forAccounts($ids) as $repayment) {
            $raw[$repayment['account_id']][] = $this->regular($repayment['payment_date'], self::TYPE_LOAN_REPAYMENT, $repayment['payment_id'], $repayment['amount']);
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array<int, list<array<string, mixed>>>  $raw
     */
    private function collectExternalRepayments(array $ids, array &$raw): void
    {
        $rows = DB::table('account_external_repayments')
            ->whereIn('account_id', $ids)
            ->get(['id', 'account_id', 'repayment_date', 'amount']);

        foreach ($rows as $row) {
            $raw[$row->account_id][] = $this->regular($row->repayment_date, self::TYPE_EXTERNAL_REPAYMENT, $row->id, (float) $row->amount);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function regular(string $date, string $type, int $id, float $amount): array
    {
        return [
            'date' => substr($date, 0, self::DATE_LENGTH),
            'order' => self::ORDER_REGULAR,
            'type' => $type,
            'id' => $id,
            'amount' => $amount,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function sorted(array $entries): array
    {
        usort($entries, fn (array $a, array $b) => [$a['date'], $a['order'], self::TYPE_RANK[$a['type']] ?? 0, $a['id']]
            <=> [$b['date'], $b['order'], self::TYPE_RANK[$b['type']] ?? 0, $b['id']]);

        return $entries;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function run(array $entries, float $balance): array
    {
        foreach ($entries as &$entry) {
            if (in_array($entry['type'], self::BALANCE_TYPES, true)) {
                $entry['amount'] = round($entry['target'] - $balance, MONEY_DECIMALS);
                $balance = $entry['target'];
            } else {
                $balance = round($balance + $entry['amount'], MONEY_DECIMALS);
            }
            unset($entry['order']);
            $entry['balance'] = $balance;
        }
        unset($entry);

        return $entries;
    }
}
