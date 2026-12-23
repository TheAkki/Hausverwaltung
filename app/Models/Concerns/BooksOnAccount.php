<?php

namespace App\Models\Concerns;

use App\Models\Account;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\RentalUnit;
use App\Services\Accounts\AccountBookingRules;
use App\Services\Accounts\PaymentAccounts;
use App\Services\GroupOwnership\GroupOwnership;
use App\Services\GroupOwnership\ReferenceIntegrity;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein am Mietvertrag (bzw. bei Leerstand an der Mieteinheit) gebuchter Geldeingang oder
 * -ausgang mit Konto und Buchungsdatum – Forderung und Sondervorauszahlung
 * (Konzept.md "### Kontosystem"):
 *
 * - Ohne angegebenes Konto bekommt der Datensatz beim Speichern das Defaultkonto der
 *   Verwaltungsgruppe, solange er nicht vor dessen Startdatum gebucht ist.
 * - Ein angegebenes Konto gehört zur Verwaltungsgruppe, und gebucht wird nicht vor
 *   seinem Startdatum.
 *
 * Das Modell braucht die Spalten account_id und booking_date sowie owner() und
 * managementGroup().
 */
trait BooksOnAccount
{
    public const FIELD_ACCOUNT = 'account_id';

    public const FIELD_BOOKING_DATE = 'booking_date';

    protected static function bootBooksOnAccount(): void
    {
        static::saving(function (self $record): void {
            $owner = $record->owner();

            if ($owner === null) {
                return;
            }

            if ($record->account_id === null) {
                $record->account_id = $record->defaultAccountId($owner);

                return;
            }

            AccountBookingRules::assertNotBeforeStartOf($record->account_id, $record->booking_date, self::FIELD_BOOKING_DATE);

            if (! GroupOwnership::isSuspended()) {
                ReferenceIntegrity::assertAccountBelongsTo($record->account_id, $record->managementGroup(), self::FIELD_ACCOUNT);
            }
        });
    }

    /**
     * Mietvertrag bzw. Mieteinheit, an dem der Datensatz hängt.
     */
    abstract public function owner(): Lease|RentalUnit|null;

    abstract public function managementGroup(): ?ManagementGroup;

    /**
     * Konto, auf dem der gebuchte Datensatz zählt (Kontensystem).
     *
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function isOpen(): bool
    {
        return $this->booking_date === null;
    }

    /**
     * Defaultkonto der Verwaltungsgruppe, solange der Datensatz nicht vor dessen
     * Startdatum gebucht ist – sonst bleibt er ohne Konto (etwa beim Import eines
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
}
