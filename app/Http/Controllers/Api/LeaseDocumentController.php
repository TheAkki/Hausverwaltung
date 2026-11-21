<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Services\AttachedDocuments;
use App\Support\FileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REST-API für Dokumente eines Mietvertrags: hochladen, herunterladen und entfernen –
 * dieselbe Logik wie Web und Seeder (AttachedDocuments).
 */
class LeaseDocumentController extends Controller
{
    public function __construct(private readonly AttachedDocuments $documents) {}

    public function store(Request $request, Lease $lease): JsonResponse
    {
        $this->authorize('update', $lease);

        $file = $request->validate(AttachedDocuments::rules())[AttachedDocuments::FIELD_FILE];

        return response()->json($this->documents->attach($lease, $file, $file->getClientOriginalName()), 201);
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
}
