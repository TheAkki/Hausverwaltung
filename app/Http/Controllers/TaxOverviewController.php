<?php

namespace App\Http\Controllers;

use App\Models\ManagementGroup;
use App\Services\Reports\TaxOverview;
use App\Support\ReportYear;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shows the Steuerübersicht (tax overview) for a Verwaltungsgruppe: a Mieteinnahmen-
 * Pivot grouped by Etage (with Nachzahlungen/Rückzahlungen) and a Werbungskosten table
 * of steuerrelevante Kostenkategorien plus the Absetzung für Abnutzung of the
 * Anlagegüter – all scoped to a selectable Abrechnungsjahr and
 * based only on tatsächlich gebuchte (confirmed) Beträge (Konzept.md "### Steuerübersicht").
 * The calculation lives in TaxOverview, shared with the API.
 */
class TaxOverviewController extends Controller
{
    public function show(Request $request, ManagementGroup $managementGroup, TaxOverview $taxOverview): View
    {
        $this->authorize('view', $managementGroup);

        $year = ReportYear::fromRequest($request);
        $overview = $taxOverview->for($managementGroup, $year);

        return view('tax-overview.show', [
            'managementGroup' => $managementGroup,
            'year' => $year,
            'income' => $overview['income'],
            'expenses' => $overview['expenses'],
            'depreciation' => $overview['depreciation'],
            'totalExpenses' => $overview['total_expenses'],
        ]);
    }
}
