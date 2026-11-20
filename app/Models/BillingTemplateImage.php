<?php

namespace App\Models;

use App\Support\FileStorage;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein weiteres Bild einer Abrechnungsvorlage (Konzept.md "#### Template": "andere
 * Bild-Dateien ..., die im Template eingefügt werden können"). Das Template spricht es
 * über seinen Namen an: <img src="{{ $images['unterschrift'] }}">.
 */
#[Fillable(['name', 'file_path', 'original_name'])]
#[Hidden(['file_path'])]
class BillingTemplateImage extends Model
{
    /** Erlaubte Namen: Kleinbuchstaben, Ziffern, "-" und "_" – direkt als Array-Schlüssel nutzbar. */
    public const NAME_PATTERN = '/^[a-z0-9][a-z0-9_-]*$/';

    public const NAME_MAX_LENGTH = 50;

    /**
     * @return BelongsTo<BillingTemplate, $this>
     */
    public function billingTemplate(): BelongsTo
    {
        return $this->belongsTo(BillingTemplate::class);
    }

    public function url(): string
    {
        return route('files.billing-template-extra-image', $this);
    }

    public function dataUri(): ?string
    {
        return FileStorage::dataUri($this->file_path);
    }
}
