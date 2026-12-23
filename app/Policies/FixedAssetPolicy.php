<?php

namespace App\Policies;

use App\Models\FixedAsset;
use App\Models\User;

/**
 * Ein Anlagegut sehen darf, wer in der Benutzergruppe seiner Verwaltungsgruppe ist;
 * ändern nur mit Schreibrolle – ein Viewer liest nur (Konzept.md "### Benutzergruppen").
 */
class FixedAssetPolicy
{
    public function view(User $user, FixedAsset $fixedAsset): bool
    {
        return $user->groups->contains($fixedAsset->managementGroup->user_group_id);
    }

    public function update(User $user, FixedAsset $fixedAsset): bool
    {
        return $user->canWriteGroup($fixedAsset->managementGroup->user_group_id);
    }
}
