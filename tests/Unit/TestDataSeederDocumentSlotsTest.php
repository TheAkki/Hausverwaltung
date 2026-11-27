<?php

// KI-generiert

namespace Tests\Unit;

use App\Enums\DocumentWarningStart;
use App\Enums\LeaseDocumentSlot;
use App\Models\Group;
use App\Models\GroupDocumentWarning;
use App\Models\Lease;
use App\Services\LeaseDocuments\LeaseDocumentSlots;
use App\Support\FileStorage;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Dokumentenplatzhalter in den Seed-Daten (Konzept.md "## Testdaten"): "Dokumente" eines
 * Mietvertrags (Platzhalter mit Datei und Aktiv, "Other" mit Datei-* und Beschreibung)
 * und "Dokumenten-Warnung" einer Group-*.
 */
class TestDataSeederDocumentSlotsTest extends TestDataSeederTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->seed(CostCategorySeeder::class);
        foreach (['vertrag.pdf', 'vertrag-neu.pdf', 'dsgvo.pdf', 'zaehler.jpg'] as $name) {
            file_put_contents($this->fixturePath($name), '%PDF-1.4');
        }
    }

    /**
     * @param  string  $dokumente  YAML unter dem Mietvertrag, ab Spalte 0
     * @param  string  $warnung  YAML unter der Group-1, ab Spalte 0
     */
    private function seedWith(string $dokumente = '', string $warnung = ''): void
    {
        $dokumente = $this->indent($dokumente, self::LEASE_INDENT);
        $warnung = $this->indent($warnung, self::GROUP_INDENT);
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Dokument User"
            Passwort: "geheim123"

            Group-1:
                Name: "Dokument Gruppe"
                Groups:
                    - Verwaltungsgruppe-1
                Mieter:
                    Mieter-1:
                        Vorname: "Max"
                        Name: "Mustermann"
                        Straße: "A"
                        PLZ: 1
                        Ort: "B"
        {$warnung}

            Verwaltungsgruppe-1:
                Beschreibung: "Dokument VG"

                Intervall-0:
                    Start: 1.1.2026
                    Ende: 31.12.2026

                Verwaltungseinheit-1:
                    Straße: "Dokumentweg 1"
                    PLZ: 11111
                    Stadt: "Dokumentstadt"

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
        {$dokumente}
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    /** Einrückung der Einträge eines Mietvertrags bzw. einer Group-* in seedWith(). */
    private const LEASE_INDENT = 20;

    private const GROUP_INDENT = 8;

    private function indent(string $yaml, int $spaces): string
    {
        return implode("\n", array_map(fn (string $line) => $line === '' ? '' : str_repeat(' ', $spaces).$line, explode("\n", $yaml)));
    }

    private const DOKUMENTE = <<<'YAML'
        Dokumente:
            DSGVO:
                Datei: dsgvo.pdf
                Aktiv: false
            Mietvertrag:
                Datei: vertrag.pdf
            Protokoll-Auszug:
                Aktiv: false
            Kaution-Einzug:
            Other:
                Datei-1:
                    Datei: zaehler.jpg
                    Beschreibung: "Zählerstand"
        YAML;

    private const WARNUNG = <<<'YAML'
        Dokumenten-Warnung:
            DSGVO:
                Aktiv: true
                WarnungAb: "Begin Mietvertrag"
            Kaution-Auszug:
                WarnungAb: "Mietvertrag exisitier"
        YAML;

    public function test_slots_checks_other_documents_and_group_warnings_are_seeded(): void
    {
        $this->seedWith(self::DOKUMENTE, self::WARNUNG);
        $lease = Lease::sole();

        $this->assertSame(['dsgvo.pdf' => 'privacy', 'vertrag.pdf' => 'contract', 'zaehler.jpg' => null], $lease->documents()->orderBy('original_name')->get()
            ->mapWithKeys(fn ($document) => [$document->original_name => $document->slot?->value])->all());
        $this->assertSame('Zählerstand', $lease->documents()->whereNull('slot')->sole()->description);
        $checks = app(LeaseDocumentSlots::class)->checks($lease);
        $this->assertFalse($checks['privacy']);
        $this->assertFalse($checks['handover_move_out']);
        $this->assertTrue($checks['deposit_receipt']);

        $group = Group::where('name', 'Dokument Gruppe')->sole();
        $privacy = GroupDocumentWarning::where('group_id', $group->id)->where('slot', LeaseDocumentSlot::Privacy)->sole();
        $this->assertTrue($privacy->active);
        $this->assertSame(DocumentWarningStart::LeaseStart, $privacy->warning_start);
        $payout = GroupDocumentWarning::where('group_id', $group->id)->where('slot', LeaseDocumentSlot::DepositPayout)->sole();
        $this->assertFalse($payout->active, 'Ohne "Aktiv" bleibt der Standard.');
        $this->assertSame(DocumentWarningStart::ContractStored, $payout->warning_start);
    }

    public function test_a_second_run_keeps_the_files_and_a_new_name_replaces_the_slot_file(): void
    {
        $this->seedWith(self::DOKUMENTE);
        $first = Lease::sole()->documents()->where('slot', LeaseDocumentSlot::Contract)->sole();

        $this->seed(TestDataSeeder::class);
        $this->assertSame($first->id, Lease::sole()->documents()->where('slot', LeaseDocumentSlot::Contract)->sole()->id);
        $this->assertSame(3, Lease::sole()->documents()->count());

        $this->seedWith(str_replace(['vertrag.pdf', 'Zählerstand'], ['vertrag-neu.pdf', 'Zähler neu'], self::DOKUMENTE));
        $lease = Lease::sole();
        $this->assertSame('vertrag-neu.pdf', $lease->documents()->where('slot', LeaseDocumentSlot::Contract)->sole()->original_name);
        $this->assertSame('Zähler neu', $lease->documents()->whereNull('slot')->sole()->description);
        FileStorage::disk()->assertMissing($first->file_path);
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function invalidEntries(): array
    {
        return [
            'unbekannter Platzhalter' => ["Dokumente:\n    Ausweis:\n        Datei: dsgvo.pdf", '', 'unbekannte Einträge "Ausweis"'],
            'Liste statt Einträge' => ["Dokumente:\n    - dsgvo.pdf", '', 'erwartet die Einträge'],
            'unbekanntes Feld' => ["Dokumente:\n    DSGVO:\n        Pfad: dsgvo.pdf", '', 'unbekannte Einträge "Pfad"'],
            'Aktiv kein Wahrheitswert' => ["Dokumente:\n    DSGVO:\n        Aktiv: \"ja\"", '', '"Aktiv" muss true oder false sein'],
            'leerer Pfad' => ["Dokumente:\n    DSGVO:\n        Datei: \"\"", '', '"Datei" braucht einen Pfad'],
            'fehlende Datei' => ["Dokumente:\n    DSGVO:\n        Datei: fehlt.pdf", '', 'Dokumente.DSGVO'],
            'unzulässiger Dateityp' => ["Dokumente:\n    DSGVO:\n        Datei: seeddata.yaml", '', 'Dokumente.DSGVO'],
            'Other als Liste' => ["Dokumente:\n    Other:\n        - zaehler.jpg", '', 'Dokumente.Other: erwartet Einträge'],
            'Other unbekannter Eintrag' => ["Dokumente:\n    Other:\n        Bild-1:\n            Datei: zaehler.jpg", '', 'unbekannter Eintrag "Bild-1"'],
            'Other ohne Datei' => ["Dokumente:\n    Other:\n        Datei-1:\n            Beschreibung: \"x\"", '', '"Datei" braucht einen Pfad'],
            'Other Beschreibung als Liste' => ["Dokumente:\n    Other:\n        Datei-1:\n            Datei: zaehler.jpg\n            Beschreibung: [a]", '', '"Beschreibung" muss ein Text sein'],
            'Other fehlende Datei' => ["Dokumente:\n    Other:\n        Datei-1:\n            Datei: fehlt.jpg", '', 'Dokumente.Other.Datei-1'],
            'unbekannter Zeitpunkt' => ['', "Dokumenten-Warnung:\n    DSGVO:\n        WarnungAb: \"morgen\"", '"WarnungAb" muss einer dieser Werte sein: Erstellen'],
            'Warnung Aktiv als Text' => ['', "Dokumenten-Warnung:\n    DSGVO:\n        Aktiv: \"ja\"", 'Dokumenten-Warnung.DSGVO: "Aktiv" muss true oder false sein'],
            'Warnung unbekannter Platzhalter' => ['', "Dokumenten-Warnung:\n    Ausweis:\n        Aktiv: true", 'Dokumenten-Warnung: unbekannte Einträge "Ausweis"'],
        ];
    }

    #[DataProvider('invalidEntries')]
    public function test_invalid_entries_abort_the_seed(string $dokumente, string $warnung, string $message): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage($message);

        $this->seedWith($dokumente, $warnung);
    }

    public function test_empty_sections_change_nothing(): void
    {
        $this->seedWith("Dokumente:\n    Other:", 'Dokumenten-Warnung:');

        $this->assertSame(0, Lease::sole()->documents()->count());
        $this->assertSame(0, GroupDocumentWarning::count());
    }
}
