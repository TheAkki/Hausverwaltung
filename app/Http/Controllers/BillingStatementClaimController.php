<?php

namespace App\Http\Controllers;

use App\Enums\StatementClaimAction;
use App\Models\BillingInterval;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Services\BillingStatementClaims\BillingStatementClaims;
use App\Services\BillingStatementClaims\StatementClaimPlanItem;
use App\Services\BillingStatementPdf;
use App\Support\PageSection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\View\View;

/**
 * Forderungen aus der Betriebskostenabrechnung anlegen – für einen einzelnen Mieter,
 * eine Verwaltungseinheit oder alle Verwaltungseinheiten einer Verwaltungsgruppe. Erst eine Vorschau (was je
 * Mietvertrag geschieht), dann das Anlegen; der Plan wird dabei neu berechnet, nicht
 * aus dem Formular übernommen. Regeln: BillingStatementClaims.
 *
 * Nur mit Schreibrecht: Ein Viewer darf die Abrechnung herunterladen, aber keine
 * Forderungen anlegen.
 */
class BillingStatementClaimController extends Controller
{
    /** Sitzungsschlüssel der Zusammenfassung nach dem Anlegen. */
    public const STATUS = 'billing-statement-claims-status';

    public function previewUnit(ManagementUnit $managementUnit, BillingInterval $billingInterval, BillingStatementClaims $claims, BillingStatementPdf $statement): View
    {
        $this->authorizeFor($managementUnit->managementGroup, $billingInterval, $managementUnit);

        return $this->preview(
            $claims->planForUnit($managementUnit, $billingInterval),
            $billingInterval,
            $managementUnit->managementGroup,
            $statement,
            route('billing-statement-claims.unit.store', [$managementUnit, $billingInterval]),
            route('management-units.show', $managementUnit).'#'.PageSection::unitBillingInterval($billingInterval->id),
            $managementUnit->street.', '.$managementUnit->postal_code.' '.$managementUnit->city,
        );
    }

    public function storeUnit(ManagementUnit $managementUnit, BillingInterval $billingInterval, BillingStatementClaims $claims, BillingStatementPdf $statement): RedirectResponse
    {
        $this->authorizeFor($managementUnit->managementGroup, $billingInterval, $managementUnit);
        $this->ensureTemplate($statement, $managementUnit->managementGroup);

        $counts = $claims->apply($claims->planForUnit($managementUnit, $billingInterval), $billingInterval);

        // Zurück zum aufgeklappten Abrechnungsintervall (open-details-for-hash.js).
        return redirect()->route('management-units.show', $managementUnit)
            ->withFragment(PageSection::unitBillingInterval($billingInterval->id))
            ->with(self::STATUS, self::summary($counts));
    }

    public function previewLease(ManagementUnit $managementUnit, BillingInterval $billingInterval, Lease $lease, BillingStatementClaims $claims, BillingStatementPdf $statement): View
    {
        $plan = $this->leasePlan($managementUnit, $billingInterval, $lease, $claims);

        return $this->preview(
            $plan,
            $billingInterval,
            $managementUnit->managementGroup,
            $statement,
            route('billing-statement-claims.lease.store', [$managementUnit, $billingInterval, $lease]),
            route('management-units.show', $managementUnit).'#'.PageSection::unitBillingLease($billingInterval->id, $lease->id),
            $lease->tenantNames(),
        );
    }

    public function storeLease(ManagementUnit $managementUnit, BillingInterval $billingInterval, Lease $lease, BillingStatementClaims $claims, BillingStatementPdf $statement): RedirectResponse
    {
        $plan = $this->leasePlan($managementUnit, $billingInterval, $lease, $claims);
        $this->ensureTemplate($statement, $managementUnit->managementGroup);

        $counts = $claims->apply($plan, $billingInterval);

        // Zurück zur Zeile des Mieters, mit aufgeklapptem Abrechnungsintervall (open-details-for-hash.js).
        return redirect()->route('management-units.show', $managementUnit)
            ->withFragment(PageSection::unitBillingLease($billingInterval->id, $lease->id))
            ->with(self::STATUS, self::summary($counts));
    }

