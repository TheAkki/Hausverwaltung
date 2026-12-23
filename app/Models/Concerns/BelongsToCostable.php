<?php

namespace App\Models\Concerns;

use App\Models\Lease;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Models\RentalUnit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Ein Datensatz mit einer Zuordnung (costable: Verwaltungsgruppe, Verwaltungseinheit,
 * Mieteinheit oder Mietvertrag) – Rechnung und Serie. Sichtbarkeit, Verwaltungsgruppe
 * und Anzeige der Zuordnung sind für beide gleich.
 */
trait BelongsToCostable
{
    /**
     * @return MorphTo<Model, $this>
     */
    public function costable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Scopes records to those whose costable (ManagementGroup/Unit/RentalUnit/Lease,
     * whichever it directly targets) belongs to a management group the given user
     * is a member of.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        $managementGroupIds = ManagementGroup::visibleTo($user)->pluck('id');
        $managementUnitIds = ManagementUnit::whereIn('management_group_id', $managementGroupIds)->pluck('id');
        $rentalUnitIds = RentalUnit::whereIn('management_unit_id', $managementUnitIds)->pluck('id');
        $leaseIds = Lease::whereIn('rental_unit_id', $rentalUnitIds)->pluck('id');

        return $query->where(function (Builder $q) use ($managementGroupIds, $managementUnitIds, $rentalUnitIds, $leaseIds) {
            $q->where(fn (Builder $q2) => $q2->where('costable_type', 'management_group')->whereIn('costable_id', $managementGroupIds))
                ->orWhere(fn (Builder $q2) => $q2->where('costable_type', 'management_unit')->whereIn('costable_id', $managementUnitIds))
                ->orWhere(fn (Builder $q2) => $q2->where('costable_type', 'rental_unit')->whereIn('costable_id', $rentalUnitIds))
                ->orWhere(fn (Builder $q2) => $q2->where('costable_type', 'lease')->whereIn('costable_id', $leaseIds));
        });
    }

    /**
     * The ManagementGroup that owns this record's costable scope, regardless of which
     * of the costable types it was assigned to directly. Used for authorization
     * checks (a user may only see/edit records of groups they belong to).
     */
    public function managementGroup(): ?ManagementGroup
    {
        return match (true) {
            $this->costable instanceof ManagementGroup => $this->costable,
            $this->costable instanceof ManagementUnit => $this->costable->managementGroup,
            $this->costable instanceof RentalUnit => $this->costable->managementUnit->managementGroup,
            $this->costable instanceof Lease => $this->costable->rentalUnit->managementUnit->managementGroup,
            default => null,
        };
    }

    /**
     * Die Verwaltungseinheit der Zuordnung: die Verwaltungseinheit selbst bzw. die der
     * Mieteinheit oder des Mietvertrags; null bei einer Zuordnung zur Verwaltungsgruppe.
     * Eine Logik für die Vorbelegung eines Anlageguts im Web und für den Seeder.
     */
    public function costableManagementUnit(): ?ManagementUnit
    {
        return match (true) {
            $this->costable instanceof ManagementUnit => $this->costable,
            $this->costable instanceof RentalUnit => $this->costable->managementUnit,
            $this->costable instanceof Lease => $this->costable->rentalUnit->managementUnit,
            default => null,
        };
    }

    /**
     * Display label for the costable scope (Wirkungsrahmen), e.g.
     * "Verwaltungseinheit: Musterstraße 1".
     */
    public function costableLabel(): string
    {
        return match (true) {
            $this->costable instanceof ManagementGroup => 'Verwaltungsgruppe: '.($this->costable->description ?? "#{$this->costable->id}"),
            $this->costable instanceof ManagementUnit => 'Verwaltungseinheit: '.$this->costable->street,
            $this->costable instanceof RentalUnit => 'Mieteinheit: '.$this->costable->label(),
            $this->costable instanceof Lease => 'Mietvertrag: '.$this->costable->tenantNames(),
            default => '–',
        };
    }
}
