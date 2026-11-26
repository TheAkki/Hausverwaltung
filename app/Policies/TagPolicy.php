<?php

namespace App\Policies;

use App\Models\Tag;
use App\Models\User;

/**
 * Tags sind je Benutzergruppe sichtbar (Konzept.md "#### Tags"). Anbringen und
 * Entfernen an einem Datensatz darf, wer den Datensatz bearbeiten darf; ein Tag
 * gruppenweit löschen nur ein Admin der Gruppe und der Administrator.
 */
class TagPolicy
{
    public function view(User $user, Tag $tag): bool
    {
        return $user->groups->contains($tag->group_id) || $user->isAdministrator();
    }

    public function delete(User $user, Tag $tag): bool
    {
        return $user->isAdminOf($tag->group) || $user->isAdministrator();
    }
}
