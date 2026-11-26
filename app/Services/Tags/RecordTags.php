<?php

namespace App\Services\Tags;

use App\Models\Group;
use App\Models\Invoice;
use App\Models\SettlementClaim;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Tags an Rechnungen und Forderungen (Konzept.md "#### Tags") – eine Logik für
 * Weboberfläche, REST-API, Seeder und Backup:
 *
 * - ein Datensatz hat beliebig viele Tags (höchstens MAX_PER_RECORD);
 * - ein noch unbekannter Name legt das Tag an, und zwar in der Benutzergruppe der
 *   Verwaltungsgruppe des Datensatzes – Tags sind je Gruppe sichtbar;
 * - Namen werden getrimmt, Leerraum zusammengefasst und ohne Rücksicht auf Groß- und
 *   Kleinschreibung wiedererkannt (die zuerst verwendete Schreibweise bleibt);
 * - ein Tag bleibt bestehen, wenn es an keinem Datensatz mehr hängt, bis es gelöscht
 *   wird (nur Admins der Gruppe und der Administrator, siehe TagPolicy).
 */
final class RecordTags
{
    /** Feld der Tags in Formularen und Anfragen. */
    public const FIELD = 'tags';

    public const MAX_PER_RECORD = 30;

    /** Trenner im Textfeld des Formulars ("Heizung, Wartung"). */
    public const SEPARATOR = ',';

    /** Kein Trenner und keine Steuerzeichen im Namen. */
    public const NAME_PATTERN = '/^[^,\p{C}]+$/u';

    /**
     * Regeln für die Tags einer Anfrage (eine Liste von Namen). Ohne Feld bleiben die
     * Tags eines Datensatzes unverändert, eine leere Liste entfernt alle.
     *
     * @return array<string, list<string>>
     */
    public static function rules(bool $required = false): array
    {
        return [
            self::FIELD => [$required ? 'present' : 'sometimes', 'array', 'max:'.self::MAX_PER_RECORD],
            self::FIELD.'.*' => ['required', 'string', 'max:'.Tag::NAME_MAX_LENGTH, 'regex:'.self::NAME_PATTERN],
        ];
    }

    /**
     * Verständliche Meldungen zu den Regeln.
     *
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [
            self::FIELD.'.*.regex' => __('Ein Tag darf kein Komma und keine Steuerzeichen enthalten.'),
            self::FIELD.'.*.max' => __('Ein Tag darf höchstens :max Zeichen lang sein.'),
            self::FIELD.'.max' => __('Ein Datensatz kann höchstens :max Tags haben.'),
        ];
    }

    /**
     * Die Namen aus dem Textfeld des Formulars ("Heizung, Wartung") bzw. aus einer
     * Liste; leere Einträge fallen weg.
     *
     * @return list<string>
     */
    public static function split(mixed $input): array
    {
        $parts = match (true) {
            is_string($input) => explode(self::SEPARATOR, $input),
            is_array($input) => $input,
            default => [],
        };

        $names = [];
        foreach ($parts as $part) {
            $name = is_string($part) || is_int($part) || is_float($part) ? self::clean((string) $part) : '';
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * Nur gültige Namen (Länge, kein Komma, keine Steuerzeichen), ohne Dubletten,
     * höchstens MAX_PER_RECORD – für Daten, die nicht durch die Validierung liefen
     * (Backup-Dateien).
     *
     * @return list<string>
     */
    public static function valid(mixed $input): array
    {
        $names = array_filter(
            self::normalize(self::split($input)),
            fn (string $name) => mb_strlen($name) <= Tag::NAME_MAX_LENGTH && preg_match(self::NAME_PATTERN, $name) === 1,
        );

        return array_slice(array_values($names), 0, self::MAX_PER_RECORD);
    }

    /**
     * Bereinigte Namen ohne Dubletten (Groß- und Kleinschreibung zählt nicht), in der
     * angegebenen Reihenfolge und Schreibweise.
     *
     * @param  list<string>  $names
     * @return list<string>
     */
    public static function normalize(array $names): array
    {
        $unique = [];
        foreach ($names as $name) {
            $name = self::clean($name);
            if ($name !== '') {
                $unique[Tag::keyOf($name)] ??= $name;
            }
        }

        return array_values($unique);
    }

    private static function clean(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $name));
    }

