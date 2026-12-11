<?php

namespace App\Services\Accounts;

use App\Exceptions\AccountBookingException;
use App\Models\Account;
use App\Models\Invoice;
use App\Services\GroupOwnership\ReferenceIntegrity;
use App\Services\InvoiceSeries\CostableManagementGroup;
use Illuminate\Database\Eloquent\Model;

/**
 * Konto der Zahlungen einer Rechnung (Konzept.md "### Kontosystem": "Jede Zahlung hat
 * ihr eigenes Konto") und einer gebuchten Forderung. Gemeinsame Logik für Seeder, Web
 * und REST-API:
 *
 * - Mit aktivem Kontensystem geht eine Zahlung auf das angegebene Konto, sonst auf das
 *   Defaultkonto der Verwaltungsgruppe – wie bei den Mietzahlungen
 *   (RentPaymentGenerator). Hat die Verwaltungsgruppe kein Konto, ist das ein Fehler.
 * - Das gilt für jede Zuordnung, auch für einen Mietvertrag: Bezahlt wird vom Konto,
 *   angerechnet wird dem Mieter. Kosten, die nur extern ermittelt wurden, haben einfach
 *   keine Zahlung und erscheinen deshalb in keinem Kontostand.
 * - Ohne Kontensystem gibt es kein Konto; ein angegebenes Konto ist dann ein Fehler,
 *   statt still übergangen zu werden.
 */
final class PaymentAccounts
{
    public const FIELD_ACCOUNT = 'account_id';

    /**
     * Konto für Zahlungen dieser Zuordnung; null ohne Kontensystem.
     *
     * @throws AccountBookingException wenn ein Konto angegeben ist, aber keins erlaubt ist,
     *                                 oder die Verwaltungsgruppe kein Konto hat
     */
    public function accountFor(Model $costable, ?Account $requested): ?Account
    {
        $managementGroup = CostableManagementGroup::of($costable);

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
     * Validierungsregel für ein angegebenes Konto ("account_id"); ob es zur
     * Verwaltungsgruppe passt, prüft requestedId().
     *
     * @return array<string, list<string>>
     */
    public static function accountRules(): array
    {
        return [self::FIELD_ACCOUNT => ['nullable', 'integer']];
    }

    /**
     * Id des angegebenen Kontos, geprüft wie accountFor(); null ohne Angabe.
     *
     * @throws AccountBookingException wenn es das Konto nicht gibt oder es nicht erlaubt ist
     */
    public function requestedId(Model $costable, mixed $accountId): ?int
    {
        if ($accountId === null) {
            return null;
        }

        $account = Account::find($accountId)
            ?? throw new AccountBookingException(self::FIELD_ACCOUNT, __('Das Konto gibt es nicht.'));

        return $this->accountFor($costable, $account)?->id;
    }

    /**
     * Defaultkonto für eine Zahlung ohne Angabe, ohne Fehler: null ohne Kontensystem oder
     * wenn die Verwaltungsgruppe (noch) kein Konto hat – dann bleibt die Zahlung ohne
     * Konto, wie bisher eine gebuchte Kostenzeile.
     */
    public function defaultFor(?Model $costable): ?Account
    {
        if ($costable === null) {
            return null;
        }

        $managementGroup = CostableManagementGroup::of($costable);

        return $managementGroup->kontosystemEnabled() ? $managementGroup->defaultAccount() : null;
    }

    /**
     * Konto der Rechnung ("Konto" im Seeder, "account_id" der API): Mit Angabe gehen alle
     * Zahlungen der Rechnung auf dieses Konto (ein erneuter Lauf bucht sie um); ohne
     * Angabe bekommen nur Zahlungen ohne Konto das Defaultkonto.
     */
    public function assignToInvoice(Invoice $invoice, ?Account $requested): void
    {
        $payments = $invoice->payments()->get();

        if ($payments->isEmpty()) {
            if ($requested !== null && $invoice->costable !== null) {
                $this->accountFor($invoice->costable, $requested);
            }

            return;
        }

        $account = $this->accountFor($invoice->costable, $requested);

        if ($account === null) {
            return;
        }

        foreach ($payments as $payment) {
            if ($requested !== null || $payment->account_id === null) {
                $payment->update(['account_id' => $account->id]);
            }
        }
    }

    private function rejectRequested(?Account $requested, string $message): void
    {
        if ($requested !== null) {
            throw new AccountBookingException(self::FIELD_ACCOUNT, $message);
        }
    }
}
