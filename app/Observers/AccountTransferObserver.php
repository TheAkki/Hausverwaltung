<?php

namespace App\Observers;

use App\Models\AccountTransfer;
use App\Services\Accounts\AccountBookingRules;

/**
 * Eine Umbuchung liegt nicht vor dem Startdatum eines ihrer beiden Konten.
 */
class AccountTransferObserver
{
    public function saving(AccountTransfer $transfer): void
    {
        if (! $transfer->isDirty(['from_account_id', 'to_account_id', 'transfer_date'])) {
            return;
        }

        foreach ([$transfer->from_account_id, $transfer->to_account_id] as $accountId) {
            AccountBookingRules::assertNotBeforeStartOf($accountId, $transfer->transfer_date, AccountBookingRules::FIELD_TRANSFER_DATE);
        }
    }
}
