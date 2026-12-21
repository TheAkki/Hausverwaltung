<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Represents a billing period (Abrechnungszeitraum) belonging to a ManagementGroup,
 * over which costs and invoice occurrences are grouped.
 */
#[Fillable(['management_group_id', 'start_date', 'end_date', 'description'])]
class BillingInterval extends Model
{
    use HasFactory;

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    /**
     * @return BelongsTo<ManagementGroup, $this>
     */
    public function managementGroup(): BelongsTo
    {
        return $this->belongsTo(ManagementGroup::class);
    }

    /**
     * Gehört dieses Abrechnungsintervall zur angegebenen Verwaltungsgruppe? Routen mit
     * Verwaltungseinheit/-gruppe und Abrechnungsintervall prüfen das, damit über die ID
     * eines fremden Intervalls weder dessen Zeitraum sichtbar wird noch Kosten
     * verschiedener Verwaltungsgruppen vermischt werden.
     */
    public function belongsToManagementGroup(int|string|null $managementGroupId): bool
    {
        return $managementGroupId !== null
            && (int) $this->management_group_id === (int) $managementGroupId;
    }
}