    /**
     * Die Tags aus der Anfrage – null, wenn sie keine enthält. Das Textfeld des
     * Formulars wird dafür in eine Liste umgewandelt.
     *
     * @return list<string>|null
     *
     * @throws ValidationException
     */
    public function fromRequest(Request $request, bool $required = false): ?array
    {
        if (! $request->has(self::FIELD) && ! $required) {
            return null;
        }

        if ($request->has(self::FIELD) && ! is_array($request->input(self::FIELD))) {
            $request->merge([self::FIELD => self::split($request->input(self::FIELD))]);
        }

        return $request->validate(self::rules($required), self::messages())[self::FIELD] ?? [];
    }

    /**
     * Setzt die Tags aus der Anfrage, sofern sie welche enthält.
     *
     * @param  list<string>|null  $names
     */
    public function syncIfGiven(Invoice|SettlementClaim $record, ?array $names): void
    {
        if ($names !== null) {
            $this->sync($record, $names);
        }
    }

    /**
     * Setzt die Tags eines Datensatzes auf genau diese Namen; fehlende Tags entstehen in
     * seiner Gruppe.
     *
     * @param  list<string>  $names
     * @return Collection<int, Tag>
     *
     * @throws ValidationException wenn der Datensatz zu keiner Gruppe gehört
     */
    public function sync(Invoice|SettlementClaim $record, array $names): Collection
    {
        $names = self::normalize($names);
        $groupId = $this->groupIdOf($record);

        if ($groupId === null) {
            throw ValidationException::withMessages([
                self::FIELD => __('Ohne Zuordnung zu einer Verwaltungsgruppe kann der Datensatz keine Tags haben.'),
            ]);
        }

        $ids = array_map(fn (string $name) => $this->findOrCreate($groupId, $name)->id, $names);
        $record->tags()->sync($ids);
        $record->unsetRelation('tags');

        return $record->tags()->get();
    }

    /** Die Benutzergruppe, in der die Tags des Datensatzes liegen. */
    public function groupIdOf(Invoice|SettlementClaim $record): ?int
    {
        $managementGroup = $record->managementGroup();

        if ($managementGroup !== null) {
            return $managementGroup->user_group_id;
        }

        return $record instanceof Invoice ? $record->invoiceIssuer?->user_group_id : null;
    }

    /** Das Tag dieses Namens in der Gruppe – vorhanden oder neu angelegt. */
    public function findOrCreate(int $groupId, string $name): Tag
    {
        $name = self::clean($name);

        return Tag::firstOrCreate(
            ['group_id' => $groupId, 'name_key' => Tag::keyOf($name)],
            ['name' => $name],
        );
    }

    /** Löscht das Tag; es verschwindet dabei von allen Rechnungen und Forderungen. */
    public function delete(Tag $tag): void
    {
        $tag->delete();
    }

    /**
     * Die Tags einer Gruppe mit der Zahl ihrer Rechnungen und Forderungen.
     *
     * @return Collection<int, Tag>
     */
    public function ofGroup(Group $group): Collection
    {
        return $this->withCounts($group->tags()->getQuery())->get();
    }

    /**
     * Alle Tags der Gruppen des Benutzers, optional nur einer Gruppe und/oder nur mit
     * diesem Namen (Groß- und Kleinschreibung zählt nicht).
     *
     * @return Collection<int, Tag>
     */
    public function visibleTo(User $user, ?int $groupId = null, ?string $name = null): Collection
    {
        $query = Tag::visibleTo($user)->with('group:id,name');
        if ($groupId !== null) {
            $query->where('group_id', $groupId);
        }
        if ($name !== null) {
            $query->named([self::clean($name)]);
        }

        return $this->withCounts($query)->get();
    }

    /**
     * Die Namen aller sichtbaren Tags, je Name einmal – für die Vorschläge im Formular
     * und die Suche (wie gleichnamige Kategorien mehrerer Gruppen).
     *
     * @return list<string>
     */
    public function suggestions(User $user): array
    {
        return Tag::visibleTo($user)->orderBy('name')->pluck('name')
            ->unique(fn (string $name) => Tag::keyOf($name))->values()->all();
    }

    /**
     * @param  Builder<Tag>  $query
     * @return Builder<Tag>
     */
    private function withCounts($query)
    {
        return $query->withCount(['invoices', 'settlementClaims'])->orderBy('name')->orderBy('id');
    }
}
