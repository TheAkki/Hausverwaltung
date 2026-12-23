<?php

namespace App\Services\Accounts;

use App\Exceptions\AccountBookingException;
use App\Models\Account;
use App\Models\AccountBalanceBooking;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Regeln des Kontensystems (Konzept.md "#### Buchungen"), geprüft in den Observern, damit
 * Weboberfläche, API, Seeder und Backup-Import dieselben Regeln haben:
 *
 * - Vor der Initialbuchung (dem Startdatum des Kontos) darf nichts gebucht werden –
 *   weder Ausgaben, Mietzahlungen, Forderungen und Umbuchungen noch Saldenbuchungen.
 * - Zu Beginn des Startdatums gilt die Initialbuchung; dort ist keine zweite
 *   Saldenbuchung möglich.
 * - Je Konto, Tag und Zeitpunkt (Tagesanfang/-ende) gibt es höchstens eine Saldenbuchung.
 */
final class AccountBookingRules
{
    public const FIELD_BOOKING_DATE = 'booking_date';

    public const FIELD_TRANSFER_DATE = 'transfer_date';

    public const FIELD_POSITION = 'position';

    public const DATE_FORMAT = 'd.m.Y';

    /**
     * @throws AccountBookingException wenn $date vor dem Startdatum des Kontos liegt
     */
    public static function assertNotBeforeStart(Account $account, CarbonInterface|string|null $date, string $field): void
    {
        if ($date === null || $account->start_date === null) {
            return;
        }

        $day = Carbon::parse($date)->startOfDay();

        if ($day->lt($account->start_date->copy()->startOfDay())) {
            throw new AccountBookingException($field, __('Am :date kann auf dem Konto „:account“ nicht gebucht werden: Es beginnt am :start.', [
                'date' => $day->format(self::DATE_FORMAT),
                'account' => $account->name,
                'start' => $account->start_date->format(self::DATE_FORMAT),
            ]));
        }
    }

    /**
     * Wie assertNotBeforeStart() für ein Konto, das nur als Id vorliegt (Pivot-Zeilen).
     */
    public static function assertNotBeforeStartOf(int|string|null $accountId, CarbonInterface|string|null $date, string $field): void
    {
        if ($accountId === null || $date === null) {
            return;
        }

        $account = Account::find($accountId);

        if ($account !== null) {
            self::assertNotBeforeStart($account, $date, $field);
        }
    }

    /**
     * Ein neues oder geändertes Startdatum darf nicht nach einer vorhandenen Buchung liegen.
     *
     * @throws AccountBookingException
     */
    public static function assertStartBeforeBookings(Account $account): void
    {
        if (! $account->exists || $account->start_date === null) {
            return;
        }

        $earliest = self::earliestBookingDate($account->id);

        if ($earliest !== null && Carbon::parse($earliest)->lt($account->start_date->copy()->startOfDay())) {
            throw new AccountBookingException(Account::FIELD_START_DATE, __('Auf dem Konto „:account“ ist schon am :date gebucht; das Startdatum darf nicht danach liegen.', [
                'account' => $account->name,
                'date' => Carbon::parse($earliest)->format(self::DATE_FORMAT),
            ]));
        }
    }

    /**
     * @throws AccountBookingException
     */
    public static function assertBalanceBookingAllowed(AccountBalanceBooking $booking): void
    {
        $account = $booking->account;

        self::assertNotBeforeStart($account, $booking->booking_date, self::FIELD_BOOKING_DATE);

        if ($account->start_date !== null
            && $booking->position === AccountBalanceBooking::POSITION_START
            && $booking->booking_date->isSameDay($account->start_date)) {
            throw new AccountBookingException(self::FIELD_POSITION, __('Zu Beginn des Startdatums gilt die Initialbuchung des Kontos; ändere dafür den Startsaldo.'));
        }

        $taken = AccountBalanceBooking::where('account_id', $account->id)
            ->whereDate('booking_date', $booking->booking_date)
            ->where('position', $booking->position)
            ->whereKeyNot($booking->getKey())
            ->exists();

        if ($taken) {
            throw new AccountBookingException(self::FIELD_BOOKING_DATE, __('Für dieses Konto gibt es zu diesem Zeitpunkt schon eine Saldenbuchung.'));
        }
    }

    /**
     * Frühester Tag (Y-m-d), an dem auf dem Konto gebucht ist: Zahlungsdatum einer Rechnung
     * oder Mietzahlung, Datum einer Umbuchung oder Saldenbuchung, Buchungsdatum einer
     * Forderung oder Sondervorauszahlung, Zahlungsdatum einer Rechnung mit diesem Darlehenskonto, Datum einer
     * externen Sondertilgung.
     */
    public static function earliestBookingDate(int $accountId): ?string
    {
        $dates = array_filter([
            DB::table('invoice_payments')->where('account_id', $accountId)->min('payment_date'),
            DB::table('account_rent_payment')->join('rent_payments', 'rent_payments.id', '=', 'account_rent_payment.rent_payment_id')
                ->where('account_rent_payment.account_id', $accountId)->min('rent_payments.booking_date'),
            DB::table('account_transfers')
                ->where(fn ($q) => $q->where('from_account_id', $accountId)->orWhere('to_account_id', $accountId))
                ->min('transfer_date'),
            DB::table('account_balance_bookings')->where('account_id', $accountId)->min('booking_date'),
            DB::table('settlement_claims')->where('account_id', $accountId)->min('booking_date'),
            DB::table('special_advance_payments')->where('account_id', $accountId)->min('booking_date'),
            DB::table('invoice_payments')->join('invoices', 'invoices.id', '=', 'invoice_payments.invoice_id')
                ->where('invoices.loan_account_id', $accountId)->min('invoice_payments.payment_date'),
            DB::table('account_external_repayments')->where('account_id', $accountId)->min('repayment_date'),
        ]);

        return $dates === [] ? null : substr((string) min($dates), 0, 10);
    }
}
