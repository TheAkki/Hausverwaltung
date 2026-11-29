<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Cost;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * "Konto" einer Rechnung in den Seed-Daten (Konzept.md "## Testdaten"): Mit aktivem
 * Kontensystem gehen die Zahlungen der Rechnung (hier die automatische aus dem
 * Buchungsdatum) auf dieses Konto, ohne Angabe auf das Defaultkonto; ohne Kontensystem
 * bricht ein "Konto" den Seed ab.
 */
class TestDataSeederCostAccountsTest extends TestDataSeederTestCase
{
    /** Einrückung der Felder einer Rechnung im Seed-YAML. */
    private const RECHNUNG_INDENT = '                ';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(CostCategorySeeder::class);
    }

    /**
     * @param  string  $konto  YAML-Zeile "Konto: …" unter der Rechnung (ohne Einrückung) oder leer
     */
    private function seedWith(string $konto = '', string $kontosystem = 'true', string $buchungsdatum = '2.1.2026', string $konten = ''): void
    {
        $konten = $konten !== '' ? $konten : <<<'YAML'
                Konto-1:
                    Name: "Giro"
                    Startdatum: 1.1.2026
                    Default: true

                Konto-2:
                    Name: "Kasse"
                    Startdatum: 1.1.2026
        YAML;
        $konto = $konto === '' ? '' : self::RECHNUNG_INDENT.$konto;
        $buchung = $buchungsdatum === '' ? '' : self::RECHNUNG_INDENT."Buchungsdatum: {$buchungsdatum}";

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Konto User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Konten"
                Kontosystem: {$kontosystem}

        {$konten}

            Rechnungssteller-1:
                Firma: "Drogerie"
                Ort: "Stadt"

            Rechnungen:
                Verwaltungsgruppe-1:
                    Rechnung-1:
                        Rechnungssteller: Rechnungssteller-1
                        Rechnungsdatum: 2.1.2026
                        Betrag: 7,00€
                        Beschreibung: "Müllsäcke"
                        Wiederholung: "einmalig"
        {$buchung}
        {$konto}
                        Zuordnung:
                            Kategorie: "Sach- und Haftpflichtversicherung"
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    /**
     * @return list<string>
     */
    private function accountNamesOfTheBookedCost(): array
    {
        // KI-generiert: Konten der Zahlungen (Konzept.md "#### Zahlungen").
        return InvoicePayment::with('account')->get()->map(fn (InvoicePayment $payment) => $payment->account?->name)->filter()->values()->all();
    }

    private function assertSeedFails(string $message, callable $seed): void
    {
        try {
            $seed();
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    // KI-generiert
    public function test_the_named_konto_receives_the_booked_cost(): void
    {
        $this->seedWith('Konto: Konto-2');

        $this->assertSame(['Kasse'], $this->accountNamesOfTheBookedCost());
        $this->assertEqualsWithDelta(7.0, (float) InvoicePayment::sole()->amount, 0.001);
    }

    // KI-generiert
    public function test_without_konto_the_default_account_receives_the_booked_cost(): void
    {
        $this->seedWith();

        $this->assertSame(['Giro'], $this->accountNamesOfTheBookedCost());
    }

    // KI-generiert
    public function test_an_unbooked_cost_gets_no_account(): void
    {
        $this->seedWith('Konto: Konto-2', buchungsdatum: '');

        $this->assertSame(0, InvoicePayment::count());
        $this->assertSame(1, Cost::count());
    }

    // KI-generiert
    public function test_reseeding_with_another_konto_moves_the_booked_cost_without_duplicates(): void
    {
        $this->seedWith();
        $this->seedWith('Konto: Konto-2');
        $this->seedWith('Konto: Konto-2');

        $this->assertSame(1, Invoice::count());
        $this->assertSame(['Kasse'], $this->accountNamesOfTheBookedCost());
    }

    // KI-generiert
    public function test_without_kontosystem_no_account_is_assigned(): void
    {
        $this->seedWith(kontosystem: 'false');

        $this->assertSame([], $this->accountNamesOfTheBookedCost());
    }

    // KI-generiert
    public function test_a_konto_without_kontosystem_aborts_instead_of_being_ignored(): void
    {
        $this->assertSeedFails('ist das Kontensystem nicht aktiv', fn () => $this->seedWith('Konto: Konto-1', kontosystem: 'false'));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidKonto(): array
    {
        return [
            'unbekanntes Konto' => ['Konto: Konto-9'],
            'leer' => ['Konto: ""'],
            'Liste' => ['Konto: [Konto-1]'],
        ];
    }

    // KI-generiert
    #[DataProvider('invalidKonto')]
    public function test_an_invalid_konto_reference_aborts_with_the_invoice(string $konto): void
    {
        $this->assertSeedFails('"Müllsäcke"', fn () => $this->seedWith($konto));
        $this->assertSeedFails('"Konto" muss ein bestehendes Konto-* dieser Verwaltungsgruppe referenzieren', fn () => $this->seedWith($konto));
    }

    // KI-generiert
    public function test_a_booking_before_the_start_of_the_konto_aborts_with_the_invoice(): void
    {
        $this->assertSeedFails('Rechnung "Müllsäcke"', fn () => $this->seedWith('Konto: Konto-2', buchungsdatum: '31.12.2025'));
    }

    // KI-generiert
    public function test_a_kontosystem_without_any_konto_aborts_for_a_booked_cost(): void
    {
        $this->assertSeedFails('es gibt aber kein Konto', fn () => $this->seedWith(konten: '        # keine Konten'));
    }
}
