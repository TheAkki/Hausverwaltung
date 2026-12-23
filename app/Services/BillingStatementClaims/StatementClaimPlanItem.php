<?php

namespace App\Services\BillingStatementClaims;

use App\Enums\StatementClaimAction;
use App\Models\Lease;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\SettlementClaim;
use Illuminate\Support\Collection;

/**
 * Ein Mietvertrag in der Vorschau „Forderungen aus der Betriebskostenabrechnung“: sein
 * offener Saldo laut Abrechnung, seine offenen (ungebuchten) Forderungen im
 * Abrechnungsintervall und was damit geschehen soll.
 */
final readonly class StatementClaimPlanItem
{
    /**
     * @param  array<string, mixed>  $entry  Eintrag aus BillingStatementLeaseResolver::forInterval()
     * @param  Collection<int, SettlementClaim>  $openClaims  älteste zuerst
     */
    public function __construct(
        public ManagementUnit $managementUnit,
        public array $entry,
        public float $balance,
        public Collection $openClaims,
        public StatementClaimAction $action,
    ) {}

    public function lease(): Lease
    {
        return $this->entry['lease'];
    }

    public function rentalUnit(): RentalUnit
    {
        return $this->entry['rentalUnit'];
    }

    public function tenantNames(): string
    {
        return $this->entry['tenantNames'];
    }

    /** Summe der offenen Forderungen, die ersetzt bzw. gelöscht werden. */
    public function openAmount(): float
    {
        return round((float) $this->openClaims->sum('amount'), MONEY_DECIMALS);
    }
}
