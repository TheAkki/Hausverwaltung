<?php

namespace App\Http\Controllers;

use App\Models\BillingInterval;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Services\Reports\BillingStatistics;
use Illuminate\View\View;

/**
 * Statistik der Betriebskostenabrechnung (Konzept.md "#### Betriebskostenabrechnung"
 * unter "### Statistik") je Abrechnungszeitraum – für eine Verwaltungseinheit oder die
 * ganze Verwaltungsgruppe. Liefert nur den Block ohne Seitenrahmen: Die Detailseiten
 * laden ihn erst beim Aufklappen nach (lazy-details.js), damit nicht für jedes
 * Abrechnungsintervall die ganze Abrechnung vorab gerechnet wird. Die Berechnung teilt
 * sich die Seite mit der API (BillingStatistics).
 */
class BillingStatisticsController extends Controller
{
    private const VIEW = 'billing-statistics._statistics';

    public function managementUnit(ManagementUnit $managementUnit, BillingInterval $billingInterval, BillingStatistics $statistics): View
    {
        $this->authorize('view', $managementUnit);
        $this->abortUnlessIntervalOf($managementUnit->management_group_id, $billingInterval);

        return view(self::VIEW, [
            'statistics' => $statistics->forManagementUnit($managementUnit, $billingInterval),
            'showManagementUnit' => false,
        ]);
    }

    public function managementGroup(ManagementGroup $managementGroup, BillingInterval $billingInterval, BillingStatistics $statistics): View
    {
        $this->authorize('view', $managementGroup);
        $this->abortUnlessIntervalOf($managementGroup->id, $billingInterval);

        return view(self::VIEW, [
            'statistics' => $statistics->forManagementGroup($managementGroup, $billingInterval),
            'showManagementUnit' => true,
        ]);
    }

    /**
     * Ein Abrechnungsintervall einer anderen Verwaltungsgruppe gibt es hier nicht (404 statt
     * 403, damit fremde IDs nichts verraten).
     */
    private function abortUnlessIntervalOf(int|string $managementGroupId, BillingInterval $billingInterval): void
    {
        abort_unless($billingInterval->belongsToManagementGroup($managementGroupId), 404);
    }
}
