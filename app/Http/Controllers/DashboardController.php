<?php

namespace App\Http\Controllers;

use App\Services\LeaseDocuments\MissingDocuments;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Dashboard nach dem Login; weist auf fehlende Dokumente hin (Konzept.md "#### Dokumente").
 */
class DashboardController extends Controller
{
    public function show(Request $request, MissingDocuments $missing): View
    {
        return view('dashboard', ['missingDocumentCount' => $missing->forUser($request->user())->count()]);
    }
}
