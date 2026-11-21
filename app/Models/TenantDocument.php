<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Eine gespeicherte Datei (z. B. Ausweiskopie, Schufa-Auskunft) eines Mieters.
 */
#[Fillable(['tenant_id', 'file_path', 'original_name'])]
class TenantDocument extends Model
{
    /**
     * @return BelongsTo<Tenant, $this>
     */
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }
}
