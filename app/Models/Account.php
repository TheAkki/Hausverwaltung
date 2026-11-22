<?php

namespace App\Models;

use App\Models\Pivots\AccountCost;
use App\Models\Pivots\AccountRentPayment;
use App\Observers\AccountObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Konto (ledger account) belonging to a ManagementGroup, only relevant when that
 * Verwaltungsgruppe has the Kontensystem enabled. Startsaldo (initial_balance) and
 * Startdatum (start_date) form its Initialbuchung: before it the balance is 0,00 €,
 * and nothing may be booked earlier (AccountBookingRules). Can be marked as the
 * group's default account and receives Cost (Ausgabe) and RentPayment allocations,
 * inter-account transfers and Saldenbuchungen.
 */
#[ObservedBy(AccountObserver::class)]
#[Fillable(['management_group_id', 'name', 'description', 'initial_balance', 'start_date', 'is_default'])]
class Account extends Model
{
    use HasFactory;

    public const FIELD_START_DATE = 'start_date';

    protected function casts(): array
    {
        return [
            'initial_balance' => 'decimal:2',
            'start_date' => 'date',
            'is_default' => 'boolean',
        ];
    }

    /**
     * @return HasMany<AccountBalanceBooking, $this>
     */
    public function balanceBookings(): HasMany
    {
        return $this->hasMany(AccountBalanceBooking::class);
    }

    /**
     * @return BelongsTo<ManagementGroup, $this>
     */
    public function managementGroup(): BelongsTo
    {
        return $this->belongsTo(ManagementGroup::class);
    }

    /**
     * @return BelongsToMany<Cost, $this>
     */
    public function costs(): BelongsToMany
    {
        return $this->belongsToMany(Cost::class, 'account_cost')->using(AccountCost::class)->withPivot('amount')->withTimestamps();
    }

    /**
     * @return BelongsToMany<RentPayment, $this>
     */
    public function rentPayments(): BelongsToMany
    {
        return $this->belongsToMany(RentPayment::class, 'account_rent_payment')->using(AccountRentPayment::class)->withPivot('amount')->withTimestamps();
    }

    /**
     * @return HasMany<AccountTransfer, $this>
     */
    public function transfersOut(): HasMany
    {
        return $this->hasMany(AccountTransfer::class, 'from_account_id');
    }

    /**
     * @return HasMany<AccountTransfer, $this>
     */
    public function transfersIn(): HasMany
    {
        return $this->hasMany(AccountTransfer::class, 'to_account_id');
    }
}
