<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\ManagementGroup;
use App\Services\Accounts\AccountInput;
use App\Services\Accounts\AccountStatement;
use App\Services\Accounts\LoanHistory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Manages Konten (accounts) belonging to a ManagementGroup, only reachable when that
 * Verwaltungsgruppe has the Kontensystem enabled. Startsaldo und Startdatum bilden
 * die Initialbuchung des Kontos; show() ist die Feinübersicht.
 */
class AccountController extends Controller
{
    public function create(Request $request): View
    {
        $managementGroup = ManagementGroup::visibleTo($request->user())
            ->findOrFail($request->integer('management_group_id'));
        $this->authorizeKontosystem($managementGroup);

        return view('accounts.create', compact('managementGroup'));
    }

    public function store(Request $request): RedirectResponse
    {
        $managementGroupId = $request->validate(['management_group_id' => ['required', 'integer']])['management_group_id'];
        $managementGroup = ManagementGroup::visibleTo($request->user())->findOrFail($managementGroupId);
        $this->authorizeKontosystem($managementGroup);

        $validated = $request->validate(AccountInput::accountRules());

        AccountInput::resetDefaultIfRequested($request, $managementGroup);
        $managementGroup->accounts()->create(AccountInput::accountAttributes($request, $validated));

        return redirect()->route('management-groups.show', $managementGroup);
    }

    /**
     * Feinübersicht: Kontostand zu Beginn, jede Buchung mit dem Stand danach und der
     * Stand am Ende des gewählten Zeitraums (Standard: das laufende Jahr).
     */
    public function show(Request $request, Account $account, AccountStatement $statement, LoanHistory $loans): View
    {
        $managementGroup = $account->managementGroup;
        $this->authorize('view', $managementGroup);
        abort_unless($managementGroup->kontosystemEnabled(), 404);

        [$from, $to] = AccountStatement::range($request->validate(AccountStatement::RANGE_RULES));
        $result = $statement->for($account, $from, $to);
        // Kreditverlauf über die ganze Laufzeit, unabhängig vom gewählten Zeitraum.
        $loanHistory = $account->isLoan() ? $loans->forAccount($account) : null;

        return view('accounts.show', [
            'account' => $account, 'managementGroup' => $managementGroup, 'from' => $from, 'to' => $to,
            'entries' => $result['entries'], 'opening' => $result['opening'], 'closing' => $result['closing'],
            'entryLabels' => $result['labels'],
            'loanHistory' => $loanHistory,
            'loanChart' => $loanHistory === null ? null : LoanHistory::chart($loanHistory),
        ]);
    }

    public function edit(Account $account): View
    {
        $this->authorizeKontosystem($account->managementGroup);

        return view('accounts.edit', compact('account'));
    }

    public function update(Request $request, Account $account): RedirectResponse
    {
        $this->authorizeKontosystem($account->managementGroup);

        $validated = $request->validate(AccountInput::accountRules());

        AccountInput::resetDefaultIfRequested($request, $account->managementGroup, $account);
        $account->update(AccountInput::accountAttributes($request, $validated));

        return redirect()->route('management-groups.show', $account->managementGroup);
    }

    public function destroy(Account $account): RedirectResponse
    {
        $managementGroup = $account->managementGroup;
        $this->authorizeKontosystem($managementGroup);

        $account->delete();

        return redirect()->route('management-groups.show', $managementGroup);
    }

    /**
     * Ohne Kontensystem gibt es keine Konten (Konzept.md: "an keiner anderen Stelle
     * Anzeichen dieses Kontosystems").
     */
    private function authorizeKontosystem(ManagementGroup $managementGroup): void
    {
        $this->authorize('update', $managementGroup);
        abort_unless($managementGroup->kontosystemEnabled(), 404);
    }
}
