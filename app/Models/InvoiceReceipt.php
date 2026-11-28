<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Ein Beleg (Datei) einer Rechnung – eine Rechnung kann mehrere haben, z. B. die
 * Rechnung selbst und eine Korrektur oder Gutschrift.
 */
#[Fillable(['invoice_id', 'file_path', 'original_name'])]
class InvoiceReceipt extends Model
{
    /** Felder in der JSON-Ausgabe (REST-API); der Speicherpfad bleibt intern. */
    protected $visible = ['id', 'original_name'];

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Angezeigter Dateiname (ohne Originalnamen der Name der gespeicherten Datei).
     */
    public function displayName(): string
    {
        return $this->original_name ?? basename($this->file_path);
    }
}
