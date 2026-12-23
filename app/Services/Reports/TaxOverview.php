<?php

namespace App\Services\Reports;

use App\Models\Cost;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Services\Depreciation\DepreciationOverview;
use App\Services\FinancialOverviewService;
use App\Services\Payments\PaymentShares;
use App\Services\RentPaymentGenerator;
use Illuminate\Support\Collection;

/**
 * Steuerübersicht einer Verwaltungsgruppe (Konzept.md "### Steuerübersicht"):
 * Mieteinnahmen je Etage (mit Nach- und Rückzahlungen), Werbungskosten der
 * steuerrelevanten Kategorien – nur tatsächlich gebuchte Beträge eines Jahres – und die
 * Absetzung für Abnutzung der Anlagegüter (DepreciationOverview, nach Anschaffungsdatum
 * statt Zahlung).
 * Gemeinsam für die Webseite und die API.
 */
class TaxOverview
{
    /** Beziehungen jeder Kostenzeile, die die Werbungskosten-Tabelle braucht. */
    private const COST_RELATIONS = ['costCategory', 'billingInterval', 'invoice.invoiceIssuer', 'invoice.invoiceIssuerAccount'];

    /** Datum, nach dem die Werbungskosten einem Monat zugeordnet werden: das Zahlungsdatum. */
    private const EXPENSE_DATE_FIELD = PaymentShares::PAID_ON;

    public function __construct(
        private readonly FinancialOverviewService $overview,
        private readonly RentPaymentGenerator $rentPaymentGenerator,
        private readonly PaymentShares $paymentShares,
        private readonly DepreciationOverview $depreciation,
    ) {}

    /**
     * @return array{income: array<string, mixed>, expenses: array<string, mixed>, depreciation: array<string, mixed>, total_expenses: float}
     */
    public function for(ManagementGroup $managementGroup, int $year): array
    {
        $managementGroup->load('managementUnits.rentalUnits.leases.tenants', 'managementUnits.rentalUnits.leases.leaseIntervals');
        $leases = $managementGroup->managementUnits->flatMap->rentalUnits->flatMap->leases;

        // Setzt rentPayments an den Intervallen – loadMissing lädt sie nicht noch einmal.
        $this->rentPaymentGenerator->generateMany($leases->flatMap->leaseIntervals);

        $managementGroup->loadMissing(
            'managementUnits.rentalUnits.leases.leaseIntervals.rentPayments',
            'managementUnits.rentalUnits.leases.settlementClaims',
            'managementUnits.rentalUnits.leases.specialAdvancePayments'
        );
        $leases = $managementGroup->managementUnits->flatMap->rentalUnits->flatMap->leases;

        $expenses = $this->overview->expensesByCategory($this->taxRelevantCosts($managementGroup, $year), $year, self::EXPENSE_DATE_FIELD);
        $depreciation = $this->depreciation->for($managementGroup, $year);

        return [
            'income' => $this->overview->taxOverviewIncomeByFloor($leases, $year),
            'expenses' => $expenses,
            'depreciation' => $depreciation,
            // Werbungskosten einschließlich AfA und abgesetzter Restbuchwerte.
            'total_expenses' => round($expenses['grandTotal'] + $depreciation['total'], MONEY_DECIMALS),
        ];
    }

    /**
     * Bezahlte Anteile der Kostenzeilen steuerrelevanter Kategorien auf allen drei Ebenen
     * (Zahlungen anteilig umgelegt, Konzept.md "#### Zahlungen").
     *
     * @return Collection<int, Cost>
     */
    private function taxRelevantCosts(ManagementGroup $managementGroup, int $year): Collection
    {
        $costs = $managementGroup->costs()->with(self::COST_RELATIONS)->get()
            ->merge($managementGroup->managementUnits->flatMap(fn (ManagementUnit $managementUnit) => $managementUnit->costs()->with(self::COST_RELATIONS)->get()
                ->merge($managementUnit->rentalUnits->flatMap(
                    fn (RentalUnit $rentalUnit) => $rentalUnit->costs()->with(self::COST_RELATIONS)->get()
                ))))
            ->filter(fn (Cost $cost) => $cost->costCategory->is_tax_relevant);

        return $this->paymentShares->paidRows($costs, $year);
    }
}
