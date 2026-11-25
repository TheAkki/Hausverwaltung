<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Account;
use App\Models\Invoice;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;

/**
 * Beträge mit Tausenderpunkt im Seed-YAML: "22.500,00 €" wird als 22500 gebucht (früher
 * still als 22,50), ein unlesbarer Betrag bricht den Seed mit Fundstelle ab.
 */
class TestDataSeederAmountFormatTest extends TestDataSeederTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
    }

    private function seedWith(string $betrag, string $initial = '1.000,00 €'): void
    {
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Betrag User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Beträge"
                Kontosystem: true

                Konto-1:
                    Name: "Giro"
                    Startdatum: 1.1.2026
                    Initial: "{$initial}"

            Rechnungssteller-1:
                Firma: "Notariat"
                Ort: "Stadt"

            Rechnungen:
                Verwaltungsgruppe-1:
                    Rechnung-1:
                        Rechnungssteller: Rechnungssteller-1
                        Rechnungsdatum: 2.1.2026
                        Betrag: "{$betrag}"
                        Beschreibung: "Kaufpreis"
                        Wiederholung: "einmalig"
                        Zuordnung:
                            Kategorie: "Sach- und Haftpflichtversicherung"
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    // KI-generiert
    public function test_amounts_with_thousands_separators_are_seeded_in_full(): void
    {
        $this->seedWith('22.500,00 €', initial: '1.234.567');

        $this->assertEqualsWithDelta(22500.0, (float) Invoice::sole()->amount, 0.001);
        $this->assertEqualsWithDelta(1234567.0, (float) Account::sole()->initial_balance, 0.001);
    }

    // KI-generiert
    public function test_an_ambiguous_amount_aborts_the_seed_with_its_location(): void
    {
        try {
            $this->seedWith('22.500 €');
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('Mehrdeutiger Betrag "22.500 €"', $exception->getMessage());
            $this->assertStringContainsString('Account-1', $exception->getMessage());
        }

        $this->assertSame(0, Invoice::count());
    }

    // KI-generiert
    public function test_an_unreadable_initial_balance_aborts_the_seed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Ungültiger Betrag "1.000,00 EUR"');

        $this->seedWith('7,00', initial: '1.000,00 EUR');
    }
}
