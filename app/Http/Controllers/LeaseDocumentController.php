<?php

namespace App\Http\Controllers;

use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Services\LeaseDocuments;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Handles uploading and removing LeaseDocuments (e.g. the signed contract PDF)
 * attached to a Lease – same logic as REST-API and Seeder (LeaseDocuments).
 */
class LeaseDocumentController extends Controller
{
    public function __construct(private readonly LeaseDocuments $documents) {}

    /**
     * Store a newly uploaded document for the given lease.
     */
    public function store(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorize('update', $lease);

        $file = $request->validate(LeaseDocuments::rules())[LeaseDocuments::FIELD_FILE];
        $this->documents->attach($lease, $file, $file->getClientOriginalName());

        return redirect()->route('leases.show', $lease);
    }

    /**
     * Remove the specified document.
     */
    public function destroy(LeaseDocument $leaseDocument): RedirectResponse
    {
        $lease = $leaseDocument->lease;
        $this->authorize('update', $lease);

        $this->documents->remove($leaseDocument);

        return redirect()->route('leases.show', $lease);
    }
}
