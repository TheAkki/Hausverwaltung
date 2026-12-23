<?php

namespace App\Services;

use App\Models\BillingInterval;
use App\Models\Lease;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Resolves which Mietverträge a Betriebskostenabrechnung must cover for a given
 * ManagementUnit/BillingInterval: only leases of abrechnungsrelevante Mieteinheiten,
 * active at any point during the interval.
 *
 * "Vorverträge" (Lease::is_pre_contract) get no statement of their own: each real lease
 * absorbs the run of pre-contracts that immediately precede it on the same Mieteinheit –
 * its billed period is extended back over them and their Betriebskostenvorauszahlungen are
 * credited to it (Konzept.md "### Mietvertrag"/"### Mieteinheit").
 *
 * Je Eintrag kommen die Sondervorauszahlungen und die gebuchten Forderungen dieses
 * Abrechnungsintervalls dazu (samt denen der aufgenommenen Vorverträge) – Grundlage für
 * Ergebnis und offenen Saldo (BillingBalance).
 */
class BillingStatementLeaseResolver
{
    /** Relationen der Verwaltungseinheit, die jeder Eintrag braucht. */
    private const RELATIONS = ['rentalUnits.leases.tenants', 'rentalUnits.leases.leaseIntervals'];

    /**
     * @return Collection<int, array{
     *     lease: Lease, tenants: Collection, tenantNames: string, rentalUnit: RentalUnit,
     *     periodStart: Carbon, periodEnd: Carbon, days: int, currentColdRent: float,
     *     currentUtilityAdvance: float, monthlyUtilityAdvances: Collection<string, array{label: string, amount: float}>,
     *     totalUtilityAdvance: float, otherRents: Collection<int, array{rentalUnit: RentalUnit, coldRent: float, utilityAdvance: float}>,
     *     absorbedLeases: Collection<int, Lease>,
     *     specialAdvancePayments: Collection<int, SpecialAdvancePayment>, totalSpecialAdvance: float,
     *     settledClaims: Collection<int, SettlementClaim>, totalSettledClaims: float
     * }>
     */
    public function forInterval(ManagementUnit $managementUnit, BillingInterval $billingInterval): Collection
    {
        $credits = $this->creditsFor($managementUnit, $billingInterval);

        return $this->resolve(
            $managementUnit,
            fn (Lease $lease, Collection $preContracts, RentalUnit $rentalUnit) => $this->buildEntry($lease, $preContracts, $rentalUnit, $billingInterval, $managementUnit, $credits)
        );
    }

    /**
     * Sondervorauszahlungen (gebucht und offen) und gebuchte Forderungen aller
     * Mietverträge der Verwaltungseinheit für dieses Abrechnungsintervall, je
     * Mietvertrag – mit einer Abfrage je Art statt einer je Mietvertrag.
     *
     * @return array{special: Collection<int|string, Collection<int, SpecialAdvancePayment>>, claims: Collection<int|string, Collection<int, SettlementClaim>>}
     */
    private function creditsFor(ManagementUnit $managementUnit, BillingInterval $billingInterval): array
    {
        $managementUnit->loadMissing(self::RELATIONS);
        $leaseIds = $managementUnit->rentalUnits->flatMap->leases->pluck('id');

        return [
            'special' => SpecialAdvancePayment::whereIn('lease_id', $leaseIds)
                ->where('billing_interval_id', $billingInterval->id)
                ->orderBy('date')->orderBy('id')
                ->get()->groupBy('lease_id'),
            'claims' => SettlementClaim::whereIn('lease_id', $leaseIds)
                ->where('billing_interval_id', $billingInterval->id)
                ->whereNotNull('booking_date')
                ->orderBy('booking_date')->orderBy('id')
                ->get()->groupBy('lease_id'),
        ];
    }

    /**
     * Dieselben Mietverträge wie forInterval(), aber nur mit Mietvertrag, Mietern und
     * Mieteinheit – für Listen wie auf der Seite der Verwaltungseinheit, ohne die
     * Vorauszahlungen Monat für Monat und die übrigen Mieten zu berechnen.
     *
     * @return Collection<int, array{lease: Lease, tenantNames: string, rentalUnit: RentalUnit}>
     */
    public function summaryForInterval(ManagementUnit $managementUnit, BillingInterval $billingInterval): Collection
    {
        return $this->resolve(
            $managementUnit,
            fn (Lease $lease, Collection $preContracts, RentalUnit $rentalUnit) => $this->period($lease, $preContracts, $billingInterval) === null
                ? null
                : ['lease' => $lease, 'tenantNames' => $lease->tenantNames(), 'rentalUnit' => $rentalUnit]
        );
    }

