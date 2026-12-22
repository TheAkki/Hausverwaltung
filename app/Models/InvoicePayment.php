<?php

namespace App\Models;

use App\Services\Accounts\AccountBookingRules;
use App\Services\Accounts\LoanAccounts;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;
use App\Services\InvoiceSeries\CostableManagementGroup;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Zahlung einer Rechnung (Konzept.md "#### Zahlungen"): wann (payment_date), wie viel
 * (amount) und – mit aktivem Kontensystem – von welchem Konto Geld geflossen ist, für
 * welchen Termin (period_date). Eine Zahlung hat keine Kategorie; die Zuordnung steht
 * in den Kostenzeilen des Termins.
 *
 * Ein Konto gehört zur Verwaltungsgruppe der Rechnung und die Zahlung liegt nicht vor
 * seinem Startdatum. Hat die Rechnung ein Darlehenskonto, geht die Zahlung nicht von ihm
 * ab und liegt nicht vor seinem Startdatum (LoanAccounts).
 *
 * @property int $id
 * @property int $invoice_id
 * @property Carbon $period_date
 * @property Carbon $payment_date
 * @property string $amount
 * @property int|null $account_id
 */
#[Fillable(['invoice_id', 'period_date', 'payment_date', 'amount', 'account_id'])]
class InvoicePayment extends Model
{
    public const FIELD_PAYMENT_DATE = 'payment_date';

    public const FIELD_ACCOUNT = 'account_id';

    protected function casts(): array
    {
        return [
            'period_date' => 'date',
            'payment_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $payment): void {
            if ($payment->isDirty(['invoice_id', self::FIELD_ACCOUNT, self::FIELD_PAYMENT_DATE])) {
                LoanAccounts::assertPaymentAllowed($payment);
            }

            if ($payment->account_id === null) {
                return;
            }

            AccountBookingRules::assertNotBeforeStartOf($payment->account_id, $payment->payment_date, self::FIELD_PAYMENT_DATE);

            if (! GroupOwnership::isSuspended()) {
                $costable = $payment->invoice?->costable;
                ReferenceIntegrity::assertAccountBelongsTo($payment->account_id, $costable === null ? null : CostableManagementGroup::of($costable), self::FIELD_ACCOUNT);
            }
        });
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
