<?php

namespace App\Services;

use App\Models\BillingInterval;
use App\Models\BillingTemplate;
use App\Models\Cost;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Services\Payments\PaymentShares;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Die eine Berechnung hinter der Betriebskostenabrechnung einer Verwaltungseinheit in
 * einem Abrechnungsintervall: Ergebnis und offener Saldo je Mietvertrag (BillingBalance),
 * Template-Daten und das Rendern als HTML bzw. PDF. Vorschau, PDF-/ZIP-Download
 * (BillingStatementController) und das Anlegen von Forderungen aus der Abrechnung
 * (BillingStatementClaims) verwenden sie gemeinsam – der Betrag einer so angelegten
 * Forderung ist damit genau der, der in ihrer PDF steht.
 */
class BillingStatementPdf
{
    /** Relation einer Kostenzeile zu ihrer Kostenstelle (Cost::costable()). */
    private const COSTABLE_RELATION = 'costable';

    /** Zuordnungsebenen der Buchungsübersicht, in dieser Reihenfolge. */
    private const ASSIGNMENT_LEVELS = ['Verwaltungsgruppe', 'Verwaltungseinheit', 'Mieteinheit', 'Mietvertrag'];

    /** Zeichen, die in einem Dateinamen nicht vorkommen dürfen. */
    private const UNSAFE_FILENAME_CHARACTERS = '/[\/\\\\:*?"<>|]/';

    public function __construct(
        private readonly BillingCostAllocationService $costAllocation,
        private readonly BillingTemplateRenderer $renderer,
    ) {}

    /**
     * Was je Abrechnung nur einmal zu berechnen ist (siehe
     * BillingCostAllocationService::precomputeForStatement()) – für mehrere Abrechnungen
     * derselben Verwaltungseinheit (ZIP, Forderungen) wiederverwendbar.
     *
     * @return array<string, mixed>
     */
    public function precompute(ManagementUnit $managementUnit, BillingInterval $billingInterval): array
    {
        $managementGroup = $managementUnit->managementGroup;
        $managementGroup->loadMissing('managementUnits.rentalUnits.leases.leaseIntervals');

        return $this->costAllocation->precomputeForStatement($managementGroup, $managementUnit, $billingInterval);
    }

    /**
     * Ergänzt die Einträge (BillingStatementLeaseResolver::forInterval() bzw.
     * BillingCostAllocationService::vacancyLeaseEntries()) um umgelegte Kosten, Ergebnis,
     * offenen Saldo und den Vorschlag für eine neue Vorauszahlung.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @param  array<string, mixed>|null  $precomputed  aus precompute(); ohne wird es berechnet
     * @return Collection<int, array<string, mixed>>
     */
    public function withBalances(ManagementUnit $managementUnit, BillingInterval $billingInterval, Collection $entries, ?array $precomputed = null): Collection
    {
        $precomputed ??= $this->precompute($managementUnit, $billingInterval);
        $managementGroup = $managementUnit->managementGroup;

        // Anzahl der Monate im Abrechnungsintervall (üblicherweise 12), Nenner für den
        // Vorschlag einer neuen monatlichen Betriebskostenvorauszahlung unten.
        $billingIntervalMonths = $this->intervalMonths($billingInterval);

        return $entries->map(function ($entry) use ($managementGroup, $managementUnit, $billingInterval, $precomputed, $billingIntervalMonths) {
            $allocatedCosts = $this->costAllocation->allocateForLease(
                $managementGroup, $managementUnit, $entry['rentalUnit'], $entry['lease'], $billingInterval,
                $entry['periodStart'], $entry['periodEnd'], $precomputed
            );
            $result = BillingBalance::result($allocatedCosts['total'], $entry);

            return [
                ...$entry,
                'allocatedCosts' => $allocatedCosts,
                // Ergebnis der Abrechnung: Nachzahlung (positiv) bzw. Rückerstattung
                // (negativ) gegenüber den Vorauszahlungen und gebuchten
                // Sondervorauszahlungen dieses Mietvertrags (BillingBalance).
                'result' => $result,
                // Noch offen: das Ergebnis abzüglich der schon gebuchten Forderungen
                // dieses Abrechnungsintervalls – das, was jetzt zu zahlen ist.
                'balance' => BillingBalance::outstanding($result, $entry),
                // Vorschlag für eine neue monatliche Betriebskostenvorauszahlung, auf
                // Basis der tatsächlichen Abrechnung dieses Mietvertrags (siehe
                // BillingCostAllocationService::suggestedMonthlyUtilityAdvance()).
                // "Mietdauer" (Konzept.md Regel b) = Monate seit Vertragsbeginn bis zum
                // Ende dieses Abrechnungsintervalls, unabhängig vom Intervallbeginn.
                'suggestedUtilityAdvance' => $this->costAllocation->suggestedMonthlyUtilityAdvance(
                    $allocatedCosts['total'], (float) $entry['rentalUnit']->size, $billingIntervalMonths,
                    $entry['currentUtilityAdvance'], max(0, (int) $entry['lease']->start_date->diffInMonths($billingInterval->end_date))
                ),
            ];
        });
    }

