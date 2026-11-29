<?php

// KI-generiert

namespace Tests\Feature;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Jede Fremdschlüssel-Spalte hat einen Index (Migration add_foreign_key_indexes):
 * SQLite legt ihn nicht von selbst an, ohne ihn liest z. B. "Kostenzeilen dieser
 * Rechnung" die ganze Tabelle. Neue Fremdschlüssel ohne Index lassen den ersten Test
 * scheitern – dann in der neuen Migration einen Index ergänzen.
 */
class ForeignKeyIndexesTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = 'migrations/2026_11_29_000002_add_foreign_key_indexes.php';

    private const SUFFIX = '_fk_index';

    private function migration(): Migration
    {
        return require database_path(self::MIGRATION);
    }

    /**
     * Fremdschlüssel-Spalten ohne Index, in dem sie an erster Stelle stehen.
     *
     * @return list<string> "tabelle.spalte"
     */
    private function unindexedForeignKeys(): array
    {
        $missing = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $leading = array_map(fn (array $index) => $index['columns'][0] ?? null, Schema::getIndexes($table));

            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                if (! in_array($foreignKey['columns'][0], $leading, true)) {
                    $missing[] = $table.'.'.$foreignKey['columns'][0];
                }
            }
        }

        return $missing;
    }

    /**
     * @return list<string>
     */
    private function ownIndexes(): array
    {
        $names = [];

        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getIndexes($table) as $index) {
                if (str_ends_with($index['name'], self::SUFFIX)) {
                    $names[] = $index['name'];
                }
            }
        }

        sort($names);

        return $names;
    }

    // KI-generiert
    public function test_every_foreign_key_column_is_indexed(): void
    {
        $this->assertSame([], $this->unindexedForeignKeys());
        $this->assertTrue(Schema::hasIndex('costs', ['invoice_id']));
        $this->assertTrue(Schema::hasIndex('lease_intervals', ['lease_id']));
    }

    // KI-generiert
    public function test_columns_leading_an_existing_index_get_no_second_one(): void
    {
        // invoice_payments.invoice_id führt schon den Index (invoice_id, period_date).
        $this->assertNotContains('invoice_payments_invoice_id'.self::SUFFIX, $this->ownIndexes());
        $this->assertContains('costs_invoice_id'.self::SUFFIX, $this->ownIndexes());
    }

    // KI-generiert
    public function test_down_removes_only_its_own_indexes_and_up_restores_them(): void
    {
        $before = $this->ownIndexes();
        $this->assertNotSame([], $before);

        $this->migration()->down();

        $this->assertSame([], $this->ownIndexes());
        $this->assertNotSame([], $this->unindexedForeignKeys());
        // Fremde Indizes bleiben.
        $this->assertTrue(Schema::hasIndex('invoice_payments', ['invoice_id', 'period_date']));

        $this->migration()->up();

        $this->assertSame($before, $this->ownIndexes());
    }

    // KI-generiert
    public function test_running_up_twice_adds_nothing(): void
    {
        $before = $this->ownIndexes();

        $this->migration()->up();

        $this->assertSame($before, $this->ownIndexes());
    }
}
