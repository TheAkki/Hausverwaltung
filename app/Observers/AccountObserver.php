<?php

namespace App\Observers;

use App\Models\Account;
use App\Services\Accounts\AccountBookingRules;
use App\Services\Accounts\LoanAccounts;

/**
 * Das Startdatum (die Initialbuchung) eines Kontos darf nicht nach einer vorhandenen
 * Buchung liegen (Konzept.md "##### Initialbuchung"). Ein Kredit mit Verweisen behält
 * seine Art (LoanAccounts).
 */
class AccountObserver
{
    public function saving(Account $account): void
    {
        if ($account->isDirty(Account::FIELD_START_DATE)) {
            AccountBookingRules::assertStartBeforeBookings($account);
        }

        LoanAccounts::assertTypeChangeAllowed($account);
    }
}
