<?php

namespace App\Http\Controllers;

use App\Models\Tenant;
use App\Models\TenantDocument;
use App\Services\AttachedDocuments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Dokumente eines Mieters hochladen und entfernen – dieselbe Logik wie REST-API und
 * Seeder (AttachedDocuments). Heruntergeladen wird über FileDownloadController.
 */
class TenantDocumentController extends Controller
{
    public function __construct(private readonly AttachedDocuments $documents) {}

    public function store(Request $request, Tenant $tenant): RedirectResponse
    {
        $this->authorize('update', $tenant);

        $file = $request->validate(AttachedDocuments::rules())[AttachedDocuments::FIELD_FILE];
        $this->documents->attach($tenant, $file, $file->getClientOriginalName());

        return redirect()->route('tenants.show', $tenant);
    }

    public function destroy(TenantDocument $tenantDocument): RedirectResponse
    {
        $tenant = $tenantDocument->tenant;
        $this->authorize('update', $tenant);

        $this->documents->remove($tenantDocument);

        return redirect()->route('tenants.show', $tenant);
    }
}
