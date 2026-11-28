<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\InvoiceSeries;
use App\Models\ManagementUnit;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;
use Illuminate\Support\Carbon;

/**
 * Der Block "Serien" (Konzept.md "### Serien" unter "## Testdaten") und "Serie: Serie-N"
 * einer Rechnung.
 */
class TestDataSeederSeriesTest extends TestDataSeederTestCase
{
    private const SERIE = <<<'YAML'
    Serie-0: # Kartengebühr
        Rechnungssteller: Rechnungssteller-1
        Account: Kundenaccount-0
        Beschreibung: "Kartengebühr"
        Wiederholung: "jährlich"
        Anfang: 1.2.2025
        Ende: 31.12.2026
        Betrag: 6,00 €
        Zuordnung:
            Kategorie: "Zinsen"
    YAML;

    private const RECHNUNG = <<<'YAML'
    Rechnung-1:
        Rechnungssteller: Rechnungssteller-1
        Account: Kundenaccount-0
        Serie: Serie-0
        Rechnungsdatum: 6.2.2026
        Buchungsdatum: 6.2.2026
        Betrag: 7,00 €
        Beschreibung: "Kartengebühr 2026"
        Wiederholung: "einmalig"
        Zuordnung:
            Kategorie: "Zinsen"
    YAML;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-06-15');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function indent(string $yaml, int $spaces): string
    {
        return implode("\n", array_map(fn ($line) => $line === '' ? '' : str_repeat(' ', $spaces).$line, explode("\n", trim($yaml))));
    }

