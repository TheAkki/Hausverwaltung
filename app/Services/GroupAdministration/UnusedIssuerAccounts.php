<?php

namespace App\Services\GroupAdministration;

use App\Models\Group;
use App\Models\InvoiceIssuerAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Leere Kundenaccounts einer Benutzergruppe (Konzept.md "Benutzergruppen →
 * Administration → Leere Accounts"): Accounts der Rechnungssteller dieser Gruppe, auf
 * die keine Rechnung und keine Serie verweist – auch keine wiederkehrende. Weboberfläche und API nutzen
 * dieselbe Logik.
 *
 * Gelöscht wird nur, was beim Löschen noch leer ist: Die Bedingung steckt in derselben
 * Abfrage wie das Löschen, so verliert keine inzwischen angelegte Rechnung ihren Account
 * (der Fremdschlüssel würde sonst still auf NULL gesetzt).
 */
class UnusedIssuerAccounts
{
    /** Feld der Fehlermeldung, wenn ein Account nicht (mehr) gelöscht werden darf. */
    public const FIELD = 'invoice_issuer_account';

    /**
     * Die leeren Accounts, sortiert nach Rechnungssteller und Kundennummer.
     *
     * @return Collection<int, InvoiceIssuerAccount>
     */
    public function list(Group $group): Collection
    {
        return $this->query($group)
            ->with('invoiceIssuer')
            ->get()
            ->sortBy(fn (InvoiceIssuerAccount $account) => [
                mb_strtolower($account->invoiceIssuer->fullName()), mb_strtolower((string) $account->customer_number),
            ])
            ->values();
    }

    /**
     * Löscht einen einzelnen Account, wenn er zu dieser Gruppe gehört und leer ist.
     *
     * @throws ValidationException wenn eine Rechnung ihn verwendet oder er zu einer anderen Gruppe gehört
     */
    public function delete(Group $group, InvoiceIssuerAccount $account): void
    {
        if ($this->query($group)->whereKey($account->getKey())->delete() === 0) {
            throw ValidationException::withMessages([
                self::FIELD => __('Der Kundenaccount „:account“ wird verwendet oder gehört nicht zu dieser Gruppe und wurde nicht gelöscht.', [
                    'account' => $account->label(),
                ]),
            ]);
        }
    }

    /**
     * Löscht alle leeren Accounts der Gruppe und gibt ihre Anzahl zurück.
     */
    public function deleteAll(Group $group): int
    {
        return $this->query($group)->delete();
    }

    /**
     * @return Builder<InvoiceIssuerAccount>
     */
    private function query(Group $group): Builder
    {
        return InvoiceIssuerAccount::query()
            ->whereHas('invoiceIssuer', fn (Builder $issuers) => $issuers->where('user_group_id', $group->getKey()))
            ->whereDoesntHave('invoices')
            ->whereDoesntHave('series');
    }
}
