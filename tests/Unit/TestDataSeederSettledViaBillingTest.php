<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Invoice;
use Database\Seeders\TestDataSeeder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "BKA" einer Rechnung in den Seed-Daten: Schalter "Wird über
 * die Betriebskostenabrechnung verrechnet". Nur an einem Mietvertrag erlaubt und dort
 * ohne Angabe an; eine Angabe gilt auch für eine schon vorhandene Rechnung.
 */
class TestDataSeederSettledViaBillingTest extends TestDataSeederTestCase
{
    /**
     * @param  string  $leaseSwitch  Zeile unter der Rechnung am Mietvertrag, bereits eingerückt
     * @param  string  $groupSwitch  Zeile unter der Rechnung an der Verwaltungsgruppe
     */
    private function seedWith(string $leaseSwitch = '', string $groupSwitch = ''): void
    {
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Verrechnung"
            Passwort: "geheim123"

            Kategorien:
                Kategorie-0:
                    Name: "Wasserversorgung"
                    Abrechnungsrelevant: true
                    Abrechnungsschlüssel: "Individuell"

            Mieter-1:
                Vorname: "Erika"
                Name: "Muster"
                Straße: "A"
                PLZ: 1
                Ort: "B"

            Verwaltungsgruppe-1:
                Beschreibung: "VG"

                Verwaltungseinheit-1:
                    Straße: "Weg 1"
                    PLZ: 12345
                    Stadt: "Ort"

                    Mieteinheit-1:
                        Typ: "Wohnung"
                        Größe: 50

                        Mietvertrag-1:
                            MieterId: Mieter-1
                            Beginn: 1.1.2026
                            Mietpreistyp: "Fix"
                            Kaltmiete: 500
                            Nebenkosten: 100

            Rechnungssteller-1:
                Firma: "Wasserwerk"
                Ort: "Ort"

            Rechnungen:
                Verwaltungsgruppe-1:
                    Rechnung-0:
                        Rechnungssteller: Rechnungssteller-1
                        Rechnungsdatum: 1.1.2026
                        Betrag: 50
                        Beschreibung: "VG-Rechnung"
                        Wiederholung: "einmalig"
                        Zuordnung:
                            Kategorie: "Wasserversorgung"
        {$groupSwitch}
                    Verwaltungseinheit-1:
                        Mieteinheit-1:
                            Mietvertrag-1:
                                Rechnung-0:
                                    Rechnungssteller: Rechnungssteller-1
                                    Rechnungsdatum: 1.1.2026
                                    Betrag: 240
                                    Beschreibung: "Mietvertrag-Rechnung"
                                    Wiederholung: "einmalig"
                                    Zuordnung:
                                        Kategorie: "Wasserversorgung"
        {$leaseSwitch}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function settled(string $description): bool
    {
        return Invoice::where('description', $description)->sole()->settled_via_billing;
    }

    // KI-generiert
    public function test_without_the_switch_only_the_lease_invoice_is_settled_via_billing(): void
    {
        $this->seedWith();

        $this->assertTrue($this->settled('Mietvertrag-Rechnung'));
        $this->assertFalse($this->settled('VG-Rechnung'));
    }

    // KI-generiert
    public function test_the_switch_overrides_the_default(): void
    {
        $this->seedWith('                            BKA: false', '                BKA: false');

        $this->assertFalse($this->settled('Mietvertrag-Rechnung'));
        $this->assertFalse($this->settled('VG-Rechnung'));
    }

    // KI-generiert
    public function test_true_on_another_assignment_than_a_lease_aborts_the_seed(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"BKA: true" ist nur bei einer Rechnung an einem Mietvertrag erlaubt.');

        $this->seedWith(groupSwitch: '                BKA: true');
    }

    // KI-generiert
    public function test_a_later_run_applies_a_changed_switch_to_the_existing_invoice(): void
    {
        $this->seedWith();
        $this->seedWith('                            BKA: false');

        $this->assertSame(1, Invoice::where('description', 'Mietvertrag-Rechnung')->count());
        $this->assertFalse($this->settled('Mietvertrag-Rechnung'));

        $this->seedWith();
        $this->assertFalse($this->settled('Mietvertrag-Rechnung'), 'ohne Angabe bleibt der Wert');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidValues(): array
    {
        return ['Text' => ['"ja"'], 'Zahl' => ['1'], 'leer' => ['""']];
    }

    // KI-generiert
    #[DataProvider('invalidValues')]
    public function test_a_value_other_than_true_or_false_aborts_the_seed(string $value): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"BKA" muss true oder false sein.');

        $this->seedWith("                            BKA: {$value}");
    }
}
