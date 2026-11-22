<?php

namespace App\Services\Accounts;

use App\Exceptions\AccountBookingException;
use App\Models\Account;
use App\Models\Cost;
use App\Models\Invoice;
use App\Models\Lease;
use App\Services\GroupOwnership\ReferenceIntegrity;
use App\Services\InvoiceSeries\CostableManagementGroup;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;

/**
 * Konto der gebuchten Kostenzeilen einer Rechnung (Konzept.md "### Kontosystem": "Dieses
 * Konto kann in der Buchung ausgewählt werden."). Gemeinsame Logik für Seeder und
 * REST-API, wenn Kostenzeilen nicht einzeln über das Kostenformular gebucht werden:
 *
 * - Mit aktivem Kontensystem geht jede gebuchte Kostenzeile auf das angegebene Konto,
 *   sonst auf das Defaultkonto der Verwaltungsgruppe – wie bei den Mietzahlungen
 *   (RentPaymentGenerator). Hat die Verwaltungsgruppe kein Konto, ist das ein Fehler.
 * - Ohne Kontensystem und bei Kosten eines Mietvertrags gibt es kein Konto; ein
 *   angegebenes Konto ist dann ein Fehler, statt still übergangen zu werden.
 * - Ein angegebenes Konto gilt auch für schon gebuchte Zeilen mit anderem Konto; ohne
 *   Angabe bleibt eine vorhandene Zuordnung (z. B. aus der Weboberfläche) unverändert.
 */
final class CostAccounts
{
    public const FIELD_ACCOUNT = 'account_id';

    /**
     * Konto für die gebuchten Kostenzeilen dieser Zuordnung; null ohne Kontensystem bzw.
     * bei einem Mietvertrag.
     *
     * @throws AccountBookingException wenn ein Konto angegeben ist, aber keins erlaubt ist,
     *                                 oder die Verwaltungsgruppe kein Konto hat
     */
    public function accountFor(Model $costable, ?Account $requested): ?Account
    {
        $managementGroup = CostableManagementGroup::of($costable);

        if ($costable instanceof Lease) {
            $this->rejectRequested($requested, __('Einem Mietvertrag zugewiesene Kosten gehen nicht in die Kontensystem-Bilanzierung ein und können keinem Konto zugeordnet werden.'));

            return null;
        }

        if (! $managementGroup->kontosystemEnabled()) {
            $this->rejectRequested($requested, __('In der Verwaltungsgruppe „:management_group“ ist das Kontensystem nicht aktiv; Kosten können keinem Konto zugeordnet werden.', [
                'management_group' => $managementGroup->description,
            ]));

            return null;
        }

        if ($requested !== null) {
            ReferenceIntegrity::assertAccountBelongsTo($requested->id, $managementGroup, self::FIELD_ACCOUNT);

            return $requested;
        }

        return $managementGroup->defaultAccount() ?? throw new AccountBookingException(self::FIELD_ACCOUNT, __(
            'In der Verwaltungsgruppe „:management_group“ ist das Kontensystem aktiv, es gibt aber kein Konto, auf das gebucht werden kann.',
            ['management_group' => $managementGroup->description],
        ));
    }

    /**
     * Bucht die gebuchten Kostenzeilen der Rechnung auf ihr Konto (siehe Klassenkommentar).
     */
    public function assignBooked(Invoice $invoice, ?Account $requested = null): void
    {
        $this->assignTo($invoice->costable, $invoice->costs()->whereNotNull('booking_date')->with('accounts')->get(), $requested);
    }

    /**
     * Wie assignBooked(), aber nur für die angegebenen Kostenzeilen derselben Zuordnung
     * (z. B. die eben gebuchten Abbuchungen); noch offene Zeilen bleiben ohne Konto.
     *
     * @param  Collection<int, Cost>  $costs
     */
    public function assignTo(Model $costable, Collection $costs, ?Account $requested = null): void
    {
        $booked = $costs->filter(fn (Cost $cost) => $cost->booking_date !== null);

        // Ohne gebuchte Zeile braucht es kein Konto; ein angegebenes wird trotzdem geprüft.
        if ($booked->isEmpty() && $requested === null) {
            return;
        }

        $account = $this->accountFor($costable, $requested);

        if ($account === null) {
            return;
        }

        foreach ($booked as $cost) {
            $this->assign($cost, $account, $requested !== null);
        }
    }

    private function assign(Cost $cost, Account $account, bool $explicit): void
    {
        $current = $cost->accounts;

        if ($current->isEmpty()) {
            $cost->accounts()->attach($account->id, ['amount' => $cost->amount]);

            return;
        }

        $onlyThisAccount = $current->count() === 1 && $current->first()->id === $account->id;

        if ($explicit && ! $onlyThisAccount) {
            $cost->accounts()->sync([$account->id => ['amount' => $cost->amount]]);
        }
    }

    private function rejectRequested(?Account $requested, string $message): void
    {
        if ($requested !== null) {
            throw new AccountBookingException(self::FIELD_ACCOUNT, $message);
        }
    }
}
