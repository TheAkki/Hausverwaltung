<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\BillingStatementController;
use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\BillingInterval;
use App\Models\Invoice;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Services\Accounts\AccountStatement;
use App\Services\FinancialOverviewService;
use App\Services\Reports\TaxOverview;
use App\Services\UnassignedBookingFinder;
use App\Services\UnassignedPaymentFinder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * "Berichte erstellen" (Konzept.md "## API"): liefert dieselbe Betriebskosten
 * abrechnung wie die Web-Oberfläche – als JSON-Rohdaten (Einnahmen/Ausgaben, siehe
 * FinancialOverviewService) oder als fertige PDF-Abrechnung. Die PDF-Generierung
 * selbst delegiert an BillingStatementController, um dessen bestehende Berechnung
 * (BillingCostAllocationService, BillingTemplateRenderer) nicht zu duplizieren.
 * Dazu kommen Steuerübersicht, Kontoübersicht (Grob- und Feinübersicht) und die nicht
 * zugeordneten Buchungen – jeweils mit derselben Logik wie die Webseiten.
 */
class ReportController extends Controller
{
    /** Erlaubtes Berichtsjahr (Anfrage-Parameter "year", Standard: laufendes Jahr). */
    private const YEAR_MIN = 1900;

    private const YEAR_MAX = 2200;

    /** Felder eines Kontos in den Kontoberichten. */
    private const ACCOUNT_FIELDS = ['id', 'name', 'description', 'is_default', 'start_date', 'initial_balance'];

    /** Felder einer Rechnung in der Liste der nicht zugeordneten Buchungen. */
    private const INVOICE_FIELDS = ['id', 'invoice_number', 'invoice_date', 'description', 'amount', 'periodicity'];

    /** Felder einer Zahlung ohne Kategorie (Datumsfelder und Betrag setzt unassignedPayments()). */
    private const PAYMENT_FIELDS = ['id', 'account_id'];

    /**
     * Rohdaten-Bericht: Einnahmen je Mieteinheitstyp und Ausgaben je Kategorie einer
     * Verwaltungsgruppe für ein gegebenes Jahr (Default: laufendes Jahr).
     */
    public function financialOverview(Request $request, ManagementGroup $managementGroup, FinancialOverviewService $overview): JsonResponse
    {
        $this->authorize('view', $managementGroup);

        $year = (int) $request->query('year', now()->year);

        $managementGroup->load('managementUnits.rentalUnits.leases.leaseIntervals');

        $leases = $managementGroup->managementUnits->flatMap->rentalUnits->flatMap->leases;
        $income = $overview->incomeByRentalUnitType($leases, $year);

        $costs = $managementGroup->costs()->with('costCategory')->get()
            ->merge($managementGroup->managementUnits->flatMap(function (ManagementUnit $managementUnit) {
                return $managementUnit->costs()->with('costCategory')->get()
                    ->merge($managementUnit->rentalUnits->flatMap(
                        fn ($rentalUnit) => $rentalUnit->costs()->with('costCategory')->get()
                    ));
            }));
        $expenses = $overview->expensesByCategory($costs, $year);

        return response()->json([
            'year' => $year,
            'income' => $income,
            'expenses' => $expenses,
        ]);
    }

    /**
     * Kombinierte Betriebskostenabrechnung einer Verwaltungseinheit (alle
     * abrechnungsrelevanten Mieter plus Leerstände) als PDF-Download.
     */
    public function statementPdf(ManagementUnit $managementUnit, BillingInterval $billingInterval): Response
    {
        return app()->call([app(BillingStatementController::class), 'pdf'], [
            'managementUnit' => $managementUnit,
            'billingInterval' => $billingInterval,
        ]);
    }

    /**
     * Einzelabrechnung eines Mietvertrags als PDF-Download.
     */
    public function leaseStatementPdf(ManagementUnit $managementUnit, BillingInterval $billingInterval, Lease $lease): Response
    {
        return app()->call([app(BillingStatementController::class), 'pdfLease'], [
            'managementUnit' => $managementUnit,
            'billingInterval' => $billingInterval,
            'lease' => $lease,
        ]);
    }

    /**
     * Alle Einzelabrechnungen einer Verwaltungseinheit als ZIP-Download.
     */
    public function statementZip(ManagementUnit $managementUnit, BillingInterval $billingInterval): BinaryFileResponse
    {
        return app()->call([app(BillingStatementController::class), 'zip'], [
            'managementUnit' => $managementUnit,
            'billingInterval' => $billingInterval,
        ]);
    }

