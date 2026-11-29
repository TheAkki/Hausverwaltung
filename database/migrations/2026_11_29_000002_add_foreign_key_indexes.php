<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Index für jede Fremdschlüssel-Spalte: SQLite und PostgreSQL legen für Fremdschlüssel
 * keinen Index an, ohne ihn liest jede Abfrage "Kostenzeilen dieser Rechnung",
 * "Intervalle dieses Mietvertrags" usw. die ganze Tabelle (bei "Offene Buchungen" und
 * der Rechnungsliste vielfach je Zeile). MySQL/MariaDB haben diese Indizes über den
 * Fremdschlüssel schon – dort wird nichts angelegt. Eine Spalte, die schon vorn in einem
 * Index steht, bekommt ebenfalls keinen weiteren.
 *
 * Die Namen tragen eine eigene Endung, damit down() nur die hier angelegten entfernt.
 */
return new class extends Migration
{
    private const SUFFIX = '_fk_index';

    public function up(): void
    {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach ($this->unindexedForeignKeyColumns($table) as $column) {
                Schema::table($table, fn (Blueprint $blueprint) => $blueprint->index($column, $table.'_'.$column.self::SUFFIX));
            }
        }
    }

    public function down(): void
    {
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            foreach (Schema::getIndexes($table) as $index) {
                if (str_ends_with($index['name'], self::SUFFIX)) {
                    Schema::table($table, fn (Blueprint $blueprint) => $blueprint->dropIndex($index['name']));
                }
            }
        }
    }

    /**
     * Einspaltige Fremdschlüssel, deren Spalte in keinem Index an erster Stelle steht.
     *
     * @return list<string>
     */
    private function unindexedForeignKeyColumns(string $table): array
    {
        $leading = array_map(fn (array $index) => $index['columns'][0] ?? null, Schema::getIndexes($table));
        $columns = [];

        foreach (Schema::getForeignKeys($table) as $foreignKey) {
            $column = $foreignKey['columns'][0];

            if (count($foreignKey['columns']) === 1 && ! in_array($column, $leading, true) && ! in_array($column, $columns, true)) {
                $columns[] = $column;
            }
        }

        return $columns;
    }
};
