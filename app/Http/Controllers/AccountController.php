<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\ManagementGroup;
use App\Services\Accounts\AccountInput;
use App\Services\Accounts\AccountLedger;
use App\Services\Accounts\AccountLedgerLabels;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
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
    public function show(Request $request, Account $account, AccountLedger $ledger, AccountLedgerLabels $labels): View
    {
        $managementGroup = $account->managementGroup;
        $this->authorize('view', $managementGroup);
        abort_unless($managementGroup->kontosystemEnabled(), 404);

        [$from, $to] = $this->range($request);

        $accountLedger = $ledger->forAccounts(collect([$account]))[$account->id];
        $entries = AccountLedger::between($accountLedger, $from, $to);
        $opening = AccountLedger::balanceBefore($accountLedger, $from);
        $closing = $entries === [] ? $opening : end($entries)['balance'];
        $entryLabels = $labels->for($entries, $account);

        return view('accounts.show', compact('account', 'managementGroup', 'from', 'to', 'entries', 'opening', 'closing', 'entryLabels'));
    }

    /**
     * Zeitraum der Feinübersicht (Y-m-d), Standard ist das laufende Jahr.
     *
     * @return array{0: string, 1: string}
     *
     * @throws ValidationException
     */
    private function range(Request $request): array
    {
        $range = $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $from = Carbon::parse($range['from'] ?? now()->startOfYear())->toDateString();
        $to = Carbon::parse($range['to'] ?? now()->endOfYear())->toDateString();

        if ($to < $from) {
            throw ValidationException::withMessages(['to' => __('Das Enddatum darf nicht vor dem Startdatum liegen.')]);
        }

        return [$from, $to];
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
