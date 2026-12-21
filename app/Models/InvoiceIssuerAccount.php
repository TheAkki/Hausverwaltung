<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A Kundenaccount: one of possibly several customer accounts an InvoiceIssuer bills
 * under (e.g. separate accounts for electricity, water, district heating).
 */
#[Fillable(['invoice_issuer_id', 'customer_number', 'description', 'direct_debit', 'notes'])]
class InvoiceIssuerAccount extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'direct_debit' => 'boolean',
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
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Serien dieses Kundenaccounts (Konzept.md "#### Serie").
     *
     * @return HasMany<InvoiceSeries, $this>
     */
    public function series(): HasMany
    {
        return $this->hasMany(InvoiceSeries::class);
    }

    /**
     * Der gleiche Kundenaccount des Rechnungsstellers, falls vorhanden – für Seeder,
     * Importskript und das Verschieben von Verwaltungsgruppen dieselbe Regel: gleiche
     * Kundennummer und gleiche Beschreibung. Ein Versorger führt unter einer Kundennummer
     * oft mehrere Accounts (z. B. Fernwärme und Betriebskostenabrechnung); nur über die
     * Kundennummer erkannt, landeten deren Rechnungen still im falschen Account.
     * Beschreibungen zählen ohne Leerzeichen am Rand, eine leere wie keine. Verglichen
     * wird in PHP statt per SQL, damit Groß-/Kleinschreibung auf jeder Datenbank zählt.
     */
    public static function findSame(InvoiceIssuer $issuer, string $customerNumber, ?string $description): ?self
    {
        $wanted = self::normalizedDescription($description);

        return $issuer->accounts()
            ->where('customer_number', $customerNumber)
            ->orderBy('id')
            ->get()
            ->first(fn (self $account) => self::normalizedDescription($account->description) === $wanted);
    }

    /** Beschreibung zum Vergleichen: ohne Leerzeichen am Rand, leer als null. */
    public static function normalizedDescription(?string $description): ?string
    {
        $trimmed = trim((string) $description);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * Anzeigename in Auswahllisten: Kundennummer, mit Beschreibung in Klammern – so
     * bleiben Accounts mit gleicher (z. B. Platzhalter-)Kundennummer unterscheidbar.
     */
    public function label(): string
    {
        return $this->description ? "{$this->customer_number} ({$this->description})" : (string) $this->customer_number;
    }
}
