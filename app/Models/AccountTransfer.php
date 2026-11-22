<?php

namespace App\Models;

use App\Observers\AccountTransferObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A booking-neutral transfer of money between two Konten of the same ManagementGroup.
 * Does not affect the P&L, only the balance of the two involved accounts. The amount
 * is always positive (Konzept.md "##### Umbuchung").
 */
#[ObservedBy(AccountTransferObserver::class)]
#[Fillable(['from_account_id', 'to_account_id', 'amount', 'transfer_date', 'comment', 'file_path', 'file_original_name'])]
class AccountTransfer extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'transfer_date' => 'date',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function fromAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'from_account_id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function toAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'to_account_id');
    }
}
