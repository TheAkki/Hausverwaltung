<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use App\Models\AccountBalanceBooking;
use App\Models\AccountExternalRepayment;
use App\Models\AccountTransfer;
use App\Models\ManagementGroup;
use App\Services\Accounts\AccountInput;
use App\Support\FileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * REST-API für Konten (Kontensystem) einer Verwaltungsgruppe, Umbuchungen zwischen
 * ihnen, Saldenbuchungen und externe Sondertilgungen eines Kredits – gespiegelt von
 * den Web-Controllern, mit denselben Regeln (AccountInput, AccountBookingRules,
 * LoanAccounts).
 */
class AccountController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $managementGroupId = $request->validate(['management_group_id' => ['required', 'integer']])['management_group_id'];
        $managementGroup = ManagementGroup::visibleTo($request->user())->findOrFail($managementGroupId);
        $this->authorizeKontosystem($managementGroup);

        $validated = $request->validate(AccountInput::accountRules());

        AccountInput::resetDefaultIfRequested($request, $managementGroup);
        $account = $managementGroup->accounts()->create(AccountInput::accountAttributes($request, $validated));

        return response()->json($account, 201);
    }

    public function update(Request $request, Account $account): JsonResponse
    {
        $this->authorizeKontosystem($account->managementGroup);

        $validated = $request->validate(AccountInput::accountRules());

        AccountInput::resetDefaultIfRequested($request, $account->managementGroup, $account);
        $account->update(AccountInput::accountAttributes($request, $validated));

        return response()->json($account);
    }

    public function destroy(Account $account): JsonResponse
    {
        $this->authorizeKontosystem($account->managementGroup);

        $account->delete();

        return response()->json(status: 204);
    }

    public function transfer(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'management_group_id' => ['required', 'integer'],
            ...AccountInput::transferRules(),
        ]);

        $managementGroup = ManagementGroup::visibleTo($request->user())->findOrFail($validated['management_group_id']);
        $this->authorizeKontosystem($managementGroup);
        AccountInput::assertTransferAccountsIn($managementGroup, $validated);

        $transfer = AccountTransfer::create(AccountInput::transferAttributes($validated));

        return response()->json($transfer, 201);
    }

    public function updateTransfer(Request $request, AccountTransfer $accountTransfer): JsonResponse
    {
        $managementGroup = $accountTransfer->fromAccount->managementGroup;
        $this->authorizeKontosystem($managementGroup);

        $validated = $request->validate(AccountInput::transferRules());
        AccountInput::assertTransferAccountsIn($managementGroup, $validated);

        $accountTransfer->update(AccountInput::transferAttributes($validated));

        return response()->json($accountTransfer);
    }

    public function destroyTransfer(AccountTransfer $accountTransfer): JsonResponse
    {
        $this->authorizeKontosystem($accountTransfer->fromAccount->managementGroup);

        $path = $accountTransfer->file_path;
        $accountTransfer->delete();
        DB::afterCommit(fn () => FileStorage::delete($path));

        return response()->json(status: 204);
    }

    public function storeBalance(Request $request, Account $account): JsonResponse
    {
        $this->authorizeKontosystem($account->managementGroup);

        $booking = $account->balanceBookings()->create(
            AccountInput::balanceBookingAttributes($request->validate(AccountInput::balanceBookingRules()))
        );

        return response()->json($booking, 201);
    }

    public function updateBalance(Request $request, AccountBalanceBooking $balanceBooking): JsonResponse
    {
        $this->authorizeKontosystem($balanceBooking->account->managementGroup);

        $balanceBooking->update(AccountInput::balanceBookingAttributes($request->validate(AccountInput::balanceBookingRules())));

        return response()->json($balanceBooking);
    }

    public function destroyBalance(AccountBalanceBooking $balanceBooking): JsonResponse
    {
        $this->authorizeKontosystem($balanceBooking->account->managementGroup);

        $balanceBooking->delete();

        return response()->json(status: 204);
    }

    public function storeExternalRepayment(Request $request, Account $account): JsonResponse
    {
        $this->authorizeKontosystem($account->managementGroup);

        $repayment = $account->externalRepayments()->create(
            AccountInput::externalRepaymentAttributes($request->validate(AccountInput::externalRepaymentRules()))
        );

        return response()->json($repayment, 201);
    }

    public function updateExternalRepayment(Request $request, AccountExternalRepayment $externalRepayment): JsonResponse
    {
        $this->authorizeKontosystem($externalRepayment->account->managementGroup);

        $externalRepayment->update(AccountInput::externalRepaymentAttributes($request->validate(AccountInput::externalRepaymentRules())));

        return response()->json($externalRepayment);
    }

    public function destroyExternalRepayment(AccountExternalRepayment $externalRepayment): JsonResponse
    {
        $this->authorizeKontosystem($externalRepayment->account->managementGroup);

        $path = $externalRepayment->file_path;
        $externalRepayment->delete();
        DB::afterCommit(fn () => FileStorage::delete($path));

        return response()->json(status: 204);
    }

    private function authorizeKontosystem(ManagementGroup $managementGroup): void
    {
        $this->authorize('update', $managementGroup);
        abort_unless($managementGroup->kontosystemEnabled(), 404, __(
            'In der Verwaltungsgruppe „:management_group“ ist das Kontensystem nicht aktiviert.',
            ['management_group' => $managementGroup->description],
        ));
    }
}
