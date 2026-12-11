<?php

namespace App\Models;

use App\Services\Accounts\AccountBookingRules;
use App\Services\Accounts\PaymentAccounts;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A Betriebskostennachzahlung (positive amount) or -rückzahlung (negative amount),
 * tied to the BillingInterval it settles ("Forderung" in Konzept.md). Recorded as its
 * own bookable event – rather than only the live, ever-changing computed BKA balance
 * (BillingStatementController::render()'s 'balance') – so the Steuerübersicht has a
 * historized amount per Abrechnungsjahr to report on.
 *
 * Belongs to EITHER a Mietvertrag (lease_id – the usual case) OR a Mieteinheit
 * (rental_unit_id – Konzept.md "#### Berechnung": "Zu diesem Leerstand müssen auch
 * Forderungen, die z. B. von einer Abrechnungsgesellschaft kommen, verbucht werden."
 * für eine zeitweise leerstehende, abrechnungsrelevante Mieteinheit ohne Mietvertrag),
 * nie beide, nie keines – enforced in SettlementClaimController, not by a DB
 * constraint.
 *
 * Kontensystem (Konzept.md "### Kontosystem"): Eine Forderung mit Buchungsdatum zählt an
 * diesem Tag im Kontostand ihres Kontos – eine Nachzahlung als Eingang, eine Rückzahlung
 * als Ausgang. Ohne angegebenes Konto bekommt sie beim Speichern das Defaultkonto der
 * Verwaltungsgruppe (wie Mietzahlungen und Rechnungszahlungen); ein angegebenes Konto
 * gehört zur Verwaltungsgruppe, und gebucht wird nicht vor seinem Startdatum.
 *
 * @property int|null $account_id
 * @property int|null $lease_id
 * @property int|null $rental_unit_id
 * @property Carbon|null $booking_date
 */
#[Fillable(['lease_id', 'rental_unit_id', 'billing_interval_id', 'account_id', 'amount', 'date', 'booking_date', 'notes', 'file_path', 'file_original_name'])]
class SettlementClaim extends Model
{
    use HasFactory;

    public const FIELD_ACCOUNT = 'account_id';

    public const FIELD_BOOKING_DATE = 'booking_date';

    protected static function booted(): void
    {
        static::saving(function (self $claim): void {
            $owner = $claim->owner();

            if ($owner === null) {
                return;
            }

            if ($claim->account_id === null) {
                $claim->account_id = $claim->defaultAccountId($owner);

                return;
            }

            AccountBookingRules::assertNotBeforeStartOf($claim->account_id, $claim->booking_date, self::FIELD_BOOKING_DATE);

            if (! GroupOwnership::isSuspended()) {
                ReferenceIntegrity::assertAccountBelongsTo($claim->account_id, $claim->managementGroup(), self::FIELD_ACCOUNT);
            }
        });
    }

    /**
     * Defaultkonto der Verwaltungsgruppe, solange die Forderung nicht vor dessen
     * Startdatum gebucht ist – sonst bleibt sie ohne Konto (etwa beim Import eines
     * älteren Backups), statt mit einem Fehler abzubrechen.
     */
    private function defaultAccountId(Lease|RentalUnit $owner): ?int
    {
        $account = app(PaymentAccounts::class)->defaultFor($owner);

        if ($account === null) {
            return null;
        }

        $startsLater = $this->booking_date !== null && $account->start_date !== null
            && $this->booking_date->copy()->startOfDay()->lt($account->start_date->copy()->startOfDay());

        return $startsLater ? null : $account->id;
    }

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'booking_date' => 'date',
        ];
    }

    public function isOpen(): bool
    {
        return $this->booking_date === null;
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }

    /**
     * @return BelongsTo<RentalUnit, $this>
     */
    public function rentalUnit(): BelongsTo
    {
        return $this->belongsTo(RentalUnit::class);
    }

    /**
     * Konto, auf dem die gebuchte Forderung zählt (Kontensystem).
     *
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * Mietvertrag bzw. (bei Leerstand) Mieteinheit der Forderung.
     */
    public function owner(): Lease|RentalUnit|null
    {
        return match (true) {
            $this->lease_id !== null => $this->lease,
            $this->rental_unit_id !== null => $this->rentalUnit,
            default => null,
        };
    }

    /**
     * @return BelongsTo<BillingInterval, $this>
     */
    public function billingInterval(): BelongsTo
    {
        return $this->belongsTo(BillingInterval::class);
    }

    /**
     * Tags der Forderung (Konzept.md "#### Tags"), alle aus der Benutzergruppe ihrer
     * Verwaltungsgruppe (RecordTags).
     *
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->orderBy('name');
    }

    /**
     * True for a Leerstands-Forderung (an dieser Mieteinheit, kein Mietvertrag), false
     * für die übliche, an einen Mietvertrag gebundene Forderung.
     */
    public function isForVacancy(): bool
    {
        return $this->rental_unit_id !== null;
    }

    /**
     * The ManagementGroup this Forderung's Mietvertrag bzw. Mieteinheit gehört, für
     * Autorisierung/Abrechnungsintervall-Filterung unabhängig davon, welche der beiden
     * Zuordnungen gesetzt ist.
     */
    public function managementGroup(): ?ManagementGroup
    {
        return match (true) {
            $this->lease_id !== null => $this->lease->rentalUnit->managementUnit->managementGroup,
            $this->rental_unit_id !== null => $this->rentalUnit->managementUnit->managementGroup,
            default => null,
        };
    }
}
