<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\FixedAsset;
use App\Models\Invoice;
use Database\Seeders\TestDataSeeder;

/**
 * Seeder für "Anlagegut-*" (Konzept.md "#### Abschreibungen (AfA)", "## Testdaten"): unter
 * Verwaltungsgruppe, Verwaltungseinheit und Rechnung, mit denselben Regeln wie Web und
 * API; ein erneuter Seed legt nichts doppelt an.
 */
class TestDataSeederFixedAssetsTest extends TestDataSeederTestCase
{
    private const GEBAEUDE = <<<'YAML'
        Anlagegut-1:
            Bezeichnung: "Wohngebäude"
            Art: Gebäude
            Anschaffung: 1.3.2026
            Betrag: 250.000,00 €
            AfA-Satz: 2,5
        YAML;

    private const KUECHE = <<<'YAML'
        Anlagegut-1:
            Bezeichnung: "Einbauküche"
            Betrag: 6000
            Nutzungsdauer: 10
        Anlagegut-2:
            Bezeichnung: "Herd"
            Anschaffung: 15.2.2026
            Betrag: 700
            Nutzungsdauer: 5
            Abgang: 30.6.2028
            Abgangsart: Verschrottung
            Notiz: "defekt"
        YAML;

    /**
     * @param  string  $gruppe  Einträge der Verwaltungsgruppe (ohne Einrückung)
     * @param  string  $einheit  Einträge der Verwaltungseinheit (ohne Einrückung)
     * @param  string  $rechnung  Einträge der Rechnung (ohne Einrückung)
     */
    private function seedWith(string $gruppe = '', string $einheit = '', string $rechnung = ''): void
    {
        $gruppe = preg_replace('/^/m', '        ', $gruppe);
        $einheit = preg_replace('/^/m', '            ', $einheit);
        $rechnung = preg_replace('/^/m', '                    ', $rechnung);

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Konto User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Anlagen"
        {$gruppe}

                Verwaltungseinheit-1:
                    Straße: "Weg 1"
                    PLZ: 11111
                    Stadt: "Ort"
        {$einheit}

            Rechnungssteller-1:
                Firma: "Möbelhaus"
                Ort: "Stadt"

            Rechnungen:
                Verwaltungsgruppe-1:
                    Verwaltungseinheit-1:
                        Rechnung-1:
                            Rechnungssteller: Rechnungssteller-1
                            Rechnungsdatum: 10.2.2026
                            Betrag: 6700,00€
                            Beschreibung: "Küche"
                            Wiederholung: "einmalig"
        {$rechnung}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function assertSeedFails(string $message, string $gruppe): void
    {
        try {
            $this->seedWith($gruppe);
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    // KI-generiert
    public function test_a_building_is_seeded_at_the_management_group(): void
    {
        $this->seedWith(self::GEBAEUDE);

        $asset = FixedAsset::sole();
        $this->assertSame(FixedAsset::TYPE_BUILDING, $asset->type);
        $this->assertSame('250000.00', $asset->acquisition_cost);
        $this->assertSame('2.50', $asset->depreciation_rate);
        $this->assertNull($asset->useful_life_years);
        $this->assertNull($asset->management_unit_id);
        $this->assertNull($asset->invoice_id);
    }

    // KI-generiert
    public function test_an_asset_of_a_management_unit_belongs_to_it(): void
    {
        $this->seedWith(einheit: self::GEBAEUDE);

        $this->assertSame('Weg 1', FixedAsset::sole()->managementUnit->street);
    }

    // KI-generiert
    public function test_assets_of_an_invoice_take_its_date_group_and_unit(): void
    {
        $this->seedWith(rechnung: self::KUECHE);

        $invoice = Invoice::sole();
        $kitchen = FixedAsset::where('description', 'Einbauküche')->sole();
        $stove = FixedAsset::where('description', 'Herd')->sole();

        $this->assertSame($invoice->id, $kitchen->invoice_id);
        $this->assertSame('2026-02-10', $kitchen->acquisition_date->toDateString());
        $this->assertSame(FixedAsset::TYPE_MOVABLE, $kitchen->type);
        $this->assertSame('Weg 1', $kitchen->managementUnit->street);
        $this->assertSame('2026-02-15', $stove->acquisition_date->toDateString());
        $this->assertSame(FixedAsset::DISPOSAL_SCRAPPING, $stove->disposal_type);
        $this->assertSame('defekt', $stove->notes);
    }

    // KI-generiert
    public function test_an_asset_of_a_rental_unit_invoice_belongs_to_the_units_management_unit(): void
    {
        $this->seedWith(einheit: "Mieteinheit-1:\n    Typ: \"Wohnung\"");
        $yaml = (string) file_get_contents($this->path);
        $yaml = str_replace(
            "                Rechnung-1:\n",
            "                Mieteinheit-1:\n                    Rechnung-1:\n                        Rechnungssteller: Rechnungssteller-1\n".
            "                        Rechnungsdatum: 1.4.2026\n                        Betrag: 900\n                        Wiederholung: \"einmalig\"\n".
            "                        Anlagegut-1:\n                            Bezeichnung: \"Waschmaschine\"\n                            Betrag: 900\n".
            "                            Nutzungsdauer: 10\n                Rechnung-1:\n",
            $yaml,
        );
        file_put_contents($this->path, $yaml);

        $this->seed(TestDataSeeder::class);

        $asset = FixedAsset::sole();
        $this->assertSame('Waschmaschine', $asset->description);
        $this->assertSame('Weg 1', $asset->managementUnit->street);
        $this->assertSame('2026-04-01', $asset->acquisition_date->toDateString());
    }

    // KI-generiert
    public function test_seeding_twice_updates_instead_of_duplicating(): void
    {
        $this->seedWith(self::GEBAEUDE, rechnung: self::KUECHE);
        $this->seedWith(str_replace('AfA-Satz: 2,5', 'AfA-Satz: 3', self::GEBAEUDE), rechnung: self::KUECHE);

        $this->assertSame(3, FixedAsset::count());
        $this->assertSame('3.00', FixedAsset::where('description', 'Wohngebäude')->sole()->depreciation_rate);
    }

    // KI-generiert
    public function test_an_unknown_type_aborts_the_seed(): void
    {
        $this->assertSeedFails("'Art' muss beweglich oder Gebäude sein", str_replace('Art: Gebäude', 'Art: Fahrzeug', self::GEBAEUDE));
    }

    // KI-generiert
    public function test_an_unknown_disposal_type_aborts_the_seed(): void
    {
        $this->assertSeedFails("'Abgangsart' muss Verkauf oder Verschrottung sein", self::GEBAEUDE."\n    Abgang: 1.1.2030\n    Abgangsart: Schenkung");
    }

    // KI-generiert
    public function test_both_useful_life_and_rate_abort_the_seed_with_the_context(): void
    {
        $this->assertSeedFails('Anlagegut-1', self::GEBAEUDE."\n    Nutzungsdauer: 50");
    }

    // KI-generiert
    public function test_a_missing_amount_aborts_the_seed(): void
    {
        $this->assertSeedFails('Anlagegut-1', str_replace('Betrag: 250.000,00 €', 'Betrag: ""', self::GEBAEUDE));
    }

    // KI-generiert
    public function test_an_unreadable_amount_aborts_the_seed_with_the_context(): void
    {
        $this->assertSeedFails('Anlagegut-1', str_replace('Betrag: 250.000,00 €', 'Betrag: "1.500"', self::GEBAEUDE));
    }
}
