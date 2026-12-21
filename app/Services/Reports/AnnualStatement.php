<?php

namespace App\Services\Reports;

use App\Models\Cost;
use App\Models\CostCategory;
use App\Models\Group;
use App\Models\InvoicePayment;
use App\Models\Lease;
use App\Models\LeaseInterval;
use App\Models\ManagementGroup;
use App\Models\RentalUnit;
use App\Models\RentPayment;
use App\Models\SettlementClaim;
use App\Models\User;
use App\Services\FinancialOverviewService;
use App\Services\GroupOwnership\ManagementGroupCostables;
use App\Services\Payments\PaymentShares;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;

/**
 * Jahresabschluss einer Verwaltungsgruppe (Konzept.md "### Statistik", "#### Jahres
 * abschluss"): was im Jahr tatsächlich geflossen ist (Cashflow), gemeinsam für die
 * Webseite und die API.
 *
 * Je Verwaltungsgruppe oder zusammengefasst für alle Verwaltungsgruppen einer
 * Benutzergruppe.
 *
 * - Konten (nur mit aktivem Kontensystem): Stand zu Jahresbeginn und -ende und die
 *   Veränderung (Ende − Beginn) je Konto und in Summe, abgeglichen mit der Differenz der
 *   Summen (Einnahmen − Ausgaben). Die Summe der absoluten Stände sagt wenig, wenn
 *   Kredit- oder Einlagenkonten dabei sind; die Veränderung schon. Eine Abweichung
 *   erklären Salden-/Initialbuchungen, Zahlungen ohne Kategorie oder Buchungen ohne
 *   Konto.
 * - Einnahmen: Kaltmiete und Betriebskostenvorauszahlungen der Mietzahlungen mit
 *   Buchungsdatum im Jahr, Nach-/Rückzahlungen (Forderungen) mit Buchungsdatum im Jahr.
 * - Ausgaben: die Zahlungen mit Zahlungsdatum im Jahr, im Verhältnis der Kostenzeilen
 *   ihres Termins auf die Kategorien umgelegt (PaymentShares) – aller Ebenen. Gegliedert
 *   als Baum der Kategorien ("::"); alle abrechnungsrelevanten Kategorien stehen unter
 *   einem Sammelknoten "Betriebskosten". Jeder Knoten hat seine eigene Summe und die
 *   Summe einschließlich aller Unterkategorien.
 */
final class AnnualStatement
{
    /** Schlüssel der Einnahmenarten. */
    public const INCOME_RENT = 'rent';

    public const INCOME_UTILITY_ADVANCES = 'utility_advances';

    public const INCOME_SETTLEMENTS = 'settlements';

    /** Reihenfolge der Einnahmenarten. */
    private const INCOME_KEYS = [self::INCOME_RENT, self::INCOME_UTILITY_ADVANCES, self::INCOME_SETTLEMENTS];

    /** Pfad des Sammelknotens; kann keine echte Kategorie sein (beginnt mit dem Trenner). */
    public const OPERATING_COSTS_PATH = CostCategory::SEPARATOR.'operating_costs';

    public function __construct(
        private readonly FinancialOverviewService $overview,
        private readonly PaymentShares $paymentShares,
    ) {}

    /**
     * Jahresabschluss einer Verwaltungsgruppe.
     *
     * @return array{
     *     year: int,
     *     accounts: array{rows: list<array{id: int, name: string, managementGroup: string, opening: float, closing: float, change: float}>, openingTotal: float, closingTotal: float, change: float, difference: float, deviation: float}|null,
     *     income: array{rows: list<array{key: string, label: string, amount: float}>, total: float},
     *     expenses: array{categories: list<array<string, mixed>>, total: float},
     *     difference: float
     * }
     */
    public function for(ManagementGroup $managementGroup, int $year): array
    {
        return $this->forManagementGroups(new EloquentCollection([$managementGroup]), $year);
    }

    /**
     * Zusammengefasster Jahresabschluss der Verwaltungsgruppen einer Benutzergruppe – nur
     * derer, die der Betrachter sehen darf (der Administrator sieht jede Benutzergruppe,
     * aber nicht deren Verwaltungsgruppen).
     *
     * @return array<string, mixed> wie for()
     */
    public function forGroup(Group $group, User $viewer, int $year): array
    {
        $managementGroups = ManagementGroup::visibleTo($viewer)
            ->where('user_group_id', $group->id)
            ->orderBy('id')
            ->get();

        return $this->forManagementGroups($managementGroups, $year);
    }

