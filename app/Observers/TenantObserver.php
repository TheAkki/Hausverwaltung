<?php

namespace App\Observers;

use App\Models\Tenant;
use App\Services\GroupOwnership\GroupOwnership;
use App\Support\FileStorage;
use Illuminate\Support\Facades\DB;

/**
 * Ein Mieter darf nicht in eine andere Benutzergruppe wechseln, solange ihn ein
 * Mietvertrag einer Verwaltungsgruppe der bisherigen Gruppe verwendet (siehe
 * GroupOwnership).
 *
 * Beim Löschen verschwinden auch die Dateien seiner Dokumente (die Zeilen entfernt die
 * Datenbank selbst, cascadeOnDelete).
 */
class TenantObserver
{
    /**
     * Die Dateien werden erst nach dem Festschreiben gelöscht – wird das Löschen
     * zurückgenommen (TransactionPerRequest), bleiben die Dokumente erhalten.
     */
    public function deleting(Tenant $tenant): void
    {
        $paths = $tenant->documents()->pluck('file_path')->all();

        DB::afterCommit(function () use ($paths) {
            foreach ($paths as $path) {
                FileStorage::delete($path);
            }
        });
    }

    public function updating(Tenant $tenant): void
    {
        if (GroupOwnership::isSuspended() || ! $tenant->isDirty('user_group_id')) {
            return;
        }

        foreach ($tenant->leases()->with('rentalUnit.managementUnit.managementGroup')->get() as $lease) {
            GroupOwnership::assertTenantFits($tenant, $lease->rentalUnit->managementUnit->managementGroup, GroupOwnership::FIELD_GROUP);
        }
    }
}
