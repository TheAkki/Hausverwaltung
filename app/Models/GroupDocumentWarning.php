<?php

namespace App\Models;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Einstellung der Dokumenten-Warnung einer Gruppe für einen Platzhalter (Konzept.md
 * "##### Überprüfung auf fehlende Dokumente"): ob er geprüft wird und ab wann.
 */
#[Fillable(['group_id', 'slot', 'active', 'warning_start'])]
class GroupDocumentWarning extends Model
{
    protected function casts(): array
    {
        return [
            'slot' => LeaseDocumentSlot::class,
            'active' => 'boolean',
            'warning_start' => DocumentWarningStart::class,
        ];
    }

    /**
     * @return BelongsTo<Group, $this>
     */
    public function group(): BelongsTo
    {
        return $this->belongsTo(Group::class);
    }
}
