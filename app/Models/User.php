<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\GroupRole;
use App\Observers\UserObserver;
use App\Services\AdministratorAccount;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Laravel\Sanctum\HasApiTokens;

/**
 * Represents an authenticated application user, belonging to many Groups (with a
 * role pivot), owning Groups, and having a UI Theme.
 */
#[Fillable(['name', 'email', 'password', 'theme_id'])]
#[Hidden(['password', 'remember_token'])]
#[ObservedBy(UserObserver::class)]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'must_change_password' => 'boolean',
        ];
    }

    protected function email(): Attribute
    {
        return Attribute::make(
            set: fn (string $value) => strtolower($value),
        );
    }

    /**
     * @return BelongsToMany<Group, $this>
     */
    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(Group::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * @return HasMany<Group, $this>
     */
    public function ownedGroups(): HasMany
    {
        return $this->hasMany(Group::class, 'owner_id');
    }

    /**
     * Die persönliche Gruppe ("Gruppe von <Name>"): Der UserObserver legt sie beim
     * Erstellen des Benutzers an, sie ist deshalb die erste Gruppe, die er besitzt.
     * Gemeinsame Gruppen, in denen er nur Mitglied ist, zählen nicht.
     */
    public function personalGroup(): ?Group
    {
        return $this->ownedGroups()->orderBy('id')->first();
    }

    public function isAdminOf(Group $group): bool
    {
        return $this->roleIn($group->id) === GroupRole::Admin;
    }

    /**
     * Die Rolle in der Gruppe, null ohne Mitgliedschaft.
     */
    public function roleIn(mixed $groupId): ?GroupRole
    {
        $membership = $groupId === null ? null : $this->groups->firstWhere('id', (int) $groupId);

        return $membership === null ? null : GroupRole::fromPivot($membership->pivot->role);
    }

    /**
     * Die Gruppen, deren Daten der Benutzer ändern darf (Admin oder Benutzer, nicht
     * Viewer – Konzept.md "### Benutzergruppen"). Aus der schon geladenen Relation
     * groups, ohne weitere Abfrage.
     *
     * @return Collection<int, Group>
     */
    public function writableGroups(): Collection
    {
        return $this->groups
            ->filter(fn (Group $group) => GroupRole::fromPivot($group->pivot->role)->canWrite())
            ->values();
    }

    /**
     * @return Collection<int, int>
     */
    public function writableGroupIds(): Collection
    {
        return $this->writableGroups()->pluck('id');
    }

    /**
     * Ob der Benutzer die Daten der Gruppe ändern darf. Ein Viewer darf das nie,
     * auch nicht mit einem API-Token, der "Schreiben" hat.
     */
    public function canWriteGroup(mixed $groupId): bool
    {
        return $this->roleIn($groupId)?->canWrite() ?? false;
    }

    /** Ob der Benutzer in mindestens einer Gruppe schreiben darf. */
    public function canWriteAnyGroup(): bool
    {
        return $this->writableGroupIds()->isNotEmpty();
    }

    /**
     * Whether this user is the Administrator account (ADMIN_EMAIL, see
     * AdministratorAccount), which may additionally export/import ALL settings
     * (Backup-Konzept), not just its own data. Without a configured ADMIN_EMAIL
     * nobody is the Administrator, not even an account with an empty address.
     */
    public function isAdministrator(): bool
    {
        return app(AdministratorAccount::class)->isAdministratorEmail($this->email);
    }

    /**
     * @return BelongsTo<Theme, $this>
     */
    public function theme(): BelongsTo
    {
        return $this->belongsTo(Theme::class);
    }
}
