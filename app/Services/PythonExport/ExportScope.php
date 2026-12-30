<?php

namespace App\Services\PythonExport;

use App\Enums\GroupRole;
use App\Models\Group;
use App\Models\User;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Welche Gruppen eines Benutzers in den Export kommen (php artisan export:python --scope):
 *
 * - "all": die persönliche Gruppe und alle Gruppen, in denen er Mitglied ist,
 * - "admin": die persönliche Gruppe und die Gruppen, in denen er Admin ist,
 * - "personal": nur die persönliche Gruppe.
 *
 * Die persönliche Gruppe steht immer zuerst.
 */
final class ExportScope
{
    public const ALL = 'all';

    public const ADMIN = 'admin';

    public const PERSONAL = 'personal';

    public const VALUES = [self::ALL, self::ADMIN, self::PERSONAL];

    public static function assertValid(string $scope): void
    {
        if (! in_array($scope, self::VALUES, true)) {
            throw new InvalidArgumentException(__('Unbekannter Umfang ":scope"; möglich sind :values.', [
                'scope' => $scope, 'values' => implode(', ', self::VALUES),
            ]));
        }
    }

    /**
     * @return Collection<int, Group>
     */
    public static function groupsOf(User $user, string $scope): Collection
    {
        self::assertValid($scope);
        $personal = $user->personalGroup();
        $groups = $scope === self::PERSONAL ? collect() : $user->groups()->orderBy('groups.id')->get()
            ->filter(fn (Group $group) => $scope === self::ALL || self::isAdmin($group))
            ->reject(fn (Group $group) => $personal !== null && $group->id === $personal->id);

        return collect($personal === null ? [] : [$personal])->merge($groups)->values();
    }

    private static function isAdmin(Group $group): bool
    {
        return GroupRole::fromPivot($group->pivot->role) === GroupRole::Admin;
    }
}
