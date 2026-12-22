<?php

namespace App\Observers;

use App\Models\AccountExternalRepayment;
use App\Services\Accounts\LoanAccounts;

/**
 * Eine externe Sondertilgung gibt es nur auf einem Kredit, mit positivem Betrag und nicht
 * vor dem Startdatum des Kontos (LoanAccounts).
 */
class AccountExternalRepaymentObserver
{
    public function saving(AccountExternalRepayment $repayment): void
    {
        LoanAccounts::assertExternalRepaymentAllowed($repayment);
    }
}
