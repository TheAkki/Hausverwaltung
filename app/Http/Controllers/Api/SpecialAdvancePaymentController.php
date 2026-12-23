<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lease;
use App\Models\SpecialAdvancePayment;
use App\Services\RecordReceipt;
use App\Services\SpecialAdvancePayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * REST-API für Sondervorauszahlungen eines Mietvertrags, gespiegelt von
 * SpecialAdvancePaymentController (Web). "account_id" ist das Konto, auf dem die
 * gebuchte Sondervorauszahlung zählt (ohne Angabe das Defaultkonto, bei einer Änderung
 * bleibt das bisherige). Den Beleg verwaltet /special-advance-payments/{id}/file.
 */
class SpecialAdvancePaymentController extends Controller
{
    public function __construct(private readonly SpecialAdvancePayments $payments) {}

    public function store(Request $request): JsonResponse
    {
        $request->validate(['lease_id' => ['required', 'integer']]);
        $lease = Lease::findOrFail($request->input('lease_id'));
        $this->authorize('update', $lease);

        $validated = $request->validate($this->payments->rules($lease->rentalUnit->managementUnit->managementGroup));

        return response()->json($this->payments->create($lease, $validated), 201);
    }

    public function update(Request $request, SpecialAdvancePayment $specialAdvancePayment): JsonResponse
    {
        $this->authorize('update', $specialAdvancePayment);

        $validated = $request->validate($this->payments->rules($specialAdvancePayment->managementGroup()));

        return response()->json($this->payments->update($specialAdvancePayment, $validated));
    }

    public function destroy(SpecialAdvancePayment $specialAdvancePayment, RecordReceipt $receipt): JsonResponse
    {
        $this->authorize('update', $specialAdvancePayment);

        $receipt->forget($specialAdvancePayment);
        $specialAdvancePayment->delete();

        return response()->json(status: 204);
    }
}
