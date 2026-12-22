<?php

namespace App\Models;

use App\Observers\AccountExternalRepaymentObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Externe Sondertilgung (Konzept.md "### Kontosystem"): Ein Betrag mindert die Restschuld
 * eines Kreditkontos, ohne dass ein anderes Konto der Verwaltungsgruppe belastet wird –
 * z. B. ein Tilgungszuschuss des Darlehensgebers. Der Betrag ist positiv; die
 * Sondertilgung liegt nicht vor dem Startdatum des Kontos.
 *
 * @property int $id
 * @property int $account_id
 * @property Carbon $repayment_date
 * @property string $amount
 * @property string|null $comment
 * @property string|null $file_path
 * @property string|null $file_original_name
 */
#[ObservedBy(AccountExternalRepaymentObserver::class)]
#[Fillable(['account_id', 'repayment_date', 'amount', 'comment', 'file_path', 'file_original_name'])]
class AccountExternalRepayment extends Model
{
    public const FIELD_REPAYMENT_DATE = 'repayment_date';

    public const FIELD_AMOUNT = 'amount';

    protected function casts(): array
    {
        return [
            self::FIELD_REPAYMENT_DATE => 'date',
            self::FIELD_AMOUNT => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
