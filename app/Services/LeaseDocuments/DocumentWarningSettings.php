<?php

namespace App\Services\LeaseDocuments;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use App\Models\Group;
use App\Models\GroupDocumentWarning;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Einstellungen der Dokumenten-Warnung je Gruppe (Konzept.md "##### Überprüfung auf
 * fehlende Dokumente"): je Platzhalter ein-/ausgeschaltet und "Warnung ab". Ohne
 * gespeicherte Einstellung gilt der Standard aus Konzept.md (LeaseDocumentSlot).
 */
final class DocumentWarningSettings
{
    /** Formularfeld: Platzhalter => {active, warning_start}. */
    public const FIELD = 'warnings';

    public const FIELD_ACTIVE = 'active';

    public const FIELD_START = 'warning_start';

    /**
     * Teilangaben sind erlaubt – nicht genannte Platzhalter bleiben, wie sie sind.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [
            self::FIELD => ['required', 'array', 'array:'.implode(',', LeaseDocumentSlot::values())],
            self::FIELD.'.*' => ['required', 'array:'.self::FIELD_ACTIVE.','.self::FIELD_START],
            self::FIELD.'.*.'.self::FIELD_ACTIVE => ['sometimes', 'boolean'],
            self::FIELD.'.*.'.self::FIELD_START => ['sometimes', Rule::enum(DocumentWarningStart::class)],
        ];
    }

    /**
     * @return array<string, WarningRule> Platzhalter-Wert => Einstellung, in Reihenfolge der Platzhalter
     */
    public function forGroup(Group $group): array
    {
        return $this->forGroupIds([$group->id])[$group->id];
    }

    /**
     * Die Einstellungen mehrerer Gruppen mit einer Abfrage.
     *
     * @param  iterable<int>  $groupIds
     * @return array<int, array<string, WarningRule>>
     */
    public function forGroupIds(iterable $groupIds): array
    {
        $ids = collect($groupIds)->unique()->values();
        $stored = GroupDocumentWarning::whereIn('group_id', $ids)->get()->groupBy('group_id');
        $defaults = [];

        foreach (LeaseDocumentSlot::cases() as $slot) {
            $defaults[$slot->value] = WarningRule::default($slot);
        }

        return $ids->mapWithKeys(function (int $groupId) use ($stored, $defaults) {
            $rules = $defaults;

            foreach ($stored->get($groupId, []) as $warning) {
                $rules[$warning->slot->value] = new WarningRule($warning->slot, $warning->active, $warning->warning_start);
            }

            return [$groupId => $rules];
        })->all();
    }

    /**
     * Prüft die Eingaben und speichert sie.
     *
     * @return array<string, WarningRule>
     */
    public function updateFromRequest(Request $request, Group $group): array
    {
        return $this->update($group, $request->validate(self::rules())[self::FIELD]);
    }

    /**
     * Speichert die angegebenen Platzhalter; fehlt ein Feld, bleibt sein bisheriger Wert.
     *
     * @param  array<string, array<string, mixed>>  $warnings  bereits validiert
     * @return array<string, WarningRule>
     */
    public function update(Group $group, array $warnings): array
    {
        $current = $this->forGroup($group);

        foreach ($warnings as $slot => $values) {
            $rule = $current[$slot];
            $group->documentWarnings()->updateOrCreate(['slot' => $rule->slot], [
                'active' => array_key_exists(self::FIELD_ACTIVE, $values)
                    ? filter_var($values[self::FIELD_ACTIVE], FILTER_VALIDATE_BOOLEAN) : $rule->active,
                'warning_start' => isset($values[self::FIELD_START])
                    ? DocumentWarningStart::from($values[self::FIELD_START]) : $rule->start,
            ]);
        }

        return $this->forGroup($group);
    }
}
