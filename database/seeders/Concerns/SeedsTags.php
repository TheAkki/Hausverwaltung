<?php

namespace Database\Seeders\Concerns;

use App\Models\Invoice;
use App\Models\SettlementClaim;
use App\Services\Tags\RecordTags;
use Illuminate\Support\Facades\Validator;

/**
 * "Tag" einer Rechnung bzw. Forderung (Konzept.md "## Testdaten"): eine Liste von Namen
 * (ein einzelner Name geht auch). Ist der Eintrag angegeben, hat der Datensatz danach
 * genau diese Tags – auch ein bei einem früheren Lauf schon angelegter; ohne Eintrag
 * bleiben seine Tags unverändert. Fehlende Tags entstehen in der Benutzergruppe der
 * Verwaltungsgruppe (RecordTags, dieselbe Logik wie Weboberfläche und API).
 */
trait SeedsTags
{
    private const TAG_KEY = 'Tag';

    /**
     * @param  array<string, mixed>  $data  der Eintrag der Rechnung bzw. Forderung
     */
    private function seedTags(Invoice|SettlementClaim $record, array $data, string $context): void
    {
        $value = $data[self::TAG_KEY] ?? null;

        if ($value === null) {
            return;
        }

        $names = $this->tagNames($value, $context);
        $validator = Validator::make([RecordTags::FIELD => $names], RecordTags::rules(required: true), RecordTags::messages());

        if ($validator->fails()) {
            throw new \RuntimeException("{$context}: \"".self::TAG_KEY.'": '.$validator->errors()->first());
        }

        app(RecordTags::class)->sync($record, $names);
    }

    /**
     * @return list<string>
     */
    private function tagNames(mixed $value, string $context): array
    {
        $entries = is_array($value) ? array_values($value) : [$value];

        foreach ($entries as $entry) {
            if (! is_string($entry) && ! is_int($entry) && ! is_float($entry)) {
                throw new \RuntimeException("{$context}: \"".self::TAG_KEY.'" muss eine Liste von Namen sein ("- Name" je Zeile).');
            }
        }

        return RecordTags::split(array_map(fn ($entry) => (string) $entry, $entries));
    }
}