    /**
     * @param  string  $blocks  Blöcke auf Account-Ebene ("Serien:", "Rechnungen:", "Buchungen:"), ohne Einrückung
     */
    private function seedWith(string $blocks): void
    {
        $this->seed(CostCategorySeeder::class);
        $blocks = $this->indent($blocks, 4);

        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Serien User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Haus"

                Intervall-0:
                    Start: 1.1.2026
                    Ende: 31.12.2026

                Verwaltungseinheit-1:
                    Straße: "Weg 1"
                    PLZ: 11111
                    Stadt: "Ort"

            Rechnungssteller-1:
                Firma: "Bank"
                Ort: "Ort"
                Kundenaccount-0:
                    Kundenummer: "123"

        {$blocks}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    /**
     * @param  string  $series  Inhalt unter "Serien: Verwaltungsgruppe-1:"
     * @param  string  $invoices  Inhalt unter "Rechnungen: Verwaltungsgruppe-1:"
     */
    private function seedGroupLevel(string $series = self::SERIE, string $invoices = ''): void
    {
        $blocks = "Serien:\n  Verwaltungsgruppe-1:\n".$this->indent($series, 4);

        if ($invoices !== '') {
            $blocks .= "\nRechnungen:\n  Verwaltungsgruppe-1:\n".$this->indent($invoices, 4);
        }

        $this->seedWith($blocks);
    }

    private function assertSeedFails(string $needle, callable $seed): void
    {
        try {
            $seed();
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($needle, $exception->getMessage());

            return;
        }

        $this->fail('Der Seed hätte abbrechen müssen.');
    }

    // KI-generiert
    public function test_a_series_is_seeded_and_an_invoice_fulfills_one_of_its_terms(): void
    {
        $this->seedGroupLevel(invoices: self::RECHNUNG);

        $series = InvoiceSeries::sole();
        $this->assertSame('Kartengebühr', $series->description);
        $this->assertSame(Invoice::PERIODICITY_YEARLY, $series->periodicity);
        $this->assertSame('123', $series->invoiceIssuerAccount->customer_number);
        $this->assertSame(6.0, $series->startAmount());
        $this->assertSame($series->id, Invoice::sole()->invoice_series_id);
        // 2025 bleibt Prognose (mit dem Betrag der Rechnung), 2026 ist erfüllt.
        $this->assertSame(['2025-02-01'], $series->forecastCosts()->pluck('period_date')->map->toDateString()->all());
        $this->assertSame(7.0, (float) $series->forecastCosts()->value('amount'));
    }

    // KI-generiert
    public function test_an_invoice_in_the_buchungen_block_refers_to_the_series_too(): void
    {
        $this->seedWith("Serien:\n  Verwaltungsgruppe-1:\n".$this->indent(self::SERIE, 4)
            ."\nBuchungen:\n  Verwaltungsgruppe-1:\n".$this->indent(self::RECHNUNG, 4));

        $this->assertSame(InvoiceSeries::sole()->id, Invoice::sole()->invoice_series_id);
    }

    // KI-generiert
    public function test_the_level_of_the_series_is_its_assignment(): void
    {
        $this->seedWith("Serien:\n  Verwaltungsgruppe-1:\n    Verwaltungseinheit-1:\n".$this->indent(self::SERIE, 6)
            ."\nRechnungen:\n  Verwaltungsgruppe-1:\n    Verwaltungseinheit-1:\n".$this->indent(self::RECHNUNG, 6));

        $series = InvoiceSeries::sole();
        $this->assertTrue($series->costable->is(ManagementUnit::sole()));
        $this->assertSame($series->id, Invoice::sole()->invoice_series_id);
    }

    // KI-generiert
    public function test_a_reference_to_a_series_of_another_level_fails(): void
    {
        $this->assertSeedFails('"Serie: Serie-0" gibt es auf dieser Ebene nicht', fn () => $this->seedWith(
            "Serien:\n  Verwaltungsgruppe-1:\n".$this->indent(self::SERIE, 4)
            ."\nRechnungen:\n  Verwaltungsgruppe-1:\n    Verwaltungseinheit-1:\n".$this->indent(self::RECHNUNG, 6)
        ));
    }

    // KI-generiert
    public function test_several_categories_are_seeded_with_their_amounts(): void
    {
        $this->seedGroupLevel(str_replace(
            "Betrag: 6,00 €\n    Zuordnung:\n        Kategorie: \"Zinsen\"",
            "Zuordnung:\n        Kategorie-1: \"Zinsen\"\n        Betrag-1: 4\n        Kategorie-2: \"Tilgung\"\n        Betrag-2: 2",
            self::SERIE,
        ));

        $this->assertSame([4.0, 2.0], InvoiceSeries::sole()->allocations->map(fn ($a) => (float) $a->amount)->all());
    }

    // KI-generiert
    public function test_betrag_beside_several_categories_fails(): void
    {
        $this->assertSeedFails('ist "Betrag" nicht erlaubt', fn () => $this->seedGroupLevel(str_replace(
            "Zuordnung:\n        Kategorie: \"Zinsen\"",
            "Zuordnung:\n        Kategorie-1: \"Zinsen\"\n        Betrag-1: 4",
            self::SERIE,
        )));
    }

    // KI-generiert
    public function test_invoice_fields_in_a_series_fail(): void
    {
        $this->assertSeedFails('unbekannte Einträge "Rechnungsdatum"', fn () => $this->seedGroupLevel(self::SERIE."\n    Rechnungsdatum: 1.2.2025"));
    }

    // KI-generiert
    public function test_a_missing_start_fails(): void
    {
        $this->assertSeedFails('Der Eintrag "Anfang" fehlt', fn () => $this->seedGroupLevel(str_replace("    Anfang: 1.2.2025\n", '', self::SERIE)));
    }

    // KI-generiert
    public function test_an_invalid_date_fails(): void
    {
        $this->assertSeedFails('"Ende" ist kein gültiges Datum', fn () => $this->seedGroupLevel(str_replace('31.12.2026', 'irgendwann', self::SERIE)));
    }

    // KI-generiert
    public function test_a_once_series_fails(): void
    {
        $this->assertSeedFails('monatlich, quartalsweise oder jährlich', fn () => $this->seedGroupLevel(str_replace('"jährlich"', '"einmalig"', self::SERIE)));
    }

    // KI-generiert
    public function test_an_unknown_issuer_account_or_category_fails(): void
    {
        $this->assertSeedFails('unbekannter Rechnungssteller', fn () => $this->seedGroupLevel(str_replace('Rechnungssteller: Rechnungssteller-1', 'Rechnungssteller: Rechnungssteller-9', self::SERIE)));
        $this->assertSeedFails('unbekannter Kundenaccount', fn () => $this->seedGroupLevel(str_replace('Kundenaccount-0', 'Kundenaccount-5', self::SERIE)));
        $this->assertSeedFails('unbekannte Kategorie "Gibt es nicht"', fn () => $this->seedGroupLevel(str_replace('"Zinsen"', '"Gibt es nicht"', self::SERIE)));
    }

    // KI-generiert
    public function test_a_missing_category_fails(): void
    {
        $this->assertSeedFails('Die Zuordnung ergibt keine Kategorie', fn () => $this->seedGroupLevel(str_replace('Kategorie: "Zinsen"', 'Notiz: "x"', self::SERIE)));
    }

    // KI-generiert
    public function test_an_unknown_series_reference_fails(): void
    {
        $this->assertSeedFails('"Serie: Serie-4" gibt es auf dieser Ebene nicht', fn () => $this->seedGroupLevel(invoices: str_replace('Serie-0', 'Serie-4', self::RECHNUNG)));
    }

    // KI-generiert
    public function test_a_recurring_invoice_with_a_series_fails(): void
    {
        $this->assertSeedFails('Nur eine einmalige Rechnung kann zu einer Serie gehören', fn () => $this->seedGroupLevel(invoices: str_replace(
            'Wiederholung: "einmalig"', "Wiederholung: \"monatlich\"\n    Anfang: 1.1.2026\n    Ende: 31.3.2026", self::RECHNUNG,
        )));
    }

    // KI-generiert
    public function test_a_series_among_the_invoices_fails(): void
    {
        $this->assertSeedFails('"Serie-0" ist keine Rechnung', fn () => $this->seedWith("Rechnungen:\n  Verwaltungsgruppe-1:\n".$this->indent(self::SERIE, 4)));
    }

    // KI-generiert
    public function test_unknown_entries_or_levels_in_the_block_fail(): void
    {
        $this->assertSeedFails('unbekannte Einträge "Rechnung-1"', fn () => $this->seedGroupLevel(self::SERIE."\nRechnung-1:\n    Betrag: 1"));
        $this->assertSeedFails('"Verwaltungsgruppe-9" gibt es in der Verwaltungsstruktur nicht', fn () => $this->seedWith("Serien:\n  Verwaltungsgruppe-9:\n".$this->indent(self::SERIE, 4)));
        $this->assertSeedFails('Der Block muss die Verwaltungsstruktur enthalten', fn () => $this->seedWith('Serien: "keine"'));
    }

    // KI-generiert
    public function test_an_empty_level_is_allowed(): void
    {
        $this->seedWith("Serien:\n  Verwaltungsgruppe-1:");

        $this->assertSame(0, InvoiceSeries::count());
    }

    // KI-generiert
    public function test_a_second_seed_run_reuses_the_series(): void
    {
        $this->seedGroupLevel(invoices: self::RECHNUNG);

        $this->seed(TestDataSeeder::class);

        $this->assertSame(1, InvoiceSeries::count());
        $this->assertSame(InvoiceSeries::sole()->id, Invoice::sole()->invoice_series_id);
    }

    // KI-generiert
    public function test_a_series_without_account_and_end_is_open_ended(): void
    {
        $this->seedGroupLevel(str_replace(["    Account: Kundenaccount-0\n", "    Ende: 31.12.2026\n"], '', self::SERIE));

        $series = InvoiceSeries::sole();
        $this->assertNull($series->invoice_issuer_account_id);
        $this->assertNull($series->recurrence_end);
        // Prognose bis zum Prognosehorizont (Standard: Ende des Folgejahres).
        $this->assertSame('2027-02-01', substr((string) $series->forecastCosts()->max('period_date'), 0, 10));
    }

    // KI-generiert
    public function test_bookings_of_a_removed_master_invoice_fail_with_a_clear_message(): void
    {
        // Umstellung auf Serien: Die Stammdaten-Rechnung ist entfernt, die Jahresdatei
        // bucht aber noch auf "Rechnung-7".
        $this->assertSeedFails('Rechnung-7 hat keinen Rechnungssteller', fn () => $this->seedWith(
            "Buchungen:\n  Verwaltungsgruppe-1:\n    Rechnung-7:\n      Buchungen:\n        - 6.2.2026"
        ));
    }
}
