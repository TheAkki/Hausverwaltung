<?php

namespace App\Policies;

use App\Models\Group;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Authorizes access to Group models: membership grants view, admin role grants
 * update. Deleting: the owner only while nobody else is a member, the Administrator
 * always, the personal group never. The Administrator (who sets up user accounts and
 * their groups) may view and manage every group.
 */
class GroupPolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, Group $group): bool
    {
        return $group->users->contains($user->id) || $user->isAdministrator();
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return true;
    }

    /**
     * Determine whether the user can update the model (manage membership).
     */
    public function update(User $user, Group $group): bool
    {
        return $user->isAdminOf($group) || $user->isAdministrator();
    }

    /**
     * Löschen (Konzept.md "## API" → Gruppen): Die persönliche Gruppe nie, sonst der
     * Administrator immer und der Besitzer nur, solange außer ihm niemand Mitglied ist.
     * Die Begründung steht in der Antwort, damit Web und API sie anzeigen können.
     */
    public function delete(User $user, Group $group): Response
    {
        if ($group->isPersonal()) {
            return Response::deny(__('Die persönliche Gruppe kann nicht gelöscht werden.'));
        }

        if ($user->isAdministrator()) {
            return Response::allow();
        }

        if ($group->owner_id !== $user->id) {
            return Response::deny(__('Nur der Besitzer kann die Gruppe löschen.'));
        }

        return $group->hasOtherMembers()
            ? Response::deny(__('Die Gruppe hat noch weitere Mitglieder. Entferne sie zuerst, dann kannst du die Gruppe löschen.'))
            : Response::allow();
    }
}
