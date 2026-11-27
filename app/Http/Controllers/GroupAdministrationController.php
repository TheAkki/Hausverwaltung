<?php

namespace App\Http\Controllers;

use App\Enums\DocumentWarningStart;
use App\Models\Group;
use App\Models\InvoiceIssuerAccount;
use App\Models\Tag;
use App\Services\GroupAdministration\UnusedIssuerAccounts;
use App\Services\LeaseDocuments\DocumentWarningSettings;
use App\Services\Tags\RecordTags;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Administrationsseite einer Benutzergruppe (Konzept.md "Benutzergruppen →
 * Administration"): Aufräumen, z. B. leere Kundenaccounts löschen, und die Tags der
 * Gruppe (Konzept.md "#### Tags") auflisten und löschen sowie die Dokumenten-Warnung
 * einstellen (Konzept.md "##### Überprüfung auf fehlende Dokumente"). Nur für Admins der
 * Gruppe und den Administrator (GroupPolicy::update bzw. TagPolicy::delete).
 */
class GroupAdministrationController extends Controller
{
    /** Sitzungsschlüssel der Erfolgsmeldung nach dem Löschen. */
    public const STATUS = 'group-administration-status';

    public function __construct(
        private readonly UnusedIssuerAccounts $unusedAccounts,
        private readonly RecordTags $tags,
        private readonly DocumentWarningSettings $documentWarnings,
    ) {}

    public function show(Group $group): View
    {
        $this->authorize('update', $group);

        return view('groups.administration', [
            'group' => $group,
            'unusedAccounts' => $this->unusedAccounts->list($group),
            'tags' => $this->tags->ofGroup($group),
            'documentWarnings' => $this->documentWarnings->forGroup($group),
            'warningStarts' => DocumentWarningStart::cases(),
        ]);
    }

    /** Speichert, welche Dokumentenplatzhalter die Gruppe prüft und ab wann. */
    public function updateDocumentWarnings(Request $request, Group $group): RedirectResponse
    {
        $this->authorize('update', $group);

        $this->documentWarnings->updateFromRequest($request, $group);

        return redirect()->route('groups.administration', $group)->withFragment('document-warnings')
            ->with(self::STATUS, __('Die Dokumenten-Warnung wurde gespeichert.'));
    }

    /** Löscht ein Tag der Gruppe; es verschwindet von allen Rechnungen und Forderungen. */
    public function destroyTag(Group $group, Tag $tag): RedirectResponse
    {
        $this->authorize('delete', $tag);

        $this->tags->delete($tag);

        return redirect()->route('groups.administration', $group)->withFragment('tags')
            ->with(self::STATUS, __('Das Tag „:name“ wurde gelöscht.', ['name' => $tag->name]));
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
