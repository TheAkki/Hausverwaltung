<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\LeaseDocuments\MissingDocuments;
use App\Services\LeaseDocuments\SlotStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * REST-API "Fehlende Dokumente" (Konzept.md "#### Dokumente"), gespiegelt von der
 * Webseite: je fehlendem Platzhalter der Mietvertrag, seit wann es fehlt und die Mieter.
 */
class MissingDocumentController extends Controller
{
    public function index(Request $request, MissingDocuments $missing): JsonResponse
    {
        return response()->json($missing->forUser($request->user())->map(fn (SlotStatus $status) => [
            ...$status->toArray(),
            'lease_id' => $status->lease->id,
            'rental_unit_id' => $status->lease->rental_unit_id,
            'rental_unit' => $status->lease->rentalUnit->managementUnit->street.' – '.$status->lease->rentalUnit->label(),
            'tenants' => $status->lease->tenantNames(),
        ])->all());
    }
}