    /**
     * Geht die abrechnungsrelevanten Mieteinheiten durch und baut je echtem Mietvertrag
     * (mit den unmittelbar vorangehenden Vorverträgen) einen Eintrag; null wird ausgelassen.
     *
     * @param  callable(Lease, Collection<int, Lease>, RentalUnit): (array<string, mixed>|null)  $entry
     * @return Collection<int, array<string, mixed>>
     */
    private function resolve(ManagementUnit $managementUnit, callable $entry): Collection
    {
        $managementUnit->loadMissing(self::RELATIONS);

        return $managementUnit->rentalUnits
            ->where('is_relevant_for_billing', true)
            ->flatMap(function ($rentalUnit) use ($entry) {
                $entries = collect();
                $pendingPreContracts = collect();

                foreach ($rentalUnit->leases->sortBy(fn (Lease $l) => $l->start_date->timestamp) as $lease) {
                    if ($lease->is_pre_contract) {
                        $pendingPreContracts->push($lease);

                        continue;
                    }

                    $built = $entry($lease, $pendingPreContracts, $rentalUnit);
                    $pendingPreContracts = collect();

                    if ($built !== null) {
                        $entries->push($built);
                    }
                }

                // Trailing Vorverträge without a following lease are invalid data (a Vorvertrag
                // must not be the last lease, see PreContractRequiresFollowingLease) and get dropped.
                return $entries;
            })->values();
    }

    /**
     * Builds one statement entry for a real lease, folding in the run of pre-contracts that
     * immediately precede it: the billed period is extended back over them and their
     * Betriebskostenvorauszahlungen are counted.
     *
     * @param  Collection<int, Lease>  $preContracts
     * @param  array{special: Collection, claims: Collection}  $credits  siehe creditsFor()
     * @return array<string, mixed>|null
     */
    private function buildEntry(Lease $lease, Collection $preContracts, RentalUnit $rentalUnit, BillingInterval $billingInterval, ManagementUnit $managementUnit, array $credits): ?array
    {
        $absorbedLeases = $preContracts->concat([$lease]);
        $period = $this->period($lease, $preContracts, $billingInterval);

        if ($period === null) {
            return null;
        }

        [$start, $end] = $period;
        $current = $lease->currentLeaseInterval();
        $monthlyUtilityAdvances = $this->monthlyUtilityAdvances($absorbedLeases, $start, $end);
        $specialAdvancePayments = $this->creditsOf($credits['special'], $absorbedLeases)->sortBy(fn (SpecialAdvancePayment $p) => $p->date->timestamp)->values();
        $settledClaims = $this->creditsOf($credits['claims'], $absorbedLeases)->sortBy(fn (SettlementClaim $c) => $c->booking_date->timestamp)->values();

        return [
            'lease' => $lease,
            'tenants' => $lease->tenants,
            'tenantNames' => $lease->tenantNames(),
            'rentalUnit' => $rentalUnit,
            'periodStart' => $start,
            'periodEnd' => $end,
            'days' => $start->diffInDays($end) + 1,
            'currentColdRent' => (float) ($current->rent_amount ?? 0),
            'currentUtilityAdvance' => (float) ($current->utility_advance_payment ?? 0),
            'monthlyUtilityAdvances' => $monthlyUtilityAdvances,
            'totalUtilityAdvance' => $monthlyUtilityAdvances->sum('amount'),
            'otherRents' => $this->otherRents($managementUnit, $lease),
            // Der Mietvertrag samt aufgenommenen Vorverträgen – deren gebuchte
            // Vorauszahlungen und Forderungen zählen mit (Statistik, BillingStatistics).
            'absorbedLeases' => $absorbedLeases,
            // Alle Sondervorauszahlungen des Intervalls; ins Ergebnis zählen nur die gebuchten.
            'specialAdvancePayments' => $specialAdvancePayments,
            'totalSpecialAdvance' => round((float) $specialAdvancePayments->reject->isOpen()->sum('amount'), MONEY_DECIMALS),
            // Bereits gebuchte Nach-/Rückzahlungen des Intervalls, vom Ergebnis abgezogen.
            'settledClaims' => $settledClaims,
            'totalSettledClaims' => round((float) $settledClaims->sum('amount'), MONEY_DECIMALS),
        ];
    }

