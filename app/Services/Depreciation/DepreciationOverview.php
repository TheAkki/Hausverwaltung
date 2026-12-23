<?php

namespace App\Services\Depreciation;

use App\Models\Cost;
use App\Models\FixedAsset;
use App\Models\ManagementGroup;
use Illuminate\Support\Collection;

/**
 * Abschnitt "Absetzung für Abnutzung" der Steuerübersicht (Konzept.md "#### Abschreibungen
 * (AfA)"): je Anlagegut der Verwaltungsgruppe, das im Jahr im Bestand ist oder abgeht, die
 * Werte des Jahres, dazu Summen und Hinweise (GWG, Rechnung mit steuerrelevanten
 * Kostenzeilen). Gemeinsam für Webseite und API.
 */
final class DepreciationOverview
{
    private const YEAR_START = '%04d-01-01';

    private const YEAR_END = '%04d-12-31';

    public function __construct(private readonly DepreciationSchedule $schedule) {}

    /**
     * @return array{assets: list<array<string, mixed>>, total_depreciation: float, total_write_off: float, total: float}
     */
    public function for(ManagementGroup $managementGroup, int $year): array
    {
        $assets = $managementGroup->fixedAssets()
            ->with('managementUnit')
            ->whereDate('acquisition_date', '<=', sprintf(self::YEAR_END, $year))
            ->where(fn ($query) => $query->whereNull('disposal_date')->orWhereDate('disposal_date', '>=', sprintf(self::YEAR_START, $year)))
            ->orderBy('acquisition_date')->orderBy('id')
            ->get();
        $doubleCounted = $this->invoicesWithTaxRelevantCosts($assets);

        $rows = [];

        foreach ($assets as $asset) {
            $values = $this->schedule->forYear($asset, $year);

            if ($this->schedule->isRelevant($asset, $values)) {
                $rows[] = $this->row($asset, $values, $doubleCounted);
            }
        }

        $depreciation = round(array_sum(array_column($rows, 'depreciation')), MONEY_DECIMALS);
        $writeOff = round(array_sum(array_column($rows, 'disposal_write_off')), MONEY_DECIMALS);

        return [
            'assets' => $rows,
            'total_depreciation' => $depreciation,
            'total_write_off' => $writeOff,
            'total' => round($depreciation + $writeOff, MONEY_DECIMALS),
        ];
    }

    /**
     * @param  array<string, mixed>  $values  DepreciationSchedule::forYear()
     * @param  array<int, true>  $doubleCounted  Rechnungs-IDs mit steuerrelevanten Kostenzeilen
     * @return array<string, mixed>
     */
    private function row(FixedAsset $asset, array $values, array $doubleCounted): array
    {
        return [
            'id' => $asset->id,
            'description' => $asset->description,
            'type' => $asset->type,
            'type_label' => $asset->typeLabel(),
            'management_unit' => $asset->managementUnit?->street,
            'invoice_id' => $asset->invoice_id,
            'acquisition_date' => $asset->acquisition_date->toDateString(),
            'acquisition_cost' => (float) $asset->acquisition_cost,
            FixedAsset::FIELD_USEFUL_LIFE => $asset->useful_life_years,
            FixedAsset::FIELD_RATE => $asset->depreciation_rate === null ? null : (float) $asset->depreciation_rate,
            'disposal_date' => $asset->disposal_date?->toDateString(),
            'disposal_type' => $asset->disposal_type,
            'disposal_type_label' => $asset->disposalTypeLabel(),
            ...collect($values)->except('year')->all(),
            'is_low_value' => $asset->isLowValue(),
            'invoice_counted_as_expense' => $asset->invoice_id !== null && isset($doubleCounted[$asset->invoice_id]),
        ];
    }

    /**
     * Rechnungen der Anlagegüter, die steuerrelevante Kostenzeilen haben – deren Zahlung
     * zählt sonst zusätzlich zur AfA als Werbungskosten. Eine Abfrage für alle.
     *
     * @param  Collection<int, FixedAsset>  $assets
     * @return array<int, true>
     */
    private function invoicesWithTaxRelevantCosts(Collection $assets): array
    {
        $invoiceIds = $assets->pluck('invoice_id')->filter()->unique()->values();

        if ($invoiceIds->isEmpty()) {
            return [];
        }

        return Cost::whereIn('invoice_id', $invoiceIds)
            ->whereHas('costCategory', fn ($query) => $query->where('is_tax_relevant', true))
            ->distinct()->pluck('invoice_id')
            ->mapWithKeys(fn ($id) => [(int) $id => true])->all();
    }
}
