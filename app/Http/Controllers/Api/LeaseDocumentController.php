<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Services\AttachedDocuments;
use App\Services\LeaseDocuments\LeaseDocumentSlots;
use App\Services\LeaseDocuments\MissingDocuments;
use App\Services\LeaseDocuments\SlotStatus;
use App\Support\FileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REST-API für Dokumente eines Mietvertrags: hochladen (in einen Platzhalter oder als
 * weiteres Dokument mit Beschreibung), herunterladen und entfernen sowie Zustand und
 * Prüfung der Platzhalter (Konzept.md "#### Dokumente") – dieselbe Logik wie Web und
 * Seeder (LeaseDocumentSlots, AttachedDocuments).
 */
class LeaseDocumentController extends Controller
{
    public function __construct(
        private readonly AttachedDocuments $documents,
        private readonly LeaseDocumentSlots $slots,
        private readonly MissingDocuments $missing,
    ) {}

    public function store(Request $request, Lease $lease): JsonResponse
    {
        $this->authorize('update', $lease);

        return response()->json($this->slots->storeFromRequest($request, $lease), 201);
    }

    /** Zustand aller Platzhalter: vorhanden, fehlend, noch nicht fällig oder nicht geprüft. */
    public function status(Lease $lease): JsonResponse
    {
        $this->authorize('view', $lease);

        return $this->statusResponse($lease);
    }

    /** Setzt je Platzhalter, ob er bei diesem Mietvertrag geprüft wird. */
    public function updateChecks(Request $request, Lease $lease): JsonResponse
    {
        $this->authorize('update', $lease);

        $this->slots->updateChecks($lease, $request->validate(LeaseDocumentSlots::checkRules())[LeaseDocumentSlots::FIELD_CHECKS]);

        return $this->statusResponse($lease->fresh());
    }

    public function show(LeaseDocument $leaseDocument): StreamedResponse
    {
        $this->authorize('view', $leaseDocument->lease);

        return FileStorage::response($leaseDocument->file_path, $leaseDocument->original_name);
    }

    public function destroy(LeaseDocument $leaseDocument): JsonResponse
    {
        $this->authorize('update', $leaseDocument->lease);

        $this->documents->remove($leaseDocument);

        return response()->json(status: 204);
    }

    private function statusResponse(Lease $lease): JsonResponse
    {
        return response()->json(array_values(array_map(
            fn (SlotStatus $status) => $status->toArray(),
            $this->missing->forLease($lease),
        )));
    }
}