    /**
     * Rechnet je Verwaltungsgruppe die Rohbeträge und fasst sie zusammen. Der Kontoabgleich
     * zählt nur die Verwaltungsgruppen mit aktivem Kontensystem; hat keine eins, gibt es
     * keine Konten (null).
     *
     * @param  EloquentCollection<int, ManagementGroup>  $managementGroups
     * @return array<string, mixed> wie for()
     */
    private function forManagementGroups(EloquentCollection $managementGroups, int $year): array
    {
        [$from, $until] = $this->yearRange($year);
        $incomeAmounts = array_fill_keys(self::INCOME_KEYS, 0.0);
        $categoryAmounts = [];
        $categories = [];
        $accountGroups = [];

        foreach ($managementGroups as $managementGroup) {
            $idsByType = ManagementGroupCostables::idsOf($managementGroup);
            $groupIncome = $this->incomeAmounts($idsByType, $from, $until);
            $groupExpenses = $this->categoryAmounts($idsByType, $year, $from, $until, $categories);

            foreach ($groupIncome as $key => $amount) {
                $incomeAmounts[$key] += $amount;
            }

            foreach ($groupExpenses as $categoryId => $amount) {
                $categoryAmounts[$categoryId] = ($categoryAmounts[$categoryId] ?? 0.0) + $amount;
            }

            if ($managementGroup->kontosystemEnabled()) {
                $accountGroups[] = [$managementGroup, array_sum($groupIncome) - array_sum($groupExpenses)];
            }
        }

        $income = $this->incomeRows($incomeAmounts);
        $tree = $this->categoryTree($categoryAmounts, $categories);
        $expenseTotal = round(array_sum(array_column($tree, 'total')), MONEY_DECIMALS);

        return [
            'year' => $year,
            'accounts' => $accountGroups === [] ? null : $this->accounts($accountGroups, $year),
            'income' => $income,
            'expenses' => ['categories' => $tree, 'total' => $expenseTotal],
            'difference' => round($income['total'] - $expenseTotal, MONEY_DECIMALS),
        ];
    }

    /**
     * Erster Tag des Jahres und erster Tag des Folgejahres (halboffen, damit auch als
     * Datum mit Uhrzeit gespeicherte Werte am 31.12. mitzählen).
     *
     * @return array{0: string, 1: string}
     */
    private function yearRange(int $year): array
    {
        return [
            Carbon::create($year, 1, 1)->toDateString(),
            Carbon::create($year + 1, 1, 1)->toDateString(),
        ];
    }

    /**
     * Gebuchte Einnahmen je Art (INCOME_KEYS).
     *
     * @param  array<string, list<int>>  $idsByType
     * @return array<string, float>
     */
    private function incomeAmounts(array $idsByType, string $from, string $until): array
    {
        $leaseIds = $idsByType[(new Lease)->getMorphClass()];
        $rentalUnitIds = $idsByType[(new RentalUnit)->getMorphClass()];

        $rent = RentPayment::whereIn('lease_interval_id', LeaseInterval::whereIn('lease_id', $leaseIds)->select('id'))
            ->whereNotNull('booking_date')
            ->where('booking_date', '>=', $from)
            ->where('booking_date', '<', $until)
            ->selectRaw('COALESCE(SUM(COALESCE(rent_amount, amount)), 0) AS rent, COALESCE(SUM(COALESCE(utility_amount, 0)), 0) AS utility')
            ->first();

        $settlements = SettlementClaim::where(fn ($query) => $query->whereIn('lease_id', $leaseIds)->orWhereIn('rental_unit_id', $rentalUnitIds))
            ->whereNotNull('booking_date')
            ->where('booking_date', '>=', $from)
            ->where('booking_date', '<', $until)
            ->sum('amount');

        return [
            self::INCOME_RENT => (float) $rent->rent,
            self::INCOME_UTILITY_ADVANCES => (float) $rent->utility,
            self::INCOME_SETTLEMENTS => (float) $settlements,
        ];
    }

    /**
     * @param  array<string, float>  $amounts
     * @return array{rows: list<array{key: string, label: string, amount: float}>, total: float}
     */
    private function incomeRows(array $amounts): array
    {
        $labels = [
            self::INCOME_RENT => __('Mieteinnahmen'),
            self::INCOME_UTILITY_ADVANCES => __('Betriebskostenvorauszahlungen'),
            self::INCOME_SETTLEMENTS => __('Nachzahlungen / Rückzahlungen'),
        ];
        $rows = array_map(
            fn (string $key) => ['key' => $key, 'label' => $labels[$key], 'amount' => round($amounts[$key], MONEY_DECIMALS)],
            self::INCOME_KEYS,
        );

        return ['rows' => $rows, 'total' => round(array_sum(array_column($rows, 'amount')), MONEY_DECIMALS)];
    }

    /**
     * Bezahlte Beträge je Kategorie: Zahlungen im Jahr, anteilig umgelegt (PaymentShares).
     *
     * @param  array<string, list<int>>  $idsByType
     * @param  array<int, CostCategory>  $categories  wird um die gefundenen Kategorien ergänzt
     * @return array<int, float> Kategorie-ID => Betrag
     */
    private function categoryAmounts(array $idsByType, int $year, string $from, string $until, array &$categories): array
    {
        // Nur Kostenzeilen von Rechnungen mit einer Zahlung im Jahr – die übrigen haben
        // keinen Anteil, und je Zahlung und Zeile entsteht eine Kopie.
        $paidInvoices = InvoicePayment::where('payment_date', '>=', $from)
            ->where('payment_date', '<', $until)
            ->select('invoice_id');

        $costs = ManagementGroupCostables::costs($idsByType)
            ->whereIn('invoice_id', $paidInvoices)
            ->with('costCategory')
            ->get();

        $amounts = [];

        foreach ($this->paymentShares->paidRows($costs, $year) as $row) {
            /** @var Cost $row */
            $categories[$row->cost_category_id] = $row->costCategory;
            $amounts[$row->cost_category_id] = ($amounts[$row->cost_category_id] ?? 0.0) + (float) $row->amount;
        }

        return $amounts;
    }

