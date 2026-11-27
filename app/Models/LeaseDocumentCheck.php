<?php

namespace App\Models;

use App\Enums\LeaseDocumentSlot;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Checkbox je Mietvertrag und Dokumentenplatzhalter (Konzept.md "#### Dokumente"): ob der
 * Platzhalter bei diesem Mietvertrag geprüft wird.
 */
#[Fillable(['lease_id', 'slot', 'active'])]
class LeaseDocumentCheck extends Model
{
    protected function casts(): array
    {
        return ['slot' => LeaseDocumentSlot::class, 'active' => 'boolean'];
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }
}
