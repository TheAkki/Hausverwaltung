<?php

// KI-generiert

namespace Tests\Feature\Accounts;

use App\Exceptions\AccountBookingException;
use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountTransfer;
use App\Models\InvoicePayment;
use App\Services\Accounts\AccountBookingRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Konzept.md "##### Initialbuchung": "Es darf keine Buchungen vor der Initialbuchung
 * geben." – für Ausgaben, Mietzahlungen, Umbuchungen und Saldenbuchungen; dazu die
 * Regeln für Saldenbuchungen und das Startdatum.
 */
class AccountBookingRulesTest extends TestCase
{
    use AccountFixtures, RefreshDatabase;

    private const BEFORE_START = '2025-12-31';

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeKontosystem();
    }

    private function assertRejected(string $field, callable $action): void
    {
        try {
            $action();
            $this->fail('Die Buchung hätte abgelehnt werden müssen.');
        } catch (AccountBookingException $exception) {
            $this->assertSame($field, $exception->field);
        }
    }

    // KI-generiert: Zahlungen statt gebuchter Kostenzeilen (Konzept.md "#### Zahlungen").
    public function test_a_payment_before_the_start_date_cannot_be_assigned(): void
    {
        $account = $this->makeAccount('Giro');

        $this->assertRejected(InvoicePayment::FIELD_PAYMENT_DATE, fn () => $this->bookedCost($account, 10.0, self::BEFORE_START));
        $this->assertSame(0, $account->invoicePayments()->count());
    }

    public function test_a_payment_on_the_start_date_is_allowed_and_an_unpaid_invoice_has_none(): void
    {
        $account = $this->makeAccount('Giro');

        $this->bookedCost($account, 10.0, self::START);
        $this->bookedCost($account, 20.0, null);

        $this->assertSame(1, $account->invoicePayments()->count());
    }

    public function test_moving_a_payment_before_the_start_is_rejected(): void
    {
        $payment = $this->bookedCost($this->makeAccount('Giro'), 10.0, self::START);

        $this->assertRejected(InvoicePayment::FIELD_PAYMENT_DATE, fn () => $payment->update(['payment_date' => self::BEFORE_START]));
        $this->assertSame(self::START, $payment->fresh()->payment_date->toDateString());
    }

    public function test_rent_booked_before_the_start_is_rejected_when_assigned_or_booked(): void
    {
        $account = $this->makeAccount('Giro');

        $this->assertRejected(AccountBookingRules::FIELD_BOOKING_DATE, fn () => $this->bookedRent($account, 500.0, self::BEFORE_START));

        $payment = $this->bookedRent($account, 500.0, null, '2026-03-01');
        $this->assertRejected(AccountBookingRules::FIELD_BOOKING_DATE, fn () => $payment->update(['booking_date' => self::BEFORE_START]));
        $payment->update(['booking_date' => '2026-03-02']);
        $this->assertSame('2026-03-02', $payment->fresh()->booking_date->toDateString());
    }

    public function test_a_transfer_before_the_start_of_either_account_is_rejected(): void
    {
        $giro = $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage', start: '2026-06-01');
        $transfer = fn (string $date) => AccountTransfer::create([
            'from_account_id' => $giro->id, 'to_account_id' => $reserve->id, 'amount' => 5, 'transfer_date' => $date,
        ]);

        $this->assertRejected(AccountBookingRules::FIELD_TRANSFER_DATE, fn () => $transfer('2026-05-31'));
        $created = $transfer('2026-06-01');
        $this->assertRejected(AccountBookingRules::FIELD_TRANSFER_DATE, fn () => $created->update(['transfer_date' => '2026-02-01']));
        $created->fresh()->update(['comment' => 'nur Kommentar']);
        $this->assertSame(1, AccountTransfer::count());
    }

    public function test_the_start_date_cannot_move_after_an_existing_booking(): void
    {
        $account = $this->makeAccount('Giro');
        $this->bookedCost($account, 10.0, '2026-03-01');

        $this->assertRejected(Account::FIELD_START_DATE, fn () => $account->update(['start_date' => '2026-03-02']));
        $account->update(['start_date' => '2026-03-01']);
        $account->update(['start_date' => '2025-01-01']);
        $this->assertSame('2025-01-01', $account->fresh()->start_date->toDateString());
    }

    public function test_the_earliest_booking_date_spans_all_kinds_of_bookings(): void
    {
        $giro = $this->makeAccount('Giro');
        $reserve = $this->makeAccount('Rücklage');
        $this->assertNull(AccountBookingRules::earliestBookingDate($giro->id));

        $this->bookedCost($giro, 1.0, '2026-04-01');
        $this->bookedRent($giro, 1.0, '2026-03-01');
        $giro->balanceBookings()->create(['booking_date' => '2026-02-15', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 0]);
        AccountTransfer::create(['from_account_id' => $reserve->id, 'to_account_id' => $giro->id, 'amount' => 1, 'transfer_date' => '2026-02-01']);

        $this->assertSame('2026-02-01', AccountBookingRules::earliestBookingDate($giro->id));
    }

    public function test_balance_bookings_respect_the_start_date_and_the_initial_booking(): void
    {
        $account = $this->makeAccount('Giro');
        $create = fn (string $date, string $position) => $account->balanceBookings()->create([
            'booking_date' => $date, 'position' => $position, 'balance' => 1,
        ]);

        $this->assertRejected(AccountBookingRules::FIELD_BOOKING_DATE, fn () => $create(self::BEFORE_START, AccountBalanceBooking::POSITION_END));
        $this->assertRejected(AccountBookingRules::FIELD_POSITION, fn () => $create(self::START, AccountBalanceBooking::POSITION_START));
        $create(self::START, AccountBalanceBooking::POSITION_END);
        $this->assertSame(1, $account->balanceBookings()->count());
    }

    public function test_only_one_balance_booking_per_account_day_and_position(): void
    {
        $account = $this->makeAccount('Giro');
        $other = $this->makeAccount('Rücklage');
        $values = ['booking_date' => '2026-03-31', 'position' => AccountBalanceBooking::POSITION_END, 'balance' => 1];
        $booking = $account->balanceBookings()->create($values);

        $this->assertRejected(AccountBookingRules::FIELD_BOOKING_DATE, fn () => $account->balanceBookings()->create($values));
        $other->balanceBookings()->create($values);
        $account->balanceBookings()->create([...$values, 'position' => AccountBalanceBooking::POSITION_START]);
        $booking->update(['balance' => 2]);

        $this->assertSame(3, AccountBalanceBooking::count());
    }

    public function test_an_account_without_start_date_accepts_any_booking(): void
    {
        $account = $this->makeAccount('Alt', start: null);

        $this->bookedCost($account, 1.0, '1999-01-01');
        $account->balanceBookings()->create(['booking_date' => '1999-01-01', 'position' => AccountBalanceBooking::POSITION_START, 'balance' => 0]);

        $this->assertSame(1, $account->invoicePayments()->count());
        $this->assertSame(1, $account->balanceBookings()->count());
    }

    public function test_an_unknown_account_id_is_ignored_by_the_id_check(): void
    {
        AccountBookingRules::assertNotBeforeStartOf(PHP_INT_MAX, self::BEFORE_START, AccountBookingRules::FIELD_BOOKING_DATE);
        AccountBookingRules::assertNotBeforeStartOf(null, self::BEFORE_START, AccountBookingRules::FIELD_BOOKING_DATE);

        $this->assertSame(0, Account::count());
    }
}
