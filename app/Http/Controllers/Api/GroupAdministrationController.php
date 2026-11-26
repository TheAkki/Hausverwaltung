<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Group;
use App\Models\InvoiceIssuerAccount;
use App\Services\GroupAdministration\UnusedIssuerAccounts;
use Illuminate\Http\JsonResponse;

/**
 * REST-API der Gruppen-Administration, gespiegelt von GroupAdministrationController:
 * leere Kundenaccounts auflisten und löschen – einzeln oder alle. Nur für Admins der
 * Gruppe und den Administrator (GroupPolicy::update).
 */
class GroupAdministrationController extends Controller
{
    /** Feld der Antwort beim Löschen aller leeren Accounts. */
    public const DELETED_FIELD = 'deleted';

    /** Felder des Rechnungsstellers in der Liste (ohne Bank- und Kontaktdaten). */
    private const ISSUER_FIELDS = ['id', 'name', 'first_name', 'company_name'];

    public function __construct(private readonly UnusedIssuerAccounts $unusedAccounts) {}

    public function index(Group $group): JsonResponse
    {
        $this->authorize('update', $group);

        return response()->json($this->unusedAccounts->list($group)->map(fn (InvoiceIssuerAccount $account) => [
            ...$account->withoutRelations()->toArray(),
            'label' => $account->label(),
            'invoice_issuer' => [
                ...$account->invoiceIssuer->only(self::ISSUER_FIELDS),
                'full_name' => $account->invoiceIssuer->fullName(),
            ],
        ])->all());
    }

    public function destroy(Group $group, InvoiceIssuerAccount $invoiceIssuerAccount): JsonResponse
    {
        $this->authorize('update', $group);

        $this->unusedAccounts->delete($group, $invoiceIssuerAccount);

        return response()->json(status: 204);
    }

    public function destroyAll(Group $group): JsonResponse
    {
        $this->authorize('update', $group);

        return response()->json([self::DELETED_FIELD => $this->unusedAccounts->deleteAll($group)]);
    }
}
