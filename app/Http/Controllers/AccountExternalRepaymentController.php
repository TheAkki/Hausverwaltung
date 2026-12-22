<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountExternalRepayment;
use App\Models\ManagementGroup;
use App\Services\Accounts\AccountInput;
use App\Services\RecordReceipt;
use App\Support\FileStorage;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Externe Sondertilgungen eines Kreditkontos (Konzept.md "### Kontosystem"), optional mit
 * Beleg (RecordReceipt): anlegen, bearbeiten, löschen. Die Regeln (nur auf einem Kredit,
 * positiver Betrag, nicht vor dem Startdatum) prüft LoanAccounts.
 */
class AccountExternalRepaymentController extends Controller
{
    public function store(Request $request, Account $account, RecordReceipt $receipt): RedirectResponse
    {
        $this->authorizeKontosystem($account->managementGroup);

        $validated = $request->validate([...AccountInput::externalRepaymentRules(), ...RecordReceipt::rules()]);
        $repayment = $account->externalRepayments()->create(AccountInput::externalRepaymentAttributes($validated));
        $receipt->applyUpload($repayment, $request->file(RecordReceipt::FIELD_FILE), false);

        return $this->backTo($account);
    }

    public function edit(AccountExternalRepayment $externalRepayment): View
    {
        $this->authorizeKontosystem($externalRepayment->account->managementGroup);

        return view('external-repayments.edit', ['repayment' => $externalRepayment, 'account' => $externalRepayment->account]);
    }

    public function update(Request $request, AccountExternalRepayment $externalRepayment, RecordReceipt $receipt): RedirectResponse
    {
        $this->authorizeKontosystem($externalRepayment->account->managementGroup);

        $validated = $request->validate([...AccountInput::externalRepaymentRules(), ...RecordReceipt::rules()]);
        $externalRepayment->update(AccountInput::externalRepaymentAttributes($validated));
        $receipt->applyUpload($externalRepayment, $request->file(RecordReceipt::FIELD_FILE), $request->boolean(RecordReceipt::FIELD_REMOVE));

        return $this->backTo($externalRepayment->account);
    }

    /**
     * Löscht die Sondertilgung; ihr Beleg verschwindet erst nach dem Festschreiben.
     */
    public function destroy(AccountExternalRepayment $externalRepayment): RedirectResponse
    {
        $account = $externalRepayment->account;
        $this->authorizeKontosystem($account->managementGroup);

        $path = $externalRepayment->file_path;
        $externalRepayment->delete();
        DB::afterCommit(fn () => FileStorage::delete($path));

        return $this->backTo($account);
    }

    /**
     * Beleg einer Sondertilgung hochladen (ersetzt einen vorhandenen).
     */
    public function storeFile(Request $request, AccountExternalRepayment $externalRepayment, RecordReceipt $receipt): RedirectResponse
    {
        $this->authorize('update', $externalRepayment);

        $file = $request->validate([RecordReceipt::FIELD_FILE => ['required', ...FileStorage::uploadRules()]])[RecordReceipt::FIELD_FILE];
        $receipt->attach($externalRepayment, $file, $file->getClientOriginalName());

        return $this->backTo($externalRepayment->account);
    }

    public function destroyFile(AccountExternalRepayment $externalRepayment, RecordReceipt $receipt): RedirectResponse
    {
        $this->authorize('update', $externalRepayment);

        $receipt->remove($externalRepayment);

        return $this->backTo($externalRepayment->account);
    }

    private function authorizeKontosystem(ManagementGroup $managementGroup): void
    {
        $this->authorize('update', $managementGroup);
        abort_unless($managementGroup->kontosystemEnabled(), 404);
    }

    private function backTo(Account $account): RedirectResponse
    {
        return redirect()->route('accounts.show', $account);
    }
}