    /**
     * Abrechnung der Einträge als HTML.
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     */
    public function renderHtml(ManagementUnit $managementUnit, BillingInterval $billingInterval, Collection $entries): string
    {
        $prepared = $this->prepare($managementUnit, $billingInterval, $entries);

        return $this->renderer->render($prepared['template']->content, $prepared['template']->header, $prepared['template']->footer, $prepared['data'], $prepared['template']->css_content);
    }

    /**
     * Abrechnung der Einträge als PDF (Inhalt der Datei).
     *
     * @param  Collection<int, array<string, mixed>>  $entries
     * @param  array<string, mixed>|null  $precomputed  aus precompute()
     */
    public function renderPdf(ManagementUnit $managementUnit, BillingInterval $billingInterval, Collection $entries, ?array $precomputed = null): string
    {
        $prepared = $this->prepare($managementUnit, $billingInterval, $entries, $precomputed);

        return $this->renderer->renderPdf($prepared['template']->content, $prepared['template']->header, $prepared['template']->footer, $prepared['data'], $prepared['template']->css_content);
    }

    /**
     * Dateiname der Einzelabrechnung eines Mietvertrags:
     * "{Abrechnungsjahr}__Betriebskostenabrechnung__{Mietername}.pdf".
     */
    public static function leaseFilename(BillingInterval $billingInterval, string $tenantNames): string
    {
        $year = $billingInterval->start_date->year;
        $safeName = str_replace(' ', '_', preg_replace(self::UNSAFE_FILENAME_CHARACTERS, '-', $tenantNames));

        return "{$year}__Betriebskostenabrechnung__{$safeName}.pdf";
    }

    /**
     * Builds the template + data pair shared by both the HTML preview and the PDF
     * export – kept separate from the actual rendering (BillingTemplateRenderer::
     * render() vs. renderPdf()) so both output modes reuse the exact same computed
     * numbers.
     *
     * @param  Collection<int, array{lease: Lease, tenants: Collection, tenantNames: string, rentalUnit: RentalUnit, periodStart: Carbon, periodEnd: Carbon, days: int}>  $entries
     * @param  array<string, mixed>|null  $precomputed
     * @return array{template: BillingTemplate, data: array<string, mixed>}
     */
    private function prepare(ManagementUnit $managementUnit, BillingInterval $billingInterval, Collection $entries, ?array $precomputed = null): array
    {
        $managementGroup = $managementUnit->managementGroup;
        $precomputed ??= $this->precompute($managementUnit, $billingInterval);
        $leases = $this->withBalances($managementUnit, $billingInterval, $entries, $precomputed);

        $template = $this->template($managementGroup);

        abort_if($template === null, 404, 'Kein Betriebskostenabrechnung-Template hinterlegt.');

        $allCosts = $managementUnit->costs()->with('costCategory')
            ->where('billing_interval_id', $billingInterval->id)
            ->get()
            ->merge($managementUnit->rentalUnits->flatMap(
                fn ($ru) => $ru->costs()->with('costCategory')->where('billing_interval_id', $billingInterval->id)->get()
            ))
            ->filter(fn ($cost) => $cost->costCategory->is_relevant_for_billing)
            ->values();

        $costsByCategory = $allCosts->groupBy(fn ($cost) => $cost->costCategory->name)
            ->map(fn ($costs) => $costs->sum('amount'));

        $costsByMonth = $allCosts->groupBy(fn ($cost) => $cost->period_date->format('Y-m'))
            ->sortKeys()
            ->map(fn ($costs) => [
                'label' => $costs->first()->period_date->locale('de')->translatedFormat('F Y'),
                'amount' => $costs->sum('amount'),
            ]);

        $bookingsByLevel = $this->bookingsByAssignmentLevel($managementGroup, $managementUnit, $billingInterval, $leases);

        $data = [
            'managementGroup' => $managementGroup,
            'managementUnit' => $managementUnit,
            'billingInterval' => $billingInterval,
            'landlord' => $managementGroup->effectiveLandlord(),
            'leases' => $leases,
            'costsByCategory' => $costsByCategory,
            'costsByMonth' => $costsByMonth,
            // $headerImage, $footerImage, $images: embedded as data URIs (not plain
            // storage URLs) – mPDF doesn't fetch "remote" URLs, see FileStorage::dataUri().
            ...$template->imageVariables(),
            'managementUnitTotalArea' => $precomputed['areaUnit'],
            'managementGroupTotalArea' => $precomputed['areaGroup'],
            // Anzahl der abrechnungsrelevanten Mieteinheiten – Nenner des Abrechnungsschlüssels
            // "Mieteinheit" und im Template verfügbar (Konzept "Abrechnungsschlüssel Mieteinheit").
            'managementUnitRelevantUnits' => $precomputed['relevantUnitsUnit'],
            'managementGroupRelevantUnits' => $precomputed['relevantUnitsGroup'],
            'managementUnitPersonMonths' => $precomputed['personMonthsUnit'],
            'managementGroupPersonMonths' => $precomputed['personMonthsGroup'],
            'billingIntervalDays' => $billingInterval->start_date->diffInDays($billingInterval->end_date) + 1,
            'billingIntervalMonths' => $this->intervalMonths($billingInterval),
            'bookingsByLevel' => $bookingsByLevel,
        ];

        return ['template' => $template, 'data' => $data];
    }

