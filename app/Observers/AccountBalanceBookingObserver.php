<?php

namespace App\Observers;

use App\Models\AccountBalanceBooking;
use App\Services\Accounts\AccountBookingRules;

/**
 * Prüft eine Saldenbuchung gegen Startdatum und andere Saldenbuchungen des Kontos.
 */
class AccountBalanceBookingObserver
{
    public function saving(AccountBalanceBooking $booking): void
    {
        AccountBookingRules::assertBalanceBookingAllowed($booking);
    }
}
