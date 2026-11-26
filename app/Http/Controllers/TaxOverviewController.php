<?php

namespace App\Http\Controllers;

use App\Models\ManagementGroup;
use App\Services\Reports\TaxOverview;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Shows the Steuerübersicht (tax overview) for a Verwaltungsgruppe: a Mieteinnahmen-
 * Pivot grouped by Etage (with Nachzahlungen/Rückzahlungen) and a Werbungskosten table
 * of steuerrelevante Kostenkategorien – both scoped to a selectable Abrechnungsjahr and
 * based only on tatsächlich gebuchte (confirmed) Beträge (Konzept.md "### Steuerübersicht").
 * The calculation lives in TaxOverview, shared with the API.
 */
class TaxOverviewController extends Controller
{
    public function show(Request $request, ManagementGroup $managementGroup, TaxOverview $taxOverview): View
    {
        $this->authorize('view', $managementGroup);

        $year = (int) $request->query('year', now()->year);
        ['income' => $income, 'expenses' => $expenses] = $taxOverview->for($managementGroup, $year);

        return view('tax-overview.show', compact('managementGroup', 'year', 'income', 'expenses'));
    }
}
