<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountTransfer;
use App\Services\Accounts\AccountLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Kontoverlauf (Konzept.md "#### Buchungen"): Initialbuchung, Ausgaben und Mietzahlungen
 * am Buchungsdatum, Umbuchungen und dynamische Saldenbuchungen in der richtigen
 * Reihenfolge eines Tages.
 */
class AccountLedgerTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeKontosystem();
    }

    /**
     * @return array{base: float, entries: list<array<string, mixed>>}
     */
    private function ledgerOf(Account $account): array
    {
        return (new AccountLedger)->forAccounts(collect([$account->fresh()]))[$account->id];
    }

    /**
     * @param  array{base: float, entries: list<array<string, mixed>>}  $ledger
     * @return list<array{0: string, 1: string, 2: float, 3: float}>
     */
    private function rows(array $ledger): array
    {
        return array_map(fn (array $e) => [$e['date'], $e['type'], $e['amount'], $e['balance']], $ledger['entries']);
    }

    public function test_the_initial_booking_sets_the_balance_from_zero_at_the_start_date(): void
    {
        $account = $this->makeAccount('Giro', 1000.0, '2026-02-01');

        $ledger = $this->ledgerOf($account);

        $this->assertSame(0.0, $ledger['base']);
        $this->assertSame([['2026-02-01', AccountLedger::TYPE_INITIAL, 1000.0, 1000.0]], $this->rows($ledger));
        $this->assertSame(0.0, AccountLedger::balanceBefore($ledger, '2026-02-01'));
        $this->assertSame(1000.0, AccountLedger::balanceBefore($ledger, '2026-02-02'));
    }

    public function test_an_account_without_start_date_starts_with_its_initial_balance(): void
    {
        $account = $this->makeAccount('Alt', 250.0, null);

        $ledger = $this->ledgerOf($account);

        $this->assertSame(250.0, $ledger['base']);
        $this->assertSame([], $ledger['entries']);
        $this->assertSame(250.0, AccountLedger::balanceBefore($ledger, '2020-01-01'));
    }

    // KI-generiert: Ausgaben zählen als Zahlungen am Zahlungsdatum.
    public function test_payments_and_rent_count_on_their_date_and_unpaid_ones_not_at_all(): void
    {
        $account = $this->makeAccount('Giro', 100.0);
        $payment = $this->bookedCost($account, 30.0, '2026-03-10');
        $this->bookedCost($account, 999.0, null);
        $rent = $this->bookedRent($account, 500.0, '2026-02-03');

        $ledger = $this->ledgerOf($account);

        $this->assertSame([
            [self::START, AccountLedger::TYPE_INITIAL, 100.0, 100.0],
            ['2026-02-03', AccountLedger::TYPE_RENT, 500.0, 600.0],
            ['2026-03-10', AccountLedger::TYPE_INVOICE_PAYMENT, -30.0, 570.0],
        ], $this->rows($ledger));
        $this->assertSame([$rent->id, $payment->id], [$ledger['entries'][1]['id'], $ledger['entries'][2]['id']]);
    }

    public function test_a_transfer_debits_the_source_and_credits_the_target(): void
    {
        $giro = $this->makeAccount('Giro', 1000.0);
        $reserve = $this->makeAccount('Rücklage');
        AccountTransfer::create([
            'from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 300, 'transfer_date' => '2026-05-10',
        ]);

        $ledgers = (new AccountLedger)->forAccounts(collect([$giro->fresh(), $reserve->fresh()]));

        $this->assertSame([self::START, AccountLedger::TYPE_INITIAL, 1000.0, 1000.0], $this->rows($ledgers[$giro->id])[0]);
        $this->assertSame(['2026-05-10', AccountLedger::TYPE_TRANSFER_OUT, -300.0, 700.0], $this->rows($ledgers[$giro->id])[1]);
        $this->assertSame(['2026-05-10', AccountLedger::TYPE_TRANSFER_IN, 300.0, 300.0], $this->rows($ledgers[$reserve->id])[1]);
    }

    public function test_a_transfer_only_lists_the_requested_side(): void
    {
        $giro = $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        AccountTransfer::create([
            'from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 10, 'transfer_date' => '2026-05-10',
        ]);

        $ledgers = (new AccountLedger)->forAccounts(collect([$reserve->fresh()]));

        $this->assertSame([$reserve->id], array_keys($ledgers));
        $this->assertSame(AccountLedger::TYPE_TRANSFER_IN, $ledgers[$reserve->id]['entries'][1]['type']);
    }

    public function test_balance_bookings_set_the_balance_at_the_start_or_end_of_their_day(): void
    {
        $account = $this->makeAccount('Giro', 100.0);
        $this->bookedCost($account, 40.0, '2026-04-01');
        $account->balanceBookings()->create(['booking_date' => '2026-04-01', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 50]);
        $account->balanceBookings()->create(['booking_date' => '2026-04-01', 'position' => AccountBalanceBooking::POSITION_START, 'balance' => 120]);

        $this->assertSame([
            [self::START, AccountLedger::TYPE_INITIAL, 100.0, 100.0],
            ['2026-04-01', AccountLedger::TYPE_BALANCE, 20.0, 120.0],
            ['2026-04-01', AccountLedger::TYPE_INVOICE_PAYMENT, -40.0, 80.0],
            ['2026-04-01', AccountLedger::TYPE_BALANCE, -30.0, 50.0],
        ], $this->rows($this->ledgerOf($account)));
    }

    public function test_the_amount_of_a_balance_booking_follows_earlier_changes(): void
    {
        $account = $this->makeAccount('Giro', 100.0);
        $account->balanceBookings()->create(['booking_date' => '2026-06-30', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 100]);
        $this->assertSame(0.0, $this->ledgerOf($account)['entries'][1]['amount']);

        $this->bookedCost($account, 25.0, '2026-06-01');

        $entries = $this->ledgerOf($account)['entries'];
        $this->assertSame(25.0, end($entries)['amount']);
        $this->assertSame(100.0, end($entries)['balance']);
    }

    public function test_between_includes_both_ends_and_balance_before_excludes_the_day(): void
    {
        $account = $this->makeAccount('Giro');
        $this->bookedCost($account, 1.0, '2026-03-01');
        $this->bookedCost($account, 2.0, '2026-03-31');
        $this->bookedCost($account, 4.0, '2026-04-01');
        $ledger = $this->ledgerOf($account);

        $this->assertSame([-1.0, -2.0], array_column(AccountLedger::between($ledger, '2026-03-01', '2026-03-31'), 'amount'));
        $this->assertSame(0.0, AccountLedger::balanceBefore($ledger, '2026-03-01'));
        $this->assertSame(-3.0, AccountLedger::balanceBefore($ledger, '2026-04-01'));
    }

    public function test_no_accounts_give_an_empty_ledger(): void
    {
        $this->assertSame([], (new AccountLedger)->forAccounts(collect()));
    }
}
