<?php

namespace App\Http\Controllers;

use App\Models\Group;
use App\Models\InvoiceIssuerAccount;
use App\Services\GroupAdministration\UnusedIssuerAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Administrationsseite einer Benutzergruppe (Konzept.md "Benutzergruppen →
 * Administration"): Aufräumen, z. B. leere Kundenaccounts löschen. Nur für Admins der
 * Gruppe und den Administrator (GroupPolicy::update).
 */
class GroupAdministrationController extends Controller
{
    /** Sitzungsschlüssel der Erfolgsmeldung nach dem Löschen. */
    public const STATUS = 'group-administration-status';

    public function __construct(private readonly UnusedIssuerAccounts $unusedAccounts) {}

    public function show(Group $group): View
    {
        $this->authorize('update', $group);

        return view('groups.administration', [
            'group' => $group,
            'unusedAccounts' => $this->unusedAccounts->list($group),
        ]);
    }

    public function destroyAccount(Group $group, InvoiceIssuerAccount $invoiceIssuerAccount): RedirectResponse
    {
        $this->authorize('update', $group);

        $this->unusedAccounts->delete($group, $invoiceIssuerAccount);

        return $this->backWithStatus($group, 1);
    }

    public function destroyAllAccounts(Group $group): RedirectResponse
    {
        $this->authorize('update', $group);

        return $this->backWithStatus($group, $this->unusedAccounts->deleteAll($group));
    }

    private function backWithStatus(Group $group, int $deleted): RedirectResponse
    {
        return redirect()->route('groups.administration', $group)->with(self::STATUS, trans_choice(
            '{0} Es gab keine leeren Kundenaccounts.|{1} Ein leerer Kundenaccount wurde gelöscht.|[2,*] :count leere Kundenaccounts wurden gelöscht.',
            $deleted,
        ));
    }
}
