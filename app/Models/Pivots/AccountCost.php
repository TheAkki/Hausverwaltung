<?php

namespace App\Models\Pivots;

use App\Models\Cost;
use App\Services\Accounts\AccountBookingRules;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * Konto einer Kostenzeile (Kontensystem). Das Konto gehört zur Verwaltungsgruppe der
 * Zuordnung der Kostenzeile (siehe ReferenceIntegrity); eine gebuchte Kostenzeile liegt
 * nicht vor dem Startdatum des Kontos (AccountBookingRules).
 */
class AccountCost extends Pivot
{
    protected $table = 'account_cost';

    public $incrementing = true;

    protected static function booted(): void
    {
        static::saving(function (self $pivot): void {
            $cost = Cost::find($pivot->cost_id);

            AccountBookingRules::assertNotBeforeStartOf($pivot->account_id, $cost?->booking_date, AccountBookingRules::FIELD_BOOKING_DATE);

            if (! GroupOwnership::isSuspended()) {
                ReferenceIntegrity::assertAccountBelongsTo($pivot->account_id, $cost?->managementGroup());
            }
        });
    }
}