    /**
     * Baum der Kategorien mit Beträgen. Fehlt eine Überkategorie (sie hat selbst keine
     * Zahlung), entsteht ihr Knoten mit eigener Summe 0.
     *
     * @param  array<int, float>  $amounts  Kategorie-ID => Betrag
     * @param  array<int, CostCategory>  $categories
     * @return list<array<string, mixed>>
     */
    private function categoryTree(array $amounts, array $categories): array
    {
        $root = ['children' => []];

        foreach ($amounts as $categoryId => $amount) {
            $category = $categories[$categoryId];
            $path = explode(CostCategory::SEPARATOR, $category->name);

            if ($category->is_relevant_for_billing) {
                array_unshift($path, self::OPERATING_COSTS_PATH);
            }

            $this->addToTree($root, $path, $amount);
        }

        return $this->finishNodes($root['children'], '');
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  list<string>  $path
     */
    private function addToTree(array &$node, array $path, float $amount): void
    {
        $segment = array_shift($path);
        $node['children'][$segment] ??= ['own' => 0.0, 'children' => []];

        if ($path === []) {
            $node['children'][$segment]['own'] += $amount;

            return;
        }

        $this->addToTree($node['children'][$segment], $path, $amount);
    }

    /**
     * Setzt Name, Pfad und Summen und sortiert die Knoten nach Namen.
     *
     * @param  array<string, array<string, mixed>>  $nodes
     * @return list<array{name: string, path: string, synthetic: bool, own: float, total: float, children: list<array<string, mixed>>}>
     */
    private function finishNodes(array $nodes, string $parentPath): array
    {
        $finished = [];

        foreach ($nodes as $segment => $node) {
            $segment = (string) $segment;
            $synthetic = $segment === self::OPERATING_COSTS_PATH;
            // Der Sammelknoten ist kein Teil des Kategorienamens seiner Unterkategorien.
            $namePrefix = $parentPath === self::OPERATING_COSTS_PATH ? '' : $parentPath;
            $path = $synthetic || $namePrefix === '' ? $segment : $namePrefix.CostCategory::SEPARATOR.$segment;
            $children = $this->finishNodes($node['children'], $path);

            $finished[] = [
                'name' => $synthetic ? __('Betriebskosten') : $segment,
                'path' => $path,
                'synthetic' => $synthetic,
                'own' => round($node['own'], MONEY_DECIMALS),
                'total' => round($node['own'] + array_sum(array_column($children, 'total')), MONEY_DECIMALS),
                'children' => $children,
            ];
        }

        usort($finished, fn (array $a, array $b) => strcasecmp($a['name'], $b['name']));

        return $finished;
    }

    /**
     * Konten der Verwaltungsgruppen mit Kontensystem und Abgleich: Veränderung der
     * Kontostände im Jahr gegen die Differenz der Summen dieser Verwaltungsgruppen.
     *
     * @param  list<array{0: ManagementGroup, 1: float}>  $accountGroups  Verwaltungsgruppe und ihre Differenz
     * @return array{rows: list<array{id: int, name: string, managementGroup: string, opening: float, closing: float, change: float}>, openingTotal: float, closingTotal: float, change: float, difference: float, deviation: float}
     */
    private function accounts(array $accountGroups, int $year): array
    {
        $rows = [];
        $difference = 0.0;

        foreach ($accountGroups as [$managementGroup, $groupDifference]) {
            $managementGroup->loadMissing('accounts');
            $difference += $groupDifference;

            foreach ($this->overview->accountBalances($managementGroup, $year)['rows'] as $row) {
                $rows[] = [
                    'id' => $row['account']->id,
                    'name' => $row['account']->name,
                    'managementGroup' => (string) $managementGroup->description,
                    'opening' => $row['opening'],
                    'closing' => $row['closing'],
                    'change' => round($row['closing'] - $row['opening'], MONEY_DECIMALS),
                ];
            }
        }

        $openingTotal = round(array_sum(array_column($rows, 'opening')), MONEY_DECIMALS);
        $closingTotal = round(array_sum(array_column($rows, 'closing')), MONEY_DECIMALS);
        $change = round($closingTotal - $openingTotal, MONEY_DECIMALS);
        $difference = round($difference, MONEY_DECIMALS);

        return [
            'rows' => $rows,
            'openingTotal' => $openingTotal,
            'closingTotal' => $closingTotal,
            'change' => $change,
            'difference' => $difference,
            'deviation' => round($change - $difference, MONEY_DECIMALS),
        ];
    }
}
