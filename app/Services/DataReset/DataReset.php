<?php

namespace App\Services\DataReset;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Leert alle Fachdaten und lässt die Benutzer stehen ("php artisan hv:reset-data"):
 * Konten, Passwörter, Anmeldungen, API-Tokens, Themes und die persönliche Gruppe jedes
 * Benutzers bleiben, alles andere wird gelöscht – auch gemeinsame Gruppen und fremde
 * Mitglieder persönlicher Gruppen. Danach sieht die Datenbank aus wie nach
 * "migrate:fresh", nur mit den alten Benutzern; es läuft kein Seeder (auch nicht für
 * Referenzdaten wie Standardkategorien und Standardvorlage).
 *
 * Geleert wird jede Tabelle, die nicht in KEPT_TABLES steht – auch künftige. Die
 * Reihenfolge ergibt sich aus den Fremdschlüsseln (abhängige Tabellen zuerst), damit
 * der Reset ohne abgeschaltete Fremdschlüssel in einer Transaktion läuft (SQLite
 * erlaubt das Abschalten in einer Transaktion nicht) und auf jeder unterstützten
 * Datenbank gleich arbeitet. Hochgeladene Dateien bleiben liegen; "files:prune"
 * entfernt sie danach.
 */
class DataReset
{
    /** Gruppen: nur die persönliche jedes Benutzers bleibt. */
    public const GROUPS_TABLE = 'groups';

    /** Mitgliedschaften: nur die des Besitzers in seiner persönlichen Gruppe bleibt. */
    public const MEMBERSHIPS_TABLE = 'group_user';

    /**
     * Tabellen, die der Reset nie anfasst: Benutzer samt Anmeldungen und Tokens, Themes
     * und die Infrastruktur von Laravel (Migrationen, Cache, Warteschlange).
     */
    public const KEPT_TABLES = [
        'migrations',
        'users',
        'password_reset_tokens',
        'sessions',
        'personal_access_tokens',
        'themes',
        // Backup-Läufe: Ein laufender Upload oder Export überlebt den Reset (und ein
        // Gesamt-Import, der den Reset nutzt, seinen eigenen Lauf).
        'backup_runs',
        'cache',
        'cache_locks',
        'jobs',
        'job_batches',
        'failed_jobs',
    ];

    /** Höchstens so viele IDs je DELETE … WHERE id IN (…). */
    private const DELETE_CHUNK_SIZE = 500;

    /**
     * Was reset() löschen würde, ohne etwas zu ändern.
     */
    public function plan(): DataResetSummary
    {
        $rows = [];

        foreach ($this->deletionOrder() as $table) {
            $rows[$table] = DB::table($table)->count();
        }

        return new DataResetSummary(
            rows: $rows,
            groups: $this->sharedGroups()->count(),
            memberships: $this->foreignMembershipIds()->count(),
        );
    }

    /**
     * Löscht alle Fachdaten, gemeinsame Gruppen und fremde Mitgliedschaften – ganz oder
     * gar nicht.
     *
     * @return DataResetSummary was gelöscht wurde
     */
    public function reset(): DataResetSummary
    {
        return DB::transaction(function () {
            $summary = $this->plan();

            $this->wipeTables(array_keys($summary->rows));
            $this->deleteSharedGroups();
            $this->deleteForeignMemberships();

            return $summary;
        });
    }

    /**
     * Die zu leerenden Tabellen, abhängige vor den Tabellen, auf die sie verweisen.
     *
     * @return list<string>
     *
     * @throws \RuntimeException bei zyklischen Fremdschlüsseln
     */
    public function deletionOrder(): array
    {
        $remaining = $this->referencedTablesByTable($this->wipedTables());
        $order = [];

        while ($remaining !== []) {
            $stillReferenced = array_merge(...array_values($remaining));
            $unreferenced = array_values(array_diff(array_keys($remaining), $stillReferenced));

            if ($unreferenced === []) {
                throw new \RuntimeException('Zyklische Fremdschlüssel zwischen: '.implode(', ', array_keys($remaining)));
            }

            array_push($order, ...$unreferenced);
            $remaining = array_diff_key($remaining, array_flip($unreferenced));
        }

        return $order;
    }

    /**
     * Alle Tabellen außer den erhaltenen und den Gruppentabellen (die nur teilweise
     * geleert werden).
     *
     * @return list<string>
     */
    public function wipedTables(): array
    {
        $untouched = [...self::KEPT_TABLES, self::GROUPS_TABLE, self::MEMBERSHIPS_TABLE];

        return array_values(array_diff(Schema::getTableListing(schemaQualified: false), $untouched));
    }

    /**
     * Je Tabelle die anderen zu leerenden Tabellen, auf die sie verweist (Selbstverweise
     * zählen nicht: eine Tabelle wird mit einer Anweisung geleert).
     *
     * @param  list<string>  $tables
     * @return array<string, list<string>>
     */
    private function referencedTablesByTable(array $tables): array
    {
        $references = [];

        foreach ($tables as $table) {
            $references[$table] = collect(Schema::getForeignKeys($table))
                ->pluck('foreign_table')
                ->intersect($tables)
                ->reject(fn (string $referenced) => $referenced === $table)
                ->unique()
                ->values()
                ->all();
        }

        return $references;
    }

    /**
     * @param  list<string>  $tables  in Löschreihenfolge
     */
    private function wipeTables(array $tables): void
    {
        foreach ($tables as $table) {
            DB::table($table)->delete();
        }
    }

    /**
     * Die persönliche Gruppe jedes Benutzers: seine erste eigene (User::personalGroup()).
     *
     * @return Collection<int, int>
     */
    private function personalGroupIds(): Collection
    {
        return DB::table(self::GROUPS_TABLE)
            ->selectRaw('MIN(id) AS id')
            ->groupBy('owner_id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id);
    }

    /** Alle Gruppen außer den persönlichen. */
    private function sharedGroups(): Builder
    {
        return DB::table(self::GROUPS_TABLE)->whereNotIn('id', $this->personalGroupIds());
    }

    /**
     * Gemeinsame Gruppen löschen; ihre Mitgliedschaften gehen per Fremdschlüssel mit.
     * Die IDs der persönlichen Gruppen werden vorab gelesen, weil MySQL im DELETE keine
     * Unterabfrage auf dieselbe Tabelle erlaubt.
     */
    private function deleteSharedGroups(): void
    {
        $this->sharedGroups()->delete();
    }

    /**
     * Mitgliedschaften in persönlichen Gruppen, die nicht dem Besitzer gehören.
     *
     * @return Collection<int, int>
     */
    private function foreignMembershipIds(): Collection
    {
        $memberships = self::MEMBERSHIPS_TABLE;
        $groups = self::GROUPS_TABLE;

        return DB::table($memberships)
            ->join($groups, "{$groups}.id", '=', "{$memberships}.group_id")
            ->whereIn("{$groups}.id", $this->personalGroupIds())
            ->whereColumn("{$memberships}.user_id", '!=', "{$groups}.owner_id")
            ->pluck("{$memberships}.id")
            ->map(fn ($id) => (int) $id);
    }

    private function deleteForeignMemberships(): void
    {
        foreach ($this->foreignMembershipIds()->chunk(self::DELETE_CHUNK_SIZE) as $ids) {
            DB::table(self::MEMBERSHIPS_TABLE)->whereIn('id', $ids->values())->delete();
        }
    }
}
