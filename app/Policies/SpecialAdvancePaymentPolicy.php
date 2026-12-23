<?php

namespace App\Policies;

use App\Models\SpecialAdvancePayment;
use App\Models\User;

/**
 * Eine Sondervorauszahlung sehen darf, wer in der Benutzergruppe ihrer
 * Verwaltungsgruppe ist; ändern nur mit Schreibrolle – wie bei Forderung und
 * Mietvertrag (Konzept.md "### Benutzergruppen").
 */
class SpecialAdvancePaymentPolicy
{
    public function view(User $user, SpecialAdvancePayment $specialAdvancePayment): bool
    {
        $managementGroup = $specialAdvancePayment->managementGroup();

        return $managementGroup !== null && $user->groups->contains($managementGroup->user_group_id);
    }

    public function update(User $user, SpecialAdvancePayment $specialAdvancePayment): bool
    {
        return $user->canWriteGroup($specialAdvancePayment->managementGroup()?->user_group_id);
    }
}
