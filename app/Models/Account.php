<?php

namespace App\Models;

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
 * group's default account and receives InvoicePayment (Ausgabe) and RentPayment allocations,
 * inter-account transfers and Saldenbuchungen.
 *
 * Its Kontoart (type) is Bankkonto, Kredit or Einlage (Konzept.md "### Kontosystem"). A
 * Kredit is credited with the Tilgungsanteil of the payments of invoices that name it as
 * their Darlehenskonto and with external Sondertilgungen (AccountExternalRepayment).
 */
#[ObservedBy(AccountObserver::class)]
#[Fillable(['management_group_id', 'name', 'type', 'description', 'initial_balance', 'start_date', 'is_default'])]
class Account extends Model
{
    use HasFactory;

    public const FIELD_START_DATE = 'start_date';

    /** Kontoart (Formular- und API-Feld, Spalte). */
    public const FIELD_TYPE = 'type';

    public const TYPE_BANK = 'bank';

    public const TYPE_LOAN = 'loan';

    public const TYPE_CONTRIBUTION = 'contribution';

    /** Kontoarten in der Reihenfolge, in der Übersichten sie gruppieren. */
    public const TYPES = [self::TYPE_BANK, self::TYPE_LOAN, self::TYPE_CONTRIBUTION];

    /**
     * Bezeichnung einer Kontoart (übersetzt).
     */
    public static function typeLabel(string $type): string
    {
        return match ($type) {
            self::TYPE_LOAN => __('Kredit'),
            self::TYPE_CONTRIBUTION => __('Einlage'),
            default => __('Bankkonto'),
        };
    }

    /**
     * Kontoarten mit Bezeichnung für Auswahllisten.
     *
     * @return array<string, string>
     */
    public static function typeOptions(): array
    {
        return collect(self::TYPES)->mapWithKeys(fn (string $type) => [$type => self::typeLabel($type)])->all();
    }

    public function isLoan(): bool
    {
        return $this->type === self::TYPE_LOAN;
    }

    protected function casts(): array
    {
        return [
            'initial_balance' => 'decimal:2',
            'start_date' => 'date',
            'is_default' => 'boolean',
        ];
    }

    /**
     * Ohne Angabe ist ein Konto ein Bankkonto (wie der Standardwert der Spalte), auch an
     * einem noch nicht gespeicherten Modell.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        self::FIELD_TYPE => self::TYPE_BANK,
    ];

    /**
     * @return HasMany<AccountBalanceBooking, $this>
     */
    public function balanceBookings(): HasMany
    {
        return $this->hasMany(AccountBalanceBooking::class);
    }

    /**
     * Externe Sondertilgungen eines Kreditkontos.
     *
     * @return HasMany<AccountExternalRepayment, $this>
     */
    public function externalRepayments(): HasMany
    {
        return $this->hasMany(AccountExternalRepayment::class)->orderBy('repayment_date')->orderBy('id');
    }

    /**
     * Rechnungen, deren Tilgungsanteil diesem (Kredit-)Konto gutgeschrieben wird.
     *
     * @return HasMany<Invoice, $this>
     */
    public function loanInvoices(): HasMany
    {
        return $this->hasMany(Invoice::class, Invoice::FIELD_LOAN_ACCOUNT);
    }

    /**
     * @return BelongsTo<ManagementGroup, $this>
     */
    public function managementGroup(): BelongsTo
    {
        return $this->belongsTo(ManagementGroup::class);
    }

    /**
     * Zahlungen von Rechnungen über dieses Konto (Konzept.md "#### Zahlungen").
     *
     * @return HasMany<InvoicePayment, $this>
     */
    public function invoicePayments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class);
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
