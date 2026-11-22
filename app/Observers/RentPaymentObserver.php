<?php

namespace App\Observers;

use App\Models\RentPayment;
use App\Services\Accounts\AccountBookingRules;

/**
 * Eine Mietzahlung wird nicht vor dem Startdatum eines ihrer Konten gebucht. Geprüft wird
 * nur, wenn sich das Buchungsdatum einer vorhandenen Zahlung ändert (neue Zahlungen
 * haben noch keine Konten; deren Zuordnung prüft AccountRentPayment).
 */
class RentPaymentObserver
{
    public function saving(RentPayment $payment): void
    {
        if (! $payment->exists || $payment->booking_date === null || ! $payment->isDirty('booking_date')) {
            return;
        }

        foreach ($payment->accounts as $account) {
            AccountBookingRules::assertNotBeforeStart($account, $payment->booking_date, AccountBookingRules::FIELD_BOOKING_DATE);
        }
    }
}
