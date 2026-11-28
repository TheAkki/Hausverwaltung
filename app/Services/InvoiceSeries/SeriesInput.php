<?php

namespace App\Services\InvoiceSeries;

use App\Models\InvoiceSeries;
use Illuminate\Validation\Rule;

/**
 * Form der Eingabe einer Serie – gleich für Webformular und REST-API. Die fachlichen
 * Regeln prüft SeriesRecorder.
 */
final class SeriesInput
{
    /** Zuordnung im Format "typ:id", z. B. "management_unit:3". */
    public const COSTABLE_PATTERN = '/^[a-z_]+:\d+$/';

    /** Höchstzahl der Kategorien einer Serie. */
    public const MAX_ALLOCATIONS = 20;

    /**
     * @param  bool  $partial  beim Ändern über die API: nur angegebene Felder prüfen
     * @return array<string, list<mixed>>
     */
    public static function rules(bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return [
            'invoice_issuer_id' => [$required, 'integer', 'exists:invoice_issuers,id'],
            'invoice_issuer_account_id' => ['nullable', 'integer', 'exists:invoice_issuer_accounts,id'],
            'costable' => [$required, 'string', 'regex:'.self::COSTABLE_PATTERN],
            'description' => ['nullable', 'string', 'max:'.InvoiceSeries::DESCRIPTION_MAX_LENGTH],
            'periodicity' => [$required, Rule::in(InvoiceSeries::PERIODICITIES)],
            'recurrence_start' => [$required, 'date'],
            'recurrence_end' => ['nullable', 'date'],
            SeriesRecorder::FIELD_ALLOCATIONS => [$required, 'array', 'max:'.self::MAX_ALLOCATIONS],
            SeriesRecorder::FIELD_ALLOCATIONS.'.*.cost_category_id' => ['nullable', 'integer', 'exists:cost_categories,id'],
            SeriesRecorder::FIELD_ALLOCATIONS.'.*.amount' => ['nullable', 'numeric'],
        ];
    }

    /**
     * Die Aufteilung ohne leere Zeilen (Formular mit freien Zeilen).
     *
     * @param  array<string, mixed>  $validated
     * @return list<array{cost_category_id: int, amount: float}>|null null, wenn nicht angegeben
     */
    public static function allocations(array $validated): ?array
    {
        if (! array_key_exists(SeriesRecorder::FIELD_ALLOCATIONS, $validated)) {
            return null;
        }

        return collect($validated[SeriesRecorder::FIELD_ALLOCATIONS] ?? [])
            ->filter(fn ($row) => is_array($row) && ! empty($row['cost_category_id']))
            ->map(fn (array $row) => [
                'cost_category_id' => (int) $row['cost_category_id'],
                'amount' => round((float) ($row['amount'] ?? 0), 2),
            ])
            ->values()
            ->all();
    }

    /**
     * Die Felder der Serie selbst (ohne Zuordnung und Aufteilung).
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function attributes(array $validated): array
    {
        return collect($validated)->only([
            'invoice_issuer_id', 'invoice_issuer_account_id', 'description', 'periodicity', 'recurrence_start', 'recurrence_end',
        ])->all();
    }
}
