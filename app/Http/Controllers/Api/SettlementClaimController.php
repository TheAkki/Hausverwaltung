<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\RentalUnit;
use App\Models\SettlementClaim;
use App\Services\Accounts\PaymentAccounts;
use App\Services\RecordReceipt;
use App\Services\Tags\RecordTags;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * REST-API für Forderungen (Nachzahlung/Guthaben aus einer Abrechnung),
 * gespiegelt von SettlementClaimController: eine Forderung gehört entweder zu
 * einem Mietvertrag oder – bei Leerstand – zu einer Mieteinheit. "account_id" ist das
 * Konto, auf dem die gebuchte Forderung zählt (Kontensystem; ohne Angabe das
 * Defaultkonto, bei einer Änderung bleibt das bisherige).
 */
class SettlementClaimController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        [$lease, $rentalUnit, $managementGroup] = $this->resolveOwner($request->input('lease_id'), $request->input('rental_unit_id'));

        $validated = $request->validate($this->rules($managementGroup));
        $tags = app(RecordTags::class)->fromRequest($request);
        $validated[SettlementClaim::FIELD_ACCOUNT] = app(PaymentAccounts::class)->requestedId($lease ?? $rentalUnit, $validated[SettlementClaim::FIELD_ACCOUNT] ?? null);

        $claim = SettlementClaim::create([
            ...$validated,
            'lease_id' => $lease?->id,
            'rental_unit_id' => $rentalUnit?->id,
        ]);
        app(RecordTags::class)->syncIfGiven($claim, $tags);

        return response()->json($claim->load('tags'), 201);
    }

    public function update(Request $request, SettlementClaim $settlementClaim): JsonResponse
    {
        $this->authorizeClaim($settlementClaim);

        $validated = $request->validate($this->rules($settlementClaim->managementGroup()));
        $tags = app(RecordTags::class)->fromRequest($request);
        $validated[SettlementClaim::FIELD_ACCOUNT] = app(PaymentAccounts::class)->requestedId($settlementClaim->owner(), $validated[SettlementClaim::FIELD_ACCOUNT] ?? null)
            ?? $settlementClaim->account_id;

        $settlementClaim->update($validated);
        app(RecordTags::class)->syncIfGiven($settlementClaim, $tags);

        return response()->json($settlementClaim->load('tags'));
    }

    public function destroy(SettlementClaim $settlementClaim, RecordReceipt $receipt): JsonResponse
    {
        $this->authorizeClaim($settlementClaim);

        $receipt->forget($settlementClaim);
        $settlementClaim->delete();

        return response()->json(status: 204);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function rules(ManagementGroup $managementGroup): array
    {
        return [
            'billing_interval_id' => ['required', Rule::exists('billing_intervals', 'id')->where('management_group_id', $managementGroup->id)],
            'date' => ['required', 'date'],
            'amount' => ['required', 'numeric'],
            'booking_date' => ['nullable', 'date'],
            'notes' => ['nullable', 'string'],
            ...PaymentAccounts::accountRules(),
        ];
    }

    /**
     * @return array{0: ?Lease, 1: ?RentalUnit, 2: ManagementGroup}
     */
    private function resolveOwner(mixed $leaseId, mixed $rentalUnitId): array
    {
        if (($leaseId !== null) === ($rentalUnitId !== null)) {
            throw ValidationException::withMessages([
                'lease_id' => 'Eine Forderung braucht entweder einen Mietvertrag oder eine (leerstehende) Mieteinheit – nicht beides, nicht keines.',
            ]);
        }

        if ($leaseId !== null) {
            $lease = Lease::findOrFail($leaseId);
            $this->authorize('update', $lease);

            return [$lease, null, $lease->rentalUnit->managementUnit->managementGroup];
        }

        $rentalUnit = RentalUnit::findOrFail($rentalUnitId);
        $this->authorize('update', $rentalUnit);

        return [null, $rentalUnit, $rentalUnit->managementUnit->managementGroup];
    }

    private function authorizeClaim(SettlementClaim $settlementClaim): void
    {
        $this->authorize('update', $settlementClaim->lease_id !== null ? $settlementClaim->lease : $settlementClaim->rentalUnit);
    }
}
