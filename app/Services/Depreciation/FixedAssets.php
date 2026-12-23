<?php

namespace App\Services\Depreciation;

use App\Models\FixedAsset;
use App\Models\Invoice;
use App\Models\ManagementGroup;
use App\Rules\DateAfterField;
use Closure;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Anlagegüter anlegen und ändern – eine Logik für Weboberfläche, REST-API und Seeder
 * (Konzept.md "#### Abschreibungen (AfA)"):
 *
 * - Genau eines von Nutzungsdauer (ganze Jahre) und AfA-Satz (Prozent) ist anzugeben;
 *   beim Speichern wird das andere geleert.
 * - Verwaltungseinheit und Rechnung gehören zur Verwaltungsgruppe des Anlageguts.
 * - Ein Abgang hat Datum und Art und liegt nicht vor dem Anschaffungsdatum; ohne
 *   Abgangsdatum wird die Abgangsart geleert.
 */
final class FixedAssets
{
    /** Kleinste Anschaffungskosten (ein Cent). */
    public const MIN_COST = 0.01;

    /** Größter Betrag, den die Spalte decimal(12,2) aufnimmt. */
    public const MAX_COST = 9999999999.99;

    /** Größter AfA-Satz in Prozent (Abschreibung in einem Jahr). */
    public const MAX_RATE = 100;

    public const MIN_USEFUL_LIFE = 1;

    /** Längste Notiz (Zeichen). */
    public const MAX_NOTES = 10000;

    public const MAX_DESCRIPTION = 255;

    private const CENTS_PER_EURO = 100;

    /**
     * Validierungsregeln für Anlegen und Ändern. $acquisitionDate ist die Eingabe des
     * Anschaffungsdatums, gegen die das Abgangsdatum geprüft wird (DateAfterField statt
     * "after_or_equal:acquisition_date", siehe dort).
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(ManagementGroup $managementGroup, mixed $acquisitionDate = null): array
    {
        $maxYears = $this->maxUsefulLife();

        return [
            'type' => ['required', 'string', Rule::in(FixedAsset::TYPES)],
            'description' => ['required', 'string', 'max:'.self::MAX_DESCRIPTION],
            'acquisition_date' => ['required', 'date'],
            'acquisition_cost' => ['required', 'numeric', 'min:'.self::MIN_COST, 'max:'.self::MAX_COST],
            FixedAsset::FIELD_USEFUL_LIFE => [
                'nullable', 'integer', 'min:'.self::MIN_USEFUL_LIFE, 'max:'.$maxYears,
                'required_without:'.FixedAsset::FIELD_RATE, 'prohibits:'.FixedAsset::FIELD_RATE,
            ],
            FixedAsset::FIELD_RATE => [
                'nullable', 'numeric', 'min:'.$this->minRate(), 'max:'.self::MAX_RATE,
                'required_without:'.FixedAsset::FIELD_USEFUL_LIFE,
            ],
            'management_unit_id' => [
                'nullable', 'integer',
                Rule::exists('management_units', 'id')->where('management_group_id', $managementGroup->id),
            ],
            'invoice_id' => ['nullable', 'integer', $this->invoiceOf($managementGroup)],
            'disposal_date' => [
                'nullable', 'date',
                new DateAfterField(is_string($acquisitionDate) ? $acquisitionDate : null, __('Der Abgang darf nicht vor dem Anschaffungsdatum liegen.'), orEqual: true),
            ],
            'disposal_type' => ['nullable', 'required_with:disposal_date', 'string', Rule::in(FixedAsset::DISPOSAL_TYPES)],
            'notes' => ['nullable', 'string', 'max:'.self::MAX_NOTES],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated  nach rules() geprüfte Werte
     */
    public function create(ManagementGroup $managementGroup, array $validated): FixedAsset
    {
        return FixedAsset::create([...$this->attributes($validated), 'management_group_id' => $managementGroup->id]);
    }

    /**
     * @param  array<string, mixed>  $validated  nach rules() geprüfte Werte
     */
    public function update(FixedAsset $asset, array $validated): FixedAsset
    {
        $asset->update($this->attributes($validated));

        return $asset;
    }