    /**
     * Steuerübersicht: Mieteinnahmen je Etage und Werbungskosten eines Jahres.
     */
    public function taxOverview(Request $request, ManagementGroup $managementGroup, TaxOverview $taxOverview): JsonResponse
    {
        $this->authorize('view', $managementGroup);
        $year = $this->year($request);

        return response()->json(['year' => $year, ...$taxOverview->for($managementGroup, $year)]);
    }

    /**
     * Kontoübersicht (Grobübersicht): Stand je Konto zu Jahresbeginn, Veränderung je
     * Monat und Stand am Jahresende.
     */
    public function accountOverview(Request $request, ManagementGroup $managementGroup, FinancialOverviewService $overview): JsonResponse
    {
        $this->authorizeKontosystem($managementGroup);
        $year = $this->year($request);

        $managementGroup->load('accounts');
        $balances = $overview->accountBalances($managementGroup, $year);
        $balances['rows'] = array_map(
            fn (array $row) => [...$row, 'account' => $row['account']->only(self::ACCOUNT_FIELDS)],
            array_values($balances['rows']),
        );

        return response()->json(['year' => $year, ...$balances]);
    }

    /**
     * Feinübersicht eines Kontos: jede Buchung des Zeitraums mit dem Stand danach.
     */
    public function accountStatement(Request $request, Account $account, AccountStatement $statement): JsonResponse
    {
        $this->authorizeKontosystem($account->managementGroup);

        [$from, $to] = AccountStatement::range($request->validate(AccountStatement::RANGE_RULES));
        $result = $statement->for($account, $from, $to);
        $labels = $result['labels'];
        unset($result['labels']);

        $result['entries'] = array_map(fn (array $entry) => [
            ...$entry,
            'label' => $labels[$entry['type'].':'.$entry['id']]['label'] ?? null,
            'detail' => $labels[$entry['type'].':'.$entry['id']]['detail'] ?? null,
        ], $result['entries']);

        return response()->json(['account' => $account->only(self::ACCOUNT_FIELDS), ...$result]);
    }

    /**
     * Nicht zugeordnete Buchungen: Rechnungen, deren gebuchte Kostenzeilen zu einem
     * Termin nicht zum Rechnungsbetrag passen.
     */
    public function unassignedBookings(Request $request, UnassignedBookingFinder $finder): JsonResponse
    {
        return response()->json($finder->find($request->user())->map(fn (array $row) => [
            ...$row,
            'invoice' => $this->invoiceSummary($row['invoice']),
        ])->all());
    }

    /**
     * Zahlungen ohne Kategorie: ihr Termin hat keine Kostenzeile (mehr), sie fehlen in
     * den Auswertungen nach Kategorie.
     */
    public function unassignedPayments(Request $request, UnassignedPaymentFinder $finder): JsonResponse
    {
        return response()->json($finder->find($request->user())->map(fn (array $row) => [
            'invoice' => $this->invoiceSummary($row['invoice']),
            'payment' => [
                ...$row['payment']->only(self::PAYMENT_FIELDS),
                'period_date' => $row['payment']->period_date->toDateString(),
                'payment_date' => $row['payment']->payment_date->toDateString(),
                'amount' => (float) $row['payment']->amount,
                'account' => $row['payment']->account?->name,
            ],
        ])->all());
    }

    /**
     * @return array<string, mixed>
     */
    private function invoiceSummary(Invoice $invoice): array
    {
        return [
            ...$invoice->only(self::INVOICE_FIELDS),
            'invoice_issuer' => $invoice->invoiceIssuer?->fullName(),
            'costable' => $invoice->costable_type !== null ? $invoice->costable_type.':'.$invoice->costable_id : null,
        ];
    }

    private function year(Request $request): int
    {
        $validated = $request->validate(['year' => ['nullable', 'integer', 'min:'.self::YEAR_MIN, 'max:'.self::YEAR_MAX]]);

        return (int) ($validated['year'] ?? now()->year);
    }

    private function authorizeKontosystem(ManagementGroup $managementGroup): void
    {
        $this->authorize('view', $managementGroup);
        abort_unless($managementGroup->kontosystemEnabled(), 404, __(
            'In der Verwaltungsgruppe „:management_group“ ist das Kontensystem nicht aktiviert.',
            ['management_group' => $managementGroup->description],
        ));
    }
}