    /**
     * Die Einträge der aufgenommenen Mietverträge aus einer je Mietvertrag gruppierten Liste.
     *
     * @param  Collection<int|string, Collection<int, mixed>>  $byLease
     * @param  Collection<int, Lease>  $leases
     * @return Collection<int, mixed>
     */
    private function creditsOf(Collection $byLease, Collection $leases): Collection
    {
        return $leases->flatMap(fn (Lease $lease) => $byLease->get($lease->id, collect()));
    }

    /**
     * Abgerechneter Zeitraum: vom Beginn des ersten aufgenommenen Vorvertrags (sonst des
     * Mietvertrags) bis zu seinem Ende, beides auf das Abrechnungsintervall begrenzt.
     * null, wenn der Mietvertrag das Intervall nicht berührt.
     *
     * @param  Collection<int, Lease>  $preContracts
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function period(Lease $lease, Collection $preContracts, BillingInterval $billingInterval): ?array
    {
        // Extend the effective start back over any absorbed Vorverträge (they precede $lease).
        $effectiveStart = $preContracts->concat([$lease])
            ->sortBy(fn (Lease $l) => $l->start_date->timestamp)
            ->first()->start_date;

        $start = $effectiveStart->copy()->max($billingInterval->start_date);
        $end = ($lease->end_date ?? $billingInterval->end_date)->min($billingInterval->end_date);

        return $start->gt($end) ? null : [$start, $end];
    }

    /**
     * Month-by-month Betriebskostenvorauszahlung (utility_advance_payment of whichever
     * LeaseInterval is active) for every calendar month overlapping [$start, $end],
     * keyed by "Y-m". Across an extended period, each month picks whichever of the
     * absorbed leases (a Vorvertrag or the main lease) is active that month.
     *
     * @param  Collection<int, Lease>  $leases
     * @return Collection<string, array{label: string, amount: float}>
     */
    private function monthlyUtilityAdvances(Collection $leases, Carbon $start, Carbon $end): Collection
    {
        $months = collect();
        $cursor = $start->copy()->startOfMonth();
        $lastMonth = $end->copy()->startOfMonth();

        while ($cursor->lte($lastMonth)) {
            $monthEnd = $cursor->copy()->endOfMonth();

            $lease = $leases->first(
                fn (Lease $l) => $l->start_date->lte($monthEnd) && ($l->end_date === null || $l->end_date->gte($cursor))
            );
            $interval = $lease?->leaseIntervals->first(
                fn ($li) => $li->start_date->lte($monthEnd) && ($li->end_date === null || $li->end_date->gte($cursor))
            );

            $months->put($cursor->format('Y-m'), [
                'label' => $cursor->copy()->locale('de')->translatedFormat('F Y'),
                'amount' => (float) ($interval->utility_advance_payment ?? 0),
            ]);

            $cursor->addMonthNoOverflow();
        }

        return $months;
    }

    /**
     * Rents this lease's tenant(s) currently pay for OTHER, nicht abrechnungsrelevante
     * Mieteinheiten in the same Verwaltungseinheit (e.g. Garage, Stellplatz) that this
     * Betriebskostenabrechnung doesn't itself cover, so a template can still list them
     * for a complete overview of what the tenant pays in total.
     *
     * @return Collection<int, array{rentalUnit: RentalUnit, coldRent: float, utilityAdvance: float}>
     */
    private function otherRents(ManagementUnit $managementUnit, Lease $lease): Collection
    {
        $tenantIds = $lease->tenants->pluck('id');
        $today = Carbon::today();

        return $managementUnit->rentalUnits
            ->where('is_relevant_for_billing', false)
            ->flatMap(function (RentalUnit $rentalUnit) use ($tenantIds, $today) {
                return $rentalUnit->leases
                    ->filter(fn (Lease $other) => $other->start_date->lte($today) && ($other->end_date === null || $other->end_date->gte($today)))
                    ->filter(fn (Lease $other) => $other->tenants->pluck('id')->intersect($tenantIds)->isNotEmpty())
                    ->map(function (Lease $other) use ($rentalUnit) {
                        $current = $other->currentLeaseInterval();

                        return [
                            'rentalUnit' => $rentalUnit,
                            'coldRent' => (float) ($current->rent_amount ?? 0),
                            'utilityAdvance' => (float) ($current->utility_advance_payment ?? 0),
                        ];
                    });
            })->values();
    }
}
