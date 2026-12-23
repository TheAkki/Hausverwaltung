<?php

namespace App\Models;

use App\Models\Concerns\BooksOnAccount;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Sondervorauszahlung (Konzept.md "##### Sondervorauszahlung"): eine zusätzliche
 * Betriebskostenvorauszahlung des Mieters für ein Abrechnungsintervall, neben den
 * monatlichen Vorauszahlungen seiner Mietintervalle. Sie steht auf derselben Ebene wie
 * eine Forderung (am Mietvertrag), ihr Betrag ist immer positiv.
 *
 * Mit Buchungsdatum zählt sie an diesem Tag als Eingang im Kontostand ihres Kontos und
 * mindert das Ergebnis der Betriebskostenabrechnung wie eine Vorauszahlung
 * (BillingBalance); ohne Buchungsdatum ist sie noch offen und zählt nirgends.
 *
 * @property int $lease_id
 * @property int $billing_interval_id
 * @property int|null $account_id
 * @property string $amount
 * @property Carbon $date
 * @property Carbon|null $booking_date
 * @property string|null $notes
 * @property string|null $file_path
 * @property string|null $file_original_name
 */
#[Fillable(['lease_id', 'billing_interval_id', 'account_id', 'amount', 'date', 'booking_date', 'notes', 'file_path', 'file_original_name'])]
class SpecialAdvancePayment extends Model
{
    use BooksOnAccount;

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'booking_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    /**
     * @return BelongsTo<BillingInterval, $this>
     */
    public function billingInterval(): BelongsTo
    {
        return $this->belongsTo(BillingInterval::class);
    }

    public function owner(): Lease|RentalUnit|null
    {
        return $this->lease_id === null ? null : $this->lease;
    }

    /**
     * Verwaltungsgruppe des Mietvertrags (Autorisierung, Abrechnungsintervalle, Konten).
     */
    public function managementGroup(): ?ManagementGroup
    {
        return $this->lease?->rentalUnit?->managementUnit?->managementGroup;
    }
}