    /**
     * Template der Abrechnung: das der Verwaltungsgruppe, sonst das Standard-Template;
     * null, wenn es keines gibt.
     */
    public function template(ManagementGroup $managementGroup): ?BillingTemplate
    {
        return $managementGroup->defaultBillingTemplate
            ?? BillingTemplate::where('is_default', true)->first();
    }

    private function intervalMonths(BillingInterval $billingInterval): float|int
    {
        return $billingInterval->start_date->diffInMonths($billingInterval->end_date->copy()->addDay());
    }

    /**
     * Konzept.md "#### Template": "alle relevanten Buchungen mit (Buchungsdatum, Betrag,
     * Empfänger und Beschreibung) gruppiert nach Zuordnungsebene und danach nach
     * Kategorie. Wenn eine Zuordnungsebene keine Einträge hat wird sie weggelassen.
     * Ebenso, wenn eine Kategorie keine Einträge hat." Gathers the paid shares (je
     * Zahlung ihres Termins anteilig, PaymentShares) of every abrechnungsrelevante
     * Kostenzeile across all four Stufen
     * (Verwaltungsgruppe, Verwaltungseinheit, jede Mieteinheit, jeder in diesem
     * Abrechnungsintervall relevante Mietvertrag), then groups them level -> Kategorie
     * -> Buchungen, in this fixed Stufen-Reihenfolge; a level/Kategorie without any
     * Buchung is simply absent from the result rather than an empty group.
     *
     * @param  Collection<int, array{lease: Lease}>  $leases
     * @return Collection<string, Collection<string, Collection<int, array{date: Carbon, issuer: string, description: string, amount: float}>>>
     */
    private function bookingsByAssignmentLevel(ManagementGroup $managementGroup, ManagementUnit $managementUnit, BillingInterval $billingInterval, Collection $leases): Collection
    {
        // chaperone(): jede Zeile kennt ihre Kostenstelle (für assignmentLevelLabel())
        // ohne eigene Abfrage – es ist ja das Model, über das geladen wird.
        $withInvoiceIssuer = fn ($query) => $query
            ->chaperone(self::COSTABLE_RELATION)
            ->with('costCategory', 'invoice.invoiceIssuer')
            ->where('billing_interval_id', $billingInterval->id);

        $costs = collect()
            ->merge($withInvoiceIssuer($managementGroup->costs())->get())
            ->merge($withInvoiceIssuer($managementUnit->costs())->get())
            ->merge($managementUnit->rentalUnits->flatMap(fn ($ru) => $withInvoiceIssuer($ru->costs())->get()))
            ->merge($leases->flatMap(fn ($entry) => $withInvoiceIssuer($entry['lease']->costs())->get()))
            ->filter(fn (Cost $cost) => $cost->costCategory->is_relevant_for_billing);

        $rows = app(PaymentShares::class)->paidRows($costs)
            ->sortBy(fn (Cost $cost) => $cost->getAttribute(PaymentShares::PAID_ON)->toDateString())
            ->map(fn (Cost $cost) => [
                'level' => $cost->assignmentLevelLabel(),
                'category' => $cost->costCategory->name,
                'date' => $cost->getAttribute(PaymentShares::PAID_ON),
                'issuer' => $cost->invoice?->invoiceIssuer?->fullName() ?? '–',
                'description' => $cost->invoice?->description ?: ($cost->note ?? ''),
                'amount' => (float) $cost->amount,
            ]);

        return collect(self::ASSIGNMENT_LEVELS)
            ->mapWithKeys(fn ($level) => [$level => $rows->where('level', $level)])
            ->filter(fn ($levelRows) => $levelRows->isNotEmpty())
            ->map(fn ($levelRows) => $levelRows->groupBy('category'));
    }
}
