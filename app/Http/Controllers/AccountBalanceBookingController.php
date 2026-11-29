<?php

namespace App\Http\Controllers;

use App\Models\AccountBalanceBooking;
use App\Models\ManagementGroup;
use App\Services\Accounts\AccountInput;
use App\Services\Accounts\AccountLedger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Saldenbuchungen (Konzept.md "##### Saldenbuchung"): Übersicht je Verwaltungsgruppe
 * mit der jeweils dynamisch berechneten Buchungshöhe, Anlegen, Bearbeiten, Löschen.
 * Die Initialbuchungen der Konten stehen mit in der Übersicht; geändert werden sie am
 * Konto (Startsaldo, Startdatum).
 */
class AccountBalanceBookingController extends Controller
{
    public function index(ManagementGroup $managementGroup, AccountLedger $ledger): View
    {
        $this->authorizeKontosystem($managementGroup, 'view');
        $managementGroup->load('accounts');

        $ledgers = $ledger->forAccounts($managementGroup->accounts);
        $bookings = AccountBalanceBooking::whereIn('account_id', $managementGroup->accounts->modelKeys())->get()->keyBy('id');
        $rows = [];

        foreach ($managementGroup->accounts as $account) {
            foreach ($ledgers[$account->id]['entries'] as $entry) {
                if (in_array($entry['type'], AccountLedger::BALANCE_TYPES, true)) {
                    // Die Initialbuchung trägt die Id des Kontos, nur Saldenbuchungen haben einen Datensatz.
                    $booking = $entry['type'] === AccountLedger::TYPE_BALANCE ? $bookings->get($entry['id']) : null;
                    $rows[] = [...$entry, 'account' => $account, 'booking' => $booking];
                }
            }
        }

        usort($rows, fn (array $a, array $b) => [$a['date'], $a['account']->name] <=> [$b['date'], $b['account']->name]);

        return view('balance-bookings.index', compact('managementGroup', 'rows'));
    }

    public function store(Request $request, ManagementGroup $managementGroup): RedirectResponse
    {
        $this->authorizeKontosystem($managementGroup);

        $validated = $request->validate(['account_id' => ['required', 'integer'], ...AccountInput::balanceBookingRules()]);
        $account = AccountInput::accountOf($managementGroup, $validated['account_id']);

        $account->balanceBookings()->create(AccountInput::balanceBookingAttributes($validated));

        return redirect()->route('balance-bookings.index', $managementGroup);
    }

    public function edit(AccountBalanceBooking $balanceBooking): View
    {
        $managementGroup = $balanceBooking->account->managementGroup;
        $this->authorizeKontosystem($managementGroup);

        return view('balance-bookings.edit', ['booking' => $balanceBooking, 'managementGroup' => $managementGroup]);
    }

    public function update(Request $request, AccountBalanceBooking $balanceBooking): RedirectResponse
    {
        $managementGroup = $balanceBooking->account->managementGroup;
        $this->authorizeKontosystem($managementGroup);

        $balanceBooking->update(AccountInput::balanceBookingAttributes($request->validate(AccountInput::balanceBookingRules())));

        return redirect()->route('balance-bookings.index', $managementGroup);
    }

    public function destroy(AccountBalanceBooking $balanceBooking): RedirectResponse
    {
        $managementGroup = $balanceBooking->account->managementGroup;
        $this->authorizeKontosystem($managementGroup);

        $balanceBooking->delete();

        return redirect()->route('balance-bookings.index', $managementGroup);
    }

    /**
     * Die Übersicht der Saldenbuchungen darf jeder lesen, der die Verwaltungsgruppe
     * sieht (auch ein Viewer); ändern nur mit Schreibrecht.
     */
    private function authorizeKontosystem(ManagementGroup $managementGroup, string $ability = 'update'): void
    {
        $this->authorize($ability, $managementGroup);
        abort_unless($managementGroup->kontosystemEnabled(), 404);
    }
}
