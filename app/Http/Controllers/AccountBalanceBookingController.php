<?php

namespace App\Http\Controllers;

use App\Models\AccountBalanceBooking;
use App\Models\ManagementGroup;
use App\Services\Accounts\AccountInput;
use App\Services\Accounts\AccountLedger;
use App\Support\TableSort;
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
    /** Sortierbare Spalten der Übersicht (TableSort). */
    public const SORT_DATE = 'date';

    public const SORT_POSITION = 'position';

    public const SORT_ACCOUNT = 'account';

    public const SORT_TARGET = 'target';

    public const SORT_AMOUNT = 'amount';

    public const SORT_COMMENT = 'comment';

    public const SORT_COLUMNS = [self::SORT_DATE, self::SORT_POSITION, self::SORT_ACCOUNT, self::SORT_TARGET, self::SORT_AMOUNT, self::SORT_COMMENT];

    public function index(Request $request, ManagementGroup $managementGroup, AccountLedger $ledger): View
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

        // Grundordnung nach Datum und Konto; die gewählte Spalte sortiert stabil darüber.
        usort($rows, fn (array $a, array $b) => [$a['date'], mb_strtolower($a['account']->name)] <=> [$b['date'], mb_strtolower($b['account']->name)]);
        $sort = TableSort::fromRequest($request, self::SORT_COLUMNS, self::SORT_DATE);
        $rows = $sort->sortRows($rows, $this->sortKeys());

        return view('balance-bookings.index', compact('managementGroup', 'rows', 'sort'));
    }

    /**
     * Sortierschlüssel je Spalte. Zeitpunkt: Initialbuchung vor Tagesanfang vor Tagesende.
     *
     * @return array<string, callable(array): mixed>
     */
    private function sortKeys(): array
    {
        return [
            self::SORT_DATE => fn (array $row) => $row['date'],
            self::SORT_POSITION => fn (array $row) => $row['booking'] ? 1 + (int) array_search($row['position'], AccountBalanceBooking::POSITIONS, true) : 0,
            self::SORT_ACCOUNT => fn (array $row) => mb_strtolower($row['account']->name),
            self::SORT_TARGET => fn (array $row) => (float) $row['target'],
            self::SORT_AMOUNT => fn (array $row) => (float) $row['amount'],
            self::SORT_COMMENT => fn (array $row) => mb_strtolower((string) $row['booking']?->comment),
        ];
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
