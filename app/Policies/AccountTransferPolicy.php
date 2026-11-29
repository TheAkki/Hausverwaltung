<?php

namespace App\Policies;

use App\Models\AccountTransfer;
use App\Models\User;

/**
 * Eine Umbuchung sehen und bearbeiten darf, wer in der Benutzergruppe der
 * Verwaltungsgruppe ihrer Konten ist (beide Konten gehören zu derselben).
 */
class AccountTransferPolicy
{
    public function view(User $user, AccountTransfer $accountTransfer): bool
    {
        return $user->groups->contains($accountTransfer->fromAccount->managementGroup->user_group_id);
    }

    public function update(User $user, AccountTransfer $accountTransfer): bool
    {
        return $this->canWrite($user, $accountTransfer);
    }

    /**
     * Ändern nur mit Schreibrolle in der Benutzergruppe – ein Viewer liest nur
     * (Konzept.md "### Benutzergruppen").
     */
    private function canWrite(User $user, AccountTransfer $accountTransfer): bool
    {
        return $user->canWriteGroup($accountTransfer->fromAccount->managementGroup->user_group_id);
    }
}
