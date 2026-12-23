<?php

namespace App\Services\Reports;

use App\Models\BillingInterval;
use App\Models\Cost;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\LeaseInterval;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\RentPayment;
use App\Models\SettlementClaim;
use App\Services\BillingBalance;
use App\Services\BillingCostAllocationService;
use App\Services\BillingStatementLeaseResolver;
use App\Services\GroupOwnership\ManagementGroupCostables;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Statistik der Betriebskostenabrechnung (Konzept.md "### Statistik", "#### Betriebskosten
 * abrechnung") für einen Abrechnungszeitraum – je Verwaltungseinheit oder für die ganze
 * Verwaltungsgruppe. Gemeinsam für die Webseite und die API.
 *
 * - Ausgaben: die abrechnungsrelevanten Kostenzeilen des Abrechnungsintervalls je
 *   Kategorie – dieselbe Grundlage wie die Berechnung der Abrechnung (alle zugeordneten
 *   Kosten des Intervalls). Für eine Verwaltungseinheit zählen ihre eigenen Kosten, die
 *   ihrer Mieteinheiten und Mietverträge voll, die Kosten der Verwaltungsgruppe mit dem
 *   Anteil der Verwaltungseinheit nach Abrechnungsschlüssel (Fläche, Personenmonate,
 *   Mieteinheiten der VE geteilt durch die der VG); "individuell" lässt sich oberhalb des
 *   Mietvertrags nicht umlegen und fehlt dort, wie in der Berechnung. Für die
 *   Verwaltungsgruppe zählen alle Kosten aller Ebenen voll. Rechnungen, die über die
 *   Betriebskostenabrechnung verrechnet werden (settled_via_billing), fehlen: Sie
 *   bringen die tatsächlich bezahlten Kosten (z. B. die Heizkosten einer Kategorie mit
 *   Schlüssel "individuell" an der Verwaltungseinheit) nur "virtuell" je Mieter in die
 *   Abrechnung und würden sie sonst doppelt zählen. Was die Mieter schulden, steckt
 *   weiter im berechneten Saldo bei den Einnahmen. Kostenzeilen mit einem Termin nach
 *   heute (z. B. die geplanten Termine einer Wiederholung ohne Ende) zählen erst ab
 *   ihrer Fälligkeit.
 * - Einnahmen (gebucht + offen), je abgerechnetem Mietvertrag: gebucht sind die gebuchten
 *   Betriebskostenvorauszahlungen des abgerechneten Zeitraums samt den gebuchten
 *   Sondervorauszahlungen des Intervalls und die Forderungen (Nach-/Rückzahlungen) mit
 *   Buchungsdatum; offen die Forderungen ohne Buchungsdatum – ist für einen Mietvertrag
 *   noch keine Forderung erfasst, das berechnete Ergebnis seiner Abrechnung
 *   (BillingBalance), sobald der Abrechnungszeitraum zu Ende ist. Offene
 *   Sondervorauszahlungen zählen nicht. Für Leerstände zählen nur ihre erfassten Forderungen.
 * - Differenz Ausgaben − Einnahmen: was beim Vermieter bleibt (Leerstand, nicht umgelegte Kosten,
 *   fehlende Vorauszahlungen).
 * - Durchschnittliche Betriebskosten je m² Wohnfläche (abrechnungsrelevante Mieteinheiten)
 *   und Monat des Abrechnungszeitraums.
 */
final class BillingStatistics
{
    /** Abrechnungsschlüssel, nach denen sich Kosten der Verwaltungsgruppe auf eine VE umlegen lassen. */
    private const KEY_AREA = 'area';

    private const KEY_PERSONS = 'person_count';

    private const KEY_RENTAL_UNIT = 'rental_unit';

    /** Schlüssel einer Kategorie ohne eigenen Eintrag (wie BillingCostAllocationService). */
    private const DEFAULT_KEY = self::KEY_AREA;

    /** Termin einer Kostenzeile; eine Zeile zählt erst ab diesem Tag. */
    private const PERIOD_DATE = 'period_date';

    /** Relation einer Kostenzeile zu ihrer Rechnung (Cost::invoice()). */
    private const INVOICE_RELATION = 'invoice';

    /** Unter diesem Betrag gilt ein berechneter Saldo als ausgeglichen (Rundungsrauschen). */
    private const ZERO_TOLERANCE = 0.005;

    public function __construct(
        private readonly BillingStatementLeaseResolver $resolver,
        private readonly BillingCostAllocationService $costAllocation,
    ) {}

    /**
     * @return array<string, mixed> siehe summary()
     *
     * @throws InvalidArgumentException wenn das Abrechnungsintervall zu einer anderen Verwaltungsgruppe gehört
     */
    public function forManagementUnit(ManagementUnit $managementUnit, BillingInterval $billingInterval): array
    {
        $managementGroup = $this->groupWithStructure($managementUnit->managementGroup, $billingInterval);
        $managementUnit = $managementGroup->managementUnits->firstWhere('id', $managementUnit->id);
        $precomputed = $this->costAllocation->precomputeForStatement($managementGroup, $managementUnit, $billingInterval);

        $expenses = $this->directCosts(collect([$managementUnit]), $billingInterval)
            ->concat($this->groupCostShares($managementGroup, $billingInterval, $precomputed));

        return $this->summary(
            $expenses,
            $this->incomeOf($managementGroup, $managementUnit, $billingInterval, $precomputed),
            $this->livingArea(collect([$managementUnit])),
            $billingInterval,
        );
    }

    /**
     * @return array<string, mixed> siehe summary()
     *
     * @throws InvalidArgumentException wenn das Abrechnungsintervall zu einer anderen Verwaltungsgruppe gehört
     */
    public function forManagementGroup(ManagementGroup $managementGroup, BillingInterval $billingInterval): array
    {
        $managementGroup = $this->groupWithStructure($managementGroup, $billingInterval);
        $units = $managementGroup->managementUnits;

        $expenses = $this->directCosts($units, $billingInterval)
            ->concat($this->relevantCosts($managementGroup->costs(), $billingInterval)
                ->map(fn (Cost $cost) => ['category' => $cost->costCategory->name, 'amount' => (float) $cost->amount]));

        $income = $units->flatMap(fn (ManagementUnit $managementUnit) => $this->incomeOf(
            $managementGroup, $managementUnit, $billingInterval,
            $this->costAllocation->precomputeForStatement($managementGroup, $managementUnit, $billingInterval),
        ));

        return $this->summary($expenses, $income, $this->livingArea($units), $billingInterval);
    }

    /**
     * Lädt die Struktur der Verwaltungsgruppe einmal (Mieteinheiten, Mietverträge,
     * Mietintervalle) und prüft, dass das Abrechnungsintervall zu ihr gehört – sonst
     * würden Kosten einer fremden Gruppe gezählt.
     */
    private function groupWithStructure(ManagementGroup $managementGroup, BillingInterval $billingInterval): ManagementGroup
    {
        if ((int) $billingInterval->management_group_id !== (int) $managementGroup->id) {
            throw new InvalidArgumentException(__('Das Abrechnungsintervall gehört nicht zu dieser Verwaltungsgruppe.'));
        }

        return $managementGroup->load('managementUnits.rentalUnits.leases.tenants', 'managementUnits.rentalUnits.leases.leaseIntervals');
    }

    /**
     * Kosten der Verwaltungseinheiten, ihrer Mieteinheiten und Mietverträge, voll gezählt.
     *
     * @param  Collection<int, ManagementUnit>  $units
     * @return Collection<int, array{category: string, amount: float}>
     */
    private function directCosts(Collection $units, BillingInterval $billingInterval): Collection
    {
        $rentalUnits = $units->flatMap->rentalUnits;
        $idsByType = [
            (new ManagementUnit)->getMorphClass() => $units->pluck('id')->all(),
            (new RentalUnit)->getMorphClass() => $rentalUnits->pluck('id')->all(),
            (new Lease)->getMorphClass() => $rentalUnits->flatMap->leases->pluck('id')->all(),
        ];

        return $this->relevantCosts(ManagementGroupCostables::costs($idsByType), $billingInterval)
            ->map(fn (Cost $cost) => ['category' => $cost->costCategory->name, 'amount' => (float) $cost->amount]);
    }

    /**
     * Anteil der Verwaltungseinheit an den Kosten der Verwaltungsgruppe, je Kategorie nach
     * ihrem Abrechnungsschlüssel.
     *
     * @param  array<string, mixed>  $precomputed  BillingCostAllocationService::precomputeForStatement()
     * @return Collection<int, array{category: string, amount: float}>
     */
    private function groupCostShares(ManagementGroup $managementGroup, BillingInterval $billingInterval, array $precomputed): Collection
    {
        $keys = $precomputed['allocationKeys'];

        return $this->relevantCosts($managementGroup->costs(), $billingInterval)
            ->map(function (Cost $cost) use ($keys, $precomputed) {
                $factor = $this->unitShare($keys[$cost->cost_category_id] ?? self::DEFAULT_KEY, $precomputed);

                return $factor === null ? null : [
                    'category' => $cost->costCategory->name,
                    'amount' => (float) $cost->amount * $factor,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Anteil der Verwaltungseinheit an der Verwaltungsgruppe für einen Abrechnungsschlüssel;
     * null für einen Schlüssel, der sich nicht umlegen lässt ("individuell").
     *
     * @param  array<string, mixed>  $precomputed
     */
    private function unitShare(string $key, array $precomputed): ?float
    {
        [$unit, $group] = match ($key) {
            self::KEY_AREA => [$precomputed['areaUnit'], $precomputed['areaGroup']],
            self::KEY_PERSONS => [$precomputed['personMonthsUnit'], $precomputed['personMonthsGroup']],
            self::KEY_RENTAL_UNIT => [$precomputed['relevantUnitsUnit'], $precomputed['relevantUnitsGroup']],
            default => [null, null],
        };

        if ($unit === null) {
            return null;
        }

        return $group > 0 ? $unit / $group : 0.0;
    }

    /**
     * Abrechnungsrelevante Kostenzeilen einer Abfrage im Abrechnungsintervall, ohne die
     * Zeilen von Rechnungen, die über die Betriebskostenabrechnung verrechnet werden
     * (keine Ausgabe des Vermieters, siehe Klassenkommentar), und ohne Zeilen, die erst
     * nach heute fällig werden.
     *
     * @return Collection<int, Cost>
     */
    private function relevantCosts($query, BillingInterval $billingInterval): Collection
    {
        return $query->where('billing_interval_id', $billingInterval->id)
            ->whereDoesntHave(self::INVOICE_RELATION, fn ($invoice) => $invoice->where(Invoice::FIELD_SETTLED_VIA_BILLING, true))
            ->whereDate(self::PERIOD_DATE, '<=', Carbon::today())
            ->with('costCategory')
            ->get()
            ->filter(fn (Cost $cost) => $cost->costCategory->is_relevant_for_billing)
            ->values();
    }

    /**
     * Einnahmen einer Verwaltungseinheit: je abgerechnetem Mietvertrag eine Zeile, dazu
     * die Forderungen ihrer Leerstände.
     *
     * @param  array<string, mixed>  $precomputed
     * @return Collection<int, array{label: string, managementUnit: string, vacancy: bool, advances: float, bookedClaims: float, openClaims: float, calculated: bool}>
     */
    private function incomeOf(ManagementGroup $managementGroup, ManagementUnit $managementUnit, BillingInterval $billingInterval, array $precomputed): Collection
    {
        $unitLabel = $this->unitLabel($managementUnit);

        $leaseRows = $this->resolver->forInterval($managementUnit, $billingInterval)
            ->map(fn (array $entry) => $this->leaseIncome($managementGroup, $managementUnit, $billingInterval, $precomputed, $entry, $unitLabel));

        return $leaseRows->concat($this->vacancyIncome($managementUnit, $billingInterval, $unitLabel))->values();
    }

    /**
     * @param  array<string, mixed>  $precomputed
     * @param  array<string, mixed>  $entry  BillingStatementLeaseResolver::forInterval()
     * @return array{label: string, managementUnit: string, vacancy: bool, advances: float, bookedClaims: float, openClaims: float, calculated: bool}
     */
    private function leaseIncome(ManagementGroup $managementGroup, ManagementUnit $managementUnit, BillingInterval $billingInterval, array $precomputed, array $entry, string $unitLabel): array
    {
        $leaseIds = $entry['absorbedLeases']->pluck('id');
        $claims = SettlementClaim::whereIn('lease_id', $leaseIds)
            ->where('billing_interval_id', $billingInterval->id)
            ->get(['amount', 'booking_date']);

        $openClaims = $this->sumClaims($claims, open: true);
        // Vor dem Ende des Abrechnungszeitraums gibt es noch keine Abrechnung: Ein Saldo
        // zöge die Soll-Vorauszahlungen des ganzen Zeitraums ab, obwohl sie noch nicht
        // fällig sind.
        $calculated = $claims->isEmpty() && $this->hasEnded($billingInterval);

        if ($calculated) {
            $allocated = $this->costAllocation->allocateForLease(
                $managementGroup, $managementUnit, $entry['rentalUnit'], $entry['lease'], $billingInterval,
                $entry['periodStart'], $entry['periodEnd'], $precomputed,
            );
            $openClaims = BillingBalance::result($allocated['total'], $entry);
        }

        return [
            'label' => "{$entry['tenantNames']} – {$entry['rentalUnit']->label()}",
            'managementUnit' => $unitLabel,
            'vacancy' => false,
            // Gebuchte Sondervorauszahlungen des Intervalls sind ebenfalls Vorauszahlungen.
            'advances' => round($this->bookedAdvances($entry['absorbedLeases'], $entry['periodStart'], $entry['periodEnd']) + $entry['totalSpecialAdvance'], MONEY_DECIMALS),
            'bookedClaims' => $this->sumClaims($claims, open: false),
            'openClaims' => abs($openClaims) < self::ZERO_TOLERANCE ? 0.0 : $openClaims,
            'calculated' => $calculated,
        ];
    }

    /** Ist der (letzte Tag des) Abrechnungszeitraum(s) erreicht? */
    private function hasEnded(BillingInterval $billingInterval): bool
    {
        return $billingInterval->end_date->lte(Carbon::today());
    }

    /**
     * Forderungen der Leerstände (an der Mieteinheit statt an einem Mietvertrag), je
     * abrechnungsrelevanter Mieteinheit eine Zeile – nur, wenn es welche gibt.
     *
     * @return Collection<int, array{label: string, managementUnit: string, vacancy: bool, advances: float, bookedClaims: float, openClaims: float, calculated: bool}>
     */
    private function vacancyIncome(ManagementUnit $managementUnit, BillingInterval $billingInterval, string $unitLabel): Collection
    {
        $rentalUnits = $managementUnit->rentalUnits->where('is_relevant_for_billing', true)->keyBy('id');

        return SettlementClaim::whereIn('rental_unit_id', $rentalUnits->keys())
            ->where('billing_interval_id', $billingInterval->id)
            ->get(['rental_unit_id', 'amount', 'booking_date'])
            ->groupBy('rental_unit_id')
            ->map(fn (Collection $claims, int|string $rentalUnitId) => [
                'label' => __('Leerstand').' – '.$rentalUnits[$rentalUnitId]->label(),
                'managementUnit' => $unitLabel,
                'vacancy' => true,
                'advances' => 0.0,
                'bookedClaims' => $this->sumClaims($claims, open: false),
                'openClaims' => $this->sumClaims($claims, open: true),
                'calculated' => false,
            ])
            ->values();
    }

    /**
     * @param  Collection<int, SettlementClaim>  $claims
     */
    private function sumClaims(Collection $claims, bool $open): float
    {
        return round((float) $claims->filter(fn (SettlementClaim $claim) => $claim->isOpen() === $open)->sum('amount'), MONEY_DECIMALS);
    }

    /**
     * Gebuchte Betriebskostenvorauszahlungen der Mietverträge für die Monate des
     * abgerechneten Zeitraums. Eine Mietzahlung enthält auch die Vorauszahlung
     * gekoppelter Mietverträge (z. B. eines Stellplatzes, RentPaymentGenerator); die
     * gehört nicht in diese Abrechnung und wird abgezogen.
     *
     * @param  Collection<int, Lease>  $leases
     */
    private function bookedAdvances(Collection $leases, Carbon $periodStart, Carbon $periodEnd): float
    {
        $payments = RentPayment::whereIn('lease_interval_id', LeaseInterval::whereIn('lease_id', $leases->pluck('id'))->select('id'))
            ->whereNotNull('booking_date')
            ->where('period_date', '>=', $periodStart->copy()->startOfMonth()->toDateString())
            ->where('period_date', '<', $periodEnd->copy()->addDay()->toDateString())
            ->get(['period_date', 'utility_amount']);

        if ($payments->isEmpty()) {
            return 0.0;
        }

        $coupled = Lease::whereIn('coupled_to_lease_id', $leases->pluck('id'))->with('leaseIntervals')->get();

        return round((float) $payments->sum(
            fn (RentPayment $payment) => (float) ($payment->utility_amount ?? 0.0) - $this->coupledAdvance($coupled, $payment->period_date)
        ), MONEY_DECIMALS);
    }

    /**
     * Vorauszahlung der gekoppelten Mietverträge im Monat einer Mietzahlung.
     *
     * @param  Collection<int, Lease>  $coupled
     */
    private function coupledAdvance(Collection $coupled, Carbon $month): float
    {
        return (float) $coupled->sum(function (Lease $lease) use ($month) {
            $interval = $lease->leaseIntervals->first(
                fn (LeaseInterval $li) => $li->start_date->lte($month) && ($li->end_date === null || $li->end_date->gte($month))
            );

            return (float) ($interval->utility_advance_payment ?? 0.0);
        });
    }

    /**
     * Wohnfläche: Summe der Flächen der abrechnungsrelevanten Mieteinheiten.
     *
     * @param  Collection<int, ManagementUnit>  $units
     */
    private function livingArea(Collection $units): float
    {
        return (float) $units->flatMap->rentalUnits->where('is_relevant_for_billing', true)->sum('size');
    }

    private function unitLabel(ManagementUnit $managementUnit): string
    {
        return $managementUnit->description
            ?: trim("{$managementUnit->street}, {$managementUnit->postal_code} {$managementUnit->city}", ' ,');
    }

    /**
     * @param  Collection<int, array{category: string, amount: float}>  $expenses
     * @param  Collection<int, array{label: string, managementUnit: string, vacancy: bool, advances: float, bookedClaims: float, openClaims: float, calculated: bool}>  $income
     * @return array{
     *     expenses: array{categories: list<array{name: string, amount: float}>, total: float},
     *     income: array{
     *         booked: list<array{label: string, managementUnit: string, vacancy: bool, advances: float, claims: float, amount: float}>,
     *         bookedTotal: float,
     *         open: list<array{label: string, managementUnit: string, vacancy: bool, calculated: bool, amount: float}>,
     *         openTotal: float,
     *         total: float
     *     },
     *     difference: float,
     *     livingArea: float,
     *     months: float,
     *     costPerSquareMeterMonth: float|null
     * }
     */
    private function summary(Collection $expenses, Collection $income, float $livingArea, BillingInterval $billingInterval): array
    {
        $categories = $expenses->groupBy('category')
            ->map(fn (Collection $rows, string $name) => ['name' => $name, 'amount' => round((float) $rows->sum('amount'), MONEY_DECIMALS)])
            ->sortBy('name')
            ->values();
        $expenseTotal = round((float) $categories->sum('amount'), MONEY_DECIMALS);

        $booked = $income
            ->reject(fn (array $row) => $row['vacancy'] && $row['bookedClaims'] === 0.0)
            ->map(fn (array $row) => [
                'label' => $row['label'],
                'managementUnit' => $row['managementUnit'],
                'vacancy' => $row['vacancy'],
                'advances' => $row['advances'],
                'claims' => $row['bookedClaims'],
                'amount' => round($row['advances'] + $row['bookedClaims'], MONEY_DECIMALS),
            ])->values();
        $open = $income
            ->reject(fn (array $row) => $row['openClaims'] === 0.0)
            ->map(fn (array $row) => [
                'label' => $row['label'],
                'managementUnit' => $row['managementUnit'],
                'vacancy' => $row['vacancy'],
                'calculated' => $row['calculated'],
                'amount' => $row['openClaims'],
            ])->values();

        $bookedTotal = round((float) $booked->sum('amount'), MONEY_DECIMALS);
        $openTotal = round((float) $open->sum('amount'), MONEY_DECIMALS);
        $incomeTotal = round($bookedTotal + $openTotal, MONEY_DECIMALS);
        $months = round($this->months($billingInterval), MONEY_DECIMALS);

        return [
            'expenses' => ['categories' => $categories->all(), 'total' => $expenseTotal],
            'income' => [
                'booked' => $booked->all(),
                'bookedTotal' => $bookedTotal,
                'open' => $open->all(),
                'openTotal' => $openTotal,
                'total' => $incomeTotal,
            ],
            'difference' => round($expenseTotal - $incomeTotal, MONEY_DECIMALS),
            'livingArea' => $livingArea,
            'months' => $months,
            'costPerSquareMeterMonth' => $livingArea > 0 && $months > 0
                ? round($expenseTotal / $livingArea / $months, MONEY_DECIMALS)
                : null,
        ];
    }

    /**
     * Monate des Abrechnungsintervalls, wie in der Abrechnung selbst gezählt
     * (BillingStatementController: üblicherweise 12).
     */
    private function months(BillingInterval $billingInterval): float
    {
        return (float) $billingInterval->start_date->diffInMonths($billingInterval->end_date->copy()->addDay());
    }
}
