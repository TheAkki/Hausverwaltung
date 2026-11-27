<?php

namespace App\Http\Controllers;

use App\Models\Lease;
use App\Models\LeaseDocument;
use App\Services\AttachedDocuments;
use App\Services\LeaseDocuments\LeaseDocumentSlots;
use App\Support\PageSection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Handles uploading and removing LeaseDocuments (e.g. the signed contract PDF)
 * attached to a Lease – into a Dokumentenplatzhalter or as a weiteres Dokument with a
 * description – and the per-lease checkboxes of the Dokumenten-Warnung. Same logic as
 * REST-API and Seeder (LeaseDocumentSlots, AttachedDocuments).
 */
class LeaseDocumentController extends Controller
{
    /** Anker des Dokumentenbereichs auf der Mietvertragsseite. */
    public const FRAGMENT = PageSection::LEASE_DOCUMENTS;

    public function __construct(
        private readonly AttachedDocuments $documents,
        private readonly LeaseDocumentSlots $slots,
    ) {}

    /**
     * Store a newly uploaded document for the given lease.
     */
    public function store(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorize('update', $lease);

        $this->slots->storeFromRequest($request, $lease);

        return $this->backTo($lease);
    }

    /**
     * Save which Dokumentenplatzhalter are checked for this lease.
     */
    public function updateChecks(Request $request, Lease $lease): RedirectResponse
    {
        $this->authorize('update', $lease);

        $this->slots->updateChecks($lease, $request->validate(LeaseDocumentSlots::checkRules())[LeaseDocumentSlots::FIELD_CHECKS]);

        return $this->backTo($lease)->with('lease-documents-status', __('Die Prüfung der Dokumente wurde gespeichert.'));
    }

    /**
     * Remove the specified document.
     */
    public function destroy(LeaseDocument $leaseDocument): RedirectResponse
    {
        $lease = $leaseDocument->lease;
        $this->authorize('update', $lease);

        $this->documents->remove($leaseDocument);

        return $this->backTo($lease);
    }

    private function backTo(Lease $lease): RedirectResponse
    {
        return redirect()->route('leases.show', $lease)->withFragment(self::FRAGMENT);
    }
}
