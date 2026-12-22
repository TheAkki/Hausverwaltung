<?php

namespace App\Http\Controllers;

use App\Models\ManagementGroup;
use App\Services\Accounts\LoanHistory;
use Illuminate\View\View;

/**
 * Kreditverlauf aller Kredite einer Verwaltungsgruppe (Konzept.md "##### Kreditverlauf").
 * Liefert nur den Block ohne Seitenrahmen: Das Detailbild der Verwaltungsgruppe lädt ihn
 * erst beim Aufklappen nach (lazy-details.js), damit der Kontoverlauf aller Kredite nicht
 * bei jedem Seitenaufruf gerechnet wird. Die Berechnung teilt sich die Seite mit der API.
 */
class LoanHistoryController extends Controller
{
    public function managementGroup(ManagementGroup $managementGroup, LoanHistory $loans): View
    {
        $this->authorize('view', $managementGroup);
        abort_unless($managementGroup->kontosystemEnabled(), 404);

        $history = $loans->forManagementGroup($managementGroup);

        return view('loan-history._chart', ['history' => $history, 'chart' => LoanHistory::chart($history)]);
    }
}
