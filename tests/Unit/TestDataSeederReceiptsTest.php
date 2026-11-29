<?php

// KI-generiert

namespace Tests\Unit;

use App\Models\Invoice;
use App\Support\FileStorage;
use Database\Seeders\CostCategorySeeder;
use Database\Seeders\TestDataSeeder;
use Illuminate\Support\Facades\Storage;

/**
 * "Rechnung" einer Rechnung in den Seed-Daten: relativer Pfad zu einer Datei oder eine
 * Liste solcher Pfade; jede Datei wird hochgeladen und der Rechnung als Beleg
 * zugeordnet (Konzept.md "## Testdaten").
 */
class TestDataSeederReceiptsTest extends TestDataSeederTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(FileStorage::diskName());
        $this->seed(CostCategorySeeder::class);
    }

    private function seedWithReceipt(string $reference): void
    {
        $this->seedWithReceiptYaml('"'.$reference.'"');
    }

    /** $value ist der YAML-Wert von "Rechnung" (auch eine Liste in Flow-Schreibweise). */
    private function seedWithReceiptYaml(string $value): void
    {
        file_put_contents($this->path, <<<YAML
        lang: "de"

        Account-1:
            Name: "Beleg User"
            Passwort: "geheim123"

            Verwaltungsgruppe-1:
                Beschreibung: "Beleg Gruppe"

            Rechnungssteller-1:
                Firma: "Versicherung AG"
                Ort: "Stadt"

            Rechnungen:
                Verwaltungsgruppe-1:
                    Rechnung-1:
                        Rechnungssteller: Rechnungssteller-1
                        Rechnung: {$value}
                        Rechnungsdatum: 1.1.2026
                        Betrag: 100
                        Beschreibung: "Gebäudeversicherung"
                        Wiederholung: "einmalig"
                        Zuordnung:
                            Kategorie: "Sach- und Haftpflichtversicherung"
        YAML);

        $this->seed(TestDataSeeder::class);
    }

    private function receipt(string $name, string $contents = '%PDF-1.4'): void
    {
        if (! is_dir(dirname($this->fixturePath($name)))) {
            mkdir(dirname($this->fixturePath($name)), recursive: true);
        }

        file_put_contents($this->fixturePath($name), $contents);
    }

    // KI-generiert
    public function test_the_file_is_uploaded_and_attached_relative_to_the_seed_file(): void
    {
        $this->receipt('2026-01-02__Rechnung.pdf');

        $this->seedWithReceipt('2026-01-02__Rechnung.pdf');

        $receipt = Invoice::sole()->receipts()->sole();
        $this->assertSame('2026-01-02__Rechnung.pdf', $receipt->original_name);
        FileStorage::disk()->assertExists($receipt->file_path);
        $this->assertSame('%PDF-1.4', FileStorage::disk()->get($receipt->file_path));
    }

    // KI-generiert
    public function test_seeding_again_keeps_the_same_receipt_and_a_new_file_is_added(): void
    {
        $this->receipt('alt.pdf');
        $this->seedWithReceipt('alt.pdf');
        $first = Invoice::sole()->receipts()->sole()->file_path;

        $this->seed(TestDataSeeder::class);
        $this->assertSame($first, Invoice::sole()->receipts()->sole()->file_path);
        $this->assertCount(1, FileStorage::disk()->allFiles());

        $this->receipt('neu.pdf', '%PDF-neu');
        $this->seedWithReceipt('neu.pdf');

        $this->assertSame(['alt.pdf', 'neu.pdf'], Invoice::sole()->receipts->pluck('original_name')->all());
        FileStorage::disk()->assertExists($first);
        $this->assertCount(2, FileStorage::disk()->allFiles());
    }

    // KI-generiert
    public function test_a_list_attaches_every_file_in_order_and_a_rerun_adds_nothing(): void
    {
        $this->receipt('rechnung.pdf', '%PDF-rechnung');
        $this->receipt('korrektur.pdf', '%PDF-korrektur');

        $this->seedWithReceiptYaml('["rechnung.pdf", "korrektur.pdf"]');
        $this->seed(TestDataSeeder::class);

        $receipts = Invoice::sole()->receipts;
        $this->assertSame(['rechnung.pdf', 'korrektur.pdf'], $receipts->pluck('original_name')->all());
        $this->assertSame('%PDF-korrektur', FileStorage::disk()->get($receipts[1]->file_path));
        $this->assertCount(2, FileStorage::disk()->allFiles());
    }

    // KI-generiert
    public function test_empty_entries_in_the_list_and_an_empty_path_are_ignored(): void
    {
        $this->receipt('rechnung.pdf');

        $this->seedWithReceiptYaml('["", "rechnung.pdf", null]');

        $this->assertSame(['rechnung.pdf'], Invoice::sole()->receipts->pluck('original_name')->all());
    }

    // KI-generiert
    public function test_without_a_receipt_the_invoice_has_none(): void
    {
        $this->seedWithReceiptYaml('""');

        $this->assertCount(0, Invoice::sole()->receipts);
    }

    // KI-generiert
    public function test_an_entry_that_is_not_a_path_aborts_with_a_clear_message(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/"Gebäudeversicherung".*"Rechnung" muss ein Dateipfad oder eine Liste von Dateipfaden sein/');

        $this->seedWithReceiptYaml('[{Datei: "rechnung.pdf"}]');
    }

    // KI-generiert
    public function test_a_mapping_instead_of_a_path_aborts_with_a_clear_message(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('"Rechnung" muss ein Dateipfad oder eine Liste von Dateipfaden sein');

        $this->seedWithReceiptYaml('{Datei: "rechnung.pdf"}');
    }

    // KI-generiert
    public function test_a_missing_file_in_a_list_aborts_with_the_invoice_in_the_message(): void
    {
        $this->receipt('rechnung.pdf');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/"Gebäudeversicherung".*Referenzierte Datei nicht gefunden: "fehlt\.pdf"/');

        $this->seedWithReceiptYaml('["rechnung.pdf", "fehlt.pdf"]');
    }

    // KI-generiert
    public function test_a_missing_file_aborts_with_the_invoice_in_the_message(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/"Gebäudeversicherung".*Referenzierte Datei nicht gefunden: "fehlt\.pdf"/');

        $this->seedWithReceipt('fehlt.pdf');
    }

    // KI-generiert
    public function test_a_file_type_that_cannot_be_uploaded_is_rejected(): void
    {
        $this->receipt('notizen.txt', 'Text');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Der Beleg "notizen.txt" hat keinen erlaubten Dateityp');

        $this->seedWithReceipt('notizen.txt');
    }

    // KI-generiert: ein Scan über der früheren 10-MB-Grenze, genau an der neuen Grenze.
    public function test_a_file_exactly_at_the_upload_limit_is_accepted(): void
    {
        $this->receipt('scan.pdf');
        $handle = fopen($this->fixturePath('scan.pdf'), 'r+');
        ftruncate($handle, FileStorage::MAX_KILOBYTES * 1024);
        fclose($handle);

        $this->seedWithReceipt('scan.pdf');

        $receipt = Invoice::sole()->receipts()->sole();
        $this->assertGreaterThan(10 * 1024 * 1024, FileStorage::disk()->size($receipt->file_path));
    }

    // KI-generiert
    public function test_a_file_above_the_upload_limit_is_rejected(): void
    {
        $this->receipt('gross.pdf');
        $handle = fopen($this->fixturePath('gross.pdf'), 'r+');
        ftruncate($handle, FileStorage::MAX_KILOBYTES * 1024 + 1);
        fclose($handle);

        $this->expectException(\RuntimeException::class);
        // KI-generiert: Grenze aus der Konstante, damit sie sich anheben lässt.
        $this->expectExceptionMessage('ist größer als '.(FileStorage::MAX_KILOBYTES / 1024).' MB');

        $this->seedWithReceipt('gross.pdf');
    }
}
