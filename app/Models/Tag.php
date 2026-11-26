<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Ein Tag einer Benutzergruppe (Konzept.md "#### Tags"), angebracht an Rechnungen und
 * Forderungen. Innerhalb einer Gruppe ist der Name ohne Rücksicht auf Groß- und
 * Kleinschreibung eindeutig (name_key); die zuerst verwendete Schreibweise bleibt.
 */
#[Fillable(['group_id', 'name', 'name_key'])]
#[Hidden(['name_key', 'pivot'])]
class Tag extends Model
{
    public const NAME_MAX_LENGTH = 50;

    /** Der Schlüssel, an dem ein Name in seiner Gruppe wiedererkannt wird. */
    public static function keyOf(string $name): string
    {
        return mb_strtolower($name);
    }

    /**
     * @return BelongsTo<Group, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }

    /**
     * @return BelongsToMany<Invoice, $this>
     */
    public function invoices(): BelongsToMany
    {
        return $this->belongsToMany(Invoice::class);
    }

    /**
     * @return BelongsToMany<SettlementClaim, $this>
     */
    public function settlementClaims(): BelongsToMany
    {
        return $this->belongsToMany(SettlementClaim::class);
    }

    /**
     * Tags der Gruppen, in denen der Benutzer Mitglied ist.
     *
     * @param  Builder<Tag>  $query
     * @return Builder<Tag>
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $query->whereIn('group_id', $user->groups()->select('groups.id'));
    }

    /**
     * Tags mit einem dieser Namen (ohne Rücksicht auf Groß- und Kleinschreibung).
     *
     * @param  Builder<Tag>  $query
     * @param  list<string>  $names
     * @return Builder<Tag>
     */
    public function scopeNamed(Builder $query, array $names): Builder
    {
        return $query->whereIn('name_key', array_map(self::keyOf(...), $names));
    }
}
