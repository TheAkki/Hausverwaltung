<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\Invoice;
use App\Models\SettlementClaim;
use App\Models\Tag;
use App\Services\Tags\RecordTags;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tags über die REST-API (Konzept.md "## API" → Tags): auflisten, löschen, an
 * Rechnungen und Forderungen anbringen sowie die Rechnungen und Forderungen eines Tags
 * auflisten. Dieselbe Logik wie in der Weboberfläche (RecordTags).
 */
class TagController extends Controller
{
    private const PER_PAGE = 20;

    public function __construct(private readonly RecordTags $tags) {}

    /**
     * Die Tags der eigenen Gruppen, optional nur einer Gruppe ("group_id") und/oder mit
     * einem Namen ("name", Groß- und Kleinschreibung egal) – so findet man ein Tag samt
     * der Zahl seiner Rechnungen und Forderungen.
     */
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'group_id' => ['nullable', 'integer'],
            'name' => ['nullable', 'string', 'max:'.Tag::NAME_MAX_LENGTH],
        ]);
        $groupId = $validated['group_id'] ?? null;

        if ($groupId !== null) {
            $this->authorize('view', Group::findOrFail($groupId));
        }

        return response()->json($this->tags->visibleTo($request->user(), $groupId === null ? null : (int) $groupId, $validated['name'] ?? null));
    }

    public function show(Tag $tag): JsonResponse
    {
        $this->authorize('view', $tag);

        return response()->json($tag->load('group:id,name')->loadCount(['invoices', 'settlementClaims']));
    }

    /** Löscht das Tag gruppenweit – nur Admins der Gruppe und der Administrator. */
    public function destroy(Tag $tag): JsonResponse
    {
        $this->authorize('delete', $tag);

        $this->tags->delete($tag);

        return response()->json(status: 204);
    }

    /** Die Rechnungen mit diesem Tag, neueste zuerst. */
    public function invoices(Tag $tag): JsonResponse
    {
        $this->authorize('view', $tag);

        return response()->json($tag->invoices()->with('invoiceIssuer', 'costable', 'tags')
            ->latest('invoice_date')->orderByDesc('invoices.id')->paginate(self::PER_PAGE));
    }

    /** Die Forderungen mit diesem Tag, neueste zuerst. */
    public function settlementClaims(Tag $tag): JsonResponse
    {
        $this->authorize('view', $tag);

        return response()->json($tag->settlementClaims()->with('tags')
            ->latest('date')->orderByDesc('settlement_claims.id')->paginate(self::PER_PAGE));
    }

    /** Setzt die Tags einer Rechnung auf genau diese Namen ("tags": [...]). */
    public function updateInvoice(Request $request, Invoice $invoice): JsonResponse
    {
        $this->authorize('update', $invoice);

        return response()->json($this->tags->sync($invoice, $this->tags->fromRequest($request, required: true)));
    }

    /** Setzt die Tags einer Forderung auf genau diese Namen ("tags": [...]). */
    public function updateSettlementClaim(Request $request, SettlementClaim $settlementClaim): JsonResponse
    {
        $this->authorize('update', $settlementClaim);

        return response()->json($this->tags->sync($settlementClaim, $this->tags->fromRequest($request, required: true)));
    }
}
