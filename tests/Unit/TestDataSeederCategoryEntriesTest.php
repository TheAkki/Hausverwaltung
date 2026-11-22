<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\CostCategory;
use Database\Seeders\TestDataSeeder;

/**
 * Unter "Kategorien" (Account und Group-*) stehen nur "Kategorie-*"-Einträge; alles
 * andere bricht den Seed ab, statt still übergangen zu werden – z. B. ein dorthin
 * geratenes "Konto-*".
 */
class TestDataSeederCategoryEntriesTest extends TestDataSeederTestCase
{
    /**
     * @param  string  $kategorien  Inhalt unter "Kategorien:", vier Leerzeichen tief
     */
    private function seedAccountCategories(string $kategorien): void
    {
        $kategorien = preg_replace('/^/m', '        ', $kategorien);

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Kategorien User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Haus"

            Kategorien:
        {$kategorien}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function seedGroupCategories(string $kategorien): void
    {
        $kategorien = preg_replace('/^/m', '            ', $kategorien);

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Kategorien User"
            Passwort: "geheim123"

            Group-7:
                Name: "Gemeinsam"
                Groups:
                    - Verwaltungsgruppe-1
                Kategorien:
        {$kategorien}

            Verwaltungsgruppe-1:
                Beschreibung: "Haus"
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function assertSeedFails(string $message, callable $seed): void
    {
        try {
            $seed();
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            // Dahinter steht der Ort des Fehlers (TracksSeedContext).
            $this->assertStringStartsWith($message.' [Account-1 (Datei „', $exception->getMessage());
        }
    }

    public function test_category_entries_are_still_seeded(): void
    {
        $this->seedAccountCategories("Kategorie-1:\n    Name: \"Eigene Kategorie\"\n    Abrechnungsrelevant: false");

        $this->assertTrue(CostCategory::where('name', 'Eigene Kategorie')->exists());
    }

    public function test_an_empty_categories_node_is_allowed(): void
    {
        $this->seedAccountCategories('');

        $this->assertFalse(CostCategory::where('name', 'Eigene Kategorie')->exists());
    }

    public function test_a_konto_under_the_account_categories_aborts_with_a_hint(): void
    {
        $this->assertSeedFails(
            'Account: "Konto-0" unter "Kategorien" ist kein "Kategorie-*"-Eintrag. Konten stehen unter einer "Verwaltungsgruppe-*".',
            fn () => $this->seedAccountCategories("Kategorie-1:\n    Name: \"A\"\nKonto-0:\n    Name: \"Giro\"\n    Startdatum: 2026-01-01"),
        );
    }

    public function test_a_konto_under_the_group_categories_names_the_group(): void
    {
        $this->assertSeedFails(
            'Group-7: "Konto-3" unter "Kategorien" ist kein "Kategorie-*"-Eintrag. Konten stehen unter einer "Verwaltungsgruppe-*".',
            fn () => $this->seedGroupCategories("Konto-3:\n    Name: \"Depot\""),
        );
    }

    public function test_other_unknown_entries_and_scalars_abort_without_the_konto_hint(): void
    {
        $this->assertSeedFails(
            'Account: "Kategori-2" unter "Kategorien" ist kein "Kategorie-*"-Eintrag.',
            fn () => $this->seedAccountCategories("Kategori-2:\n    Name: \"Tippfehler\""),
        );
        $this->assertSeedFails(
            'Account: "Kategorie-3" unter "Kategorien" ist kein "Kategorie-*"-Eintrag.',
            fn () => $this->seedAccountCategories('Kategorie-3: "nur Text"'),
        );
    }

    public function test_a_scalar_categories_node_aborts(): void
    {
        file_put_contents($this->path, "lang: \"de\"\n\nAccount-1:\n    Name: \"U\"\n    Passwort: \"geheim123\"\n    Kategorien: \"Zinsen\"\n");

        $this->assertSeedFails('Account: "Kategorien" muss "Kategorie-*"-Einträge enthalten.', fn () => $this->seed(TestDataSeeder::class));
    }
}
