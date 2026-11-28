<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCostable;
use App\Observers\InvoiceSeriesObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Serie (Konzept.md "#### Serie"): eine wiederkehrende Ausgabe, deren Termine von
 * eigenen, einmaligen Rechnungen erfüllt werden (Invoice::series()). Sie ist selbst
 * keine Rechnung – kein Beleg, keine Buchung – und dient nur der Prognose: Nicht
 * erfüllte Termine werden als offene Kostenzeilen geführt (forecastCosts(), siehe
 * App\Services\InvoiceSeries\SeriesForecast).
 */
#[Fillable([
    'invoice_issuer_id', 'invoice_issuer_account_id', 'costable_type', 'costable_id', 'description',
    'periodicity', 'recurrence_start', 'recurrence_end',
])]
#[ObservedBy(InvoiceSeriesObserver::class)]
class InvoiceSeries extends Model
{
    use BelongsToCostable;
    use HasFactory;

    protected $table = 'invoice_series';

    /** Erlaubte Periodizitäten einer Serie. */
    public const PERIODICITIES = [
        Invoice::PERIODICITY_MONTHLY, Invoice::PERIODICITY_QUARTERLY, Invoice::PERIODICITY_YEARLY,
    ];

    /** Formular- und API-Feld "gehört zu Serie" einer Rechnung. */
    public const FIELD_SERIES = 'invoice_series_id';

    /** Länge einer Beschreibung (Formular und API). */
    public const DESCRIPTION_MAX_LENGTH = 1000;

    protected function casts(): array
    {
        return [
            'recurrence_start' => 'date',
            'recurrence_end' => 'date',
        ];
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
     * Aufteilung auf Kostenkategorien (Betrag je Kategorie).
     *
     * @return HasMany<InvoiceSeriesAllocation, $this>
     */
    public function allocations(): HasMany
    {
        return $this->hasMany(InvoiceSeriesAllocation::class, 'invoice_series_id')->orderBy('id');
    }

    /**
     * Die Rechnungen, die zu dieser Serie gehören.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'invoice_series_id');
    }

    /**
     * Die Prognose: je nicht erfülltem Termin und Kategorie eine offene Kostenzeile.
     *
     * @return HasMany<Cost, $this>
     */
    public function forecastCosts(): HasMany
    {
        return $this->hasMany(Cost::class, 'invoice_series_id');
    }

    /**
     * Startwert der Prognose: die Summe der Beträge der Aufteilung.
     */
    public function startAmount(): float
    {
        return round((float) $this->allocations->sum('amount'), 2);
    }

    /**
     * Anzeigename, z. B. in der Auswahl "gehört zu Serie": Rechnungssteller und
     * Beschreibung bzw. Periodizität.
     */
    public function label(): string
    {
        $issuer = $this->invoiceIssuer?->fullName() ?? '–';
        $detail = trim((string) $this->description) !== '' ? $this->description : $this->periodicityLabel();

        return "{$issuer} – {$detail}";
    }

    public function periodicityLabel(): string
    {
        return (new Invoice(['periodicity' => $this->periodicity]))->periodicityLabel();
    }
}
