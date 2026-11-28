<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Anteil einer Serie an einer Kostenkategorie (Konzept.md "#### Serie"): Der Betrag ist
 * Teil des Startwerts der Prognose und bestimmt das Verhältnis, in dem eine Prognose
 * auf die Kategorien verteilt wird.
 */
#[Fillable(['invoice_series_id', 'cost_category_id', 'amount'])]
class InvoiceSeriesAllocation extends Model
{
    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
        ];
    }

    /**
     * @return BelongsTo<InvoiceSeries, $this>
     */
    public function series(): BelongsTo
    {
        return $this->belongsTo(InvoiceSeries::class, 'invoice_series_id');
    }

    /**
     * @return BelongsTo<CostCategory, $this>
     */
    public function costCategory(): BelongsTo
    {
        return $this->belongsTo(CostCategory::class);
    }
}
