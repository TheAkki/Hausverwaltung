<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Lease;
use App\Models\SettlementClaim;
use App\Support\FileStorage;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Dateien in den Seed-Daten: "Dateien" eines Mietvertrags (Liste oder einzelner Pfad)
 * und der Beleg "Forderung" einer Forderung (Konzept.md "## Testdaten").
 */
class TestDataSeederLeaseFilesTest extends TestDataSeederTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->seed(CostCategorySeeder::class);
    }

    /**
     * @param  string  $dateien  YAML-Zeile(n) unter dem Mietvertrag, bereits eingerückt
     * @param  string  $forderung  YAML-Zeile(n) unter der Forderung, bereits eingerückt
     */
    private function seedWith(string $dateien = '', string $forderung = ''): void
    {
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Datei User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Datei Gruppe"

                Intervall-0:
                    Start: 1.1.2026
                    Ende: 31.12.2026

                Verwaltungseinheit-1:
                    Straße: "Dateiweg 1"
                    PLZ: 11111
                    Stadt: "Dateistadt"

                    Mieteinheit-1:
                        Typ: "Wohnung"
                        Größe: 60
                        Beschreibung: "EG"

                        Mietvertrag-1:
                            MieterId: Mieter-1
                            Beginn: 1.1.2026
                            Mietpreistyp: "Fix"
                            Kaltmiete: 500
                            Nebenkosten: 100
        {$dateien}
                            Intervall-0:
                                Personen: 1

            Mieter-1:
                Vorname: "Max"
                Name: "Mustermann"
                Straße: "A"
                PLZ: 1
                Ort: "B"

            Buchungen:
                Verwaltungsgruppe-1:
                    Verwaltungseinheit-1:
                        Mieteinheit-1:
                            Mietvertrag-1:
                                Forderung-0:
                                    Abrechnungsintervall: Intervall-0
                                    Datum: 1.3.2026
                                    Betrag: 120,50
        {$forderung}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function file(string $name, string $contents = '%PDF-1.4'): void
    {
        file_put_contents($this->fixturePath($name), $contents);
    }

    /**
     * @return list<string>
     */
    private function documentNames(): array
    {
        return Lease::sole()->documents()->orderBy('id')->pluck('original_name')->all();
    }

    // KI-generiert
    public function test_every_listed_file_becomes_a_lease_document(): void
    {
        $this->file('mietvertrag.pdf', '%PDF-vertrag');
        $this->file('protokoll.jpg', 'JPG');

        $this->seedWith(<<<'YAML'
                            Dateien:
                                - mietvertrag.pdf
                                - protokoll.jpg
        YAML);

        $this->assertSame(['mietvertrag.pdf', 'protokoll.jpg'], $this->documentNames());
        $document = Lease::sole()->documents()->first();
        $this->assertSame('%PDF-vertrag', FileStorage::disk()->get($document->file_path));
    }

    // KI-generiert
    public function test_a_single_path_without_a_list_is_one_document(): void
    {
        $this->file('vertrag.pdf');

        $this->seedWith('                    Dateien: vertrag.pdf');

        $this->assertSame(['vertrag.pdf'], $this->documentNames());
    }

    // KI-generiert
    public function test_seeding_again_does_not_duplicate_documents_and_adds_new_ones(): void
    {
        $this->file('a.pdf');
        $this->file('b.pdf');
        $this->seedWith('                    Dateien: [a.pdf]');

        $this->seedWith('                    Dateien: [a.pdf, b.pdf]');

        $this->assertSame(['a.pdf', 'b.pdf'], $this->documentNames());
        $this->assertCount(2, FileStorage::disk()->allFiles());
    }

    // KI-generiert
    public function test_a_lease_without_files_has_no_documents(): void
    {
        $this->seedWith();

        $this->assertSame([], $this->documentNames());
        $this->assertNull(SettlementClaim::sole()->file_path);
    }

    // KI-generiert
    public function test_a_missing_lease_document_aborts_with_the_lease_in_the_message(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Mietvertrag .*Beginn 2026-01-01.*Dateien: Referenzierte Datei nicht gefunden: "fehlt\.pdf"/');

        $this->seedWith('                    Dateien: [fehlt.pdf]');
    }

    // KI-generiert
    public function test_a_lease_document_with_a_forbidden_type_is_rejected(): void
    {
        $this->file('skript.sh', 'echo');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Das Dokument "skript.sh" hat keinen erlaubten Dateityp');

        $this->seedWith('                    Dateien: [skript.sh]');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidDateien(): array
    {
        return [
            'leere Liste' => ['                    Dateien: []'],
            'leerer Eintrag' => ['                    Dateien: [""]'],
            'Zahl in der Liste' => ['                    Dateien: [42]'],
            'Zuordnung statt Liste' => ['                    Dateien: { vertrag: a.pdf }'],
            'Zahl statt Pfad' => ['                    Dateien: 42'],
        ];
    }

    // KI-generiert
    #[DataProvider('invalidDateien')]
    public function test_an_invalid_dateien_value_aborts_instead_of_being_skipped(string $dateien): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/"Dateien" (muss eine Liste von Pfaden sein|enthält einen leeren oder ungültigen Pfad)/');

        $this->seedWith($dateien);
    }

    // KI-generiert
    public function test_the_forderung_file_is_attached_to_the_settlement_claim(): void
    {
        $this->file('abrechnung-2025.pdf', '%PDF-bka');

        $this->seedWith(forderung: '                            Forderung: abrechnung-2025.pdf');

        $claim = SettlementClaim::sole();
        $this->assertSame('abrechnung-2025.pdf', $claim->file_original_name);
        $this->assertSame('%PDF-bka', FileStorage::disk()->get($claim->file_path));
    }

    // KI-generiert
    public function test_seeding_again_keeps_the_claim_file_and_a_new_name_replaces_it(): void
    {
        $this->file('alt.pdf');
        $this->seedWith(forderung: '                            Forderung: alt.pdf');
        $first = SettlementClaim::sole()->file_path;

        $this->seedWith(forderung: '                            Forderung: alt.pdf');
        $this->assertSame($first, SettlementClaim::sole()->file_path);

        $this->file('neu.pdf', '%PDF-neu');
        $this->seedWith(forderung: '                            Forderung: neu.pdf');

        $claim = SettlementClaim::sole();
        $this->assertSame('neu.pdf', $claim->file_original_name);
        FileStorage::disk()->assertMissing($first);
        $this->assertCount(1, FileStorage::disk()->allFiles());
    }

    // KI-generiert
    public function test_a_missing_claim_file_aborts_with_the_claim_in_the_message(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/Forderung-0 des Mietvertrags .*Referenzierte Datei nicht gefunden: "fehlt\.pdf"/');

        $this->seedWith(forderung: '                            Forderung: fehlt.pdf');
    }

    // KI-generiert
    public function test_an_empty_claim_file_reference_aborts(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"Forderung" muss ein Pfad zu einer Datei sein');

        $this->seedWith(forderung: '                            Forderung: ""');
    }

    // KI-generiert
    public function test_a_claim_file_above_the_upload_limit_is_rejected(): void
    {
        $this->file('gross.pdf');
        $handle = fopen($this->fixturePath('gross.pdf'), 'r+');
        ftruncate($handle, FileStorage::MAX_KILOBYTES * 1024 + 1);
        fclose($handle);

        $this->expectException(\RuntimeException::class);
        // KI-generiert: Grenze aus der Konstante, damit sie sich anheben lässt.
        $this->expectExceptionMessage('Der Beleg "gross.pdf" ist größer als '.(FileStorage::MAX_KILOBYTES / 1024).' MB');

        $this->seedWith(forderung: '                            Forderung: gross.pdf');
    }
}
