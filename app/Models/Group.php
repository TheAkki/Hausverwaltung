<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A user group (Nutzergruppe) owned by a User, with members attached via a role-carrying pivot.
 */
#[Fillable(['name', 'description', 'owner_id'])]
class Group extends Model
{
    use HasFactory;

    /**
     * Jede Gruppe bekommt beim Anlegen eine dauerhafte Kennung (uuid), die mit ins
     * Backup geht (Konzept.md "#### Hinzufügen oder Ersetzen"). Sie ist nicht
     * massenweise zuweisbar; nur der Backup-Import übernimmt eine aus dem Backup.
     */
    protected static function booted(): void
    {
        static::creating(function (Group $group) {
            $group->uuid ??= (string) Str::uuid();
        });
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * Die Tags der Gruppe (Konzept.md "#### Tags": sichtbar je Gruppe).
     *
     * @return HasMany<Tag, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    /**
     * Abweichende Einstellungen der Dokumenten-Warnung (Konzept.md "##### Überprüfung
     * auf fehlende Dokumente"); fehlt ein Platzhalter, gilt sein Standard.
     *
     * @return HasMany<GroupDocumentWarning, $this>
     */
    public function documentWarnings(): HasMany
    {
        return $this->hasMany(GroupDocumentWarning::class);
    }

    /**
     * Ob das die persönliche Gruppe ihres Besitzers ist ("Gruppe von <Name>", siehe
     * User::personalGroup()) – sie verschwindet nur zusammen mit dem Benutzer.
     */
    public function isPersonal(): bool
    {
        return $this->owner_id !== null
            && self::where('owner_id', $this->owner_id)->orderBy('id')->value('id') === $this->getKey();
    }

    /**
     * Ob außer dem Besitzer noch jemand Mitglied ist.
     */
    public function hasOtherMembers(): bool
    {
        return $this->users()->whereKeyNot($this->owner_id)->exists();
    }
}
