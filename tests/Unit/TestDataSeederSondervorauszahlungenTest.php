<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\SettlementClaim;
use App\Models\SpecialAdvancePayment;
use App\Support\FileStorage;
use Database\Seeders\TestDataSeeder;
use Illuminate\Support\Facades\Storage;

/**
 * Seeder für "Sondervorauszahlung-*" (Konzept.md "### Buchungen"): auf derselben Ebene wie
 * "Forderung-*" am Mietvertrag, mit Abrechnungsintervall, Datum und positivem Betrag als
 * Pflichtangaben, optional Buchungsdatum, Konto, Notiz und Beleg.
 */
class TestDataSeederSondervorauszahlungenTest extends TestDataSeederTestCase
{
    private const SONDERVORAUSZAHLUNG = <<<'YAML'
        Sondervorauszahlung-0:
            Abrechnungsintervall: Intervall-0
            Datum: 15.6.2026
            Betrag: 150,00
            Buchungsdatum: 16.6.2026
            Notiz: "Heizöl"
        YAML;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
    }

    /**
     * @param  string  $mietvertrag  Einträge unter "Buchungen … Mietvertrag-1:", ohne Einrückung
     */
    private function seedWith(string $mietvertrag): void
    {
        $eintraege = preg_replace('/^/m', '                        ', $mietvertrag);

        $this->seedFile(<<<YAML
                Verwaltungsgruppe-1:
                    Verwaltungseinheit-1:
                        Mieteinheit-1:
                            Mietvertrag-1:
        {$eintraege}
        YAML);
    }

    /**
     * @param  string  $buchungen  Inhalt unter "Buchungen:", bereits eingerückt
     */
    private function seedFile(string $buchungen): void
    {
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Konto User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Sondervorauszahlungen"
                Kontosystem: true

                Konto-1:
                    Name: "Giro"
                    Startdatum: 2026-01-01
                    Default: true

                Konto-2:
                    Name: "Rücklage"
                    Startdatum: 2026-01-01

                Intervall-0:
                    Start: 1.1.2026
                    Ende: 31.12.2026

                Verwaltungseinheit-1:
                    Straße: "Weg 1"
                    PLZ: 11111
                    Stadt: "Ort"
                    Mieteinheit-1:
                        Typ: "Wohnung"
                        Mietvertrag-1:
                            MieterId: Mieter-1
                            Beginn: 1.1.2026
                            Mietpreistyp: "Fix"
                            Kaltmiete: 500

            Mieter-1:
                Vorname: "Max"
                Name: "Muster"
                Straße: "A"
                PLZ: 1
                Ort: "B"

            Buchungen:
        {$buchungen}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function assertSeedFails(string $message, string $mietvertrag): void
    {
        try {
            $this->seedWith($mietvertrag);
            $this->fail('Der Seed hätte abbrechen müssen.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }
    }

    // KI-generiert
    public function test_a_sondervorauszahlung_is_seeded_at_the_lease_on_the_default_account(): void
    {
        $this->seedWith(self::SONDERVORAUSZAHLUNG);

        $payment = SpecialAdvancePayment::with('account', 'billingInterval')->sole();
        $this->assertSame(150.0, (float) $payment->amount);
        $this->assertSame('2026-06-15', $payment->date->toDateString());
        $this->assertSame('2026-06-16', $payment->booking_date->toDateString());
        $this->assertSame('Heizöl', $payment->notes);
        $this->assertSame('Giro', $payment->account->name);
        $this->assertSame('2026-01-01', $payment->billingInterval->start_date->toDateString());
    }

    // KI-generiert
    public function test_a_konto_books_it_on_that_account(): void
    {
        $this->seedWith(self::SONDERVORAUSZAHLUNG."\n    Konto: Konto-2");

        $this->assertSame('Rücklage', SpecialAdvancePayment::sole()->account->name);
    }

    // KI-generiert: Wiedererkannt an Mietvertrag, Intervall und Datum; Werte werden angeglichen.
    public function test_seeding_again_updates_instead_of_duplicating(): void
    {
        $this->seedWith(self::SONDERVORAUSZAHLUNG);
        $this->seedWith(str_replace('150,00', '175,00', self::SONDERVORAUSZAHLUNG));

        $this->assertSame(175.0, (float) SpecialAdvancePayment::sole()->amount);
    }

    // KI-generiert: Sondervorauszahlung und Forderung nebeneinander am selben Mietvertrag.
    public function test_it_lives_next_to_forderungen(): void
    {
        $this->seedWith(self::SONDERVORAUSZAHLUNG.<<<'YAML'

        Forderung-0:
            Abrechnungsintervall: Intervall-0
            Datum: 1.3.2027
            Betrag: 20,00
        YAML);

        $this->assertSame(1, SpecialAdvancePayment::count());
        $this->assertSame(1, SettlementClaim::count());
    }

    // KI-generiert
    public function test_a_beleg_is_attached(): void
    {
        file_put_contents($this->fixturePath('heizoel.pdf'), '%PDF-sonder');

        $this->seedWith(self::SONDERVORAUSZAHLUNG."\n    Beleg: heizoel.pdf");

        $payment = SpecialAdvancePayment::sole();
        $this->assertSame('heizoel.pdf', $payment->file_original_name);
        $this->assertSame('%PDF-sonder', FileStorage::disk()->get($payment->file_path));
    }

    // KI-generiert
    public function test_missing_mandatory_values_abort_the_seed(): void
    {
        $this->assertSeedFails('alle drei sind Pflichtangaben', <<<'YAML'
        Sondervorauszahlung-0:
            Datum: 15.6.2026
            Betrag: 150,00
        YAML);
    }

    // KI-generiert
    public function test_a_non_positive_amount_aborts_the_seed(): void
    {
        $this->assertSeedFails('ist positiv', str_replace('150,00', '-150,00', self::SONDERVORAUSZAHLUNG));
        $this->assertSeedFails('ist positiv', str_replace('150,00', '0,00', self::SONDERVORAUSZAHLUNG));
    }

    // KI-generiert
    public function test_an_unknown_key_aborts_the_seed(): void
    {
        $this->assertSeedFails('unbekannte Angabe "Tag"', self::SONDERVORAUSZAHLUNG."\n    Tag: [x]");
    }

    // KI-generiert
    public function test_an_unknown_abrechnungsintervall_aborts_the_seed(): void
    {
        $this->assertSeedFails('kein bestehendes Abrechnungsintervall', str_replace('Intervall-0', 'Intervall-9', self::SONDERVORAUSZAHLUNG));
    }

    // KI-generiert
    public function test_an_unknown_konto_aborts_the_seed(): void
    {
        $this->assertSeedFails('Sondervorauszahlung-0', self::SONDERVORAUSZAHLUNG."\n    Konto: Konto-9");
    }

    // KI-generiert: Jede Jahresdatei nummeriert wieder ab 0 – beide Einträge bleiben erhalten.
    public function test_entries_of_two_year_files_are_both_kept(): void
    {
        $datei = fn (string $datum) => <<<YAML
        Buchungen:
            Verwaltungsgruppe-1:
                Verwaltungseinheit-1:
                    Mieteinheit-1:
                        Mietvertrag-1:
                            Sondervorauszahlung-0:
                                Abrechnungsintervall: Intervall-0
                                Datum: {$datum}
                                Betrag: 50,00
        YAML;
        file_put_contents($this->fixturePath('jahr-1.yaml'), $datei('1.3.2026'));
        file_put_contents($this->fixturePath('jahr-2.yaml'), $datei('1.9.2026'));

        $this->seedFile(<<<'YAML'
                from-File:
                    - jahr-1.yaml
                    - jahr-2.yaml
        YAML);

        $this->assertSame(['2026-03-01', '2026-09-01'], SpecialAdvancePayment::orderBy('date')->get()->map(fn ($p) => $p->date->toDateString())->all());
    }
}