    public function previewGroup(ManagementGroup $managementGroup, BillingInterval $billingInterval, BillingStatementClaims $claims, BillingStatementPdf $statement): View
    {
        $this->authorizeFor($managementGroup, $billingInterval, $managementGroup);

        return $this->preview(
            $claims->planForGroup($managementGroup, $billingInterval),
            $billingInterval,
            $managementGroup,
            $statement,
            route('billing-statement-claims.group.store', [$managementGroup, $billingInterval]),
            route('management-groups.show', $managementGroup).'#'.PageSection::BILLING_INTERVALS,
            $managementGroup->description,
        );
    }

    public function storeGroup(ManagementGroup $managementGroup, BillingInterval $billingInterval, BillingStatementClaims $claims, BillingStatementPdf $statement): RedirectResponse
    {
        $this->authorizeFor($managementGroup, $billingInterval, $managementGroup);
        $this->ensureTemplate($statement, $managementGroup);

        $counts = $claims->apply($claims->planForGroup($managementGroup, $billingInterval), $billingInterval);

        return redirect()->route('management-groups.show', $managementGroup)
            ->withFragment(PageSection::BILLING_INTERVALS)
            ->with(self::STATUS, self::summary($counts));
    }

    /**
     * Zusammenfassung nach dem Anlegen, eine Zeile je Aktion, die vorkam.
     *
     * @param  array<string, int>  $counts  Anzahl je StatementClaimAction::value
     * @return list<string>
     */
    public static function summary(array $counts): array
    {
        $lines = collect(StatementClaimAction::cases())
            ->filter(fn (StatementClaimAction $action) => $action->changesData() && ($counts[$action->value] ?? 0) > 0)
            ->map(fn (StatementClaimAction $action) => $action->label().': '.$counts[$action->value])
            ->values()
            ->all();

        return $lines === [] ? [__('Keine Änderungen – alle Forderungen sind aktuell.')] : $lines;
    }

    /**
     * @param  Collection<int, StatementClaimPlanItem>  $plan
     */
    private function preview(Collection $plan, BillingInterval $billingInterval, ManagementGroup $managementGroup, BillingStatementPdf $statement, string $action, string $backUrl, string $title): View
    {
        return view('billing-statement-claims.preview', [
            'plan' => $plan->groupBy(fn (StatementClaimPlanItem $item) => $item->managementUnit->id),
            'billingInterval' => $billingInterval,
            'hasChanges' => $plan->contains(fn (StatementClaimPlanItem $item) => $item->action->changesData()),
            'hasTemplate' => $statement->template($managementGroup) !== null,
            'action' => $action,
            'backUrl' => $backUrl,
            'title' => $title,
        ]);
    }

    /**
     * Schreibrecht (403) und Zugehörigkeit des Abrechnungsintervalls zur
     * Verwaltungsgruppe (404, damit fremde IDs nichts verraten).
     */
    private function authorizeFor(ManagementGroup $managementGroup, BillingInterval $billingInterval, ManagementGroup|ManagementUnit $subject): void
    {
        $this->authorize('update', $subject);
        abort_unless($billingInterval->belongsToManagementGroup($managementGroup->id), 404);
    }

    /**
     * Plan für einen Mietvertrag mit Schreibrecht auf ihn; 404, wenn er in diesem
     * Abrechnungsintervall nicht abrechnungsrelevant ist oder nicht zur
     * Verwaltungseinheit gehört.
     *
     * @return Collection<int, StatementClaimPlanItem>
     */
    private function leasePlan(ManagementUnit $managementUnit, BillingInterval $billingInterval, Lease $lease, BillingStatementClaims $claims): Collection
    {
        $this->authorizeFor($managementUnit->managementGroup, $billingInterval, $managementUnit);
        $this->authorize('update', $lease);

        $plan = $claims->planForLease($managementUnit, $billingInterval, $lease);
        abort_if($plan->isEmpty(), 404, 'Dieser Mietvertrag ist in diesem Abrechnungsintervall nicht abrechnungsrelevant.');

        return $plan;
    }

    private function ensureTemplate(BillingStatementPdf $statement, ManagementGroup $managementGroup): void
    {
        abort_if($statement->template($managementGroup) === null, 404, 'Kein Betriebskostenabrechnung-Template hinterlegt.');
    }
}
