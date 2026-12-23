<?php

namespace App\Services\GroupOwnership;

use App\Models\Tenant;
use App\Rules\TenantGroupChangeAllowed;
use App\Services\AttachedDocuments;

/**
 * Einen Mieter in eine andere Benutzergruppe holen (Konzept.md "### Mieter") – eine
 * Logik für Weboberfläche und API. Berechtigung und Zielgruppe prüfen die Requests
 * (CopyTenantRequest, MoveTenantRequest).
 */
final class TenantGroupTransfer
{
    public function __construct(
        private readonly MasterDataCopier $copier,
        private readonly AttachedDocuments $documents,
    ) {}

    /**
     * Kopiert den Mieter; gibt es in der Gruppe schon einen gleichen (Name und
     * Anschrift), wird dieser genommen. Mit $withDocuments kommen die Dokumente mit, die
     * dort noch fehlen. Das Original bleibt unverändert.
     *
     * @return array{tenant: Tenant, created: bool, documents: int}
     */
    public function copy(Tenant $tenant, int $groupId, bool $withDocuments): array
    {
        [$target, $created] = $this->copier->copyTo($tenant, $groupId);
        $documents = $withDocuments ? $this->documents->copyAll($tenant, $target) : 0;

        return ['tenant' => $target, 'created' => $created, 'documents' => $documents];
    }

    /**
     * Verschiebt den Mieter samt Dokumenten. Die Requests prüfen vorher; die Prüfung
     * hier ist das Sicherheitsnetz für jeden anderen Aufrufer.
     *
     * @throws \LogicException wenn der Mieter einem Mietvertrag zugeordnet ist
     */
    public function move(Tenant $tenant, int $groupId): Tenant
    {
        if ($tenant->user_group_id !== $groupId && TenantGroupChangeAllowed::hasLeases($tenant)) {
            throw new \LogicException(TenantGroupChangeAllowed::message());
        }

        $tenant->update(['user_group_id' => $groupId]);

        return $tenant;
    }
}
