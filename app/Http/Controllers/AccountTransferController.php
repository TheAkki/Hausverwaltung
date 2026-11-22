<?php

namespace App\Http\Controllers;

use App\Models\AccountTransfer;
use App\Models\ManagementGroup;
use App\Services\Accounts\AccountInput;
use App\Services\RecordReceipt;
use App\Support\FileStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Records booking-neutral transfers of money between two Konten of the same
 * ManagementGroup, optionally with a Beleg (RecordReceipt). Umbuchungen lassen sich
 * bearbeiten und löschen; die Regeln (positiver Betrag, beide Konten in derselben
 * Verwaltungsgruppe, nicht vor dem Startdatum) gelten dabei ebenso.
 */
class AccountTransferController extends Controller
{
    public function store(Request $request, RecordReceipt $receipt): RedirectResponse
    {
        $validated = $request->validate([
            'management_group_id' => ['required', 'integer'],
            ...AccountInput::transferRules(),
            ...RecordReceipt::rules(),
        ]);

        $managementGroup = ManagementGroup::visibleTo($request->user())->findOrFail($validated['management_group_id']);
        $this->authorizeKontosystem($managementGroup);
        AccountInput::assertTransferAccountsIn($managementGroup, $validated);

        $transfer = AccountTransfer::create(AccountInput::transferAttributes($validated));
        $receipt->applyUpload($transfer, $request->file(RecordReceipt::FIELD_FILE), false);

        return $this->backTo($managementGroup);
    }

    public function edit(AccountTransfer $accountTransfer): View
    {
        $managementGroup = $accountTransfer->fromAccount->managementGroup;
        $this->authorizeKontosystem($managementGroup);
        $managementGroup->load('accounts');

        return view('account-transfers.edit', ['transfer' => $accountTransfer, 'managementGroup' => $managementGroup]);
    }

    public function update(Request $request, AccountTransfer $accountTransfer): RedirectResponse
    {
        $managementGroup = $accountTransfer->fromAccount->managementGroup;
        $this->authorizeKontosystem($managementGroup);

        $validated = $request->validate(AccountInput::transferRules());
        AccountInput::assertTransferAccountsIn($managementGroup, $validated);

        $accountTransfer->update(AccountInput::transferAttributes($validated));

        return $this->backTo($managementGroup);
    }

    /**
     * Löscht die Umbuchung; ihr Beleg verschwindet erst nach dem Festschreiben.
     */
    public function destroy(AccountTransfer $accountTransfer): RedirectResponse
    {
        $managementGroup = $accountTransfer->fromAccount->managementGroup;
        $this->authorizeKontosystem($managementGroup);

        $path = $accountTransfer->file_path;
        $accountTransfer->delete();
        DB::afterCommit(fn () => FileStorage::delete($path));

        return $this->backTo($managementGroup);
    }

    /**
     * Beleg einer Umbuchung hochladen (ersetzt einen vorhandenen).
     */
    public function storeFile(Request $request, AccountTransfer $accountTransfer, RecordReceipt $receipt): RedirectResponse
    {
        $this->authorize('update', $accountTransfer);

        $file = $request->validate([RecordReceipt::FIELD_FILE => ['required', ...FileStorage::uploadRules()]])[RecordReceipt::FIELD_FILE];
        $receipt->attach($accountTransfer, $file, $file->getClientOriginalName());

        return $this->backTo($accountTransfer->fromAccount->managementGroup);
    }

    public function destroyFile(AccountTransfer $accountTransfer, RecordReceipt $receipt): RedirectResponse
    {
        $this->authorize('update', $accountTransfer);

        $receipt->remove($accountTransfer);

        return $this->backTo($accountTransfer->fromAccount->managementGroup);
    }

    private function authorizeKontosystem(ManagementGroup $managementGroup): void
    {
        $this->authorize('update', $managementGroup);
        abort_unless($managementGroup->kontosystemEnabled(), 404);
    }

    private function backTo(ManagementGroup $managementGroup): RedirectResponse
    {
        return redirect()->route('management-groups.show', $managementGroup);
    }
}
