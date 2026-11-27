<?php

namespace App\Models;

use App\Enums\LeaseDocumentSlot;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Represents a stored file (e.g. contract PDF) attached to a Lease. With a slot it fills
 * one of the Dokumentenplatzhalter (Konzept.md "#### Dokumente", at most one document per
 * slot), otherwise it is a "weiteres Dokument" with an optional description.
 */
#[Fillable(['lease_id', 'slot', 'file_path', 'original_name', 'description'])]
class LeaseDocument extends Model
{
    /** Höchstlänge der Beschreibung eines weiteren Dokuments. */
    public const DESCRIPTION_MAX_LENGTH = 255;

    protected function casts(): array
    {
        return ['slot' => LeaseDocumentSlot::class];
    }

    /**
     * @return BelongsTo<Lease, $this>
     */
    public function lease(): BelongsTo
    {
        return $this->belongsTo(Lease::class);
    }
}
