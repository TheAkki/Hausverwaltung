<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AppVersion;
use Illuminate\Http\JsonResponse;

/**
 * "Software Version auslesen" (Konzept.md "## API"): die Version der Hausverwaltung,
 * z. B. damit ein Script prüfen kann, ob der Server eine Funktion schon kennt. Nur für
 * angemeldete Benutzer, aber ohne Token-Berechtigung (wie das Abmelden).
 */
class VersionController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['version' => AppVersion::current()]);
    }
}
