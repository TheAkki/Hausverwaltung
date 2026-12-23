<?php

// KI-generiert

namespace Tests\Feature;

use App\Services\DataReset\DataReset;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * DataReset: welche Tabellen geleert werden und in welcher Reihenfolge (abhängige
 * Tabellen vor denen, auf die sie verweisen), damit der Reset ohne abgeschaltete
 * Fremdschlüssel auf jeder Datenbank läuft.
 */
class DataResetTest extends TestCase
{
    use RefreshDatabase;

    private const CYCLE_A = 'reset_cycle_a';

    private const CYCLE_B = 'reset_cycle_b';

    private DataReset $dataReset;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dataReset = new DataReset;
    }

    // KI-generiert
    public function test_users_tokens_themes_and_groups_are_never_wiped(): void
    {
        $wiped = $this->dataReset->wipedTables();

        foreach ([...DataReset::KEPT_TABLES, DataReset::GROUPS_TABLE, DataReset::MEMBERSHIPS_TABLE] as $table) {
            $this->assertNotContains($table, $wiped);
        }

        $this->assertContains('invoices', $wiped);
        $this->assertContains('management_groups', $wiped);
    }

    // KI-generiert
    public function test_every_table_is_deleted_before_the_tables_it_references(): void
    {
        $order = $this->dataReset->deletionOrder();
        $position = array_flip($order);

        $this->assertEqualsCanonicalizing($this->dataReset->wipedTables(), $order);

        foreach ($order as $table) {
            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                $referenced = $foreignKey['foreign_table'];

                if ($referenced !== $table && isset($position[$referenced])) {
                    $this->assertLessThan($position[$referenced], $position[$table], "{$table} muss vor {$referenced} geleert werden.");
                }
            }
        }
    }

    /**
     * Eine neue Tabelle, die auf Benutzer verweist, hält wahrscheinlich Benutzerdaten –
     * dann gehört sie nach KEPT_TABLES statt geleert zu werden. Schlägt dieser Test fehl,
     * entscheide für die neue Tabelle bewusst.
     */
    // KI-generiert
    public function test_no_wiped_table_references_a_kept_table(): void
    {
        foreach ($this->dataReset->wipedTables() as $table) {
            foreach (Schema::getForeignKeys($table) as $foreignKey) {
                $this->assertNotContains($foreignKey['foreign_table'], DataReset::KEPT_TABLES, "{$table} verweist auf {$foreignKey['foreign_table']}.");
            }
        }
    }

    // KI-generiert
    public function test_cyclic_foreign_keys_are_rejected(): void
    {
        Schema::create(self::CYCLE_A, function (Blueprint $table) {
            $table->id();
            $table->foreignId('b_id')->nullable()->constrained(self::CYCLE_B);
        });
        Schema::create(self::CYCLE_B, function (Blueprint $table) {
            $table->id();
            $table->foreignId('a_id')->nullable()->constrained(self::CYCLE_A);
        });

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Zyklische Fremdschlüssel');

        $this->dataReset->deletionOrder();
    }
}
