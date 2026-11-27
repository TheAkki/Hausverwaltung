<?php

namespace App\Http\Controllers;

use App\Services\LeaseDocuments\MissingDocuments;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * "Fehlende Dokumente" (Konzept.md "#### Dokumente"): Mietverträge, bei denen ein
 * geprüfter Dokumentenplatzhalter ab seinem Zeitpunkt keine Datei hat; von jedem
 * Eintrag geht es zum Mietvertrag.
 */
class MissingDocumentController extends Controller
{
    public function index(Request $request, MissingDocuments $missing): View
    {
        return view('missing-documents.index', ['missing' => $missing->forUser($request->user())]);
    }
}
