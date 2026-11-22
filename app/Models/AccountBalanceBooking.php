<?php

namespace App\Models;

use App\Observers\AccountBalanceBookingObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Saldenbuchung (Konzept.md "##### Saldenbuchung"): legt fest, welchen Stand ein Konto
 * zu Beginn (erste Buchung des Tages) oder am Ende (letzte Buchung des Tages) eines
 * Tages hat. Die Buchungshöhe ergibt sich daraus dynamisch (siehe AccountLedger). Die
 * Initialbuchung eines Kontos ist dessen Startsaldo am Startdatum (Account).
 */
#[ObservedBy(AccountBalanceBookingObserver::class)]
#[Fillable(['account_id', 'booking_date', 'position', 'balance', 'comment'])]
class AccountBalanceBooking extends Model
{
    use HasFactory;

    /** Erste Buchung des Tages. */
    public const POSITION_START = 'start';

    /** Letzte Buchung des Tages. */
    public const POSITION_END = 'end';

    public const POSITIONS = [self::POSITION_START, self::POSITION_END];

    protected function casts(): array
    {
        return [
            'booking_date' => 'date',
            'balance' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public static function positionLabel(string $position): string
    {
        return $position === self::POSITION_START ? __('Tagesanfang') : __('Tagesende');
    }
}
