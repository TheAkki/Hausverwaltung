<?php

namespace App\Policies;

use App\Models\InvoiceSeries;
use App\Models\User;

/**
 * Wie eine Rechnung (InvoicePolicy): Eine Serie sieht und bearbeitet nur, wer zur
 * Benutzergruppe der Verwaltungsgruppe ihrer Zuordnung gehört.
 */
class InvoiceSeriesPolicy
{
    public function viewAny(User $user): bool
    {
        return true;
    }

    public function view(User $user, InvoiceSeries $series): bool
    {
        $managementGroup = $series->managementGroup();

        return $managementGroup !== null && $user->groups->contains($managementGroup->user_group_id);
    }

    public function create(User $user): bool
    {
        return true;
    }

    public function update(User $user, InvoiceSeries $series): bool
    {
        return $this->canWrite($user, $series);
    }

    public function delete(User $user, InvoiceSeries $series): bool
    {
        return $this->canWrite($user, $series);
    }

    /**
     * Ändern nur mit Schreibrolle in der Benutzergruppe – ein Viewer liest nur
     * (Konzept.md "### Benutzergruppen").
     */
    private function canWrite(User $user, InvoiceSeries $series): bool
    {
        return $user->canWriteGroup($series->managementGroup()?->user_group_id);
    }
}