    /**
     * Prüft Werte außerhalb einer Anfrage (Seeder) mit denselben Regeln.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(ManagementGroup $managementGroup, array $values): array
    {
        return Validator::make($values, $this->rules($managementGroup, $values['acquisition_date'] ?? null))->validate();
    }

    /**
     * Vorbelegung eines neuen Anlageguts aus seiner Rechnung (Beleg): Anschaffungsdatum
     * = Rechnungsdatum, Verwaltungseinheit aus der Zuordnung der Rechnung, Bezeichnung =
     * Beschreibung der Rechnung und Anschaffungskosten = Rechnungsbetrag abzüglich der
     * Anlagegüter, die schon zu dieser Rechnung gehören (so lässt sich eine Rechnung auf
     * mehrere Anlagegüter aufteilen). Ist nichts mehr übrig, bleibt der Betrag leer.
     *
     * @return array<string, mixed>
     */
    public function defaultsFromInvoice(Invoice $invoice): array
    {
        return [
            'type' => FixedAsset::TYPE_MOVABLE,
            'description' => $this->descriptionOf($invoice),
            'acquisition_date' => $invoice->invoice_date,
            'acquisition_cost' => $this->remainingAmountOf($invoice),
            'management_unit_id' => $invoice->costableManagementUnit()?->id,
            'invoice_id' => $invoice->id,
        ];
    }

    /**
     * Ob die Rechnung zur Verwaltungsgruppe gehört (über ihre Zuordnung).
     */
    public static function invoiceBelongsTo(Invoice $invoice, ManagementGroup $managementGroup): bool
    {
        return $invoice->managementGroup()?->is($managementGroup) ?? false;
    }

    /**
     * Kleinster AfA-Satz: 100 % über die längste erlaubte Nutzungsdauer.
     */
    public function minRate(): float
    {
        return round(self::MAX_RATE / $this->maxUsefulLife(), 2);
    }

    public function maxUsefulLife(): int
    {
        return max(self::MIN_USEFUL_LIFE, (int) config('depreciation.max_useful_life_years'));
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(array $validated): array
    {
        $attributes = collect($validated)->only([
            'type', 'description', 'acquisition_date', 'acquisition_cost', 'management_unit_id', 'invoice_id',
            'disposal_date', 'disposal_type', 'notes',
        ])->all();
        $attributes[FixedAsset::FIELD_USEFUL_LIFE] = $validated[FixedAsset::FIELD_USEFUL_LIFE] ?? null;
        $attributes[FixedAsset::FIELD_RATE] = $attributes[FixedAsset::FIELD_USEFUL_LIFE] === null
            ? ($validated[FixedAsset::FIELD_RATE] ?? null)
            : null;
        $attributes['management_unit_id'] ??= null;
        $attributes['invoice_id'] ??= null;
        $attributes['disposal_date'] ??= null;

        if ($attributes['disposal_date'] === null) {
            $attributes['disposal_type'] = null;
        }

        return $attributes;
    }

    private function descriptionOf(Invoice $invoice): ?string
    {
        $description = trim((string) $invoice->description);

        return $description === '' ? null : mb_substr($description, 0, self::MAX_DESCRIPTION);
    }

    /**
     * Rechnungsbetrag minus Anschaffungskosten der Anlagegüter dieser Rechnung, in Cent
     * gerechnet; null, wenn nichts übrig ist.
     */
    private function remainingAmountOf(Invoice $invoice): ?string
    {
        $remaining = $this->cents($invoice->amount) - $this->cents($invoice->fixedAssets()->sum('acquisition_cost'));

        return $remaining > 0 ? number_format($remaining / self::CENTS_PER_EURO, 2, '.', '') : null;
    }

    private function cents(mixed $amount): int
    {
        return (int) round((float) $amount * self::CENTS_PER_EURO);
    }

    private function invoiceOf(ManagementGroup $managementGroup): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($managementGroup): void {
            $invoice = Invoice::find($value);

            if ($invoice === null || ! self::invoiceBelongsTo($invoice, $managementGroup)) {
                $fail(__('Die Rechnung gehört nicht zu dieser Verwaltungsgruppe.'));
            }
        };
    }
}
