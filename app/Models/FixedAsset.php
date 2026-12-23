<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Anlagegut (Konzept.md "#### Abschreibungen (AfA)"): ein Gegenstand oder Gebäude einer
 * Verwaltungsgruppe, das linear und monatsgenau abgeschrieben wird – über eine
 * Nutzungsdauer in Jahren oder einen jährlichen AfA-Satz in Prozent (genau eines von
 * beiden). Den Abschreibungsplan berechnet App\Services\Depreciation\DepreciationSchedule.
 *
 * @property int $id
 * @property int $management_group_id
 * @property int|null $management_unit_id
 * @property int|null $invoice_id
 * @property string $type
 * @property string $description
 * @property Carbon $acquisition_date
 * @property string $acquisition_cost
 * @property int|null $useful_life_years
 * @property string|null $depreciation_rate
 * @property Carbon|null $disposal_date
 * @property string|null $disposal_type
 * @property string|null $notes
 */
#[Fillable([
    'management_group_id', 'management_unit_id', 'invoice_id', 'type', 'description', 'acquisition_date',
    'acquisition_cost', 'useful_life_years', 'depreciation_rate', 'disposal_date', 'disposal_type', 'notes',
])]
class FixedAsset extends Model
{
    public const TYPE_MOVABLE = 'movable';

    public const TYPE_BUILDING = 'building';

    public const TYPES = [self::TYPE_MOVABLE, self::TYPE_BUILDING];

    public const DISPOSAL_SALE = 'sale';

    /** Verschrottung oder Zerstörung: Der Restbuchwert wird im Abgangsjahr abgesetzt. */
    public const DISPOSAL_SCRAPPING = 'scrapping';

    public const DISPOSAL_TYPES = [self::DISPOSAL_SALE, self::DISPOSAL_SCRAPPING];

    public const FIELD_USEFUL_LIFE = 'useful_life_years';

    public const FIELD_RATE = 'depreciation_rate';

    protected function casts(): array
    {
        return [
            'acquisition_date' => 'date',
            'acquisition_cost' => 'decimal:2',
            self::FIELD_USEFUL_LIFE => 'integer',
            self::FIELD_RATE => 'decimal:2',
            'disposal_date' => 'date',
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
     * @return BelongsTo<ManagementUnit, $this>
     */
    public function managementUnit(): BelongsTo
    {
        return $this->belongsTo(ManagementUnit::class);
    }

    /**
     * @return BelongsTo<Invoice, $this>
     */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /**
     * Arten mit ihrer (übersetzten) Beschriftung.
     *
     * @return array<string, string>
     */
    public static function typeLabels(): array
    {
        return [self::TYPE_MOVABLE => __('beweglich'), self::TYPE_BUILDING => __('Gebäude')];
    }

    /**
     * Abgangsarten mit ihrer (übersetzten) Beschriftung.
     *
     * @return array<string, string>
     */
    public static function disposalTypeLabels(): array
    {
        return [self::DISPOSAL_SALE => __('Verkauf'), self::DISPOSAL_SCRAPPING => __('Verschrottung')];
    }

    public function typeLabel(): string
    {
        return self::typeLabels()[$this->type] ?? $this->type;
    }

    public function disposalTypeLabel(): ?string
    {
        return $this->disposal_type === null ? null : (self::disposalTypeLabels()[$this->disposal_type] ?? $this->disposal_type);
    }

    /**
     * Bewegliches Anlagegut bis zur GWG-Grenze (config depreciation.low_value_threshold):
     * dürfte sofort abgezogen werden – nur ein Hinweis.
     */
    public function isLowValue(): bool
    {
        return $this->type === self::TYPE_MOVABLE
            && (float) $this->acquisition_cost <= (float) config('depreciation.low_value_threshold');
    }
}
