<?php

namespace App\Policies;

use App\Models\AccountExternalRepayment;
use App\Models\User;

/**
 * Eine externe Sondertilgung sehen darf, wer in der Benutzergruppe der Verwaltungsgruppe
 * ihres Kontos ist; ändern nur mit Schreibrolle – ein Viewer liest nur (Konzept.md
 * "### Benutzergruppen").
 */
class AccountExternalRepaymentPolicy
{
    public function view(User $user, AccountExternalRepayment $externalRepayment): bool
    {
        return $user->groups->contains($externalRepayment->account->managementGroup->user_group_id);
    }

    public function update(User $user, AccountExternalRepayment $externalRepayment): bool
    {
        return $user->canWriteGroup($externalRepayment->account->managementGroup->user_group_id);
    }
}
