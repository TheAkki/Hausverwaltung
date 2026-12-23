<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCostable;
use App\Observers\InvoiceObserver;
use App\Services\Payments\InvoiceTerms;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An invoice from an InvoiceIssuer, which may recur (monthly/quarterly/yearly/manual).
 * Its polymorphic costable (ManagementGroup/Unit/RentalUnit) is the invoice's own
 * "Wirkungsrahmen" (scope), independent of how its amount is later split across cost
 * categories via Cost rows.
 */
#[Fillable([
    'invoice_issuer_id', 'invoice_issuer_account_id', 'costable_type', 'costable_id', 'amount', 'effective_amount',
    'invoice_number', 'invoice_date', 'booking_date', 'description', 'periodicity',
    'recurrence_start', 'recurrence_end', 'disable_amount_cap', 'amount_segments', 'settled_via_billing',
    'invoice_series_id', 'loan_account_id',
])]
#[ObservedBy(InvoiceObserver::class)]
class Invoice extends Model
{
    use BelongsToCostable;
    use HasFactory;

    public const PERIODICITY_ONCE = 'once';

    public const PERIODICITY_WEEKLY = 'weekly';

    public const PERIODICITY_BIWEEKLY = 'biweekly';

    public const PERIODICITY_MONTHLY = 'monthly';

    public const PERIODICITY_QUARTERLY = 'quarterly';

    public const PERIODICITY_YEARLY = 'yearly';

    public const PERIODICITY_MANUAL = 'manual';

    /**
     * Schalter "Wird über die Betriebskostenabrechnung verrechnet" (Formular- und
     * API-Feld, Spalte): Die Rechnung wird nicht direkt beglichen, sondern mit der
     * Betriebskostenabrechnung verrechnet – sie gilt nie als offen, bleibt aber buchbar.
     */
    public const FIELD_SETTLED_VIA_BILLING = 'settled_via_billing';

    /**
     * Darlehenskonto (Formular- und API-Feld, Spalte): ein Konto der Art Kredit, dem der
     * Anteil der Tilgungskategorien jeder Zahlung gutgeschrieben wird (Konzept.md
     * "### Kontosystem").
     */
    public const FIELD_LOAN_ACCOUNT = 'loan_account_id';

    /** Zuordnung (Morph-Typ), bei der der Schalter erlaubt und vorbelegt ist. */
    public const SETTLED_VIA_BILLING_COSTABLE = 'lease';

    protected function casts(): array
    {
        return [
            'invoice_date' => 'date',
            'booking_date' => 'date',
            'recurrence_start' => 'date',
            'recurrence_end' => 'date',
            'disable_amount_cap' => 'boolean',
            'amount_segments' => 'array',
            self::FIELD_SETTLED_VIA_BILLING => 'boolean',
        ];
    }

    /**
     * Zahlungen der Rechnung (Konzept.md "#### Zahlungen").
     *
     * @return HasMany<InvoicePayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(InvoicePayment::class)->orderBy('payment_date')->orderBy('id');
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function loanAccount(): BelongsTo
    {
        return $this->belongsTo(Account::class, self::FIELD_LOAN_ACCOUNT);
    }

    /**
     * @return BelongsTo<InvoiceIssuer, $this>
     */
    public function invoiceIssuer(): BelongsTo
    {
        return $this->belongsTo(InvoiceIssuer::class);
    }

    /**
     * @return BelongsTo<InvoiceIssuerAccount, $this>
     */
    public function invoiceIssuerAccount(): BelongsTo
    {
        return $this->belongsTo(InvoiceIssuerAccount::class);
    }

    /**
     * Die Serie, zu der diese (einmalige) Rechnung gehört (Konzept.md "#### Serie").
     *
     * @return BelongsTo<InvoiceSeries, $this>
     */
    public function series(): BelongsTo
    {
        return $this->belongsTo(InvoiceSeries::class, 'invoice_series_id');
    }

    /**
     * @return HasMany<InvoiceOccurrence, $this>
     */
    public function occurrences(): HasMany
    {
        return $this->hasMany(InvoiceOccurrence::class);
    }

    /**
     * Belege (Dateien) der Rechnung in der Reihenfolge des Hochladens.
     *
     * @return HasMany<InvoiceReceipt, $this>
     */
    public function receipts(): HasMany
    {
        return $this->hasMany(InvoiceReceipt::class)->orderBy('id');
    }

    /**
     * @return HasMany<Cost, $this>
     */
    public function costs(): HasMany
    {
        return $this->hasMany(Cost::class);
    }

    /**
     * Anlagegüter, deren Beleg diese Rechnung ist (Konzept.md "#### Abschreibungen (AfA)").
     *
     * @return HasMany<FixedAsset, $this>
     */
    public function fixedAssets(): HasMany
    {
        return $this->hasMany(FixedAsset::class);
    }

