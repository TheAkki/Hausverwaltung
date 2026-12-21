<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\ManagementGroup;
use App\Services\Reports\AnnualStatement;
use App\Support\ReportYear;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Jahresabschluss einer Verwaltungsgruppe (Konzept.md "#### Jahresabschluss" unter
 * "### Statistik"): Kontostände, Einnahmen und Ausgaben eines Jahres nach Geldfluss –
 * je Verwaltungsgruppe oder zusammengefasst je Benutzergruppe.
 * Die Berechnung teilt sich die Seite mit der API (AnnualStatement).
 */
class AnnualStatementController extends Controller
{
    public function show(Request $request, ManagementGroup $managementGroup, AnnualStatement $annualStatement): View
    {
        $this->authorize('view', $managementGroup);
        $year = ReportYear::fromRequest($request);

        return view('annual-statement.show', [
            'managementGroup' => $managementGroup,
            'year' => $year,
            'statement' => $annualStatement->for($managementGroup, $year),
        ]);
    }

    public function group(Request $request, Group $group, AnnualStatement $annualStatement): View
    {
        $this->authorize('view', $group);
        $year = ReportYear::fromRequest($request);

        return view('annual-statement.show', [
            'group' => $group,
            'year' => $year,
            'statement' => $annualStatement->forGroup($group, $request->user(), $year),
        ]);
    }
}
