<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Models\TenantDocument;
use App\Services\AttachedDocuments;
use App\Support\FileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * REST-API für Dokumente eines Mieters: hochladen, herunterladen und entfernen –
 * dieselbe Logik wie Web und Seeder (AttachedDocuments).
 */
class TenantDocumentController extends Controller
{
    public function __construct(private readonly AttachedDocuments $documents) {}

    public function store(Request $request, Tenant $tenant): JsonResponse
    {
        $this->authorize('update', $tenant);

        $file = $request->validate(AttachedDocuments::rules())[AttachedDocuments::FIELD_FILE];

        return response()->json($this->documents->attach($tenant, $file, $file->getClientOriginalName()), 201);
    }

    public function show(TenantDocument $tenantDocument): StreamedResponse
    {
        $this->authorize('view', $tenantDocument->tenant);

        return FileStorage::response($tenantDocument->file_path, $tenantDocument->original_name);
    }

    public function destroy(TenantDocument $tenantDocument): JsonResponse
    {
        $this->authorize('update', $tenantDocument->tenant);

        $this->documents->remove($tenantDocument);

        return response()->json(status: 204);
    }
}
