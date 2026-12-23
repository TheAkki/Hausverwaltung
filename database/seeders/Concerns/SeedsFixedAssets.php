<?php

namespace Database\Seeders\Concerns;

use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Models\ManagementUnit;
use App\Services\Depreciation\FixedAssets;
use Illuminate\Validation\ValidationException;

/**
 * "Anlagegut-*" (Konzept.md "#### Abschreibungen (AfA)", "## Testdaten") unter einer
 * Verwaltungsgruppe, einer Verwaltungseinheit oder einer Rechnung. Dieselben Regeln wie
 * Weboberfläche und REST-API (FixedAssets). Ein Anlagegut wird an Verwaltungsgruppe,
 * Bezeichnung, Anschaffungsdatum und Rechnung wiedererkannt; seine übrigen Werte gelten
 * auch für ein schon vorhandenes.
 */
trait SeedsFixedAssets
{
    private const FIXED_ASSET_KEY = 'Anlagegut';

    /** YAML-Werte der Art => gespeicherter Wert. */
    private const FIXED_ASSET_TYPES = [
        'beweglich' => FixedAsset::TYPE_MOVABLE,
        'Gebäude' => FixedAsset::TYPE_BUILDING,
    ];

    /** YAML-Werte der Abgangsart => gespeicherter Wert. */
    private const FIXED_ASSET_DISPOSAL_TYPES = [
        'Verkauf' => FixedAsset::DISPOSAL_SALE,
        'Verschrottung' => FixedAsset::DISPOSAL_SCRAPPING,
    ];

    /**
     * Anlagegüter einer Verwaltungsgruppe oder Verwaltungseinheit (ohne Rechnung).
     *
     * @param  array<string, mixed>  $data
     */
    private function seedFixedAssetsOf(array $data, ManagementGroup $managementGroup, ?ManagementUnit $managementUnit, string $context): void
    {
        foreach ($this->entriesMatchingWithKeys($data, self::FIXED_ASSET_KEY) as $key => $assetData) {
            $this->seedFixedAsset($assetData, $managementGroup, $managementUnit, null, "{$context}, ".self::FIXED_ASSET_KEY."-{$key}");
        }
    }

    /**
     * Anlagegüter mit einer Rechnung als Beleg: Verwaltungsgruppe und -einheit folgen aus
     * der Zuordnung der Rechnung, das Anschaffungsdatum ist ohne Angabe das Rechnungsdatum.
     *
     * @param  array<string, mixed>  $data
     */
    private function seedFixedAssetsOfInvoice(array $data, Invoice $invoice, string $context): void
    {
        $entries = $this->entriesMatchingWithKeys($data, self::FIXED_ASSET_KEY);

        if ($entries === []) {
            return;
        }

        $managementGroup = $invoice->managementGroup();

        if ($managementGroup === null) {
            throw new \RuntimeException("Rechnung {$context}: Ein Anlagegut braucht eine Rechnung mit Zuordnung zu einer Verwaltungsgruppe.");
        }

        foreach ($entries as $key => $assetData) {
            $this->seedFixedAsset($assetData, $managementGroup, $invoice->costableManagementUnit(), $invoice,
                "Rechnung {$context}, ".self::FIXED_ASSET_KEY."-{$key}");
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function seedFixedAsset(array $data, ManagementGroup $managementGroup, ?ManagementUnit $managementUnit, ?Invoice $invoice, string $context): FixedAsset
    {
        $assets = app(FixedAssets::class);
        $values = $this->fixedAssetValues($data, $managementUnit, $invoice, $context);

        try {
            $validated = $assets->validate($managementGroup, $values);
        } catch (ValidationException $exception) {
            throw new \RuntimeException("{$context}: ".implode(' ', $exception->validator->errors()->all()), previous: $exception);
        }

        $existing = $managementGroup->fixedAssets()
            ->where('description', $validated['description'])
            ->whereDate('acquisition_date', $validated['acquisition_date'])
            ->where(fn ($query) => $invoice === null ? $query->whereNull('invoice_id') : $query->where('invoice_id', $invoice->id))
            ->first();

        return $existing === null ? $assets->create($managementGroup, $validated) : $assets->update($existing, $validated);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function fixedAssetValues(array $data, ?ManagementUnit $managementUnit, ?Invoice $invoice, string $context): array
    {
        try {
            return [
                'type' => $this->mappedFixedAssetValue($data['Art'] ?? 'beweglich', self::FIXED_ASSET_TYPES, 'Art'),
                'description' => trim((string) ($data['Bezeichnung'] ?? '')),
                'acquisition_date' => $this->parseDate($data['Anschaffung'] ?? null) ?? $invoice?->invoice_date?->toDateString(),
                'acquisition_cost' => $this->parseDecimal($data['Betrag'] ?? null),
                FixedAsset::FIELD_USEFUL_LIFE => $data['Nutzungsdauer'] ?? null,
                FixedAsset::FIELD_RATE => $this->parseDecimal($data['AfA-Satz'] ?? null),
                'management_unit_id' => $managementUnit?->id,
                'invoice_id' => $invoice?->id,
                'disposal_date' => $this->parseDate($data['Abgang'] ?? null),
                'disposal_type' => isset($data['Abgangsart'])
                    ? $this->mappedFixedAssetValue($data['Abgangsart'], self::FIXED_ASSET_DISPOSAL_TYPES, 'Abgangsart')
                    : null,
                'notes' => $data['Notiz'] ?? null,
            ];
        } catch (\RuntimeException $exception) {
            throw new \RuntimeException("{$context}: {$exception->getMessage()}", previous: $exception);
        }
    }

    /**
     * @param  array<string, string>  $map
     */
    private function mappedFixedAssetValue(mixed $value, array $map, string $field): string
    {
        $mapped = is_scalar($value) ? ($map[trim((string) $value)] ?? null) : null;

        if ($mapped === null) {
            throw new \RuntimeException("'{$field}' muss ".implode(' oder ', array_keys($map)).' sein, nicht "'.(is_scalar($value) ? $value : get_debug_type($value)).'".');
        }

        return $mapped;
    }
}
