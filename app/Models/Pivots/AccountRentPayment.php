<?php

namespace App\Models\Pivots;

use App\Models\RentPayment;
use App\Services\Accounts\AccountBookingRules;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Konto einer Mietzahlung (Kontensystem). Das Konto gehört zur Verwaltungsgruppe des
 * Mietvertrags (siehe ReferenceIntegrity); eine gebuchte Zahlung liegt nicht vor dem
 * Startdatum des Kontos (AccountBookingRules).
 */
class AccountRentPayment extends Pivot
{
    protected $table = 'account_rent_payment';

    public $incrementing = true;

    protected static function booted(): void
    {
        static::saving(function (self $pivot): void {
            $payment = RentPayment::with('leaseInterval.lease.rentalUnit.managementUnit.managementGroup')->find($pivot->rent_payment_id);

            AccountBookingRules::assertNotBeforeStartOf($pivot->account_id, $payment?->booking_date, AccountBookingRules::FIELD_BOOKING_DATE);

            if (! GroupOwnership::isSuspended()) {
                ReferenceIntegrity::assertAccountBelongsTo($pivot->account_id, $payment?->leaseInterval->lease->rentalUnit->managementUnit->managementGroup);
            }
        });
    }
}
