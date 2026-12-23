<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\CostCategory;
use Database\Seeders\TestDataSeeder;

/**
 * Eine Unterkategorie übernimmt "Abrechnungsrelevant" und "Steuer" immer von ihrer
 * Hauptkategorie. Widerspricht eine Angabe an der Unterkategorie, bricht der Seed ab,
 * statt sie still zu überschreiben – auch wenn die Hauptkategorie erst danach steht.
 */
class TestDataSeederSubcategoryFlagsTest extends TestDataSeederTestCase
{
    private const MAIN = "Kategorie-1:\n    Name: \"Erwerb\"\n    Abrechnungsrelevant: false\n";

    /**
     * @param  string  $kategorien  Inhalt unter "Kategorien:" (Account-Ebene)
     */
    private function seedCategories(string $kategorien): void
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
            $this->assertStringStartsWith($message, $exception->getMessage());
        }
    }

    private function flags(string $name): array
    {
        return CostCategory::where('name', $name)->firstOrFail()->only(['is_relevant_for_billing', 'is_tax_relevant']);
    }

    // KI-generiert
    public function test_a_contradicting_tax_flag_on_a_subcategory_aborts_the_seed(): void
    {
        $this->assertSeedFails(
            'Kategorie "Erwerb::Inventar": "Steuer: false" widerspricht der Hauptkategorie "Erwerb" (true).',
            fn () => $this->seedCategories(self::MAIN."Kategorie-2:\n    Name: \"Erwerb::Inventar\"\n    Steuer: false"),
        );
    }

    // KI-generiert
    public function test_it_also_aborts_when_the_main_category_comes_after_the_subcategory(): void
    {
        $this->assertSeedFails(
            'Kategorie "Erwerb::Inventar": "Steuer: false" widerspricht der Hauptkategorie "Erwerb" (true).',
            fn () => $this->seedCategories("Kategorie-2:\n    Name: \"Erwerb::Inventar\"\n    Steuer: false\n".self::MAIN),
        );
    }

    // KI-generiert
    public function test_a_contradicting_billing_flag_aborts_the_seed(): void
    {
        $this->assertSeedFails(
            'Kategorie "Erwerb::Inventar": "Abrechnungsrelevant: true" widerspricht der Hauptkategorie "Erwerb" (false).',
            fn () => $this->seedCategories(self::MAIN."Kategorie-2:\n    Name: \"Erwerb::Inventar\"\n    Abrechnungsrelevant: true"),
        );
    }

    // KI-generiert
    public function test_a_shared_groups_categories_are_checked_too(): void
    {
        $this->assertSeedFails(
            'Kategorie "Erwerb::Inventar": "Steuer: false"',
            fn () => $this->seedGroupCategories(self::MAIN."Kategorie-2:\n    Name: \"Erwerb::Inventar\"\n    Steuer: false"),
        );
    }

    // KI-generiert
    public function test_matching_or_missing_flags_are_accepted_and_inherited(): void
    {
        $this->seedCategories(
            "Kategorie-1:\n    Name: \"Anlagen\"\n    Abrechnungsrelevant: false\n    Steuer: false\n"
            ."Kategorie-2:\n    Name: \"Anlagen::Küche\"\n    Abrechnungsrelevant: false\n    Steuer: false\n"
            ."Kategorie-3:\n    Name: \"Anlagen::Möbel\"",
        );

        $expected = ['is_relevant_for_billing' => false, 'is_tax_relevant' => false];
        $this->assertSame($expected, $this->flags('Anlagen::Küche'));
        $this->assertSame($expected, $this->flags('Anlagen::Möbel'));
    }

    // KI-generiert
    public function test_a_subcategory_without_main_category_keeps_its_own_flags(): void
    {
        $this->seedCategories("Kategorie-2:\n    Name: \"Ohne Haupt::Unter\"\n    Abrechnungsrelevant: false\n    Steuer: false");

        $this->assertSame(['is_relevant_for_billing' => false, 'is_tax_relevant' => false], $this->flags('Ohne Haupt::Unter'));
    }
}