    /**
     * Tags der Rechnung (Konzept.md "#### Tags"), alle aus der Benutzergruppe ihrer
     * Verwaltungsgruppe (RecordTags).
     *
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->orderBy('name');
    }

    public function effectiveAmount(): float
    {
        return (float) ($this->effective_amount ?? $this->amount);
    }

    /**
     * Sollbetrag des Termins am $date: der Betrag des Betragsintervalls, das ihn abdeckt
     * (amount_segments), sonst der wirksame Rechnungsbetrag.
     */
    public function expectedAmountOn(string $date): float
    {
        foreach ($this->amount_segments ?? [] as $segment) {
            if ($date >= $segment['start_date'] && ($segment['end_date'] === null || $date <= $segment['end_date'])) {
                return (float) $segment['amount'];
            }
        }

        return $this->effectiveAmount();
    }

    /**
     * "Erledigt" (Konzept.md "#### Übersicht aller Rechnungen"): mindestens eine
     * Kostenzeile und jeder Termin vollständig bezahlt (InvoiceTerms). Eine Rechnung ganz
     * ohne Kostenzeilen gilt bewusst nicht als erledigt – sie würde sonst aus der
     * Standardansicht verschwinden, obwohl nichts bezahlt ist. Erwartet die Relationen
     * "costs" und "payments" geladen (sonst lädt Eloquent sie nach).
     */
    public function isFullyPaid(): bool
    {
        return InvoiceTerms::isFullyPaid($this);
    }

    /**
     * Erledigt: komplett bezahlt oder über die Betriebskostenabrechnung verrechnet.
     */
    public function isSettled(): bool
    {
        return $this->settled_via_billing || $this->isFullyPaid();
    }

    /**
     * Ob der Schalter "Wird über die Betriebskostenabrechnung verrechnet" für diese
     * Zuordnung erlaubt ist: nur an einem Mietvertrag (individuelle Kosten, die der
     * Mieter mit der Abrechnung erstattet). An Verwaltungsgruppe, -einheit oder
     * Mieteinheit ist eine Rechnung eine echte Ausgabe – sie darf nicht unbemerkt aus
     * den offenen Rechnungen verschwinden.
     */
    public static function allowsSettlingViaBilling(?string $costableType): bool
    {
        return $costableType === self::SETTLED_VIA_BILLING_COSTABLE;
    }

    /**
     * Vorbelegung des Schalters: gesetzt, wo er erlaubt ist (Mietvertrag), sonst nicht.
     */
    public static function settlesViaBillingByDefault(?string $costableType): bool
    {
        return self::allowsSettlingViaBilling($costableType);
    }

    /**
     * Noch nicht erledigt (Gegenstück zu isSettled(), in SQL): nicht über die
     * Betriebskostenabrechnung verrechnet und entweder ohne Kostenzeilen oder mit
     * mindestens einem nicht vollständig bezahlten Termin.
     *
     * @param  Builder<Invoice>  $query
     * @return Builder<Invoice>
     */
    public function scopeUnsettled(Builder $query): Builder
    {
        return $query->where(self::FIELD_SETTLED_VIA_BILLING, false)
            ->where(fn ($q) => $q->whereDoesntHave('costs')->orWhere(fn ($open) => InvoiceTerms::whereHasOpenTerm($open)));
    }

    /**
     * "Buchungsdatum oder Buchungsbeginn" (Konzept.md "#### Übersicht aller Rechnungen"):
     * bei einer einmaligen Rechnung ihr eigenes Buchungsdatum, sonst das früheste
     * Zahlungsdatum. Erwartet die Relation "payments" geladen (sonst N+1 in Listen).
     */
    public function bookingRangeStart(): ?Carbon
    {
        return $this->periodicity === self::PERIODICITY_ONCE
            ? $this->booking_date
            : $this->payments->pluck('payment_date')->filter()->min();
    }

    /**
     * Gegenstück zu bookingRangeStart(): bei einer einmaligen Rechnung null – ein
     * einzelnes Datum hat kein "Ende". Sonst das späteste Zahlungsdatum.
     */
    public function bookingRangeEnd(): ?Carbon
    {
        return $this->periodicity === self::PERIODICITY_ONCE
            ? null
            : $this->payments->pluck('payment_date')->filter()->max();
    }

    /**
     * German display label for the periodicity, since the DB value ("once", "monthly",
     * ...) has no matching translation key and __() would just echo it back untranslated.
     */
    public function periodicityLabel(): string
    {
        return match ($this->periodicity) {
            self::PERIODICITY_WEEKLY => 'Wöchentlich',
            self::PERIODICITY_BIWEEKLY => '2-wöchentlich',
            self::PERIODICITY_MONTHLY => 'Monatlich',
            self::PERIODICITY_QUARTERLY => 'Quartalsweise',
            self::PERIODICITY_YEARLY => 'Jährlich',
            self::PERIODICITY_MANUAL => 'Händisch',
            default => 'Einmalig',
        };
    }
}
