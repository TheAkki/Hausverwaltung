<?php

namespace App\Services\GroupAdministration;

use App\Enums\GroupRole;
use App\Models\Group;
use App\Models\User;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Mitglieder einer Benutzergruppe hinzufügen und ihre Rolle ändern (Konzept.md
 * "### Benutzergruppen"): Admin, Benutzer oder Viewer (nur Lesen). Eine Logik für
 * Web und API. Der Besitzer bleibt immer schreibberechtigt: Er kann nicht zum Viewer
 * gemacht werden, sonst könnte er seine eigene Gruppe nicht mehr pflegen.
 */
final class GroupMembers
{
    /** Formularfeld der Rolle. */
    public const FIELD_ROLE = 'role';

    /** Rolle beim Hinzufügen ohne Angabe. */
    public const DEFAULT_ROLE = GroupRole::User;

    /**
     * @return list<mixed>
     */
    public static function roleRules(bool $required): array
    {
        return [$required ? 'required' : 'nullable', 'string', Rule::enum(GroupRole::class)];
    }

    /**
     * Fügt den Benutzer mit der Rolle hinzu. Ist er schon Mitglied, bleibt seine
     * Rolle unverändert (ändern über changeRole()).
     */
    public function add(Group $group, User $user, ?string $role): void
    {
        if ($group->users()->whereKey($user->id)->exists()) {
            return;
        }

        $this->assertOwnerKeepsWriting($group, $user, $this->role($role));
        $group->users()->attach($user->id, [self::FIELD_ROLE => $this->role($role)->value]);
    }

    /**
     * Ändert die Rolle eines Mitglieds. Ein Benutzer, der nicht Mitglied ist, wird
     * dabei nicht hinzugefügt.
     */
    public function changeRole(Group $group, User $user, string $role): void
    {
        if (! $group->users()->whereKey($user->id)->exists()) {
            throw ValidationException::withMessages([
                self::FIELD_ROLE => __('Der Benutzer ist kein Mitglied dieser Gruppe.'),
            ]);
        }

        $this->assertOwnerKeepsWriting($group, $user, $this->role($role));
        $group->users()->updateExistingPivot($user->id, [self::FIELD_ROLE => $this->role($role)->value]);
    }

    private function role(?string $role): GroupRole
    {
        return $role === null || $role === '' ? self::DEFAULT_ROLE : GroupRole::from($role);
    }

    private function assertOwnerKeepsWriting(Group $group, User $user, GroupRole $role): void
    {
        if ($group->owner_id === $user->id && ! $role->canWrite()) {
            throw ValidationException::withMessages([
                self::FIELD_ROLE => __('Der Besitzer der Gruppe kann nicht auf „Nur Lesen“ gesetzt werden.'),
            ]);
        }
    }
}
